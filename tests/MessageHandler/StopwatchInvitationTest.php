<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Events\NotificationCreated;
use SpeedPuzzling\Web\Message\AddStopwatchPeople;
use SpeedPuzzling\Web\Message\ChooseStopwatchKind;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\Message\InviteToStopwatch;
use SpeedPuzzling\Web\Message\JoinStopwatch;
use SpeedPuzzling\Web\Message\LeaveStopwatch;
use SpeedPuzzling\Web\Message\PrepareStopwatch;
use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\Message\RemoveStopwatchPerson;
use SpeedPuzzling\Web\Message\ResetStopwatch;
use SpeedPuzzling\Web\Message\SetStopwatchBackToZero;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetStopwatchInvitations;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Results\StopwatchInvitation;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushMessage;
use SpeedPuzzling\Web\Value\PushPlatform;
use SpeedPuzzling\Web\Value\StopwatchKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * "Eva wants to puzzle with you" (docs/features/stopwatch.md "The invitation"): one line in the bell, one push, one row on the shelf,
 * and for the owner nothing that says why there was none
 */
final class StopwatchInvitationTest extends KernelTestCase
{
    use OverridesFeatureFlagEnv;
    use StopwatchesToJoin;

    private const string OWNER = PlayerFixture::PLAYER_REGULAR;
    private const string OWNER_USER = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string EVA = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string EVA_USER = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID;
    private const string BEN = PlayerFixture::PLAYER_WITH_FAVORITES;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        // Invitations of "Each their own time". Those of one clock: SharedStopwatchTest
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', 'nobody');
        self::bootKernel();

        foreach ([self::EVA, self::BEN] as $playerId) {
            $this->dispatch(new RegisterPushDevice(
                playerId: $playerId,
                installationId: 'install-' . $playerId,
                platform: PushPlatform::Android,
                token: 'token-' . $playerId,
                environment: PushEnvironment::Production,
                appVersion: '1.5.0',
            ));
        }

        $this->async()->reset();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testWhoIsPutOnTheListIsToldOnceAndOnlyAfterTheTap(): void
    {
        $id = $this->prepared([$this->code(self::EVA), 'Aunt Zoe'], PuzzleFixture::PUZZLE_500_02);
        self::assertSame(0, $this->unread(self::EVA), 'the tap waits for no message');

        self::assertSame(1, $this->sendInvitations(), 'a guest is only a name');
        $puzzle = $this->database()->fetchOne('SELECT name FROM puzzle WHERE id = ?', [PuzzleFixture::PUZZLE_500_02]);
        self::assertIsString($puzzle);

        $line = $this->line(self::EVA);
        self::assertSame($id, $line?->stopwatchId);
        self::assertSame($puzzle, $line->puzzleName);
        self::assertSame(1, $this->unread(self::EVA));
        self::assertSame([$id], $this->shelf(self::EVA));

        $pushes = $this->pushes();
        self::assertCount(1, $pushes);
        self::assertSame('Puzzling together', $pushes[0]->title);
        self::assertSame($line->ownerName . ' wants to puzzle with you: ' . $puzzle, $pushes[0]->body);
        self::assertStringStartsWith('/en/stopwatch/' . $id, $pushes[0]->path);
        self::assertSame('add', $pushes[0]->tab());
        self::assertSame('together', $pushes[0]->category->androidChannel());

        // The same job twice, as after a worker that died
        $person = $this->personOf($id, self::EVA);
        $this->dispatch(new InviteToStopwatch($person), new ReceivedStamp('async'));
        self::assertSame(1, $this->lines(self::EVA));
        self::assertSame([], $this->pushes());

        // The start, a stop and somebody new are no news for them
        $this->dispatch(new AddStopwatchPeople(Uuid::fromString($id), self::OWNER_USER, [$this->code(self::EVA), $this->code(self::BEN)]));
        self::assertSame(1, $this->sendInvitations());
        $this->pushes();
        $this->dispatch(new StartStopwatch(Uuid::fromString($id), self::OWNER_USER, null, 60_000));
        self::assertSame(0, $this->sendInvitations());
        self::assertSame(1, $this->lines(self::EVA));
        self::assertTrue($this->line(self::EVA)->isRunning ?? false);
    }

    public function testJoiningAnswersIt(): void
    {
        $id = $this->prepared([$this->code(self::EVA)]);
        $this->sendInvitations();

        $this->dispatch(new JoinStopwatch(Uuid::fromString($id), self::EVA_USER, null));

        self::assertSame([], $this->pushes(), 'joined before the worker came to the push');
        self::assertSame(0, $this->unread(self::EVA));
        self::assertSame(1, $this->lines(self::EVA));
        self::assertSame([], $this->shelf(self::EVA));
    }

    /**
     * Gone within seconds: no push about something that is not there
     */
    public function testWithoutTheStopwatchOrThePlaceOnItsListTheLineAndThePushAreGone(): void
    {
        $ends = [
            'Not with me' => fn (string $id): object => new LeaveStopwatch(Uuid::fromString($id), self::EVA_USER),
            'taken off' => fn (string $id): object => new RemoveStopwatchPerson(Uuid::fromString($id), self::OWNER_USER, $this->personOf($id, self::EVA)),
            'deleted' => fn (string $id): object => new ResetStopwatch(Uuid::fromString($id), self::OWNER_USER),
        ];

        foreach ($ends as $how => $end) {
            foreach (['before the message' => false, 'before the push' => true] as $when => $isSent) {
                $id = $this->prepared([$this->code(self::EVA)]);

                if ($isSent) {
                    $this->sendInvitations();
                    self::assertSame(1, $this->unread(self::EVA), "{$how}, {$when}");
                }

                $waiting = $this->async()->getSent();
                $this->dispatch($end($id));
                $this->requeue($waiting);
                $this->sendInvitationsAndKeepTheRest();

                self::assertSame([], $this->pushes(), "{$how}, {$when}");
                self::assertSame(0, $this->lines(self::EVA), "{$how}, {$when}");
                self::assertSame(0, $this->unread(self::EVA), "{$how}, {$when}");
                self::assertSame([], $this->shelf(self::EVA), "{$how}, {$when}");
            }
        }
    }

    public function testOncePerStopwatchForEver(): void
    {
        $id = $this->prepared([$this->code(self::EVA)]);
        $uuid = Uuid::fromString($id);
        $this->sendInvitations();
        self::assertCount(1, $this->pushes());

        // Off and on again: back on the shelf, without a second message
        $this->dispatch(new RemoveStopwatchPerson($uuid, self::OWNER_USER, $this->personOf($id, self::EVA)));
        $this->dispatch(new AddStopwatchPeople($uuid, self::OWNER_USER, [$this->code(self::EVA)]));
        self::assertSame(0, $this->sendInvitations());
        self::assertSame(0, $this->lines(self::EVA));
        self::assertSame([$id], $this->shelf(self::EVA));

        // One phone and back: hidden meanwhile
        $ben = $this->prepared([$this->code(self::BEN)]);
        $this->sendInvitations();
        self::assertCount(1, $this->pushes());
        $this->dispatch(new ChooseStopwatchKind(Uuid::fromString($ben), self::OWNER_USER, StopwatchKind::Own));
        self::assertSame([0, 0, []], [$this->lines(self::BEN), $this->unread(self::BEN), $this->shelf(self::BEN)]);
        $this->dispatch(new ChooseStopwatchKind(Uuid::fromString($ben), self::OWNER_USER, StopwatchKind::Each));
        self::assertSame(0, $this->sendInvitations());
        self::assertSame([1, 1, [$ben]], [$this->lines(self::BEN), $this->unread(self::BEN), $this->shelf(self::BEN)]);

        // Back to 0:00 is another stopwatch, and the line leads to that one
        $this->dispatch(new StartStopwatch(Uuid::fromString($ben), self::OWNER_USER, null, 1_000));
        $new = Uuid::uuid7();
        $this->dispatch(new SetStopwatchBackToZero(Uuid::fromString($ben), $new, self::OWNER_USER));
        self::assertSame(0, $this->sendInvitations());
        self::assertSame([], $this->pushes());
        self::assertSame($new->toString(), $this->line(self::BEN)?->stopwatchId);
        self::assertSame([1, 1, [$new->toString()]], [$this->lines(self::BEN), $this->unread(self::BEN), $this->shelf(self::BEN)]);
    }

    /**
     * The name was on the list of one phone, where nobody is told
     */
    public function testANameOnTheListOfOnePhoneIsToldWhenEverybodyGetsAClock(): void
    {
        $id = Uuid::uuid7();
        $this->dispatch(new PrepareStopwatch($id, self::OWNER_USER, null, [$this->code(self::EVA)]));
        self::assertSame(0, $this->sendInvitations());
        self::assertSame([], $this->shelf(self::EVA));

        $this->dispatch(new ChooseStopwatchKind($id, self::OWNER_USER, StopwatchKind::Each));
        self::assertSame(1, $this->sendInvitations());
        self::assertSame(1, $this->unread(self::EVA));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideSilence(): iterable
    {
        yield 'switched off' => ['UPDATE player SET allow_stopwatch_invitations = false WHERE id = :eva'];
        yield 'they blocked the owner' => ["INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES ('018d0000-0000-0000-0000-00000000f001', :eva, :owner, '2026-01-01', 'self')"];
        yield 'the owner blocked them' => ["INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES ('018d0000-0000-0000-0000-00000000f001', :owner, :eva, '2026-01-01', 'self')"];
        yield 'an admin blocked them' => ["INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES ('018d0000-0000-0000-0000-00000000f001', :owner, :eva, '2026-01-01', 'admin')"];
    }

    /**
     * Before the message goes out, and between the line in the bell and the push
     */
    #[DataProvider('provideSilence')]
    public function testASilentCaseSendsNothing(string $statement): void
    {
        $parameters = array_intersect_key(['eva' => self::EVA, 'owner' => self::OWNER], array_flip(str_contains($statement, ':owner') ? ['eva', 'owner'] : ['eva']));
        $told = $this->prepared([$this->code(self::EVA)]);
        $this->sendInvitations();
        $created = $this->async()->getSent();
        $this->database()->executeStatement($statement, $parameters);
        $this->requeue($created);
        self::assertSame([], $this->pushes());

        if (str_contains($statement, 'user_block')) {
            self::assertSame([0, 0, []], [$this->lines(self::EVA), $this->unread(self::EVA), $this->shelf(self::EVA)], 'the page is not there for them either');
        } else {
            self::assertSame([1, 1, [$told]], [$this->lines(self::EVA), $this->unread(self::EVA), $this->shelf(self::EVA)], 'the switch rules the next one');
        }

        $this->database()->executeStatement('DELETE FROM notification WHERE player_id = ?', [self::EVA]);
        $id = $this->prepared([$this->code(self::EVA)]);
        self::assertSame(1, $this->sendInvitations());
        self::assertSame([], $this->pushes());
        self::assertSame(0, $this->lines(self::EVA));
        self::assertNotContains($id, $this->shelf(self::EVA));
        self::assertNull($this->database()->fetchOne('SELECT invited_at FROM stopwatch_person WHERE stopwatch_id = ?', [$id]));
    }

    public function testAsLongAsItIsForAdminsOnlyNobodyElseIsTold(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'admins');
        $this->prepared([$this->code(self::EVA), $this->code(PlayerFixture::PLAYER_ADMIN)]);

        self::assertSame(2, $this->sendInvitations());
        self::assertSame([0, 1], [$this->lines(self::EVA), $this->lines(PlayerFixture::PLAYER_ADMIN)]);
    }

    /**
     * Counted apart from the rows: they go with the stopwatch. And before anything about the receiver is asked, so somebody blocked
     * uses up the number like anybody else
     */
    public function testPreparedInvitedAndDeletedAgainAndAgainIsFiveMessages(): void
    {
        $this->limits(sender: 30, pair: 5);

        for ($i = 0; $i < 6; $i++) {
            $id = $this->prepared([$this->code(self::EVA)]);
            self::assertSame(1, $this->sendInvitations());
            self::assertCount($i < 5 ? 1 : 0, $this->pushes(), 'message ' . ($i + 1));
            $this->dispatch(new ResetStopwatch(Uuid::fromString($id), self::OWNER_USER));
            $this->async()->reset();
        }

        $this->prepared([$this->code(self::BEN)]);
        $this->sendInvitations();
        self::assertCount(1, $this->pushes(), 'somebody else is still told');
    }

    public function testAStoppedMessageUsesUpTheSendersNumberToo(): void
    {
        $this->limits(sender: 2, pair: 5);
        $this->database()->executeStatement('UPDATE player SET allow_stopwatch_invitations = false WHERE id = ?', [self::EVA]);

        for ($i = 0; $i < 2; $i++) {
            $this->prepared([$this->code(self::EVA)]);
            $this->sendInvitations();
        }

        $this->prepared([$this->code(self::BEN)]);
        $this->sendInvitations();
        self::assertSame(0, $this->lines(self::BEN));
    }

    /**
     * The same rule as the page with "Join": also after the owner saved, and not a minute longer
     */
    public function testItIsThereAsLongAsThePageItOpens(): void
    {
        $id = $this->prepared([$this->code(self::EVA)]);
        $this->sendInvitations();
        $this->dispatch(new StartStopwatch(Uuid::fromString($id), self::OWNER_USER, null, 1_000));
        $this->database()->executeStatement("UPDATE stopwatch SET status = 'finished' WHERE id = ?", [$id]);
        self::assertSame([1, 1, [$id]], [$this->lines(self::EVA), $this->unread(self::EVA), $this->shelf(self::EVA)]);

        self::getContainer()->get(ClockInterface::class)->sleep(StopwatchKind::HOURS_TO_JOIN * 3600 + 5);
        self::assertSame([0, 0, []], [$this->lines(self::EVA), $this->unread(self::EVA), $this->shelf(self::EVA)]);
    }

    /**
     * Prepared and never started: after two weeks it leaves the shelf. The line in the bell and the page with "Join" stay
     */
    public function testAForgottenPlanLeavesTheShelfAfterTwoWeeks(): void
    {
        $id = $this->prepared([$this->code(self::EVA)]);
        $this->sendInvitations();
        $clock = self::getContainer()->get(ClockInterface::class);
        $clock->sleep(14 * 86400 - 60);
        self::assertSame([1, [$id]], [$this->lines(self::EVA), $this->shelf(self::EVA)]);

        $clock->sleep(120);
        self::assertSame([1, []], [$this->lines(self::EVA), $this->shelf(self::EVA)]);
        self::assertNotNull($this->line(self::EVA));
    }

    public function testASecretPuzzleLooksLikeNone(): void
    {
        $this->prepared([$this->code(self::EVA)], PuzzleFixture::PUZZLE_500_02);
        $this->sendInvitations();
        $this->database()->executeStatement("UPDATE puzzle SET hide_until = '2100-01-01', approved = false, added_by_user_id = NULL WHERE id = ?", [PuzzleFixture::PUZZLE_500_02]);

        $line = $this->line(self::EVA);
        self::assertNotNull($line);
        self::assertSame([null, null, null], [$line->puzzleName, $line->piecesCount, $line->puzzleImage]);
        self::assertSame($line->ownerName . ' wants to puzzle with you', $this->pushes()[0]->body);
    }

    /**
     * @param list<string> $people
     */
    private function prepared(array $people, null|string $puzzleId = null): string
    {
        $id = Uuid::uuid7();
        $this->dispatch(new PrepareStopwatch($id, self::OWNER_USER, $puzzleId, $people, StopwatchKind::Each));

        return $id->toString();
    }

    private function dispatch(object $message, ReceivedStamp ...$stamps): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message, array_values($stamps));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    /**
     * @param array<Envelope> $waiting
     */
    private function requeue(array $waiting): void
    {
        $this->async()->reset();

        foreach ($waiting as $envelope) {
            $this->async()->send($envelope);
        }
    }

    private function sendInvitationsAndKeepTheRest(): void
    {
        $waiting = $this->async()->getSent();
        $this->sendInvitations();
        $sent = $this->async()->getSent();
        $this->requeue([...$waiting, ...$sent]);
    }

    /**
     * @return list<PushMessage>
     */
    private function pushes(): array
    {
        foreach ($this->async()->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof NotificationCreated) {
                $this->dispatch($envelope->getMessage(), new ReceivedStamp('async'));
            }
        }

        $pushes = [];

        foreach ($this->async()->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof DeliverPush) {
                $pushes[] = $envelope->getMessage()->message;
            }
        }

        $this->async()->reset();

        return $pushes;
    }

    private function unread(string $playerId): int
    {
        return self::getContainer()->get(GetNotifications::class)->bellForReader($playerId)->aboutYou;
    }

    private function lines(string $playerId): int
    {
        return count($this->linesOf($playerId));
    }

    private function line(string $playerId): null|StopwatchInvitation
    {
        return $this->linesOf($playerId)[0]->stopwatchInvitation ?? null;
    }

    /**
     * @return list<PlayerNotification>
     */
    private function linesOf(string $playerId): array
    {
        return array_values(array_filter(
            self::getContainer()->get(GetNotifications::class)->forPlayer($playerId, 50),
            static fn (PlayerNotification $line): bool => $line->notificationType === NotificationType::StopwatchTogether,
        ));
    }

    /**
     * @return list<string>
     */
    private function shelf(string $playerId): array
    {
        return array_map(static fn (StopwatchInvitation $invitation): string => $invitation->stopwatchId, self::getContainer()->get(GetStopwatchInvitations::class)->ofPlayer($playerId));
    }

    private function limits(int $sender, int $pair): void
    {
        foreach (['stopwatch_invitations_sender' => $sender, 'stopwatch_invitations_pair' => $pair] as $id => $limit) {
            self::getContainer()->set('limiter.' . $id, new RateLimiterFactory(['id' => $id, 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 day'], new InMemoryStorage()));
        }
    }

    private function personOf(string $stopwatchId, string $playerId): string
    {
        $id = $this->database()->fetchOne('SELECT id FROM stopwatch_person WHERE stopwatch_id = ? AND player_id = ?', [$stopwatchId, $playerId]);
        self::assertIsString($id);

        return $id;
    }

    private function code(string $playerId): string
    {
        $code = $this->database()->fetchOne('SELECT code FROM player WHERE id = ?', [$playerId]);
        self::assertIsString($code);

        return '#' . $code;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function async(): InMemoryTransport
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);

        return $async;
    }
}
