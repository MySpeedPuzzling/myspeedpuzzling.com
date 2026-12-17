<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineRound;
use SpeedPuzzling\Web\Message\ConfirmOnlineResult;
use SpeedPuzzling\Web\Message\RecordOnlineEntryEvents;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Query\GetRoundResultEntries;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlineReviewEntry;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineReview;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Automatic confirmation (docs/features/online-competitions/join-link.md D4, §3.2): a settled Finished tap - or the
 * pieces reported at time-up - becomes the official result by itself, through the reviewer's own write path, with
 * every check made again when the delayed message is handled: an organiser's result first, an undo inside the window,
 * a second delivery, a round switched to the review meanwhile.
 */
final class AutoConfirmOnlineFinishHandlerTest extends KernelTestCase
{
    use OnlineReviewSeeding {
        finishTap as private finishTapWithoutPictures;
    }

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testASettledTapBecomesTheOfficialResultByItself(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $tapMs = $startMs + 1_000_345;
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $tapMs);

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        $official = $this->officialRow();
        self::assertSame(1000, $official['result_seconds']);
        // Entered by the puzzler's own tap - never credited to the organiser who turned online timing on (the write only
        // goes through them): the desk shows "Automatic (online)"
        self::assertNull($official['result_entered_by_id']);
        $entry = $this->deskEntry();
        self::assertTrue($entry['enteredAutomatically'] ?? null);
        self::assertNull($entry['enteredBy']);
        self::assertNotNull($entry['enteredAt']);

        $review = $this->reviewRow();
        self::assertSame('confirmed', $review['review_status']);
        self::assertSame('button', $review['confirmed_source']);
        self::assertSame($tapMs, $review['confirmed_moment_ms']);
        self::assertNull($review['reviewed_by_id'], 'nobody reviewed it');
        self::assertNotNull($review['auto_confirmed_at']);
    }

    public function testAnOlderAutomaticResultCreditedToTheOrganiserShowsAsAutomaticUntilAPersonCorrectsIt(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 1_000_345);
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        // A row written before 2026-12: credited to the organiser who turned online timing on - not rewritten, shown as
        // automatic all the same
        $this->connection->executeStatement(
            'UPDATE competition_participant_round SET result_entered_by_id = :admin WHERE id = :id',
            ['admin' => PlayerFixture::PLAYER_ADMIN, 'id' => OnlineRoundsFixture::ENTRY_CONNECTED],
        );
        $entry = $this->deskEntry();
        self::assertTrue($entry['enteredAutomatically'] ?? null);
        self::assertNull($entry['enteredBy']);

        // Somebody at the desk corrects it (the same second here - the test clock stands still): theirs from now on
        $this->recordAtTheDesk(RoundEntryResult::finished(1000), RoundEntryResult::finished(1001));
        $entry = $this->deskEntry();
        self::assertArrayNotHasKey('enteredAutomatically', $entry);
        self::assertIsArray($entry['enteredBy']);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $entry['enteredBy']['playerId']);
    }

    public function testAResultTheOrganiserEnteredFirstAlwaysWins(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 1_000_345);
        $this->enterAtTheResultsDesk(RoundEntryResult::finished(1234));

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        self::assertSame(1234, $this->officialRow()['result_seconds']);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $this->officialRow()['result_entered_by_id']);
        self::assertNull($this->reviewRow()['auto_confirmed_at']);
        self::assertSame('pending', $this->reviewRow()['review_status']);
    }

    public function testAnUndoneTapIsNeverConfirmedAndATapStillInsideItsUndoWindowWaits(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $this->startOnlineRound();
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $nowMs = TestClock::timestamp() * 1000;

        // Tapped by mistake and taken back within the window
        $tapId = $this->finishTap($onlineEntry, $nowMs - 60_000);
        $this->undoTap($onlineEntry, $tapId, $nowMs - 55_000);

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        self::assertNull($this->officialRow()['result_seconds']);
        self::assertSame('pending', $this->reviewRow()['review_status']);

        // A tap 3 seconds ago may still be taken back - not yet
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $nowMs - 3_000);

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        self::assertNull($this->officialRow()['result_seconds']);
        self::assertNull($this->reviewRow()['auto_confirmed_at']);
    }

    /**
     * A tap that says it happened after it reached the server: the phone's clock was wrong - a person looks at it
     */
    public function testATapLaterThanItsOwnArrivalIsLeftToTheOrganiser(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $tapId = $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 900_000);
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE online_entry_event SET received_at_ms = client_ms - 5000 WHERE id = :id',
            ['id' => $tapId],
        );

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        self::assertNull($this->officialRow()['result_seconds']);
        self::assertSame('pending', $this->reviewRow()['review_status']);
    }

    public function testASecondDeliveryChangesNothing(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 900_000);

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        $first = $this->officialRow();
        $firstReview = $this->reviewRow();
        $receipts = $this->receipts();

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        // The round's safety net finds it done as well
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame($first, $this->officialRow());
        self::assertSame($firstReview, $this->reviewRow());
        self::assertSame($receipts, $this->receipts(), 'no second write');
    }

    public function testARoundSwitchedToTheReviewMeanwhileIsLeftToTheOrganiser(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 900_000);
        $this->confirmation(OnlineConfirmation::Review);

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertNull($this->officialRow()['result_seconds']);
        self::assertSame('pending', $this->reviewRow()['review_status']);
    }

    public function testAnotherEventsRoundIsIgnored(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 900_000);

        $this->handle(new AutoConfirmOnlineFinish(Uuid::uuid7()->toString(), self::ROUND, self::OLIVIA));
        $this->handle(new AutoConfirmOnlineRound(Uuid::uuid7()->toString(), self::ROUND));

        self::assertNull($this->officialRow()['result_seconds']);
    }

    public function testTheRoundsSafetyNetConfirmsTapsAndTimeUpPieces(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 700_000);
        // Another participant did not finish: 40 pieces left at time-up
        $other = $this->enterParticipant('Tina Timer');
        $otherOnline = $this->onlineEntryOf($other->id->toString());
        $this->phoneEvent($otherOnline, OnlineEventType::TimeUpPieces, $startMs + 1_700_000, ['pieces' => 40, 'measure' => 'left']);
        $otherOnline->reportedPieces = 40;
        $otherOnline->reportedMeasure = OnlineUnfinishedMeasure::PiecesLeft;
        $this->entityManager()->flush();

        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame(700, $this->officialRow()['result_seconds']);
        $otherOfficial = $this->officialRow($other->id->toString());
        self::assertNull($otherOfficial['result_seconds']);
        self::assertNotNull($otherOfficial['result_pieces_placed']);
        self::assertNotNull($this->reviewRow($other->id->toString())['auto_confirmed_at']);
    }

    public function testAReviewersLaterDecisionIsNoLongerAutomatic(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $tapMs = $startMs + 900_000;
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $tapMs);
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        // The organiser corrects it in the review: the puzzle was not complete after all
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ConfirmOnlineResult(
            self::COMPETITION,
            self::ROUND,
            self::OLIVIA,
            null,
            OnlineConfirmedSource::Reviewer,
            2000,
            PlayerFixture::PLAYER_ADMIN,
            RoundEntryResult::finished(900),
        ));

        self::assertNull($this->officialRow()['result_seconds']);
        self::assertSame(2000, $this->officialRow()['result_pieces_placed']);
        self::assertNull($this->reviewRow()['auto_confirmed_at']);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $this->reviewRow()['reviewed_by_id']);
    }

    public function testAfterKeepPuzzlingTheNextTapReplacesTheAutomaticResult(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $firstTapMs = $startMs + 900_000;
        $firstTap = $this->finishTap($onlineEntry, $firstTapMs);
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        self::assertSame(900, $this->officialRow()['result_seconds']);

        // "Not complete? Keep puzzling" - and Finished again two minutes later
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $this->phoneEvent($onlineEntry, OnlineEventType::FinishButtonContinued, $firstTapMs + 20_000, ['eventId' => $firstTap]);
        $secondTapMs = $startMs + 1_020_500;
        $this->finishTap($onlineEntry, $secondTapMs);

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        self::assertSame(1020, $this->officialRow()['result_seconds']);
        self::assertSame($secondTapMs, $this->reviewRow()['confirmed_moment_ms']);
        self::assertNotNull($this->reviewRow()['auto_confirmed_at']);
        self::assertNull($this->reviewRow()['reviewed_by_id']);

        // A second delivery and the round's safety net change nothing more
        $receipts = $this->receipts();
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));
        self::assertSame(1020, $this->officialRow()['result_seconds']);
        self::assertSame($receipts, $this->receipts());
    }

    public function testWithoutKeepPuzzlingASecondTapNeverReplacesTheResult(): void
    {
        // An older page that sends no "Keep puzzling", or a tap from a second device: the first settled tap stays
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 900_000);
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 1_020_000);
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        self::assertSame(900, $this->officialRow()['result_seconds']);
    }

    public function testKeepPuzzlingThenTimeUpMakesTheReportedPiecesTheResult(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $tapMs = $startMs + 900_000;
        $tap = $this->finishTap($onlineEntry, $tapMs);
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        self::assertSame(900, $this->officialRow()['result_seconds']);

        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $this->phoneEvent($onlineEntry, OnlineEventType::FinishButtonContinued, $tapMs + 15_000, ['eventId' => $tap]);
        $this->endOnlineRound();
        // Time is up: 997 pieces placed is what they report (the measure "placed" needs no piece count)
        $this->phoneEvent($onlineEntry, OnlineEventType::TimeUpPieces, TestClock::timestamp() * 1000, ['pieces' => 997, 'measure' => 'placed']);
        $onlineEntry->reportedPieces = 997;
        $onlineEntry->reportedMeasure = OnlineUnfinishedMeasure::PiecesPlaced;
        $this->entityManager()->flush();

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        self::assertNull($this->officialRow()['result_seconds']);
        self::assertSame(997, $this->officialRow()['result_pieces_placed']);
        self::assertNotNull($this->reviewRow()['auto_confirmed_at']);
    }

    public function testATapFollowedByKeepPuzzlingBeforeItsConfirmationIsNeverConfirmed(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $tapMs = $startMs + 900_000;
        $tap = $this->finishTap($onlineEntry, $tapMs);
        $this->phoneEvent($onlineEntry, OnlineEventType::FinishButtonContinued, $tapMs + 12_000, ['eventId' => $tap]);

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        self::assertNull($this->officialRow()['result_seconds']);
        self::assertSame('pending', $this->reviewRow()['review_status']);
    }

    public function testAnOrganisersCorrectionIsNeverReplacedByTheNextTap(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $tapMs = $startMs + 900_000;
        $tap = $this->finishTap($onlineEntry, $tapMs);
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        // The organiser typed another time at the results desk - the online entry still says "recorded automatically"
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            changes: [RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: RoundEntryRef::participantRound(OnlineRoundsFixture::ENTRY_CONNECTED),
                field: RoundResultField::Result,
                from: RoundEntryResult::finished(900),
                to: RoundEntryResult::finished(1111),
            )],
        ));
        $this->entityManager()->clear();

        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $this->phoneEvent($onlineEntry, OnlineEventType::FinishButtonContinued, $tapMs + 20_000, ['eventId' => $tap]);
        $this->finishTap($onlineEntry, $startMs + 1_020_000);
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        self::assertSame(1111, $this->officialRow()['result_seconds']);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $this->officialRow()['result_entered_by_id']);
    }

    public function testATapOfAnAutomaticRoundQueuesItsConfirmationAfterTheUndoWindow(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $this->startOnlineRound();
        $this->transport()->reset();
        $nowMs = TestClock::timestamp() * 1000;

        $this->recordEvents([
            ['id' => Uuid::uuid7()->toString(), 'type' => 'finish.button', 'clientMs' => $nowMs, 'offsetMs' => -3.25, 'rttMs' => 22, 'data' => [], 'roundId' => self::ROUND],
        ]);

        $queued = array_values(array_filter(
            $this->transport()->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof AutoConfirmOnlineFinish,
        ));
        self::assertCount(1, $queued);
        $message = $queued[0]->getMessage();
        self::assertInstanceOf(AutoConfirmOnlineFinish::class, $message);
        self::assertSame(self::OLIVIA, $message->participantId);
        self::assertSame(self::ROUND, $message->roundId);
        self::assertSame(OnlineAutoConfirmTiming::DELAY_MS, $queued[0]->last(DelayStamp::class)?->getDelay());
    }

    public function testATapOfAReviewedRoundQueuesNothing(): void
    {
        $this->startOnlineRound();
        $this->transport()->reset();

        $this->recordEvents([
            ['id' => Uuid::uuid7()->toString(), 'type' => 'finish.button', 'clientMs' => TestClock::timestamp() * 1000, 'offsetMs' => -3.25, 'rttMs' => 22, 'data' => [], 'roundId' => self::ROUND],
        ]);

        foreach ($this->transport()->getSent() as $envelope) {
            self::assertNotInstanceOf(AutoConfirmOnlineFinish::class, $envelope->getMessage());
        }
    }

    public function testTheMessagesTakeTheEventsParticipantsLock(): void
    {
        self::assertSame(CompetitionParticipantsLock::key(self::COMPETITION), (new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA))->lockKey());
        self::assertSame(CompetitionParticipantsLock::key(self::COMPETITION), (new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND))->lockKey());
    }

    #[DataProvider('lateArrivals')]
    public function testADoneIsConfirmedByItselfOnlyWhenItCameInTime(int $lateMs, bool $confirmed, OnlineCameraMode $cameraMode): void
    {
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);
        $onlineRound->changeTimingMode($cameraMode, OnlineConfirmation::Automatic);
        $this->entityManager()->flush();
        $this->startOnlineRound();
        $tapMs = TestClock::milliseconds() - 120_000;
        $tap = $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $tapMs, $tapMs + $lateMs);

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame($confirmed ? 'confirmed' : 'pending', $this->reviewRow()['review_status']);
        self::assertSame($confirmed, $this->officialRow()['result_seconds'] !== null);
        $row = $this->assessedRow()->jsonSerialize();
        self::assertSame($confirmed, isset($row['late']) === false);

        if ($confirmed === false) {
            // What the host decides by - and the moment exactly as claimed
            self::assertSame(
                ['kind' => 'done', 'eventId' => $tap, 'momentMs' => $tapMs, 'receivedAtMs' => $tapMs + $lateMs, 'lateMs' => $lateMs, 'waiting' => true],
                $row['late'],
            );
            $this->confirmAsAReviewer($tapMs);
            self::assertSame('confirmed', $this->reviewRow()['review_status']);
            self::assertSame($tapMs, $this->reviewRow()['confirmed_moment_ms']);
            self::assertFalse($this->assessedRow()->waitsForHost, 'decided - the lateness stays readable');
            self::assertNotNull($this->assessedRow()->late);
        }
    }

    /**
     * @return iterable<string, array{int, bool, OnlineCameraMode}>
     */
    public static function lateArrivals(): iterable
    {
        yield '14 s late' => [14_000, true, OnlineCameraMode::Required];
        yield 'exactly 15 s late' => [15_000, true, OnlineCameraMode::Required];
        yield '16 s late' => [16_000, false, OnlineCameraMode::Required];
        yield 'simple timer, 14 s late' => [14_000, true, OnlineCameraMode::None];
        yield 'simple timer, 16 s late' => [16_000, false, OnlineCameraMode::None];
    }

    public function testADoneArrivingAfterTheConfirmationRanWaitsForAHost(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $this->startOnlineRound();
        $nowMs = TestClock::milliseconds();
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        self::assertSame('pending', $this->reviewRow()['review_status'], 'nothing was there yet');

        // The phone is back after 45 s - the event as the page sends it, stamped when it was tapped
        $this->recordEvents([self::phoneMessage('finish.button', $nowMs - 45_000)]);
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame('pending', $this->reviewRow()['review_status']);
        self::assertSame(45_000, $this->assessedRow()->late?->lateMs());

        // In the review the organiser's own round: nothing waits, they confirm everything there anyway
        $this->confirmation(OnlineConfirmation::Review);
        self::assertNull($this->assessedRow()->late);
    }

    public function testTheFirstArrivalOfAnEventCountsHoweverOftenItIsSentAgain(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $this->startOnlineRound();
        $tap = self::phoneMessage('finish.button', TestClock::milliseconds() - 12_000);
        $this->recordEvents([$tap]);
        self::assertIsString($tap['id']);
        $this->evidence($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), OnlineMediaKind::Button, TestClock::milliseconds() - 12_000, $tap['id'], verified: true);
        // The acknowledgement was lost: the phone sends the same event again, the stored arrival stays
        $this->connection->executeStatement('UPDATE online_entry_event SET client_ms = client_ms - 60000, received_at_ms = received_at_ms - 60000 WHERE id = :id', ['id' => $tap['id']]);
        $this->recordEvents([$tap]);

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        self::assertSame('confirmed', $this->reviewRow()['review_status']);
    }

    public function testPiecesReportedLateWaitForAHostToo(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $this->startOnlineRound();
        $this->endOnlineRound(60);
        $nowMs = TestClock::milliseconds();
        // In time first, then the phone went offline and reported better ones for a moment 16 s before they arrived
        $this->recordEvents([self::phoneMessage('timeup.pieces', $nowMs - 40_000, ['pieces' => 700, 'measure' => 'placed'])]);
        $this->recordEvents([self::phoneMessage('timeup.pieces', $nowMs - 16_000, ['pieces' => 990, 'measure' => 'placed'])]);

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        self::assertNull($this->officialRow()['result_pieces_placed']);
        self::assertSame('pieces', $this->assessedRow()->late?->kind);
        self::assertTrue($this->assessedRow()->waitsForHost);

        $this->connection->executeStatement('UPDATE online_entry_event SET received_at_ms = client_ms + 14000 WHERE type = :pieces', ['pieces' => 'timeup.pieces']);
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        self::assertSame(990, $this->officialRow()['result_pieces_placed']);
    }

    public function testAfterKeepPuzzlingALateNextTapWaitsForAHostWithNoResult(): void
    {
        $this->confirmation(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $tap = $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 900_000);
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $this->phoneEvent($onlineEntry, OnlineEventType::FinishButtonContinued, $startMs + 915_000, ['eventId' => $tap]);
        $this->finishTap($onlineEntry, $startMs + 1_000_000, $startMs + 1_400_000);

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        self::assertNull($this->officialRow()['result_seconds'], 'never the time they took back');
        self::assertSame('pending', $this->reviewRow()['review_status']);
        self::assertTrue($this->assessedRow()->waitsForHost);
    }

    private function confirmAsAReviewer(int $momentMs): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ConfirmOnlineResult(
            self::COMPETITION,
            self::ROUND,
            self::OLIVIA,
            $momentMs,
            OnlineConfirmedSource::Button,
            null,
            PlayerFixture::PLAYER_ADMIN,
            RoundEntryResult::none(),
        ));
        $this->entityManager()->clear();
    }

    private function assessedRow(): OnlineReviewEntry
    {
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);
        $row = self::getContainer()->get(OnlineReview::class)->row($onlineRound->round, self::OLIVIA, $onlineRound->detectionMode);
        self::assertNotNull($row);

        return $row;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function phoneMessage(string $type, int $clientMs, array $data = []): array
    {
        return ['id' => Uuid::uuid7()->toString(), 'type' => $type, 'clientMs' => $clientMs, 'offsetMs' => -3.25, 'rttMs' => 22, 'data' => $data, 'roundId' => self::ROUND];
    }

    private function confirmation(OnlineConfirmation $confirmation): void
    {
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);
        $onlineRound->changeTimingMode($onlineRound->cameraMode === OnlineCameraMode::None ? OnlineCameraMode::None : OnlineCameraMode::Required, $confirmation);
        $this->entityManager()->flush();
    }

    /**
     * A Finished tap with its full photo in the store - without pictures around it a camera round never confirms by itself
     * (tests/OnlineCompetitions/FinishPicturesTest.php)
     */
    private function finishTap(OnlineEntry $onlineEntry, int $momentMs, null|int $receivedAtMs = null): string
    {
        $tapId = $this->finishTapWithoutPictures($onlineEntry, $momentMs, $receivedAtMs);
        $this->evidence($onlineEntry, OnlineMediaKind::Button, $momentMs, $tapId, verified: true);

        return $tapId;
    }

    private function handle(AutoConfirmOnlineFinish|AutoConfirmOnlineRound $message): void
    {
        // As the worker gets it from the async transport
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message, [new ReceivedStamp('async')]);
        $this->entityManager()->clear();
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function recordEvents(array $events): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordOnlineEntryEvents(
            participantId: self::OLIVIA,
            roundId: self::ROUND,
            deviceId: OnlineRoundsFixture::DEVICE_CONNECTED,
            events: $events,
        ));
    }

    private function enterAtTheResultsDesk(RoundEntryResult $result): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            changes: [RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: RoundEntryRef::participantRound(OnlineRoundsFixture::ENTRY_CONNECTED),
                field: RoundResultField::Result,
                from: RoundEntryResult::none(),
                to: $result,
            )],
        ));
    }

    /**
     * Olivia's entry as the results desk gets it (RoundResultEntry JSON)
     *
     * @return array<mixed>
     */
    private function deskEntry(): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $entries = self::getContainer()->get(GetRoundResultEntries::class)->byRefs(self::ROUND, [RoundEntryRef::participantRound(OnlineRoundsFixture::ENTRY_CONNECTED)->toString()]);
        self::assertCount(1, $entries);
        $json = json_decode((string) json_encode($entries[0]), true);
        self::assertIsArray($json);

        return $json;
    }

    private function recordAtTheDesk(RoundEntryResult $from, RoundEntryResult $to): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            changes: [RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: RoundEntryRef::participantRound(OnlineRoundsFixture::ENTRY_CONNECTED),
                field: RoundResultField::Result,
                from: $from,
                to: $to,
            )],
        ));
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /**
     * @return array{result_seconds: null|int, result_pieces_placed: null|int, result_entered_by_id: null|string}
     */
    private function officialRow(string $entryId = OnlineRoundsFixture::ENTRY_CONNECTED): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT result_seconds, result_pieces_placed, result_entered_by_id FROM competition_participant_round WHERE id = :id',
            ['id' => $entryId],
        );
        assert(is_array($row));

        /** @var array{result_seconds: null|int, result_pieces_placed: null|int, result_entered_by_id: null|string} $row */
        return $row;
    }

    /**
     * @return array{review_status: string, confirmed_source: null|string, confirmed_moment_ms: null|int, reviewed_by_id: null|string, auto_confirmed_at: null|string}
     */
    private function reviewRow(string $entryId = OnlineRoundsFixture::ENTRY_CONNECTED): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT review_status, confirmed_source, confirmed_moment_ms, reviewed_by_id, auto_confirmed_at FROM online_entry WHERE entry_id = :id',
            ['id' => $entryId],
        );
        assert(is_array($row));

        /** @var array{review_status: string, confirmed_source: null|string, confirmed_moment_ms: null|int, reviewed_by_id: null|string, auto_confirmed_at: null|string} $row */
        return $row;
    }

    private function receipts(): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM round_result_change_receipt WHERE round_id = :round', ['round' => self::ROUND]);

        return is_numeric($count) ? (int) $count : -1;
    }
}
