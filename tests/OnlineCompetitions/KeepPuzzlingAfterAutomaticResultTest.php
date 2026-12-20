<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Events\OfficialRoundResultsPublished;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineRound;
use SpeedPuzzling\Web\Message\ConfirmOnlineResult;
use SpeedPuzzling\Web\Message\CreateOnlinePairingCode;
use SpeedPuzzling\Web\Message\RecordOnlineEntryEvents;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Message\RedeemOnlinePairingCode;
use SpeedPuzzling\Web\Message\ResetRoundStopwatch;
use SpeedPuzzling\Web\MessageHandler\PublishOnlineRoundWhenDoneHandler;
use SpeedPuzzling\Web\Query\GetOnlineRoundsWaiting;
use SpeedPuzzling\Web\Query\GetParticipantsSheetState;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlineReviewEntry;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineLiveState;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineReview;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundState;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineReviewAssessment;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * "Keep puzzling" after the first finish was recorded by itself (docs/features/online-competitions/venue.md §4): the old
 * time goes at once, and a second finish that has to wait for a host waits as any first one - on the review, in the control
 * room, on the puzzler's page and in the official results. The walk of 2026-12-17: 00:00:20 stayed official for a real
 * 00:02:40, with "Recorded automatically" everywhere.
 */
final class KeepPuzzlingAfterAutomaticResultTest extends KernelTestCase
{
    use OnlineReviewSeeding;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string PHONE = OnlineRoundsFixture::DEVICE_CONNECTED;
    private const string NOTEBOOK = 'device-keep-notebook';

    private Connection $connection;
    private int $startMs = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
    }

    /**
     * @return iterable<string, array{OnlineCameraMode, bool}>
     */
    public static function provideRounds(): iterable
    {
        yield 'camera, one device' => [OnlineCameraMode::Required, false];
        yield 'timer, one device' => [OnlineCameraMode::None, false];
        yield 'timer, two devices' => [OnlineCameraMode::None, true];
    }

    #[DataProvider('provideRounds')]
    public function testTheOldTimeGoesAtOnceAndAFinishThatWaitsCountsAsWaitingEverywhere(OnlineCameraMode $camera, bool $twoDevices): void
    {
        $this->round($camera, OnlineConfirmation::Automatic);
        $second = $twoDevices ? self::NOTEBOOK : self::PHONE;

        if ($twoDevices) {
            $this->pairNotebook();
        }

        $first = $this->recordedByItself();
        self::assertNotNull($this->review()->autoConfirmedAtMs);
        self::assertArrayNotHasKey('decidedByPerson', $this->state(), 'recorded by itself: "Keep puzzling" stays');

        // They puzzle on: nothing is official, nothing is offered to confirm, nobody shows them as finished
        $this->keepPuzzling($second, $first);
        $this->confirm();
        $this->assertNothingDecided();
        self::assertSame(OnlineReviewAssessment::STATUS_NO_FINISH, $this->review()->status);
        self::assertNull($this->review()->suggestion->tapEventId);
        self::assertNull($this->tile()['finish']);
        self::assertNull($this->state()['finish'] ?? null);

        // The second finish waits: no pictures around it in the camera round, 100 s late in the timer's
        $secondMs = $this->startMs + 160_000;
        $tap = $this->tap($second, $secondMs, $camera === OnlineCameraMode::Required ? 300 : 100_000);
        $this->confirm();
        $this->confirmRound();

        $this->assertNothingDecided();
        $row = $this->review();
        self::assertSame(OnlineReviewAssessment::STATUS_NEEDS_LOOK, $row->status);
        self::assertSame($tap, $row->suggestion->tapEventId, 'the review opens on the later finish');
        self::assertSame(160, $row->suggestion->seconds);
        self::assertTrue($row->waitsForHost);
        $tile = $this->tile();
        self::assertSame('pending', $tile['review']);
        self::assertSame($secondMs, is_array($tile['finish']) ? $tile['finish']['momentMs'] : null);
        self::assertSame(
            $camera === OnlineCameraMode::Required ? [null, true] : [100_000, false],
            [$tile['waitsLateMs'] ?? null, $tile['waitsForPictures'] ?? false],
        );
        $state = $this->state();
        self::assertTrue($state['waitsForHost'] ?? null);
        self::assertSame($tap, is_array($state['finish']) ? $state['finish']['eventId'] : null);

        // The round's end and its safety net settle nothing either
        $this->endOnlineRound();
        $this->entityManager()->clear();
        $this->confirmRound();
        $this->assertNothingDecided();
        self::assertSame($tap, $this->review()->suggestion->tapEventId);

        // ... a host does
        $this->confirmAsAHost($secondMs);
        self::assertSame(160, $this->officialSeconds());
        self::assertFalse($this->review()->waitsForHost);
    }

    public function testTheSecondFinishThatMayBeRecordedByItselfIs(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $first = $this->recordedByItself();
        $this->keepPuzzling(self::PHONE, $first);
        $this->confirm();
        $this->tap(self::PHONE, $this->startMs + 160_000);
        $this->confirm();

        self::assertSame(160, $this->officialSeconds());
        self::assertNotNull($this->review()->autoConfirmedAtMs);
    }

    public function testNothingMoreBeforeTheEndLeavesTheOldTapToAHost(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $first = $this->recordedByItself();
        $this->keepPuzzling(self::PHONE, $first);
        $this->endOnlineRound();
        $this->entityManager()->clear();

        // Only the round's safety net ran (its own message came late): the old time goes all the same
        $this->confirmRound();

        $this->assertNothingDecided();
        self::assertSame(OnlineReviewAssessment::STATUS_NEEDS_LOOK, $this->review()->status);
        self::assertSame($first, $this->review()->suggestion->tapEventId, 'better than nothing - a person decides');
    }

    public function testAnUndoThatArrivesAfterTheResultWasRecordedTakesItBack(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $first = $this->recordedByItself();
        $this->record(self::PHONE, [self::event('finish.button.undone', $this->startMs + 25_000, ['eventId' => $first])]);
        $this->confirm();

        $this->assertNothingDecided();
        self::assertSame(OnlineReviewAssessment::STATUS_NO_FINISH, $this->review()->status);
    }

    public function testARoundSwitchedToTheReviewMeanwhileLosesTheOldTimeToo(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $first = $this->recordedByItself();
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Review, start: false);
        $this->transport()->reset();
        $this->keepPuzzling(self::PHONE, $first);
        self::assertCount(1, $this->queued());
        $this->tap(self::PHONE, $this->startMs + 160_000);
        $this->confirm();

        $this->assertNothingDecided();
    }

    public function testTheOldTimeGoesWithoutWaitingForTheUndoWindow(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $first = $this->recordedByItself();
        $this->transport()->reset();
        $this->keepPuzzling(self::PHONE, $first);

        self::assertSame([null], $this->queued());
    }

    /**
     * The participants sheet sends a typed same value only for a result online timing recorded by itself: its state says
     * which one (`enteredAutomatically`), and a person's write ends it
     */
    public function testTheSheetKnowsWhichResultOnlineTimingRecordedByItself(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->recordedByItself();

        self::assertTrue($this->sheetPlace()['enteredAutomatically'] ?? false);

        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(20), RoundEntryResult::finished(20));

        self::assertArrayNotHasKey('enteredAutomatically', $this->sheetPlace());
    }

    /**
     * @return array<string, mixed>
     */
    private function sheetPlace(): array
    {
        $state = self::getContainer()->get(GetParticipantsSheetState::class)->forCompetition(self::COMPETITION, null);
        $json = json_decode((string) json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsArray($json['places'] ?? null);

        foreach ($json['places'] as $place) {
            if (is_array($place) && ($place['id'] ?? null) === strtolower(OnlineRoundsFixture::ENTRY_CONNECTED)) {
                /** @var array<string, mixed> $place */
                return $place;
            }
        }

        self::fail('The entry is on the sheet');
    }

    #[DataProvider('provideWhatAPersonDid')]
    public function testWhatAPersonDecidedIsNeverReopened(string $what, int $seconds): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $first = $this->recordedByItself();

        match ($what) {
            'confirmed' => $this->confirmAsAHost($this->startMs + 20_000, RoundEntryResult::finished(20)),
            'typed' => $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(20), RoundEntryResult::finished(33)),
            'typed back' => $this->typedAndTypedBack(),
            'typed the same' => $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(20), RoundEntryResult::finished(20)),
            'qualified' => $this->atTheDesk(RoundResultField::Qualified, false, true),
            'published' => $this->publish(),
            default => $this->atTheDesk(RoundResultField::MissingPieces, null, 1),
        };

        // The puzzler's page shows the person's result as final - the same rule that keeps a tap from reopening it
        self::assertSame(['seconds' => $seconds], $this->state()['decidedByPerson'] ?? null);

        // A tap that still comes (an offline phone) is recorded as it is now - the official result does not change
        $this->keepPuzzling(self::PHONE, $first);
        $late = $this->tap(self::PHONE, $this->startMs + 160_000);
        $this->confirm();
        $this->confirmRound();

        self::assertSame($seconds, $this->officialSeconds());
        self::assertSame(OnlineReviewAssessment::STATUS_CONFIRMED, $this->review()->status);
        $runTaps = $this->state()['runTaps'] ?? null;
        self::assertIsArray($runTaps);
        self::assertContains($late, array_column($runTaps, 'eventId'), 'the review sees it as a later tap');
        self::assertSame(['seconds' => $seconds], $this->state()['decidedByPerson'] ?? null);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideWhatAPersonDid(): iterable
    {
        yield 'confirmed the same moment' => ['confirmed', 20];
        yield 'typed another time' => ['typed', 33];
        yield 'typed the same time again' => ['typed back', 20];
        yield 'typed the very time it had' => ['typed the same', 20];
        yield 'noted a missing piece' => ['missing pieces', 20];
        yield 'marked them qualified' => ['qualified', 20];
        yield 'published the results' => ['published', 20];
    }

    /**
     * The page of somebody still solving reads its state once the board shows their row (board_panel.js tellOwnResult())
     */
    public function testAResultTypedWhileThePuzzlerStillSolvesIsInTheirStateAtOnce(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        self::assertArrayNotHasKey('decidedByPerson', $this->state());
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::none(), RoundEntryResult::finished(160));

        self::assertSame(['seconds' => 160], $this->state()['decidedByPerson'] ?? null, 'no tap of theirs is needed');
    }

    /**
     * A host enters a result for a player who solves, corrects it and takes it back (the walk of 2026-12-19): the board and
     * the state say the same at every step - the page compares them (board_panel.js boardDiffers()) - and a Done tapped
     * meanwhile stands once nobody's decision does, with the moment of its tap
     */
    public function testAResultCorrectedAndTakenBackIsSaidByTheBoardAndTheStateAndADoneTappedMeanwhileStands(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $none = RoundEntryResult::none();
        $steps = [
            [RoundEntryResult::finished(160), ['seconds' => 160], ['official', 160, null]],
            [RoundEntryResult::finished(175), ['seconds' => 175], ['official', 175, null]],
            [RoundEntryResult::unfinished(412), ['piecesPlaced' => 412], ['official', null, 412]],
            [RoundEntryResult::didNotStart(), ['didNotStart' => true], 'did not start'],
            [$none, null, null],
            [RoundEntryResult::finished(160), ['seconds' => 160], ['official', 160, null]],
        ];
        $before = $none;

        foreach ($steps as [$result, $decided, $row]) {
            $this->atTheDesk(RoundResultField::Result, $before, $result);
            self::assertSame($decided, $this->state()['decidedByPerson'] ?? null);
            self::assertSame($row, $this->onTheBoard());
            $before = $result;
        }

        $momentMs = $this->startMs + 40_000;
        $this->tap(self::PHONE, $momentMs);
        self::assertSame(['seconds' => 160], $this->state()['decidedByPerson'] ?? null, 'the decision still stands');

        $this->atTheDesk(RoundResultField::Result, $before, $none);
        $state = $this->state();
        self::assertArrayNotHasKey('decidedByPerson', $state);
        self::assertSame(1, $state['taps']);
        self::assertSame(40, $this->onTheBoard()[1] ?? null, 'their own Done, by its own moment');
    }

    /**
     * The walk of 2026-12-20: the automatic confirmation came while a host's result stood and did nothing; once the host took
     * it back nobody asked again, and their own Done stayed "being verified" until the round ended. Now it is asked again as
     * after a Done - also when the own time had been recorded before the host typed another one
     */
    #[DataProvider('provideWhenTheOwnTimeWasConfirmed')]
    public function testAHostsResultTakenBackLetsTheOwnDoneBeRecordedAgain(bool $recordedBefore): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $own = $recordedBefore ? RoundEntryResult::finished(20) : RoundEntryResult::none();

        if ($recordedBefore) {
            $this->recordedByItself();
        } else {
            $this->tap(self::PHONE, $this->startMs + 20_000);
        }

        $this->atTheDesk(RoundResultField::Result, $own, RoundEntryResult::finished(160));
        $this->confirm();
        self::assertSame(160, $this->officialSeconds(), 'a person\'s result wins');

        $this->transport()->reset();
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(160), RoundEntryResult::none());
        self::assertNull($this->officialSeconds());
        self::assertNotSame('confirmed', $this->state()['review'] ?? null, 'nothing is recorded now');
        self::assertSame([OnlineAutoConfirmTiming::DELAY_MS], $this->queued(), 'as after a Done: never sooner than the undo allows');

        $this->confirm();
        self::assertSame(20, $this->officialSeconds());
        self::assertSame('confirmed', $this->state()['review'] ?? null);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideWhenTheOwnTimeWasConfirmed(): iterable
    {
        yield 'asked while the host\'s result stood' => [false];
        yield 'recorded before the host typed another' => [true];
    }

    /**
     * Published results are final (venue.md §4): a result a host removes from them does not come back by itself - whether
     * they were published before the removal or in the half minute between it and the queued confirmation
     */
    #[DataProvider('provideWhenTheResultsWerePublished')]
    public function testAResultAHostRemovedNeverComesBackToPublishedResults(bool $recordedBefore, bool $publishedFirst): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $own = $recordedBefore ? RoundEntryResult::finished(20) : RoundEntryResult::none();
        $recordedBefore ? $this->recordedByItself() : $this->tap(self::PHONE, $this->startMs + 20_000);
        $this->atTheDesk(RoundResultField::Result, $own, RoundEntryResult::finished(160));

        if ($publishedFirst) {
            $this->publish();
        }

        $this->transport()->reset();
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(160), RoundEntryResult::none());
        self::assertSame($publishedFirst ? [] : [OnlineAutoConfirmTiming::DELAY_MS], $this->queued());

        if ($publishedFirst === false) {
            $this->publish();
        }

        $this->transport()->reset();
        $this->confirm();
        $this->confirmRound();
        self::assertNull($this->officialSeconds());
        self::assertSame([], array_filter($this->transport()->getSent(), static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof OfficialRoundResultsPublished), 'nobody is told again');
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function provideWhenTheResultsWerePublished(): iterable
    {
        yield 'a Done not recorded yet, published before' => [false, true];
        yield 'a Done not recorded yet, published meanwhile' => [false, false];
        yield 'recorded before, published before' => [true, true];
        yield 'recorded before, published meanwhile' => [true, false];
    }

    /**
     * Round's end, the host publishes at once: a Done tapped just before is still recorded by its own confirmation - also
     * when the host had typed something into the wrong row and taken it back while the puzzler was still solving
     */
    #[DataProvider('provideTypedWhileSolving')]
    public function testADoneJustBeforeTheResultsWerePublishedIsStillRecorded(bool $typedWhileSolving): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);

        if ($typedWhileSolving) {
            $this->atTheDesk(RoundResultField::Result, RoundEntryResult::none(), RoundEntryResult::finished(160));
            $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(160), RoundEntryResult::none());
            $this->connection->executeStatement(
                'UPDATE competition_participant_round SET result_entered_at = to_timestamp(:at) AT TIME ZONE \'UTC\' WHERE id = :id',
                ['at' => intdiv($this->startMs, 1000) + 10, 'id' => OnlineRoundsFixture::ENTRY_CONNECTED],
            );
        }

        $this->tap(self::PHONE, $this->startMs + 20_000);
        $this->publish();
        $this->confirm();
        self::assertSame(20, $this->officialSeconds());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideTypedWhileSolving(): iterable
    {
        yield 'never touched by a host' => [false];
        yield 'typed and taken back while solving' => [true];
    }

    /**
     * A host removed the recorded time: their word about it lasts, whatever they type over the empty entry later
     *
     * @param list<RoundEntryResult> $typed each typed in turn, the last one is removed
     */
    #[DataProvider('provideWhatAHostTyped')]
    public function testARecordedTimeAHostRemovedStaysRemoved(bool $removedFirst, array $typed): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        // Official times are whole seconds, the Done is not
        $this->recordedByItself(20_700);
        $this->transport()->reset();
        $now = RoundEntryResult::finished(20);

        foreach ([...($removedFirst ? [RoundEntryResult::none()] : []), ...$typed, RoundEntryResult::none()] as $next) {
            $this->atTheDesk(RoundResultField::Result, $now, $next);
            $now = $next;
        }

        self::assertSame([], $this->queued());
        $this->confirm();
        $this->confirmRound();
        self::assertNull($this->officialSeconds());
    }

    /**
     * @return iterable<string, array{bool, list<RoundEntryResult>}>
     */
    public static function provideWhatAHostTyped(): iterable
    {
        yield 'another time' => [true, [RoundEntryResult::finished(160)]];
        yield 'did not start' => [true, [RoundEntryResult::didNotStart()]];
        yield 'the same time over the recorded one' => [false, [RoundEntryResult::finished(20)]];
        yield 'another one, then the same again' => [false, [RoundEntryResult::finished(160), RoundEntryResult::finished(20)]];
    }

    /**
     * The pieces reported at the time-up follow the same rules: the own ones a host removed stay removed, another number
     * typed over them and taken back lets them count again - never on results published meanwhile
     */
    #[DataProvider('provideThePiecesAfterATakeBack')]
    public function testThePiecesAtTimeUpFollowTheSameRules(int $typed, bool $published, null|int $pieces): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->endOnlineRound();
        $this->record(self::PHONE, [self::event('timeup.pieces', RoundClock::milliseconds(TestClock::now()), ['pieces' => 412, 'measure' => 'placed'])]);
        $this->confirm();
        self::assertSame(412, $this->officialPieces());
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::unfinished(412), RoundEntryResult::unfinished($typed));
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::unfinished($typed), RoundEntryResult::none());

        if ($published) {
            $this->publish();
        }

        $this->confirm();
        self::assertSame($pieces, $this->officialPieces());
    }

    /**
     * @return iterable<string, array{int, bool, null|int}>
     */
    public static function provideThePiecesAfterATakeBack(): iterable
    {
        yield 'another number' => [430, false, 412];
        yield 'another number, published meanwhile' => [430, true, null];
        yield 'the own number' => [412, false, null];
    }

    public function testRecordedPiecesAHostRemovedStayRemovedAfterALaterReportToo(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->endOnlineRound();
        $nowMs = RoundClock::milliseconds(TestClock::now());
        $this->record(self::PHONE, [self::event('timeup.pieces', $nowMs, ['pieces' => 412, 'measure' => 'placed'])]);
        $this->confirm();
        $this->record(self::PHONE, [self::event('timeup.pieces', $nowMs + 1000, ['pieces' => 430, 'measure' => 'placed'])]);
        self::assertSame(412, $this->officialPieces());
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::unfinished(412), RoundEntryResult::none());
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::none(), RoundEntryResult::finished(160));
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(160), RoundEntryResult::none());
        $this->confirm();

        self::assertNull($this->officialPieces());
    }

    public function testARemovalInTheSameSetAsTheNextResultLastsToo(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->recordedByItself();
        [$own, $none, $typed] = [RoundEntryResult::finished(20), RoundEntryResult::none(), RoundEntryResult::finished(160)];
        $this->atTheDeskAtOnce([[$own, $none], [$none, $typed]]);
        $this->transport()->reset();
        $this->atTheDesk(RoundResultField::Result, $typed, $none);

        self::assertSame([], $this->queued());
        $this->confirmRound();
        self::assertNull($this->officialSeconds());
    }

    public function testWhatAHostConfirmedInTheReviewStaysTheirsAfterATypedResultIsTakenBack(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->tap(self::PHONE, $this->startMs + 20_000);
        $this->confirmAsAHost($this->startMs + 20_000);
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(20), RoundEntryResult::finished(160));
        $this->transport()->reset();
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(160), RoundEntryResult::none());

        self::assertSame([], $this->queued());
        $this->confirm();
        $this->confirmRound();
        self::assertNull($this->officialSeconds());
    }

    /**
     * Published by mistake and opened again: from then on a take-back works as before the publishing
     */
    public function testOnceTheResultsAreUnpublishedATakeBackAsksAgain(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->tap(self::PHONE, $this->startMs + 20_000);
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::none(), RoundEntryResult::finished(160));
        $this->publish();
        $this->publish(false);
        $this->transport()->reset();
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(160), RoundEntryResult::none());

        self::assertSame([OnlineAutoConfirmTiming::DELAY_MS], $this->queued());
        $this->confirm();
        self::assertSame(20, $this->officialSeconds());
    }

    /**
     * Reset and started again between the take-back and its confirmation: the Done is the earlier run's, never recorded in
     * the new one - and a host's word about the earlier run's time does not hold the new one's
     */
    #[DataProvider('provideWhenTheOwnTimeWasConfirmed')]
    public function testARoundStartedAgainForgetsTheRunThatWas(bool $recordedBefore): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);

        if ($recordedBefore) {
            $this->recordedByItself();
            $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(20), RoundEntryResult::none());
        } else {
            $this->tap(self::PHONE, $this->startMs + 20_000);
            $this->atTheDesk(RoundResultField::Result, RoundEntryResult::none(), RoundEntryResult::finished(160));
            $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(160), RoundEntryResult::none());
        }

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ResetRoundStopwatch(self::ROUND, self::COMPETITION));
        $this->entityManager()->clear();
        $earlierStartMs = $this->startMs;
        $round = $this->entityManager()->find(CompetitionRound::class, self::ROUND);
        self::assertNotNull($round);
        $round->startStopwatch(TestClock::now()->modify('-100 seconds'));
        $this->entityManager()->flush();
        assert($round->stopwatchStartedAt !== null);
        $this->startMs = RoundClock::milliseconds($round->stopwatchStartedAt);
        self::assertGreaterThan($earlierStartMs + 20_000, $this->startMs);

        $this->confirm();
        self::assertNull($this->officialSeconds());

        $this->tap(self::PHONE, $this->startMs + 35_000);
        $this->confirm();
        self::assertSame(35, $this->officialSeconds());
    }

    public function testNothingIsAskedAgainInAReviewRoundOrWhenAHostRemovedTheAutomaticResultItself(): void
    {
        // Removed by a person: their word, it does not come back by itself
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->recordedByItself();
        $this->transport()->reset();
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(20), RoundEntryResult::none());
        self::assertSame([], $this->queued());
        $this->confirm();
        self::assertNull($this->officialSeconds());

        $this->round(OnlineCameraMode::None, OnlineConfirmation::Review, start: false);
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::none(), RoundEntryResult::finished(160));
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(160), RoundEntryResult::none());
        self::assertSame([], $this->queued(), 'the organiser confirms this round');
    }

    /**
     * The walk of 2026-12-20: a host removed a recorded time, the page went on saying "Your time is recorded" and the live
     * board kept them first. A finish without an official result that nobody will record by itself any more is no result:
     * not on the board the pages read, counted neither as finished nor as still puzzling, said on the own page - and they
     * are not solving either (the lounge, the stage)
     *
     * @param \Closure(self): void $removed
     */
    #[DataProvider('provideRemovedForGood')]
    public function testAResultAHostRemovedIsNoResultAnywhere(OnlineConfirmation $confirmation, \Closure $removed): void
    {
        $this->round(OnlineCameraMode::None, $confirmation);
        $total = $this->counts()['total'];
        $removed($this);

        $state = $this->state();
        self::assertTrue($state['noResult'] ?? null);
        self::assertArrayNotHasKey('decidedByPerson', $state);
        self::assertSame(['no_result', null, null], $this->onTheBoard());
        self::assertSame(['finished' => 0, 'unfinished' => 0, 'puzzling' => $total - 1], array_intersect_key($this->counts(), ['finished' => 0, 'unfinished' => 0, 'puzzling' => 0]));

        $entry = $this->entityManager()->find(CompetitionParticipantRound::class, OnlineRoundsFixture::ENTRY_CONNECTED);
        self::assertNotNull($entry);
        self::assertFalse(self::getContainer()->get(LoungeAccess::class)->isStillSolving($entry->participant, $entry->round, entered: true, fresh: true));

        $board = self::getContainer()->get(OnlineBoard::class)->fresh(self::ROUND);
        self::assertTrue(PublishOnlineRoundWhenDoneHandler::mayPublish($board, PublishOnlineRoundWhenDoneHandler::TIME_UP_QUESTIONS_MS), 'decided: nothing to wait for');
        self::assertNotNull($board);
        self::assertSame([], OnlineBoard::forPages($board)['rows'], 'whose result was removed is not told to the others');

        // The hosts: not "Confirmed" over an entry without a result - one still pending waits for them in the review
        self::assertSame($this->review()->status === OnlineReviewAssessment::STATUS_CONFIRMED ? true : null, $this->tile()['resultRemoved'] ?? null);
    }

    /**
     * @return iterable<string, array{OnlineConfirmation, \Closure(self): void}>
     */
    public static function provideRemovedForGood(): iterable
    {
        [$own, $none, $typed] = [RoundEntryResult::finished(20), RoundEntryResult::none(), RoundEntryResult::finished(160)];

        yield 'recorded by itself' => [OnlineConfirmation::Automatic, static function (self $test) use ($own, $none): void {
            $test->recordedByItself();
            $test->atTheDesk(RoundResultField::Result, $own, $none);
        }];

        yield 'recorded by itself, published' => [OnlineConfirmation::Automatic, static function (self $test) use ($own, $none): void {
            $test->recordedByItself();
            $test->atTheDesk(RoundResultField::Result, $own, $none);
            $test->publish();
        }];

        yield 'confirmed in the review' => [OnlineConfirmation::Review, static function (self $test) use ($own, $none): void {
            $test->tap(self::PHONE, $test->startMs + 20_000);
            $test->confirmAsAHost($test->startMs + 20_000);
            $test->atTheDesk(RoundResultField::Result, $own, $none);
        }];

        yield 'a host\'s other time taken back, published before the own one was recorded' => [OnlineConfirmation::Automatic, static function (self $test) use ($none, $typed): void {
            $test->tap(self::PHONE, $test->startMs + 20_000);
            $test->atTheDesk(RoundResultField::Result, $none, $typed);
            $test->atTheDesk(RoundResultField::Result, $typed, $none);
            $test->publish();
        }];

        yield 'the pieces at the time-up' => [OnlineConfirmation::Automatic, static function (self $test) use ($none): void {
            $test->endOnlineRound();
            $test->record(self::PHONE, [self::event('timeup.pieces', RoundClock::milliseconds(TestClock::now()), ['pieces' => 412, 'measure' => 'placed'])]);
            $test->confirm();
            $test->atTheDesk(RoundResultField::Result, RoundEntryResult::unfinished(412), $none);
        }];
    }

    /**
     * A host removed the time (pieces were missing), the puzzler keeps puzzling and taps Done again: solving in between, then
     * a finish nobody has seen. Never recorded by itself - the host's word stays -, and never lost: it waits for a host in
     * the review, on the board, in the control room and on the own page, and the round does not publish itself over it
     */
    #[DataProvider('provideAnotherFinish')]
    public function testAnotherFinishAfterTheRemovalWaitsForAHost(string $what): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $tap = $this->recordedByItself();
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(20), RoundEntryResult::none());
        $this->removedAfterSeconds(50);
        self::assertSame(0, $this->toConfirm());
        self::assertTrue($this->tile()['resultRemoved'] ?? null);
        $this->keepPuzzling(self::PHONE, $tap);
        self::assertNull($this->onTheBoard(), 'solving again');
        self::assertSame(0, $this->toConfirm(), 'solving again');
        self::assertArrayNotHasKey('waitsForHost', $this->state());

        if ($what === 'done') {
            // Finished again and not complete again: still solving
            $this->keepPuzzling(self::PHONE, $this->tap(self::PHONE, $this->startMs + 55_000));
            self::assertSame(0, $this->toConfirm());
            self::assertNull($this->onTheBoard());
        }

        if ($what === 'pieces') {
            $this->endOnlineRound();
            $this->record(self::PHONE, [self::event('timeup.pieces', RoundClock::milliseconds(TestClock::now()), ['pieces' => 412, 'measure' => 'placed'])]);
        } else {
            // Tapped without a connection before the host removed the old one: nobody has seen it either
            $this->tap(self::PHONE, $this->startMs + ($what === 'offline' ? 45_000 : 80_000), $what === 'offline' ? 10_000 : 300);
        }

        $this->confirm();
        $this->confirmRound();
        self::assertNull($this->officialSeconds());
        self::assertNull($this->officialPieces());

        $state = $this->state();
        self::assertArrayNotHasKey('noResult', $state);
        self::assertSame(['pending', null, true, true], [$state['review'], $state['confirmedMomentMs'], $state['waitsForHost'] ?? null, $state['waitsAfterRemoval'] ?? null]);
        self::assertSame(['offline' => ['waiting', 45, null], 'pieces' => ['waiting', null, 412], 'done' => ['waiting', 80, null]][$what], $this->onTheBoard());
        $board = self::getContainer()->get(OnlineBoard::class)->fresh(self::ROUND);
        self::assertFalse(PublishOnlineRoundWhenDoneHandler::mayPublish($board, PublishOnlineRoundWhenDoneHandler::TIME_UP_QUESTIONS_MS));
        self::assertTrue(PublishOnlineRoundWhenDoneHandler::mayPublish($board, PublishOnlineRoundWhenDoneHandler::GIVE_UP_MS), 'its latest moment as for any waiting finish');
        $tile = $this->tile();
        self::assertSame(['pending', true, null], [$tile['review'], $tile['waitsAfterRemoval'] ?? null, $tile['resultRemoved'] ?? null]);
        $row = $this->review();
        self::assertSame(OnlineReviewAssessment::STATUS_NEEDS_LOOK, $row->status);
        self::assertTrue($row->waitsForHost);
        // The pieces after "Keep puzzling": the review suggests the tap before them, as in every round - the pieces beside it
        self::assertSame($this->startMs + ['offline' => 45_000, 'pieces' => 20_000, 'done' => 80_000][$what], $row->suggestion->momentMs);
        self::assertSame([null, null, null], [$row->confirmedMomentMs, $row->autoConfirmedAtMs, $row->reviewedAtMs], 'nothing is decided about this one');
        self::assertSame(1, $this->toConfirm());

        if ($what !== 'done') {
            return;
        }

        // A host looks: typed and taken back again - it was this one they did not want
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::none(), RoundEntryResult::finished(99));
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(99), RoundEntryResult::none());
        self::assertTrue($this->state()['noResult'] ?? null);
        self::assertSame(0, $this->toConfirm());

        // ... or confirms it in the review as any other
        $this->confirmAsAHost($this->startMs + 80_000);
        self::assertSame(80, $this->officialSeconds());
        self::assertArrayNotHasKey('noResult', $this->state());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnotherFinish(): iterable
    {
        yield 'another Done' => ['done'];
        yield 'another Done, tapped offline before the removal' => ['offline'];
        yield 'the pieces when time was up' => ['pieces'];
    }

    /**
     * A round its organiser reviews: the page says "being verified" again - and nobody's word about a result is left on it
     */
    public function testAnotherFinishInARoundTheOrganiserReviewsIsBeingVerified(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Review);
        $tap = $this->tap(self::PHONE, $this->startMs + 20_000);
        $this->confirmAsAHost($this->startMs + 20_000);
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(20), RoundEntryResult::none());
        $this->removedAfterSeconds(50);
        self::assertTrue($this->state()['noResult'] ?? null);

        $this->keepPuzzling(self::PHONE, $tap);
        $this->tap(self::PHONE, $this->startMs + 80_000);
        $state = $this->state();
        self::assertSame(['pending', null], [$state['review'], $state['confirmedMomentMs']]);
        self::assertSame([], array_intersect_key($state, ['noResult' => true, 'waitsForHost' => true, 'waitsAfterRemoval' => true]));
        self::assertSame(['waiting', 80, null], $this->onTheBoard());
        self::assertSame(OnlineReviewAssessment::STATUS_NEEDS_LOOK, $this->review()->status);
        self::assertSame(1, $this->toConfirm());
    }

    /**
     * Published without it: final for a finish made before the removal, however late it comes - one made after it waits
     */
    #[DataProvider('providePublishedFinishes')]
    public function testAnotherFinishAfterPublishedResults(int $afterMs, int $lateMs, bool $waits): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $tap = $this->recordedByItself();
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(20), RoundEntryResult::none());
        $this->removedAfterSeconds(50);
        $this->publish();
        $this->keepPuzzling(self::PHONE, $tap);
        $this->tap(self::PHONE, $this->startMs + $afterMs, $lateMs);
        $this->confirm();

        self::assertNull($this->officialSeconds());
        self::assertSame($waits ? null : true, $this->state()['noResult'] ?? null);
        self::assertSame($waits ? ['waiting', 80, null] : ['no_result', null, null], $this->onTheBoard());
        self::assertSame($waits ? null : true, $this->tile()['resultRemoved'] ?? null);
        self::assertSame($waits, $this->review()->waitsForHost);
        self::assertSame($waits ? 1 : 0, $this->toConfirm());
    }

    /**
     * @return iterable<string, array{int, int, bool}>
     */
    public static function providePublishedFinishes(): iterable
    {
        yield 'made after the removal' => [80_000, 300, true];
        yield 'made offline before the removal' => [45_000, 10_000, false];
    }

    /**
     * Confirmed in the review at a moment that is no tap (a photo, the detection), then removed: the tap it was confirmed
     * from is no new finish
     */
    public function testTheRemovedFinishItselfIsNoOtherOneWhateverMomentWasConfirmed(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->recordedByItself();
        $this->connection->executeStatement('UPDATE online_entry SET confirmed_moment_ms = confirmed_moment_ms - 3000 WHERE entry_id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(20), RoundEntryResult::none());
        $this->removedAfterSeconds(50);

        self::assertTrue($this->state()['noResult'] ?? null);
        self::assertSame(['no_result', null, null], $this->onTheBoard());
        self::assertTrue($this->tile()['resultRemoved'] ?? null);
        self::assertSame(OnlineReviewAssessment::STATUS_CONFIRMED, $this->review()->status);
        self::assertSame(0, $this->toConfirm());
    }

    /**
     * The suite's clock stands still: a host's removal is put to its moment of the round
     */
    private function removedAfterSeconds(int $seconds): void
    {
        $this->connection->executeStatement(
            'UPDATE competition_participant_round SET result_entered_at = to_timestamp(:at) AT TIME ZONE \'UTC\' WHERE id = :id',
            ['at' => intdiv($this->startMs, 1000) + $seconds, 'id' => OnlineRoundsFixture::ENTRY_CONNECTED],
        );
        $this->entityManager()->clear();
    }

    /**
     * "2 to confirm" of the round - on top of the others' waiting finishes of the fixtures
     */
    private function toConfirm(): int
    {
        return self::getContainer()->get(GetOnlineRoundsWaiting::class)->ofCompetition(self::COMPETITION)[strtolower(self::ROUND)]['toConfirm'] ?? 0;
    }

    /**
     * The own time comes back by itself half a minute after a host took theirs back (or it was never theirs): the page says
     * it is saved until then, never "no result" in between - the same for a Done made after a host's mistake in the row
     */
    #[DataProvider('provideTheOwnTimeComesBack')]
    public function testAnOwnTimeAboutToComeBackIsNeverCalledNoResult(bool $recordedBefore, bool $typedWhileSolving): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        [$none, $typed] = [RoundEntryResult::none(), RoundEntryResult::finished(160)];

        if ($typedWhileSolving) {
            $this->atTheDesk(RoundResultField::Result, $none, $typed);
            $this->atTheDesk(RoundResultField::Result, $typed, $none);
            self::assertNull($this->onTheBoard());
            self::assertArrayNotHasKey('noResult', $this->state(), 'still solving');
            $this->connection->executeStatement(
                'UPDATE competition_participant_round SET result_entered_at = to_timestamp(:at) AT TIME ZONE \'UTC\' WHERE id = :id',
                ['at' => intdiv($this->startMs, 1000) + 10, 'id' => OnlineRoundsFixture::ENTRY_CONNECTED],
            );
            $this->tap(self::PHONE, $this->startMs + 20_000);
            $this->publish();
        } else {
            $recordedBefore ? $this->recordedByItself() : $this->tap(self::PHONE, $this->startMs + 20_000);
            $this->atTheDesk(RoundResultField::Result, $recordedBefore ? RoundEntryResult::finished(20) : $none, $typed);
            $this->atTheDesk(RoundResultField::Result, $typed, $none);
        }

        self::assertArrayNotHasKey('noResult', $this->state());
        self::assertSame(['just_now', 20, null], $this->onTheBoard());
        self::assertArrayNotHasKey('resultRemoved', $this->tile());

        $this->confirm();
        self::assertArrayNotHasKey('noResult', $this->state());
        self::assertSame(['official', 20, null], $this->onTheBoard());
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function provideTheOwnTimeComesBack(): iterable
    {
        yield 'not recorded before the host typed' => [false, false];
        yield 'recorded before the host typed' => [true, false];
        yield 'typed into the wrong row while solving, published right after the Done' => [false, true];
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return self::getContainer()->get(OnlineBoard::class)->fresh(self::ROUND)['counts'] ?? [];
    }

    /**
     * @return null|string|array{string, null|int, null|int}
     */
    private function onTheBoard(): null|string|array
    {
        $board = self::getContainer()->get(OnlineBoard::class)->fresh(self::ROUND);
        self::assertNotNull($board);

        foreach ($board['rows'] as $row) {
            if (in_array(self::OLIVIA, $row['ids'], true)) {
                return [$row['state'], $row['seconds'], $row['pieces']];
            }
        }

        return in_array(self::OLIVIA, $board['didNotStart'], true) ? 'did not start' : null;
    }

    public function testAResultTypedPastTheReviewIsFinalForThePuzzlersPage(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->tap(self::PHONE, $this->startMs + 160_000, 100_000);
        self::assertArrayNotHasKey('decidedByPerson', $this->state());
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::none(), RoundEntryResult::finished(160));

        $state = $this->state();
        self::assertSame(['seconds' => 160], $state['decidedByPerson'] ?? null);
        self::assertArrayNotHasKey('waitsForHost', $state);
    }

    private function assertNothingDecided(): void
    {
        self::assertNull($this->officialSeconds());
        self::assertSame('pending', $this->tile()['review']);
        $json = $this->review()->jsonSerialize();
        self::assertNull($json['confirmed']);
        self::assertNull($this->state()['confirmedMomentMs'] ?? null);
    }

    private function round(OnlineCameraMode $camera, OnlineConfirmation $confirmation, bool $start = true): void
    {
        if ($start) {
            $this->startMs = $this->startOnlineRound();
        }

        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);
        $onlineRound->changeTimingMode($camera, $confirmation);
        $this->entityManager()->flush();
        $this->entityManager()->clear();
    }

    /**
     * Finished after 20 s, recorded by itself
     */
    private function recordedByItself(int $afterMs = 20_000): string
    {
        $momentMs = $this->startMs + $afterMs;
        $tap = $this->tap(self::PHONE, $momentMs);
        $this->evidence($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), OnlineMediaKind::Button, $momentMs, $tap, verified: true);
        $this->confirm();
        self::assertSame(20, $this->officialSeconds());

        return $tap;
    }

    private function tap(string $deviceId, int $momentMs, int $lateMs = 300): string
    {
        $event = self::event('finish.button', $momentMs);
        $this->record($deviceId, [$event]);
        $this->connection->executeStatement('UPDATE online_entry_event SET received_at_ms = client_ms + :late WHERE id = :id', ['late' => $lateMs, 'id' => $event['id']]);

        return $event['id'];
    }

    private function keepPuzzling(string $deviceId, string $tapId): void
    {
        $this->record($deviceId, [self::event('finish.button.continued', $this->startMs + 60_000, ['eventId' => $tapId])]);
    }

    private function pairNotebook(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $issued = $bus->dispatch(new CreateOnlinePairingCode(self::OLIVIA, self::PHONE))->last(HandledStamp::class)?->getResult();
        assert(is_object($issued) && property_exists($issued, 'code') && is_string($issued->code));
        $bus->dispatch(new RedeemOnlinePairingCode($issued->code, self::NOTEBOOK));

        foreach ([self::PHONE, self::NOTEBOOK] as $deviceId) {
            $this->record($deviceId, [self::event('device.ready', $this->startMs - 5_000, ['paired' => true, 'roles' => ['camera' => $deviceId === self::PHONE, 'controls' => true, 'sound' => false]])]);
        }
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function record(string $deviceId, array $events): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordOnlineEntryEvents(self::OLIVIA, self::ROUND, $deviceId, $events));
        $this->entityManager()->clear();
    }

    /**
     * @param array<string, mixed> $data
     * @return array{id: string, type: string, roundId: string, clientMs: int, offsetMs: float, rttMs: int, data: array<string, mixed>}
     */
    private static function event(string $type, int $clientMs, array $data = []): array
    {
        return ['id' => Uuid::uuid7()->toString(), 'type' => $type, 'roundId' => self::ROUND, 'clientMs' => $clientMs, 'offsetMs' => -3.25, 'rttMs' => 22, 'data' => $data];
    }

    private function confirm(): void
    {
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
    }

    private function confirmRound(): void
    {
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));
    }

    private function handle(object $message): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message, [new ReceivedStamp('async')]);
        $this->entityManager()->clear();
    }

    private function confirmAsAHost(int $momentMs, null|RoundEntryResult $seen = null): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ConfirmOnlineResult(
            self::COMPETITION,
            self::ROUND,
            self::OLIVIA,
            $momentMs,
            OnlineConfirmedSource::Button,
            null,
            PlayerFixture::PLAYER_ADMIN,
            $seen ?? RoundEntryResult::none(),
        ));
        $this->entityManager()->clear();
    }

    private function typedAndTypedBack(): void
    {
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(20), RoundEntryResult::finished(33));
        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(33), RoundEntryResult::finished(20));
    }

    public function testAReviewRoundsConfirmationAndAnUnfinishedResultAreFinalToo(): void
    {
        $this->round(OnlineCameraMode::None, OnlineConfirmation::Review);
        $this->tap(self::PHONE, $this->startMs + 20_000);
        self::assertArrayNotHasKey('decidedByPerson', $this->state(), 'nothing decided yet');
        $this->confirmAsAHost($this->startMs + 20_000);
        self::assertSame(['seconds' => 20], $this->state()['decidedByPerson'] ?? null);

        $this->atTheDesk(RoundResultField::Result, RoundEntryResult::finished(20), RoundEntryResult::unfinished(412));
        self::assertSame(['piecesPlaced' => 412], $this->state()['decidedByPerson'] ?? null);
    }

    private function publish(bool $published = true): void
    {
        $round = $this->entityManager()->find(CompetitionRound::class, self::ROUND);
        self::assertNotNull($round);
        $published ? $round->publishResults(TestClock::now()) : $round->unpublishResults();
        $this->entityManager()->flush();
        $this->entityManager()->clear();
    }

    /**
     * Several results of the entry in one change set
     *
     * @param list<array{RoundEntryResult, RoundEntryResult}> $changes from, to
     */
    private function atTheDeskAtOnce(array $changes): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            changes: array_map(static fn (array $change): RoundResultChange => RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: RoundEntryRef::participantRound(OnlineRoundsFixture::ENTRY_CONNECTED),
                field: RoundResultField::Result,
                from: $change[0],
                to: $change[1],
            ), $changes),
        ));
        $this->entityManager()->clear();
    }

    private function atTheDesk(RoundResultField $field, null|bool|RoundEntryResult $from, bool|int|RoundEntryResult $to): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            changes: [RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: RoundEntryRef::participantRound(OnlineRoundsFixture::ENTRY_CONNECTED),
                field: $field,
                from: $from,
                to: $to,
            )],
        ));
        $this->entityManager()->clear();
    }

    private function review(): OnlineReviewEntry
    {
        $this->entityManager()->clear();
        $row = self::getContainer()->get(OnlineReview::class)->row($this->onlineRound(), self::OLIVIA);
        self::assertNotNull($row);

        return $row;
    }

    /**
     * Olivia's tile of the control room
     *
     * @return array<string, mixed>
     */
    private function tile(): array
    {
        $this->entityManager()->clear();
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);
        $live = json_decode((string) json_encode(self::getContainer()->get(OnlineLiveState::class)->forRound($onlineRound->round, $onlineRound)), true);
        assert(is_array($live) && is_array($live['participants'] ?? null));

        foreach ($live['participants'] as $participant) {
            if (is_array($participant) && ($participant['id'] ?? $participant['participantId'] ?? null) === self::OLIVIA) {
                /** @var array<string, mixed> $participant */
                return $participant;
            }
        }

        self::fail('Olivia has a tile');
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $this->entityManager()->clear();
        $access = self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
        $entry = self::getContainer()->get(OnlineRoundState::class)->forParticipant($access)['entry'];
        self::assertNotNull($entry);

        return $entry;
    }

    private function officialSeconds(): mixed
    {
        return $this->connection->fetchOne('SELECT result_seconds FROM competition_participant_round WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
    }

    private function officialPieces(): mixed
    {
        return $this->connection->fetchOne('SELECT result_pieces_placed FROM competition_participant_round WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /**
     * @return list<null|int> the delays of the queued automatic confirmations
     */
    private function queued(): array
    {
        $delays = [];

        foreach ($this->transport()->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof AutoConfirmOnlineFinish) {
                $delays[] = $envelope->last(DelayStamp::class)?->getDelay();
            }
        }

        return $delays;
    }
}
