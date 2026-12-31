<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Exceptions\TooManyStopwatchPeople;
use SpeedPuzzling\Web\Message\AddStopwatchPeople;
use SpeedPuzzling\Web\Message\AssignStopwatchPuzzle;
use SpeedPuzzling\Web\Message\JoinStopwatch;
use SpeedPuzzling\Web\Message\LeaveStopwatch;
use SpeedPuzzling\Web\Message\RemoveStopwatchPerson;
use SpeedPuzzling\Web\Message\ResetStopwatch;
use SpeedPuzzling\Web\Message\SetStopwatchBackToZero;
use SpeedPuzzling\Web\Message\ShowStopwatchJoinCode;
use SpeedPuzzling\Web\Services\AfterResponse;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Services\StopwatchJoinCode;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * Joining a stopwatch by its code or from its list, leaving it, and who hears of it
 */
final class JoinStopwatchHandlerTest extends KernelTestCase
{
    use StopwatchesToJoin;

    private const string OWNER = PlayerFixture::PLAYER_REGULAR;
    private const string OWNER_USER = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string EVA = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string EVA_USER = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID;
    private const string BEN = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string BEN_USER = PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testByTheCodeAndASecondTapChangesNothing(): void
    {
        [$id, $code] = $this->stopwatchToJoin(self::OWNER, ['Aunt Zoe']);

        $this->join($id, self::EVA_USER, $code);
        $before = $this->rows($id);
        $this->join($id, self::EVA_USER, $code);

        self::assertSame($before, $this->rows($id));
        self::assertSame(['Aunt Zoe', self::EVA], array_column($before, 'who'));
        self::assertSame([false, true], array_column($before, 'joined'));
        self::assertSame(self::EVA, $before[1]['added_by'], 'nobody else put them there');
    }

    public function testFromTheListWithoutACodeAndOnlyFromTheList(): void
    {
        [$id] = $this->stopwatchToJoin(self::OWNER, [$this->code(self::EVA)]);
        // The code ran out meanwhile: who is on the list needs none
        $this->database->executeStatement("UPDATE stopwatch SET join_token_expires_at = '2000-01-01' WHERE id = ?", [$id]);

        $this->join($id, self::EVA_USER, null);

        self::assertSame([true], array_column($this->rows($id), 'joined'));
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new JoinStopwatch(Uuid::fromString($id), self::BEN_USER)));
    }

    public function testEveryRefusalIsTheSame(): void
    {
        [$id, $code] = $this->stopwatchToJoin(self::OWNER);
        $uuid = Uuid::fromString($id);
        $good = new JoinStopwatch($uuid, self::EVA_USER, StopwatchJoinCode::hashOf($code));

        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new JoinStopwatch($uuid, self::EVA_USER, StopwatchJoinCode::hashOf(str_repeat('0', 32)))), 'another code');
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new JoinStopwatch($uuid, self::OWNER_USER, StopwatchJoinCode::hashOf($code))), 'their own');

        foreach (
            [
                'ran out' => ["join_token_expires_at = '2000-01-01'", "join_token_expires_at = '2100-01-01'"],
                'started' => ["status = 'running'", "status = 'not_started'"],
                'of one phone' => ["kind = 'own'", "kind = 'each'"],
            ] as $why => [$set, $back]
        ) {
            $this->database->executeStatement("UPDATE stopwatch SET {$set} WHERE id = ?", [$id]);
            self::assertInstanceOf(StopwatchNotFound::class, $this->refused($good), $why);
            $this->database->executeStatement("UPDATE stopwatch SET {$back} WHERE id = ?", [$id]);
        }

        foreach ([[self::OWNER, self::EVA], [self::EVA, self::OWNER]] as [$blocker, $blocked]) {
            $this->database->executeStatement("INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (gen_uuid_v7(), ?, ?, '2026-01-01')", [$blocker, $blocked]);
            self::assertInstanceOf(StopwatchNotFound::class, $this->refused($good), 'a block, either way');
            $this->database->executeStatement('DELETE FROM user_block WHERE blocker_id = ? AND blocked_id = ?', [$blocker, $blocked]);
        }

        self::assertSame([], $this->rows($id));
        $this->dispatch($good);
        self::assertCount(1, $this->rows($id), 'nothing else was in the way');
    }

    public function testWhoLeftComesBackByTheCodeAndWhoWasTakenOutDoesNot(): void
    {
        [$id, $code] = $this->stopwatchToJoin(self::OWNER);
        $uuid = Uuid::fromString($id);
        $this->join($id, self::EVA_USER, $code);

        $this->dispatch(new LeaveStopwatch($uuid, self::EVA_USER));
        $this->dispatch(new LeaveStopwatch($uuid, self::EVA_USER));
        self::assertSame([true], array_column($this->rows($id), 'gone'));

        $this->join($id, self::EVA_USER, $code);
        $row = $this->rows($id);
        self::assertSame([[true, false]], array_map(static fn (array $person): array => [$person['joined'], $person['gone']], $row));

        $this->dispatch(new RemoveStopwatchPerson($uuid, self::OWNER_USER, $row[0]['id']));
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new JoinStopwatch($uuid, self::BEN_USER, StopwatchJoinCode::hashOf($code))), 'the code that was shown to them is over');

        $this->dispatch(new ShowStopwatchJoinCode($uuid, self::OWNER_USER));
        $next = $this->joinCodeOf($id);
        self::assertNotSame($code, $next);
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new JoinStopwatch($uuid, self::EVA_USER, StopwatchJoinCode::hashOf($next))));

        // The owner thought better of it
        $this->dispatch(new AddStopwatchPeople($uuid, self::OWNER_USER, [$this->code(self::EVA)]));
        $this->join($id, self::EVA_USER, null);
        self::assertSame([[true, false]], array_map(static fn (array $person): array => [$person['joined'], $person['gone']], $this->rows($id)));
    }

    public function testAFullListTakesOnlyWhoIsOnIt(): void
    {
        $guests = array_map(static fn (int $number): string => 'Guest ' . $number, range(2, PuzzlersGrouping::MOST_CO_PUZZLERS));
        [$id, $code] = $this->stopwatchToJoin(self::OWNER, [$this->code(self::EVA), ...$guests]);

        self::assertInstanceOf(TooManyStopwatchPeople::class, $this->refused(new JoinStopwatch(Uuid::fromString($id), self::BEN_USER, StopwatchJoinCode::hashOf($code))));
        $this->join($id, self::EVA_USER, $code);
        self::assertCount(PuzzlersGrouping::MOST_CO_PUZZLERS, $this->rows($id));

        $this->dispatch(new LeaveStopwatch(Uuid::fromString($id), self::EVA_USER));
        $this->join($id, self::BEN_USER, $code);
        self::assertInstanceOf(TooManyStopwatchPeople::class, $this->refused(new JoinStopwatch(Uuid::fromString($id), self::EVA_USER, StopwatchJoinCode::hashOf($code))), 'their place was given away');
    }

    public function testTheCodeIsTheOwnersAndStaysTheSameOne(): void
    {
        [$id, $code] = $this->stopwatchToJoin(self::OWNER);
        $uuid = Uuid::fromString($id);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $code);
        self::assertStringNotContainsString($code, (string) json_encode($this->database->fetchAssociative('SELECT * FROM stopwatch WHERE id = ?', [$id])), 'the database lets nobody in');

        $this->database->executeStatement("UPDATE stopwatch SET join_token_expires_at = '2000-01-01' WHERE id = ?", [$id]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new ShowStopwatchJoinCode($uuid, self::EVA_USER)));
        $this->dispatch(new ShowStopwatchJoinCode($uuid, self::OWNER_USER));
        self::assertSame($code, $this->joinCodeOf($id));
        $this->join($id, self::EVA_USER, $code);

        $this->database->executeStatement("UPDATE stopwatch SET kind = 'own' WHERE id = ?", [$id]);
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new ShowStopwatchJoinCode($uuid, self::OWNER_USER)));
    }

    public function testBackToZeroKeepsWhoJoinedAndEndsTheCode(): void
    {
        [$id, $code] = $this->stopwatchToJoin(self::OWNER);
        $this->join($id, self::EVA_USER, $code);
        $this->database->executeStatement("UPDATE stopwatch SET status = 'paused', countdown_seconds = 10 WHERE id = ?", [$id]);
        $new = Uuid::uuid7();

        $this->dispatch(new SetStopwatchBackToZero(Uuid::fromString($id), $new, self::OWNER_USER));

        self::assertSame([true], array_column($this->rows($new->toString()), 'joined'));
        self::assertSame(
            ['kind' => 'each', 'countdown_seconds' => 10, 'join_token_hash' => null],
            $this->database->fetchAssociative('SELECT kind, countdown_seconds, join_token_hash FROM stopwatch WHERE id = ?', [$new->toString()]),
        );
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new JoinStopwatch($new, self::BEN_USER, StopwatchJoinCode::hashOf($code))));
    }

    public function testNobodyLeavesTheListOfOnePhone(): void
    {
        [$id] = $this->stopwatchToJoin(self::OWNER, [$this->code(self::EVA)]);
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new LeaveStopwatch(Uuid::fromString($id), self::BEN_USER)));

        $this->database->executeStatement("UPDATE stopwatch SET kind = 'own' WHERE id = ?", [$id]);
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new LeaveStopwatch(Uuid::fromString($id), self::EVA_USER)));
        self::assertSame([false], array_column($this->rows($id), 'gone'));
    }

    /**
     * The owner and who joined, never who did it, never who is only a name on the list - and the message says nothing about anybody
     */
    public function testWhoIsTold(): void
    {
        [$id, $code] = $this->stopwatchToJoin(self::OWNER, [$this->code(PlayerFixture::PLAYER_ADMIN)]);
        $uuid = Uuid::fromString($id);
        $news = ['type' => 'stopwatch', 'stopwatchId' => $id, 'goesOnAs' => null];
        self::assertSame([], $this->told(), 'preparing it is nobody\'s news');

        $this->join($id, self::EVA_USER, $code);
        self::assertSame([[self::OWNER, $news]], $this->told());

        $this->join($id, self::EVA_USER, $code);
        self::assertSame([], $this->told(), 'nothing changed');

        $this->join($id, self::BEN_USER, $code);
        self::assertSame([[self::OWNER, $news], [self::EVA, $news]], $this->told());

        $this->dispatch(new AssignStopwatchPuzzle($uuid, self::OWNER_USER, PuzzleFixture::PUZZLE_500_02));
        self::assertSame([[self::EVA, $news], [self::BEN, $news]], $this->told());

        $this->dispatch(new RemoveStopwatchPerson($uuid, self::OWNER_USER, $this->rows($id)[1]['id']));
        self::assertSame([[self::BEN, $news], [self::EVA, $news]], $this->told(), 'also who was taken out: their page shows it no longer');

        $this->database->executeStatement("UPDATE stopwatch SET status = 'paused' WHERE id = ?", [$id]);
        $new = Uuid::uuid7();
        $this->dispatch(new SetStopwatchBackToZero($uuid, $new, self::OWNER_USER));
        self::assertSame([[self::BEN, ['type' => 'stopwatch', 'stopwatchId' => $id, 'goesOnAs' => $new->toString()]]], $this->told());

        $this->dispatch(new ResetStopwatch($new, self::OWNER_USER));
        self::assertSame([[self::BEN, ['type' => 'stopwatch', 'stopwatchId' => $new->toString(), 'goesOnAs' => null]]], $this->told());
    }

    private function join(string $id, string $userId, null|string $code): void
    {
        $this->dispatch(new JoinStopwatch(Uuid::fromString($id), $userId, $code === null ? null : StopwatchJoinCode::hashOf($code)));
    }

    /**
     * @return list<array{string, mixed}> player => what the message says
     */
    private function told(): array
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);
        self::getContainer()->get(AfterResponse::class)->run();
        $told = [];

        foreach ($hub->getPublishedUpdates() as $update) {
            $topic = $update->getTopics()[0];
            self::assertIsString($topic);

            if (str_starts_with($topic, '/stopwatches/')) {
                self::assertTrue($update->isPrivate());
                $told[] = [substr($topic, strlen('/stopwatches/')), json_decode($update->getData(), true, flags: JSON_THROW_ON_ERROR)];
            }
        }

        $hub->reset();

        return $told;
    }

    private function code(string $playerId): string
    {
        $code = $this->database->fetchOne('SELECT code FROM player WHERE id = ?', [$playerId]);
        self::assertIsString($code);

        return '#' . strtoupper($code);
    }

    /**
     * @return list<array{id: string, who: string, added_by: null|string, joined: bool, gone: bool}>
     */
    private function rows(string $stopwatchId): array
    {
        /** @var list<array{id: string, who: string, added_by: null|string, joined: bool, gone: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(
            'SELECT id, COALESCE(player_id::text, guest_name) AS who, added_by_id AS added_by, joined_at IS NOT NULL AS joined, gone_at IS NOT NULL AS gone FROM stopwatch_person WHERE stopwatch_id = ? ORDER BY position',
            [$stopwatchId],
        );

        return $rows;
    }

    private function dispatch(object $message): void
    {
        // What the test changed by SQL is read again
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
    }

    /**
     * @phpstan-impure the same message is refused for one reason after another
     */
    private function refused(object $message): null|Throwable
    {
        try {
            $this->dispatch($message);
        } catch (HandlerFailedException $exception) {
            return $exception->getPrevious();
        } catch (StopwatchNotFound $exception) {
            // The bus unwraps what answers 404 by itself
            return $exception;
        }

        return null;
    }
}
