<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchAlreadyStarted;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\AddStopwatchPeople;
use SpeedPuzzling\Web\Message\ChooseStopwatchKind;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\JoinStopwatch;
use SpeedPuzzling\Web\Message\LeaveStopwatch;
use SpeedPuzzling\Web\Message\MarkStopwatchPersonDone;
use SpeedPuzzling\Web\Message\RemoveStopwatchPerson;
use SpeedPuzzling\Web\Message\ResetStopwatch;
use SpeedPuzzling\Web\Message\ResumeStopwatch;
use SpeedPuzzling\Web\Message\SetStopwatchBackToZero;
use SpeedPuzzling\Web\Message\ShowStopwatchJoinCode;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Message\StopStopwatch;
use SpeedPuzzling\Web\Query\GetStopwatch;
use SpeedPuzzling\Web\Query\GetStopwatchParty;
use SpeedPuzzling\Web\Results\StopwatchPartyMember;
use SpeedPuzzling\Web\Services\AfterResponse;
use SpeedPuzzling\Web\Services\StopwatchJoinCode;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\StopwatchKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * Everybody at their own pace (docs/features/stopwatch.md "Own pace"): one start, and a clock of their own for everybody who joined
 */
final class StopwatchCommonStartTest extends KernelTestCase
{
    use OverridesFeatureFlagEnv;
    use StopwatchesToJoin;

    private const string OWNER = PlayerFixture::PLAYER_REGULAR;
    private const string OWNER_USER = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string EVA = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string EVA_USER = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID;
    private const string BEN = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string BEN_USER = PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID;

    private Connection $database;
    private MockClock $clock;

    protected function setUp(): void
    {
        // Where one clock on several phones is on, who joined stays in when the kind changes: SharedStopwatchTest
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', 'nobody');
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        /** @var MockClock $clock the test environment's clock (config/services_test.php) */
        $clock = self::getContainer()->get(ClockInterface::class);
        $this->clock = $clock;
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testEverybodyWhoJoinedGetsAClockThatBeginsAtTheSameMoment(): void
    {
        [$id, $code] = $this->stopwatchToJoin(self::OWNER, ['Aunt Zoe', $this->codeOf(PlayerFixture::PLAYER_ADMIN)], PuzzleFixture::PUZZLE_500_02);
        $this->join($id, self::EVA_USER, $code);
        $this->join($id, self::BEN_USER, $code);
        $tap = $this->clock->now();

        // Tapped two seconds ago, and sent twice
        $this->clock->sleep(2);
        $this->start($id, tappedMillisecondsAgo: 2000);
        $this->start($id, tappedMillisecondsAgo: 2000);

        $start = $tap->modify('+4 seconds')->format('Y-m-d H:i:s.v');
        $clocks = $this->database->fetchAllAssociative(
            "SELECT player_id, kind, status, name, puzzle_id, laps->0->>'start' AS start, countdown_seconds FROM stopwatch WHERE id = :id OR id IN (SELECT own_stopwatch_id FROM stopwatch_person WHERE stopwatch_id = :id) ORDER BY kind, player_id",
            ['id' => $id],
        );
        $running = ['status' => 'running', 'name' => null, 'puzzle_id' => PuzzleFixture::PUZZLE_500_02, 'start' => $start, 'countdown_seconds' => 4];
        $owners = [self::EVA, self::BEN];
        sort($owners);

        self::assertSame([
            ['player_id' => self::OWNER, 'kind' => 'each', ...$running],
            ['player_id' => $owners[0], 'kind' => 'own', ...$running],
            ['player_id' => $owners[1], 'kind' => 'own', ...$running],
        ], $clocks, 'nobody who is only a name has one');

        // Inside the countdown a clock stands at 0:00, and a Stop that got through all the same does not go below it
        $own = $this->clockOf($id, self::EVA);
        self::assertSame(0, self::getContainer()->get(GetStopwatch::class)->byId($own)->interval);
        $this->dispatch(new StopStopwatch(Uuid::fromString($own), self::EVA_USER, 0, 1));
        self::assertSame(0, self::getContainer()->get(GetStopwatch::class)->byId($own)->totalMilliseconds);
    }

    /**
     * Made while she waits: her page lost the stopwatch, so no clock starts on her phone. Made later: hers goes on, without the list
     */
    public function testABlockBetweenTheOwnerAndWhoJoined(): void
    {
        $party = self::getContainer()->get(GetStopwatchParty::class);
        $block = fn (string $blocker, string $blocked): int|string => $this->database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (gen_uuid_v7(), ?, ?, '2026-01-01')",
            [$blocker, $blocked],
        );
        [$id, $code] = $this->stopwatchToJoin(self::OWNER);
        $this->join($id, self::EVA_USER, $code);
        $this->join($id, self::BEN_USER, $code);

        foreach ([[self::EVA, self::OWNER], [self::OWNER, self::EVA]] as [$blocker, $blocked]) {
            $this->database->executeStatement('DELETE FROM user_block WHERE blocker_id = ?', [self::EVA]);
            self::assertNotNull($party->state($id, self::EVA_USER));
            $block($blocker, $blocked);
            self::assertNull($party->state($id, self::EVA_USER), $blocker . ' blocked');
            self::assertSame([], $party->members($id, self::EVA));
        }

        $this->start($id);
        self::assertSame(2, $this->clocksOfAll($id), 'the owner and Ben');
        self::assertCount(2, $this->list($id));
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new JoinStopwatch(Uuid::fromString($id), self::EVA_USER, StopwatchJoinCode::hashOf($code))));

        $ben = $this->clockOf($id, self::BEN);
        self::assertCount(2, $party->members($id, self::BEN));
        $block(self::BEN, self::OWNER);
        self::assertNull($party->state($id, self::BEN_USER));
        self::assertSame([], $party->members($id, self::BEN));
        self::assertSame('running', self::getContainer()->get(GetStopwatch::class)->byId($ben, self::BEN)->status->value);
        self::assertCount(2, $this->list($id), 'the owner is not told');
    }

    public function testEverybodyStopsOnlyTheirOwn(): void
    {
        [$id, $eva] = $this->startedWithEva(['Aunt Zoe']);
        $this->clock->sleep(64);
        $this->dispatch(new StopStopwatch(Uuid::fromString($eva), self::EVA_USER, 60_250, 1));

        self::assertSame([self::EVA . ' done 60250', self::OWNER . ' puzzling', 'Aunt Zoe puzzling'], $this->list($id));

        // Stop is also a break
        $this->clock->sleep(10);
        $this->dispatch(new ResumeStopwatch(Uuid::fromString($eva), self::EVA_USER, 0, 1));
        self::assertSame([self::OWNER . ' puzzling', 'Aunt Zoe puzzling', self::EVA . ' puzzling'], $this->list($id));
        $this->clock->sleep(5);
        $this->dispatch(new StopStopwatch(Uuid::fromString($eva), self::EVA_USER, null, 2));
        $this->dispatch(new StopStopwatch(Uuid::fromString($id), self::OWNER_USER, null, 1));
        self::assertSame([self::EVA . ' done 65250', self::OWNER . ' done 79000', 'Aunt Zoe puzzling'], $this->list($id), 'without the break');

        // A day later nobody waits for her any more
        $this->clock->sleep(86_400);
        self::assertSame('Aunt Zoe no_time', $this->list($id)[2]);

        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new StopStopwatch(Uuid::fromString($id), self::EVA_USER, null, 1)), 'the owner\'s clock is the owner\'s');
    }

    public function testJoiningOneThatRunsAlsoAfterTheOwnerSavedTheirTime(): void
    {
        [$id, $code] = $this->stopwatchToJoin(self::OWNER, [$this->codeOf(self::BEN)]);
        $this->start($id);
        $this->clock->sleep(304);
        $this->dispatch(new MarkStopwatchPersonDone(Uuid::fromString($id), self::OWNER_USER, $this->personOf($id, self::BEN), 290_500));
        $this->database->executeStatement("UPDATE stopwatch SET status = 'finished' WHERE id = ?", [$id]);

        $this->join($id, self::EVA_USER, $code);
        $this->join($id, self::EVA_USER, $code);
        $detail = self::getContainer()->get(GetStopwatch::class)->byId($this->clockOf($id, self::EVA), self::EVA);
        self::assertSame(['running', 300], [$detail->status->value, $detail->interval]);

        // The owner's phone had stopped him already: his own begins with that time, and he can go on or save it
        $this->join($id, self::BEN_USER, null);
        $detail = self::getContainer()->get(GetStopwatch::class)->byId($this->clockOf($id, self::BEN), self::BEN);
        self::assertSame(['paused', 290_500], [$detail->status->value, $detail->totalMilliseconds]);
        self::assertNull($this->database->fetchOne('SELECT done_after_milliseconds FROM stopwatch_person WHERE player_id = ? AND stopwatch_id = ?', [self::BEN, $id]));

        // The list stays open, and so does the code
        $this->dispatch(new AddStopwatchPeople(Uuid::fromString($id), self::OWNER_USER, ['Late Guest']));
        self::assertContains('Late Guest puzzling', $this->list($id));
        $this->dispatch(new ShowStopwatchJoinCode(Uuid::fromString($id), self::OWNER_USER));

        // Twelve hours after the start
        $this->database->executeStatement("UPDATE stopwatch SET join_token_expires_at = '2100-01-01' WHERE id = ?", [$id]);
        $this->clock->sleep(12 * 3600 - 301);
        $late = new JoinStopwatch(Uuid::fromString($id), 'auth0|admin003', StopwatchJoinCode::hashOf($code));
        $this->clock->sleep(1);
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused($late));
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new ShowStopwatchJoinCode(Uuid::fromString($id), self::OWNER_USER)));
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new AddStopwatchPeople(Uuid::fromString($id), self::OWNER_USER, ['Too Late'])));
        $this->clock->modify('-2 seconds');
        $this->dispatch($late);
        self::assertSame(12 * 3600 - 2, self::getContainer()->get(GetStopwatch::class)->byId($this->clockOf($id, PlayerFixture::PLAYER_ADMIN))->interval);
    }

    public function testASecretPuzzleIsNotNamedOnTheClockOfWhoMayNotSeeIt(): void
    {
        $secret = CompetitionApiFixture::PUZZLE_HIDDEN_ENTIRELY;
        [$id, $code] = $this->stopwatchToJoin(self::OWNER);
        $this->database->executeStatement('UPDATE stopwatch SET puzzle_id = ? WHERE id = ?', [$secret, $id]);
        $this->database->executeStatement("UPDATE puzzle SET hide_until = '2100-01-01' WHERE id = ?", [$secret]);
        $this->database->executeStatement('UPDATE competition_round_puzzle SET hides_everywhere = true WHERE puzzle_id = ?', [$secret]);
        $this->join($id, self::EVA_USER, $code);

        $this->start($id);

        self::assertNull(self::getContainer()->get(GetStopwatch::class)->byId($this->clockOf($id, self::EVA))->puzzleId);
    }

    public function testTheKindIsChosenBeforeTheFirstStartOnly(): void
    {
        [$id, $code] = $this->stopwatchToJoin(self::OWNER, ['Aunt Zoe']);
        $this->join($id, self::EVA_USER, $code);
        $uuid = Uuid::fromString($id);
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new ChooseStopwatchKind($uuid, self::EVA_USER, StopwatchKind::Own)));
        $this->told();

        $this->dispatch(new ChooseStopwatchKind($uuid, self::OWNER_USER, StopwatchKind::Own));

        // Her page hears of it, she stays as a name, and the code is over
        self::assertSame([self::EVA], $this->told());
        self::assertSame(
            ['kind' => 'own', 'countdown_seconds' => 0, 'join_token_hash' => null, 'on_list' => 2, 'joined' => 0],
            $this->database->fetchAssociative('SELECT kind, countdown_seconds, join_token_hash, (SELECT COUNT(*) FROM stopwatch_person WHERE stopwatch_id = stopwatch.id AND gone_at IS NULL) AS on_list, (SELECT COUNT(joined_at) FROM stopwatch_person WHERE stopwatch_id = stopwatch.id) AS joined FROM stopwatch WHERE id = ?', [$id]),
        );
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new JoinStopwatch($uuid, self::BEN_USER, StopwatchJoinCode::hashOf($code))));

        $this->start($id);
        self::assertSame(1, $this->clocksOfAll($id), 'one clock for one result');
        self::assertInstanceOf(StopwatchAlreadyStarted::class, $this->refused(new ChooseStopwatchKind($uuid, self::OWNER_USER, StopwatchKind::Each)));

        // Sent again after the start: it is what was asked for
        $this->dispatch(new ChooseStopwatchKind($uuid, self::OWNER_USER, StopwatchKind::Own));
    }

    public function testTheOwnerStopsWhoHasNoClock(): void
    {
        [$id, $eva] = $this->startedWithEva(['Aunt Zoe']);
        $uuid = Uuid::fromString($id);
        $zoe = $this->personOf($id, 'Aunt Zoe');
        $this->clock->sleep(34);
        $this->told();

        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new MarkStopwatchPersonDone($uuid, self::EVA_USER, $zoe, 20_000)), 'only the owner');

        $this->dispatch(new MarkStopwatchPersonDone($uuid, self::OWNER_USER, $zoe, 20_750));
        self::assertSame([self::EVA], $this->told());
        $this->dispatch(new MarkStopwatchPersonDone($uuid, self::OWNER_USER, $zoe, 29_000));
        self::assertSame([], $this->told(), 'the first tap was the moment');
        self::assertSame('Aunt Zoe done 20750', $this->list($id)[0]);

        $this->dispatch(new MarkStopwatchPersonDone($uuid, self::OWNER_USER, $zoe, null));
        self::assertContains('Aunt Zoe puzzling', $this->list($id));

        // Never longer than it can have been: 34 seconds since the start, and a little for a phone that runs ahead
        $this->dispatch(new MarkStopwatchPersonDone($uuid, self::OWNER_USER, $zoe, 999_999_999));
        self::assertSame('Aunt Zoe done 44000', $this->list($id)[0]);

        // Whoever has their own phone in it stops on that one alone
        $this->dispatch(new MarkStopwatchPersonDone($uuid, self::OWNER_USER, $this->personOf($id, self::EVA), 1000));
        self::assertContains(self::EVA . ' puzzling', $this->list($id));
        self::assertSame('running', $this->database->fetchOne('SELECT status FROM stopwatch WHERE id = ?', [$eva]));

        [$waiting] = $this->stopwatchToJoin(self::OWNER, ['Ben']);
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new MarkStopwatchPersonDone(Uuid::fromString($waiting), self::OWNER_USER, $this->personOf($waiting, 'Ben'), 1000)), 'nobody started it');
    }

    public function testBackToZeroForEverybodyOnlyWhileNobodyLosesAnything(): void
    {
        [$id, $eva] = $this->startedWithEva(['Aunt Zoe']);
        $zoe = $this->personOf($id, 'Aunt Zoe');
        $this->clock->sleep(40);
        $this->dispatch(new MarkStopwatchPersonDone(Uuid::fromString($id), self::OWNER_USER, $zoe, 30_000));
        $back = new SetStopwatchBackToZero(Uuid::fromString($id), $new = Uuid::uuid7(), self::OWNER_USER);

        $this->dispatch(new StopStopwatch(Uuid::fromString($eva), self::EVA_USER, null, 1));
        self::assertInstanceOf(StopwatchAlreadyStarted::class, $this->refused($back), 'she stopped: her time is hers');
        $this->dispatch(new ResumeStopwatch(Uuid::fromString($eva), self::EVA_USER, 0, 1));
        self::assertInstanceOf(StopwatchAlreadyStarted::class, $this->refused($back));
        $this->database->executeStatement('UPDATE stopwatch SET laps = (SELECT laps FROM stopwatch WHERE id = ?) WHERE id = ?', [$id, $eva]);

        $this->clock->sleep(20);
        self::assertInstanceOf(StopwatchAlreadyStarted::class, $this->refused($back), 'a minute after the start');
        self::assertSame(2, $this->clocksOfAll($id));
        $this->clock->modify('-1 second');
        $this->told();

        $this->dispatch($back);

        self::assertSame([self::EVA], $this->told());
        self::assertFalse($this->database->fetchOne('SELECT 1 FROM stopwatch WHERE id IN (?, ?)', [$id, $eva]));
        self::assertSame([self::OWNER . ' waiting', 'Aunt Zoe waiting', self::EVA . ' waiting'], $this->list($new->toString()));

        // The next start gives her another one
        $this->start($new->toString());
        self::assertSame(2, $this->clocksOfAll($new->toString()));
    }

    public function testWhoeverGoesKeepsTheirClockAndWhoeverResetsItIsOffTheList(): void
    {
        [$id, $eva, $code] = $this->startedWithEva(['Aunt Zoe'], alsoBen: true);
        $uuid = Uuid::fromString($id);
        $ben = $this->clockOf($id, self::BEN);
        $this->clock->sleep(100);
        $this->told();

        $this->dispatch(new LeaveStopwatch($uuid, self::EVA_USER));
        $told = $this->told();
        sort($told);
        self::assertSame([self::OWNER, self::BEN], $told);
        self::assertSame('running', $this->database->fetchOne('SELECT status FROM stopwatch WHERE id = ?', [$eva]));
        $this->dispatch(new StopStopwatch(Uuid::fromString($eva), self::EVA_USER, null, 1));
        self::assertSame([], $this->told(), 'it is nobody\'s news any more');

        // The code finds her the clock she had, with its time
        $this->join($id, self::EVA_USER, $code);
        self::assertSame($eva, $this->clockOf($id, self::EVA));
        self::assertSame(self::EVA . ' done 100000', $this->list($id)[0]);

        // Reset: no time of hers is left in it, until the code brings her back with a new clock
        $this->told();
        $this->dispatch(new ResetStopwatch(Uuid::fromString($eva), self::EVA_USER));
        $told = $this->told();
        sort($told);
        self::assertSame([self::OWNER, self::BEN], $told);
        self::assertSame([self::OWNER . ' puzzling', 'Aunt Zoe puzzling', self::BEN . ' puzzling'], $this->list($id));
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new JoinStopwatch($uuid, self::EVA_USER)));
        $this->join($id, self::EVA_USER, $code);
        self::assertNotSame($eva, $this->clockOf($id, self::EVA));

        // Her own "Back to 0:00" is her own too, and the new one begins at the tap like any other
        $this->dispatch(new SetStopwatchBackToZero(Uuid::fromString($this->clockOf($id, self::EVA)), $fresh = Uuid::uuid7(), self::EVA_USER));
        self::assertCount(3, $this->list($id));
        self::assertSame(0, $this->database->fetchOne('SELECT countdown_seconds FROM stopwatch WHERE id = ?', [$fresh->toString()]));

        // Taken out, and the stopwatch deleted under everybody
        $this->dispatch(new RemoveStopwatchPerson($uuid, self::OWNER_USER, $this->personOf($id, self::BEN)));
        self::assertSame('running', $this->database->fetchOne('SELECT status FROM stopwatch WHERE id = ?', [$ben]));
        $this->dispatch(new ResetStopwatch($uuid, self::OWNER_USER));
        self::assertSame('running', $this->database->fetchOne('SELECT status FROM stopwatch WHERE id = ?', [$ben]));
        self::assertInstanceOf(StopwatchNotFound::class, $this->refused(new JoinStopwatch($uuid, self::EVA_USER, StopwatchJoinCode::hashOf($code))));
        $this->dispatch(new StopStopwatch(Uuid::fromString($ben), self::BEN_USER, null, 1));
    }

    public function testTheOwnersAccountIsDeletedAndTheOthersClocksGoOn(): void
    {
        [$id, $eva] = $this->startedWithEva();

        $this->dispatch(new DeletePlayer(self::OWNER));

        self::assertSame('running', $this->database->fetchOne('SELECT status FROM stopwatch WHERE id = ?', [$eva]));
        self::assertFalse($this->database->fetchOne('SELECT 1 FROM stopwatch_person WHERE stopwatch_id = ?', [$id]));
    }

    /**
     * @param list<string> $people
     * @return array{string, string, string} the stopwatch, Eva's clock in it and the code. The countdown is still to come
     */
    private function startedWithEva(array $people = [], bool $alsoBen = false): array
    {
        [$id, $code] = $this->stopwatchToJoin(self::OWNER, $people);
        $this->join($id, self::EVA_USER, $code);

        if ($alsoBen) {
            $this->join($id, self::BEN_USER, $code);
        }

        $this->start($id);
        $this->clock->sleep(4);

        return [$id, $this->clockOf($id, self::EVA), $code];
    }

    private function start(string $id, int $tappedMillisecondsAgo = 0): void
    {
        $this->dispatch(new StartStopwatch(Uuid::fromString($id), self::OWNER_USER, null, $tappedMillisecondsAgo));
    }

    private function join(string $id, string $userId, null|string $code): void
    {
        $this->dispatch(new JoinStopwatch(Uuid::fromString($id), $userId, $code === null ? null : StopwatchJoinCode::hashOf($code)));
    }

    /**
     * @return list<string> as the owner sees it
     * @phpstan-impure
     */
    private function list(string $stopwatchId): array
    {
        return array_map(
            static fn (StopwatchPartyMember $member): string => trim(($member->playerId ?? $member->name ?? '?') . ' ' . $member->pace->value . ' ' . $member->milliseconds),
            self::getContainer()->get(GetStopwatchParty::class)->members($stopwatchId, self::OWNER),
        );
    }

    /**
     * @phpstan-impure
     */
    private function clockOf(string $stopwatchId, string $playerId): string
    {
        $id = $this->database->fetchOne('SELECT own_stopwatch_id FROM stopwatch_person WHERE stopwatch_id = ? AND player_id = ?', [$stopwatchId, $playerId]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * @phpstan-impure
     */
    private function clocksOfAll(string $stopwatchId): int
    {
        $count = $this->database->fetchOne('SELECT 1 + COUNT(own_stopwatch_id) FROM stopwatch_person WHERE stopwatch_id = ?', [$stopwatchId]);
        self::assertIsInt($count);

        return $count;
    }

    private function personOf(string $stopwatchId, string $playerIdOrName): string
    {
        $id = $this->database->fetchOne('SELECT id FROM stopwatch_person WHERE stopwatch_id = ? AND COALESCE(player_id::text, guest_name) = ?', [$stopwatchId, $playerIdOrName]);
        self::assertIsString($id);

        return $id;
    }

    private function codeOf(string $playerId): string
    {
        $code = $this->database->fetchOne('SELECT code FROM player WHERE id = ?', [$playerId]);
        self::assertIsString($code);

        return '#' . strtoupper($code);
    }

    /**
     * @return list<string> whose pages were told since the last time
     * @phpstan-impure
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
                $told[] = substr($topic, strlen('/stopwatches/'));
            }
        }

        $hub->reset();

        return $told;
    }

    private function dispatch(object $message): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
    }

    /**
     * @phpstan-impure
     */
    private function refused(object $message): null|Throwable
    {
        try {
            $this->dispatch($message);
        } catch (HandlerFailedException $exception) {
            return $exception->getPrevious();
        } catch (StopwatchNotFound $exception) {
            return $exception;
        }

        return null;
    }
}
