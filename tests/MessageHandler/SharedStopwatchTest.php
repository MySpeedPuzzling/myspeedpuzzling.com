<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Message\AddStopwatchPeople;
use SpeedPuzzling\Web\Message\ChooseStopwatchKind;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\FinishSharedStopwatch;
use SpeedPuzzling\Web\Message\JoinStopwatch;
use SpeedPuzzling\Web\Message\LeaveStopwatch;
use SpeedPuzzling\Web\Message\PrepareStopwatch;
use SpeedPuzzling\Web\Message\RemoveStopwatchPerson;
use SpeedPuzzling\Web\Message\ResumeStopwatch;
use SpeedPuzzling\Web\Message\SetStopwatchBackToZero;
use SpeedPuzzling\Web\Message\ShowStopwatchJoinCode;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Message\StopStopwatch;
use SpeedPuzzling\Web\Message\TapSharedStopwatch;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetStopwatchInvitations;
use SpeedPuzzling\Web\Query\GetStopwatchToJoin;
use SpeedPuzzling\Web\Results\StopwatchInvitation;
use SpeedPuzzling\Web\Services\AfterResponse;
use SpeedPuzzling\Web\Services\StopwatchJoinCode;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchTapAction;
use SpeedPuzzling\Web\Value\StopwatchTapOutcome;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * One clock on several phones (docs/features/stopwatch.md "The same clock"): how a stopwatch becomes one, whose taps count, who hears of
 * them and who saves the result. Which taps count: SharedStopwatchClockTest
 */
final class SharedStopwatchTest extends KernelTestCase
{
    use OverridesFeatureFlagEnv;
    use StopwatchesToJoin;

    private const string OWNER = PlayerFixture::PLAYER_REGULAR;
    private const string OWNER_USER = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string EVA = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string EVA_USER = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID;
    private const string BEN = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string BEN_USER = PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', 'everybody');
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function provideSwitch(): iterable
    {
        yield 'nobody' => ['nobody', PlayerFixture::PLAYER_ADMIN, false];
        yield 'another word' => ['yes', PlayerFixture::PLAYER_ADMIN, false];
        yield 'admins, somebody else\'s' => ['admins', self::OWNER, false];
        yield 'admins, an admin\'s: whoever joins' => ['admins', PlayerFixture::PLAYER_ADMIN, true];
        yield 'everybody' => ['everybody', self::OWNER, true];
    }

    /**
     * The same prepared stopwatch each time. The handler and every place that asks in SQL have to agree
     */
    #[DataProvider('provideSwitch')]
    public function testTheSwitchAsksWhoseItIs(string $audience, string $owner, bool $isOpen): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', $audience);
        [$id, $code] = $this->stopwatchToJoin($owner, [$this->code(self::EVA)]);
        self::assertSame(1, $this->sendInvitations());
        $this->database()->executeStatement("UPDATE stopwatch SET kind = 'own', countdown_seconds = 0 WHERE id = ?", [$id]);
        $toJoin = self::getContainer()->get(GetStopwatchToJoin::class);

        self::assertSame($isOpen, $toJoin->isCodeValid(StopwatchJoinCode::hashOf($code)));
        self::assertSame($isOpen, $toJoin->byCode(StopwatchJoinCode::hashOf($code), self::BEN) !== null);
        self::assertSame($isOpen, $toJoin->byId($id, self::EVA) !== null);
        self::assertSame($isOpen ? [$id] : [], $this->shelf(self::EVA));
        self::assertSame($isOpen ? 1 : 0, self::getContainer()->get(GetNotifications::class)->bellForReader(self::EVA)->aboutYou);

        $join = new JoinStopwatch(Uuid::fromString($id), self::BEN_USER, StopwatchJoinCode::hashOf($code));
        self::assertSame($isOpen, $this->isTaken($join));
        self::assertSame($isOpen ? 'together' : 'own', $this->stored($id)['kind']);
        self::assertSame($isOpen, $this->isTaken(new ShowStopwatchJoinCode(Uuid::fromString($id), $this->userOf($owner))));
    }

    /**
     * Switched off again: nobody new comes in, whoever is in it goes on until it is saved
     */
    public function testWhoIsInItNeedsNoSwitch(): void
    {
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA]);
        $code = $this->joinCodeOf($id);
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', 'nobody');

        self::assertFalse($this->isTaken(new JoinStopwatch(Uuid::fromString($id), self::BEN_USER, StopwatchJoinCode::hashOf($code))));

        $start = Uuid::uuid7();
        self::assertSame(StopwatchTapOutcome::Counted, $this->tap($id, self::EVA_USER, $start, null, StopwatchTapAction::Start, 5_000));
        self::assertSame(StopwatchTapOutcome::Counted, $this->tap($id, self::OWNER_USER, Uuid::uuid7(), $start, StopwatchTapAction::Stop));
        $this->dispatch(new FinishSharedStopwatch(Uuid::fromString($id), self::EVA_USER, Uuid::uuid7()));
        self::assertSame('finished', $this->stored($id)['status']);
    }

    /**
     * Also one that runs already, for as long as it is not saved, and its time stays to the millisecond
     */
    public function testARunningOneIsJoinedAndItsTimeStays(): void
    {
        $id = Uuid::uuid7();
        $this->dispatch(new StartStopwatch($id, self::OWNER_USER, null, 50_123));
        $this->database()->executeStatement("UPDATE stopwatch SET laps = jsonb_build_array(jsonb_build_object('start', to_char(" . TestClock::SQL_NOW . " - interval '3 days', 'YYYY-MM-DD HH24:MI:SS.MS'), 'end', null)) WHERE id = ?", [$id->toString()]);
        $before = $this->stored($id->toString());
        $this->dispatch(new ShowStopwatchJoinCode($id, self::OWNER_USER));
        $code = StopwatchJoinCode::hashOf($this->joinCodeOf($id->toString()));

        $this->dispatch(new JoinStopwatch($id, self::EVA_USER, $code));
        $after = $this->stored($id->toString());

        self::assertSame(['own', 'together'], [$before['kind'], $after['kind']]);
        self::assertSame([$before['laps'], $before['status']], [$after['laps'], $after['status']]);
        self::assertSame([self::OWNER, null], [$after['tapped_by_id'], $after['tap_id']], 'the owner started it');
        self::assertSame($this->startMs($after['laps']), $after['tapped_at_ms']);

        $this->dispatch(new JoinStopwatch($id, self::EVA_USER, $code));
        self::assertSame($after, $this->stored($id->toString()), 'tapped twice');
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM stopwatch_person WHERE stopwatch_id = ?', [$id->toString()]));

        $this->database()->executeStatement("UPDATE stopwatch SET status = 'finished' WHERE id = ?", [$id->toString()]);
        self::assertFalse($this->isTaken(new JoinStopwatch($id, self::BEN_USER, $code)), 'saved');
    }

    /**
     * With a clock for each, somebody's own one is their time beside the others': nobody joins that one, by no way
     */
    public function testTheOwnClockOutOfACommonStartIsNotJoined(): void
    {
        $this->stopwatchForEach(self::OWNER, [self::EVA]);
        $own = $this->database()->fetchOne('SELECT own_stopwatch_id FROM stopwatch_person WHERE player_id = ?', [self::EVA]);
        self::assertIsString($own);

        self::assertFalse($this->isTaken(new ShowStopwatchJoinCode(Uuid::fromString($own), self::EVA_USER)));
        $this->database()->executeStatement("UPDATE stopwatch SET join_token_hash = ?, join_token_expires_at = '2100-01-01' WHERE id = ?", [str_repeat('a', 64), $own]);
        self::assertFalse(self::getContainer()->get(GetStopwatchToJoin::class)->isCodeValid(str_repeat('a', 64)));
        self::assertFalse($this->isTaken(new JoinStopwatch(Uuid::fromString($own), self::BEN_USER, str_repeat('a', 64))));
    }

    public function testTheSecondOfTwoTapsHearsTheFirst(): void
    {
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA]);
        [$start, $evas, $owners] = [Uuid::uuid7(), Uuid::uuid7(), Uuid::uuid7()];

        $this->tap($id, self::OWNER_USER, $start, null, StopwatchTapAction::Start, 600_000);
        self::assertSame(StopwatchTapOutcome::Counted, $this->tap($id, self::EVA_USER, $evas, $start, StopwatchTapAction::Stop, 1_000));
        // Made on the Start too, a little earlier, and heard later
        self::assertSame(StopwatchTapOutcome::Earlier, $this->tap($id, self::OWNER_USER, $owners, $start, StopwatchTapAction::Stop, 3_500));
        self::assertSame(StopwatchTapOutcome::Known, $this->tap($id, self::EVA_USER, $evas, $start, StopwatchTapAction::Stop, 1_000));
        $stored = $this->stored($id);
        self::assertSame(['paused', $evas->toString(), $start->toString(), self::EVA, 1_000], [$stored['status'], $stored['tap_id'], $stored['tap_before'], $stored['tapped_by_id'], $stored['tap_late_ms']]);
        self::assertSame(self::nowMs() - 3_500, $stored['tapped_at_ms']);

        // An hour without a signal, and somebody else has stopped it long ago
        self::assertSame(StopwatchTapOutcome::NotCounted, $this->tap($id, self::OWNER_USER, Uuid::uuid7(), $start, StopwatchTapAction::Stop));
        self::assertSame($stored, $this->stored($id));
    }

    public function testAStartIsAtMostADayOld(): void
    {
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA]);
        $this->tap($id, self::EVA_USER, Uuid::uuid7(), null, StopwatchTapAction::Start, 90_000_000);

        self::assertSame(self::nowMs() - 86_400_000, $this->stored($id)['tapped_at_ms']);
    }

    /**
     * Left, taken out, blocked later, never joined, or not that kind of stopwatch: all the same
     */
    public function testATapIsOnlyTakenFromWhoIsInIt(): void
    {
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], [$this->code(self::BEN)]);
        $uuid = Uuid::fromString($id);
        $tap = fn (string $user): bool => $this->isTaken(new TapSharedStopwatch($uuid, $user, Uuid::uuid7(), null, StopwatchTapAction::Stop, null));

        self::assertTrue($tap(self::OWNER_USER));
        self::assertTrue($tap(self::EVA_USER));
        self::assertFalse($tap(self::BEN_USER), 'on the list, and has not joined');
        self::assertFalse($tap(PlayerFixture::PLAYER_PRIVATE_USER_ID));

        foreach ([[self::OWNER, self::EVA], [self::EVA, self::OWNER]] as [$blocker, $blocked]) {
            $this->database()->executeStatement('INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (gen_uuid_v7(), ?, ?, ?)', [$blocker, $blocked, '2026-01-01']);
            self::assertFalse($tap(self::EVA_USER), 'a block, either way');
            $this->database()->executeStatement('DELETE FROM user_block');
        }

        $this->dispatch(new LeaveStopwatch($uuid, self::EVA_USER));
        self::assertFalse($tap(self::EVA_USER));
        $this->dispatch(new JoinStopwatch($uuid, self::EVA_USER, StopwatchJoinCode::hashOf($this->joinCodeOf($id))));
        self::assertTrue($tap(self::EVA_USER));
        $person = $this->database()->fetchOne('SELECT id FROM stopwatch_person WHERE player_id = ?', [self::EVA]);
        self::assertIsString($person);
        $this->dispatch(new RemoveStopwatchPerson($uuid, self::OWNER_USER, $person));
        self::assertFalse($tap(self::EVA_USER));

        $own = Uuid::uuid7();
        $this->dispatch(new StartStopwatch($own, self::OWNER_USER, null));
        self::assertFalse($this->isTaken(new TapSharedStopwatch($own, self::OWNER_USER, Uuid::uuid7(), null, StopwatchTapAction::Stop, null)), 'one phone\'s has Stop and Continue');
    }

    /**
     * The owner's page was opened before anybody joined. What it sends is a tap, and what does not fit is no error: it would come again
     */
    public function testTheOldPageOfTheOwner(): void
    {
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA]);
        $uuid = Uuid::fromString($id);

        $this->dispatch(new StartStopwatch($uuid, self::OWNER_USER, null, 60_000));
        $started = $this->stored($id);
        self::assertSame(['running', self::OWNER, self::nowMs() - 60_000], [$started['status'], $started['tapped_by_id'], $started['tapped_at_ms']]);
        $this->dispatch(new StartStopwatch($uuid, self::OWNER_USER, null, 60_000));
        self::assertSame($started, $this->stored($id));

        // Kept for a while: the time it showed
        $this->dispatch(new StopStopwatch($uuid, self::OWNER_USER, 20_500, 1));
        $stopped = $this->stored($id);
        self::assertSame(['paused', self::nowMs() - 39_500], [$stopped['status'], $stopped['tapped_at_ms']]);
        $this->dispatch(new StopStopwatch($uuid, self::OWNER_USER, 20_500, 1));
        self::assertSame($stopped, $this->stored($id));

        $this->dispatch(new ResumeStopwatch($uuid, self::OWNER_USER, 10_000, 1));
        $resumed = $this->stored($id);
        self::assertSame(['running', self::nowMs() - 10_000], [$resumed['status'], $resumed['tapped_at_ms']]);

        // Eva stops it: a Continue of the owner's that knows nothing of it is left out
        self::assertIsString($resumed['tap_id']);
        $this->tap($id, self::EVA_USER, Uuid::uuid7(), Uuid::fromString($resumed['tap_id']), StopwatchTapAction::Stop);
        $evas = $this->stored($id);
        self::assertSame(self::EVA, $evas['tapped_by_id']);
        $this->dispatch(new ResumeStopwatch($uuid, self::OWNER_USER, 0, 2));
        $this->dispatch(new StopStopwatch($uuid, self::OWNER_USER, 99_000, 1));
        self::assertSame($evas, $this->stored($id));

        self::assertFalse($this->isTaken(new StopStopwatch($uuid, self::EVA_USER)), 'Eva\'s phone has taps');
    }

    /**
     * "Together" is one thing in the window, on one phone or on several
     */
    public function testTheKindThatIsChosenKeepsWhoJoined(): void
    {
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], ['Aunt Zoe']);
        $uuid = Uuid::fromString($id);

        $this->dispatch(new ChooseStopwatchKind($uuid, self::OWNER_USER, StopwatchKind::Own));
        self::assertSame('together', $this->stored($id)['kind']);

        $this->dispatch(new ChooseStopwatchKind($uuid, self::OWNER_USER, StopwatchKind::Each));
        self::assertSame(['each', 1], [$this->stored($id)['kind'], $this->joined($id)]);

        $this->dispatch(new ChooseStopwatchKind($uuid, self::OWNER_USER, StopwatchKind::Own));
        self::assertSame(['together', 1], [$this->stored($id)['kind'], $this->joined($id)]);

        // Without the switch they are only names again, as it has been
        $this->dispatch(new ChooseStopwatchKind($uuid, self::OWNER_USER, StopwatchKind::Each));
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', 'nobody');
        $this->dispatch(new ChooseStopwatchKind($uuid, self::OWNER_USER, StopwatchKind::Own));
        self::assertSame(['own', 0], [$this->stored($id)['kind'], $this->joined($id)]);
    }

    public function testBackToZeroGoesOnWithEverybody(): void
    {
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA]);
        $start = Uuid::uuid7();
        // Also hours later: nobody has a clock of their own that would go with it ("Own pace")
        $this->tap($id, self::EVA_USER, $start, null, StopwatchTapAction::Start, 7_200_000);
        $this->tap($id, self::EVA_USER, Uuid::uuid7(), $start, StopwatchTapAction::Stop);
        $next = Uuid::uuid7();

        self::assertFalse($this->isTaken(new SetStopwatchBackToZero(Uuid::fromString($id), $next, self::EVA_USER)), 'the owner\'s alone');
        $this->dispatch(new SetStopwatchBackToZero(Uuid::fromString($id), $next, self::OWNER_USER));

        $new = $this->stored($next->toString());
        self::assertSame(['together', 'not_started', null, null, null], [$new['kind'], $new['status'], $new['tap_id'], $new['tapped_by_id'], $new['tapped_at_ms']]);
        self::assertSame(StopwatchTapOutcome::Counted, $this->tap($next->toString(), self::EVA_USER, Uuid::uuid7(), null, StopwatchTapAction::Start));
    }

    /**
     * One phone on the table: whoever is written on its list sits there. Only an invitation that was asked for goes out
     */
    public function testAPlainNameOnTheListRingsNobody(): void
    {
        $id = Uuid::uuid7();
        $this->dispatch(new PrepareStopwatch($id, self::OWNER_USER, null, [$this->code(self::EVA)]));
        $this->dispatch(new AddStopwatchPeople($id, self::OWNER_USER, [$this->code(self::BEN)]));
        self::assertSame(0, $this->sendInvitations());

        $this->dispatch(new AddStopwatchPeople($id, self::OWNER_USER, [$this->code(PlayerFixture::PLAYER_PRIVATE)], isInviting: true));
        self::assertSame(1, $this->sendInvitations());

        // On several phones it stays like that
        $this->dispatch(new JoinStopwatch($id, self::EVA_USER));
        self::assertSame('together', $this->stored($id->toString())['kind']);
        $this->dispatch(new AddStopwatchPeople($id, self::OWNER_USER, [$this->code(PlayerFixture::PLAYER_ADMIN)]));
        self::assertSame(0, $this->sendInvitations());

        $this->dispatch(new PrepareStopwatch(Uuid::uuid7(), self::OWNER_USER, null, [$this->code(self::EVA)], isInviting: true));
        self::assertSame(1, $this->sendInvitations());

        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', 'nobody');
        $this->dispatch(new PrepareStopwatch(Uuid::uuid7(), self::OWNER_USER, null, [$this->code(self::BEN)], isInviting: true));
        self::assertSame(0, $this->sendInvitations(), 'they could not join it');

        // Who was told and does not want to be on it
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', 'everybody');
        $this->dispatch(new LeaveStopwatch($id, self::BEN_USER));
        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM stopwatch_person WHERE player_id = ? AND stopwatch_id = ? AND gone_at IS NOT NULL', [self::BEN, $id->toString()]));
    }

    /**
     * Everybody, also who tapped: nobody else knows which of them it was. A tap that changed nothing is no news
     */
    public function testEveryPhoneHearsOfATap(): void
    {
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA], [$this->code(self::BEN)]);
        $this->told();
        $start = Uuid::uuid7();
        $this->tap($id, self::EVA_USER, $start, null, StopwatchTapAction::Start, 2_000);
        $news = ['type' => 'stopwatch', 'stopwatchId' => $id, 'goesOnAs' => null, 'tappedAtMs' => self::nowMs() - 2_000];

        self::assertSame([[self::OWNER, $news], [self::EVA, $news]], $this->told());

        $this->tap($id, self::EVA_USER, $start, null, StopwatchTapAction::Start, 2_000);
        $this->tap($id, self::OWNER_USER, Uuid::uuid7(), null, StopwatchTapAction::Stop);
        self::assertSame([], $this->told());
    }

    public function testTheFirstResultStays(): void
    {
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA]);
        $uuid = Uuid::fromString($id);
        [$evas, $owners] = [Uuid::uuid7(), Uuid::uuid7()];

        self::assertFalse($this->isTaken(new FinishSharedStopwatch($uuid, self::EVA_USER, $evas)), 'it has not run');
        $this->tap($id, self::OWNER_USER, Uuid::uuid7(), null, StopwatchTapAction::Start, 60_000);
        self::assertFalse($this->isTaken(new FinishSharedStopwatch($uuid, self::BEN_USER, $evas)), 'Ben is not in it');

        // Somebody went on while Eva's form was open
        $this->dispatch(new FinishSharedStopwatch($uuid, self::EVA_USER, $evas));
        $this->dispatch(new FinishSharedStopwatch($uuid, self::OWNER_USER, $owners));

        $stored = $this->stored($id);
        self::assertSame(['finished', $evas->toString(), self::EVA], [$stored['status'], $stored['saved_time_id'], $stored['saved_by_id']]);
        self::assertStringNotContainsString('"end": null', $stored['laps']);
        self::assertSame(StopwatchTapOutcome::NotCounted, $this->tap($id, self::OWNER_USER, Uuid::uuid7(), null, StopwatchTapAction::Continue));
    }

    /**
     * Their name goes, the clock of the others stays
     */
    public function testADeletedAccountLeavesTheClock(): void
    {
        $id = $this->stopwatchOnPhones(self::OWNER, [self::EVA]);
        $start = Uuid::uuid7();
        $this->tap($id, self::EVA_USER, $start, null, StopwatchTapAction::Start, 60_000);
        $this->dispatch(new FinishSharedStopwatch(Uuid::fromString($id), self::EVA_USER, Uuid::uuid7()));
        $before = $this->stored($id);

        $this->dispatch(new DeletePlayer(self::EVA));

        self::assertSame([...$before, 'tapped_by_id' => null, 'saved_by_id' => null], $this->stored($id));
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM stopwatch_person'));
    }

    private function tap(string $id, string $userId, UuidInterface $tapId, null|UuidInterface $madeOn, StopwatchTapAction $action, int $agoMs = 0): mixed
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(MessageBusInterface::class)
            ->dispatch(new TapSharedStopwatch(Uuid::fromString($id), $userId, $tapId, $madeOn, $action, null, $agoMs))
            ->last(HandledStamp::class)?->getResult();
    }

    private function dispatch(object $message): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
    }

    /**
     * @phpstan-impure
     */
    private function isTaken(object $message): bool
    {
        try {
            $this->dispatch($message);
        } catch (HandlerFailedException | StopwatchNotFound) {
            return false;
        }

        return true;
    }

    /**
     * @return array{kind: string, status: string, laps: string, tap_id: null|string, tap_before: null|string, tapped_by_id: null|string, tapped_at_ms: null|int, tap_late_ms: null|int, saved_time_id: null|string, saved_by_id: null|string}
     *
     * @phpstan-impure
     */
    private function stored(string $id): array
    {
        /** @var false|array{kind: string, status: string, laps: string, tap_id: null|string, tap_before: null|string, tapped_by_id: null|string, tapped_at_ms: null|int, tap_late_ms: null|int, saved_time_id: null|string, saved_by_id: null|string} $row */
        $row = $this->database()->fetchAssociative('SELECT kind, status, laps::text AS laps, tap_id, tap_before, tapped_by_id, tapped_at_ms, tap_late_ms, saved_time_id, saved_by_id FROM stopwatch WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @phpstan-impure
     */
    private function joined(string $id): int
    {
        $count = $this->database()->fetchOne('SELECT COUNT(*) FROM stopwatch_person WHERE stopwatch_id = ? AND joined_at IS NOT NULL AND gone_at IS NULL', [$id]);
        self::assertIsInt($count);

        return $count;
    }

    private function startMs(string $laps): int
    {
        /** @var list<array{start: string}> $decoded */
        $decoded = json_decode($laps, true, flags: JSON_THROW_ON_ERROR);

        return (int) new DateTimeImmutable($decoded[0]['start'])->format('Uv');
    }

    /**
     * @return list<string>
     */
    private function shelf(string $playerId): array
    {
        return array_map(static fn (StopwatchInvitation $line): string => $line->stopwatchId, self::getContainer()->get(GetStopwatchInvitations::class)->ofPlayer($playerId));
    }

    /**
     * @return list<array{string, mixed}> player => what the message says
     *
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
                $told[] = [substr($topic, strlen('/stopwatches/')), json_decode($update->getData(), true, flags: JSON_THROW_ON_ERROR)];
            }
        }

        $hub->reset();

        return $told;
    }

    private function userOf(string $playerId): string
    {
        $user = $this->database()->fetchOne('SELECT user_id FROM player WHERE id = ?', [$playerId]);
        self::assertIsString($user);

        return $user;
    }

    private function code(string $playerId): string
    {
        $code = $this->database()->fetchOne('SELECT code FROM player WHERE id = ?', [$playerId]);
        self::assertIsString($code);

        return '#' . strtoupper($code);
    }

    private static function nowMs(): int
    {
        return (int) TestClock::now()->format('Uv');
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
