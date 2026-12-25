<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineRound;
use SpeedPuzzling\Web\Message\PublishOnlineRoundWhenDone;
use SpeedPuzzling\Web\Message\RecordOnlineEntryEvents;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Query\GetEditionRounds;
use SpeedPuzzling\Web\Query\GetKeptGoingSolvedSeconds;
use SpeedPuzzling\Web\Query\GetPublishedRoundResults;
use SpeedPuzzling\Web\Query\GetRoundResultEntries;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\PublishedRoundResults;
use SpeedPuzzling\Web\Results\RecordedOnlineEntryEvents;
use SpeedPuzzling\Web\Results\RecordedRoundResults;
use SpeedPuzzling\Web\Results\RoundResultEntry;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundEndSafetyNet;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundState;
use SpeedPuzzling\Web\Services\RoundResults\OfficialEntryTimePrefill;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineCompetitions\PairsAndTeams\OnlineTeamSeeding;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultChangeStatus;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Twig\Environment;

/**
 * Extra time on the server (docs/features/online-competitions/extra-time.md, Jan 2026-12-23): a finish in it counts with
 * its full time and the mark; who kept going and did not finish ranks after everybody who stopped at the limit (a stop
 * within 2 minutes after it counts as at it); the confirmation and publishing wait for its end, with no host page open.
 * With the setting off nothing changes.
 *
 * The fixture's round has a 60-minute limit; the test clock stands still, so a round "started 65 minutes ago" is 5
 * minutes into its extra time.
 *
 * @phpstan-import-type OnlineState from OnlineRoundState
 */
final class ExtraTimeTest extends KernelTestCase
{
    use OnlineReviewSeeding;
    use OnlineTeamSeeding {
        OnlineReviewSeeding::phoneEvent insteadof OnlineTeamSeeding;
    }

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::ENTRY_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::ENTRY_ANONYMOUS;
    private const int LIMIT_MS = 3_600_000;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->transport()->reset();
    }

    public function testAFinishInTheExtraTimeCountsMarkedAndRanksAfterTheFinishesInTime(): void
    {
        $this->setUpRound(extraMinutes: 10);
        $startMs = $this->startOnlineRound(65 * 60);
        $this->finishTap($this->onlineEntryOf(self::OLIVIA), $startMs + self::LIMIT_MS + 120_000);
        $this->finishTap($this->onlineEntryOf(self::ARTHUR), $startMs + self::LIMIT_MS - 60_000);

        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame([3720, true], $this->official(self::OLIVIA));
        self::assertSame([3540, false], $this->official(self::ARTHUR));

        $entries = $this->deskEntries();
        self::assertSame(2, $entries[self::OLIVIA]->rank);
        self::assertSame(1, $entries[self::ARTHUR]->rank);
        $json = $this->json($entries[self::OLIVIA]);
        self::assertTrue($json['inExtraTime'] ?? null);
        self::assertSame(['seconds' => 3720], $json['result'], 'The result keeps its one-key wire format');
        self::assertArrayNotHasKey('inExtraTime', $this->json($entries[self::ARTHUR]));
    }

    public function testAStopWithinTwoMinutesAfterTheLimitRanksBeforeKeepingGoing(): void
    {
        $this->setUpRound(extraMinutes: 10);
        $startMs = $this->startOnlineRound(75 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        // Olivia stopped 1:59 after the limit, Arthur 2:01 after it - and placed more pieces
        $this->stopped($this->onlineEntryOf(self::OLIVIA), $limitMs + 119_000, 300);
        $this->stopped($this->onlineEntryOf(self::ARTHUR), $limitMs + 121_000, 400);

        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame([300, false], $this->officialPieces(self::OLIVIA));
        self::assertSame([400, true], $this->officialPieces(self::ARTHUR));

        $entries = $this->deskEntries();
        self::assertSame(1, $entries[self::OLIVIA]->rank);
        self::assertSame(2, $entries[self::ARTHUR]->rank, 'Keeping going never passes somebody who stopped');
    }

    public function testATakenBackStopAndNoStopAtAllMeanKeepingGoing(): void
    {
        $this->setUpRound(extraMinutes: 10);
        $startMs = $this->startOnlineRound(75 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        $olivia = $this->onlineEntryOf(self::OLIVIA);
        $stopId = $this->phoneEvent($olivia, OnlineEventType::TimeUpStopped, $limitMs + 10_000);
        $this->phoneEvent($olivia, OnlineEventType::TimeUpStoppedUndone, $limitMs + 20_000, ['eventId' => $stopId]);
        $this->reportPieces($olivia, $limitMs + 600_000, 300);

        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame([300, true], $this->officialPieces(self::OLIVIA));
    }

    /**
     * The pieces sent with a stop go with its undo - also when they reached the server before it: neither the automatic
     * confirmation (queued 30 s after them) nor the ranking counts them, and a later Finished is the result. Separate
     * batches (Olivia) and one batch from a phone that was offline (Arthur).
     */
    public function testATakenBackStopTakesItsPiecesAlong(): void
    {
        $this->setUpRound(extraMinutes: 10);
        $startMs = $this->startOnlineRound(75 * 60);
        $limitMs = $startMs + self::LIMIT_MS;

        $stop = self::input('timeup.stopped', $limitMs + 10_000);
        $this->send(OnlineRoundsFixture::PARTICIPANT_CONNECTED, OnlineRoundsFixture::DEVICE_CONNECTED, [$stop]);
        $this->send(OnlineRoundsFixture::PARTICIPANT_CONNECTED, OnlineRoundsFixture::DEVICE_CONNECTED, [self::input('timeup.pieces', $limitMs + 15_000, ['pieces' => 300])]);
        self::assertSame(300, $this->reportedPieces(self::OLIVIA));
        $this->send(OnlineRoundsFixture::PARTICIPANT_CONNECTED, OnlineRoundsFixture::DEVICE_CONNECTED, [self::input('timeup.stopped.undone', $limitMs + 20_000, ['eventId' => $stop['id']])]);
        self::assertNull($this->reportedPieces(self::OLIVIA), 'The undo takes the pieces back');

        $arthurStop = self::input('timeup.stopped', $limitMs + 10_000);
        $this->send(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'phone-a', [
            $arthurStop,
            self::input('timeup.pieces', $limitMs + 15_000, ['pieces' => 400]),
            self::input('timeup.stopped.undone', $limitMs + 20_000, ['eventId' => $arthurStop['id']]),
        ]);
        self::assertNull($this->reportedPieces(self::ARTHUR));

        // The automatic confirmation the pieces queued finds nothing to record ...
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));
        self::assertSame([null, false], $this->officialPieces(self::OLIVIA));

        // ... and the Finished after it counts, in the extra time
        $this->finishTap($this->onlineEntryOf(self::OLIVIA), $limitMs + 300_000);
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));
        self::assertSame([3900, true], $this->official(self::OLIVIA));
    }

    /**
     * Extra time of 2 minutes or less: who kept going reports the pieces when it runs out - inside the grace. Only an
     * explicit "I have not finished" is a stop, so those pieces are group 4 whatever the length.
     */
    public function testPiecesWhenAShortExtraTimeRunsOutMeanKeepingGoing(): void
    {
        $this->setUpRound(extraMinutes: 2);
        $startMs = $this->startOnlineRound(63 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        $this->reportPieces($this->onlineEntryOf(self::OLIVIA), $limitMs + 120_000, 400);
        $this->stopped($this->onlineEntryOf(self::ARTHUR), $limitMs + 30_000, 300);

        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame([400, true], $this->officialPieces(self::OLIVIA));
        self::assertSame([300, false], $this->officialPieces(self::ARTHUR));
        $entries = $this->deskEntries();
        self::assertSame(1, $entries[self::ARTHUR]->rank);
        self::assertSame(2, $entries[self::OLIVIA]->rank);
    }

    /**
     * A stop that claims a moment inside the grace but reached the server 10 minutes later, with pieces told on time:
     * more than 15 s late, so a host decides - never group 3 by itself, and the round does not publish without them
     */
    public function testABackdatedStopWaitsForAHost(): void
    {
        $this->setUpRound(extraMinutes: 10, publishesItself: true);
        $startMs = $this->startOnlineRound(76 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        $olivia = $this->onlineEntryOf(self::OLIVIA);
        $this->phoneEvent($olivia, OnlineEventType::TimeUpStopped, $limitMs + 10_000, receivedAtMs: $limitMs + 600_000);
        $this->reportPieces($olivia, $limitMs + 600_000, 300);
        $this->finishTap($this->onlineEntryOf(self::ARTHUR), $limitMs - 300_000);

        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame([null, false], $this->officialPieces(self::OLIVIA), 'Not recorded by itself');
        self::assertNull($this->publish($limitMs + 600_000));
        self::assertNull($this->publishedAt());
    }

    /**
     * A finish in the extra time that waits for a host (it arrived late) is a row of the board: the round does not
     * publish itself without it
     */
    public function testAnExtraTimeFinishWaitingForAHostHoldsThePublishing(): void
    {
        $this->setUpRound(extraMinutes: 10, publishesItself: true);
        $startMs = $this->startOnlineRound(76 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        $this->finishTap($this->onlineEntryOf(self::OLIVIA), $limitMs + 150_000, receivedAtMs: $limitMs + 210_000);
        $this->finishTap($this->onlineEntryOf(self::ARTHUR), $limitMs - 300_000);

        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));
        self::assertSame([null, false], $this->official(self::OLIVIA));

        self::assertNull($this->publish($limitMs + 600_000));
        self::assertNull($this->publishedAt());
    }

    public function testTheEndOfTheExtraTimeIsPlannedOnTheServer(): void
    {
        $onlineRound = $this->setUpRound(extraMinutes: 10, publishesItself: true);
        $startMs = $this->startOnlineRound(30 * 60);
        $nowMs = TestClock::timestamp() * 1000;

        self::getContainer()->get(OnlineRoundEndSafetyNet::class)->plan($onlineRound, TestClock::now());

        // The safety net at the limit as ever, and once more at the end of the extra time
        self::assertSame(
            [$startMs + self::LIMIT_MS - $nowMs + OnlineAutoConfirmTiming::DELAY_MS, $startMs + self::LIMIT_MS + 600_000 - $nowMs + OnlineAutoConfirmTiming::DELAY_MS],
            array_map(static fn (Envelope $envelope): null|int => $envelope->last(DelayStamp::class)?->getDelay(), $this->queued(AutoConfirmOnlineRound::class)),
        );

        // Publishing by itself counts from the end of the extra time
        $publishing = $this->queued(PublishOnlineRoundWhenDone::class);
        self::assertCount(1, $publishing);
        $message = $publishing[0]->getMessage();
        self::assertInstanceOf(PublishOnlineRoundWhenDone::class, $message);
        self::assertSame($startMs + self::LIMIT_MS + 600_000, $message->endsAtMs);
    }

    public function testTheRoundPublishesItselfAfterTheExtraTimeWithNoHost(): void
    {
        $this->setUpRound(extraMinutes: 10, publishesItself: true);
        $startMs = $this->startOnlineRound(76 * 60);
        $extraEndMs = $startMs + self::LIMIT_MS + 600_000;
        $this->finishTap($this->onlineEntryOf(self::OLIVIA), $startMs + self::LIMIT_MS + 300_000);
        $this->finishTap($this->onlineEntryOf(self::ARTHUR), $startMs + self::LIMIT_MS - 300_000);
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        // An ask for the limit is not the round's end any more
        self::assertNull($this->publish($startMs + self::LIMIT_MS));
        self::assertNull($this->publishedAt());

        self::assertNotNull($this->publish($extraEndMs));
        self::assertNotNull($this->publishedAt());
    }

    public function testNothingIsPublishedDuringTheExtraTime(): void
    {
        $this->setUpRound(extraMinutes: 30, publishesItself: true);
        $startMs = $this->startOnlineRound(80 * 60);
        $this->finishTap($this->onlineEntryOf(self::OLIVIA), $startMs + self::LIMIT_MS - 300_000);
        $this->finishTap($this->onlineEntryOf(self::ARTHUR), $startMs + self::LIMIT_MS - 200_000);
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertNull($this->publish($startMs + self::LIMIT_MS + 1_800_000));
        self::assertNull($this->publish($startMs + self::LIMIT_MS));
        self::assertNull($this->publishedAt());
    }

    public function testWithTheSettingOffNothingChanges(): void
    {
        $onlineRound = $this->setUpRound(extraMinutes: null, publishesItself: true);
        $startMs = $this->startOnlineRound(75 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        // A tap after the limit does not count, the pieces are never marked
        $this->finishTap($this->onlineEntryOf(self::OLIVIA), $limitMs + 120_000);
        $this->stopped($this->onlineEntryOf(self::ARTHUR), $limitMs + 600_000, 400);

        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));

        self::assertSame([null, false], $this->official(self::OLIVIA));
        self::assertSame([400, false], $this->officialPieces(self::ARTHUR));
        self::assertArrayNotHasKey('inExtraTime', $this->json($this->deskEntries()[self::ARTHUR]));

        $this->transport()->reset();
        self::getContainer()->get(OnlineRoundEndSafetyNet::class)->plan($onlineRound, TestClock::now());
        self::assertCount(1, $this->queued(AutoConfirmOnlineRound::class));
        $publishing = $this->queued(PublishOnlineRoundWhenDone::class)[0]->getMessage();
        self::assertInstanceOf(PublishOnlineRoundWhenDone::class, $publishing);
        self::assertSame($limitMs, $publishing->endsAtMs);
    }

    /**
     * The phone's state (PR 3): the end of the extra time and every "I have not finished" of the run with its undo, of
     * every device - only in a round with extra time; every other round keeps its keys
     */
    public function testThePhonesStateCarriesTheExtraTimeEndAndTheStops(): void
    {
        $this->setUpRound(extraMinutes: 10);
        $startMs = $this->startOnlineRound(65 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        $olivia = $this->onlineEntryOf(self::OLIVIA);
        $first = $this->phoneEvent($olivia, OnlineEventType::TimeUpStopped, $limitMs + 10_000);
        $this->phoneEvent($olivia, OnlineEventType::TimeUpStoppedUndone, $limitMs + 20_000, ['eventId' => $first]);
        $second = $this->phoneEvent($olivia, OnlineEventType::TimeUpStopped, $limitMs + 30_000, deviceId: 'phone-b');

        $state = $this->phoneState();
        self::assertSame($limitMs, $state['round']['endsAtMs'] ?? null, 'ended = the limit, as for every reader');
        self::assertSame($limitMs + 600_000, $state['round']['extraEndsAtMs'] ?? null);
        self::assertSame([
            ['eventId' => strtolower($first), 'momentMs' => $limitMs + 10_000, 'deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'undone' => true],
            ['eventId' => strtolower($second), 'momentMs' => $limitMs + 30_000, 'deviceId' => 'phone-b', 'undone' => false],
        ], $state['entry']['runStops'] ?? null);

        $this->setUpRound(extraMinutes: null);
        $state = $this->phoneState();
        self::assertArrayNotHasKey('extraEndsAtMs', $state['round'] ?? []);
        self::assertArrayNotHasKey('runStops', $state['entry'] ?? []);
    }

    /**
     * The pace of whoever kept going and did not finish is over the time they solved, never over the limit: to their
     * "I have not finished" (Olivia, 5 minutes after the limit), else to the extra time's end (Arthur, 10 minutes)
     */
    public function testThePaceOfKeepingGoingIsOverTheTimeSolved(): void
    {
        $this->setUpRound(extraMinutes: 10, publishesItself: true);
        $startMs = $this->startOnlineRound(75 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        $this->stopped($this->onlineEntryOf(self::OLIVIA), $limitMs + 300_000, 400);
        $this->reportPieces($this->onlineEntryOf(self::ARTHUR), $limitMs + 610_000, 600);
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));
        self::assertNotNull($this->publish($limitMs + 600_000));

        $results = $this->publishedResults();
        self::assertSame(65 * 60, $results->unfinishedSeconds($results->entry('participant_round:' . self::OLIVIA) ?? self::fail(), 60));
        self::assertSame(70 * 60, $results->unfinishedSeconds($results->entry('participant_round:' . self::ARTHUR) ?? self::fail(), 60));
        // Their PPM and estimate say so in their tooltips, never "within the time limit"
        self::assertTrue($results->placedPastTheLimit($results->entry('participant_round:' . self::OLIVIA) ?? self::fail()));
    }

    public function testThePaceOfKeepingGoingSaysSoInItsTooltips(): void
    {
        $twig = self::getContainer()->get(Environment::class);
        $keptGoing = $twig->render('_unfinished_result_ppm.html.twig', ['placed' => 400, 'limit_seconds' => 65 * 60, 'kept_going' => true])
            . $twig->render('_unfinished_result_estimate.html.twig', ['placed' => 400, 'total' => 1000, 'limit_seconds' => 65 * 60, 'kept_going' => true]);
        $withinLimit = $twig->render('_unfinished_result_ppm.html.twig', ['placed' => 400, 'limit_seconds' => 60 * 60])
            . $twig->render('_unfinished_result_estimate.html.twig', ['placed' => 400, 'total' => 1000, 'limit_seconds' => 60 * 60]);

        self::assertStringContainsString('title="Pieces per minute over the time solved, into the extra time after the limit"', $keptGoing);
        self::assertStringContainsString('title="Estimated finish time at the pace over the time solved, into the extra time after the limit', $keptGoing);
        self::assertStringNotContainsString('within the time limit', $keptGoing);
        self::assertStringContainsString('title="Pieces per minute within the time limit"', $withinLimit);
        self::assertStringContainsString('title="Estimated finish time at the pace within the time limit', $withinLimit);
    }

    /**
     * "Add to my profile" takes the time she solved along (extra-time.md "As built: the profile keeps the time kept going"):
     * the profile's PPM stays over it whatever happens to the round's limit later; a stop at the limit takes nothing
     */
    public function testAddToMyProfileTakesTheTimeKeptGoingAlong(): void
    {
        $this->setUpRound(extraMinutes: 10, publishesItself: true);
        $startMs = $this->startOnlineRound(75 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        $this->stopped($this->onlineEntryOf(self::OLIVIA), $limitMs + 300_000, 400);
        $this->reportPieces($this->onlineEntryOf(self::ARTHUR), $limitMs + 610_000, 600);
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));
        self::assertNotNull($this->publish($limitMs + 600_000));

        $results = $this->publishedResults();
        self::assertSame(65 * 60, $results->keptGoingSecondsOf($results->entry('participant_round:' . self::OLIVIA) ?? self::fail()));
        self::assertSame(70 * 60, $results->keptGoingSecondsOf($results->entry('participant_round:' . self::ARTHUR) ?? self::fail()));

        // The fixture's event is a draft - "Add to my profile" is offered on a public one only
        $this->publishEvent();
        $prefill = self::getContainer()->get(OfficialEntryTimePrefill::class)->forViewer(self::COMPETITION, 'participant_round:' . self::OLIVIA, PlayerFixture::PLAYER_REGULAR, null);
        self::assertNotNull($prefill);
        self::assertSame(400, $prefill->piecesPlaced);
        self::assertSame(65 * 60, $prefill->keptGoingSeconds);
    }

    /**
     * The automatic result on the profile keeps it too - shown at once, or saved hidden while the puzzle is secret and
     * released with it at the reveal (the hidden result's payload carries it)
     */
    #[DataProvider('secretOrNot')]
    public function testTheAutomaticResultOnTheProfileKeepsTheTimeKeptGoing(bool $secret): void
    {
        $database = self::getContainer()->get(Connection::class);
        $this->publishEvent();
        $database->executeStatement('UPDATE competition_participant SET online_result_to_profile = true WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $this->setUpRound(extraMinutes: 10, publishesItself: true);
        $startMs = $this->startOnlineRound(75 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        $this->stopped($this->onlineEntryOf(self::OLIVIA), $limitMs + 300_000, 400);
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));
        self::assertNotNull($this->publish($limitMs + 600_000));

        if ($secret) {
            $database->executeStatement('UPDATE puzzle SET hide_until = :at WHERE id = :id', ['at' => TestClock::now()->modify('+3 days')->format('Y-m-d H:i:s'), 'id' => PuzzleFixture::PUZZLE_3000]);
            $database->executeStatement('UPDATE competition_round_puzzle SET hides_everywhere = true WHERE round_id = :round', ['round' => self::ROUND]);
        }

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddOnlineResultToProfile(self::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED), [new ReceivedStamp('async')]);
        $this->entityManager()->clear();

        /** @var list<array{id: string, payload: string}> $hidden */
        $hidden = $database->fetchAllAssociative('SELECT id, payload FROM hidden_result WHERE player_id = :player', ['player' => PlayerFixture::PLAYER_REGULAR]);
        self::assertCount($secret ? 1 : 0, $hidden);

        if ($secret) {
            $payload = json_decode($hidden[0]['payload'], true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertSame(3900, $payload['kept_going_seconds'] ?? null);
            $database->executeStatement('UPDATE puzzle SET hide_until = NULL WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_3000]);
            $database->executeStatement('UPDATE competition_round_puzzle SET hides_everywhere = false WHERE round_id = :round', ['round' => self::ROUND]);
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReleaseHiddenResult($hidden[0]['id'], evenIfNotDue: true));
        }

        $stored = $database->fetchAllAssociative(
            'SELECT pieces_placed, time_limit_seconds, kept_going_seconds, seconds_spent FROM puzzle_solving_time WHERE player_id = :player AND competition_round_id = :round',
            ['player' => PlayerFixture::PLAYER_REGULAR, 'round' => self::ROUND],
        );
        self::assertSame([['pieces_placed' => 400, 'time_limit_seconds' => 3600, 'kept_going_seconds' => 3900, 'seconds_spent' => 3900]], $stored);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function secretOrNot(): iterable
    {
        yield 'shown at once' => [false];
        yield 'secret puzzle, released at the reveal' => [true];
    }

    public function testAStopAtTheLimitTakesNoTimeKeptGoingToTheProfile(): void
    {
        $this->setUpRound(extraMinutes: 10, publishesItself: true);
        $startMs = $this->startOnlineRound(75 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        $this->stopped($this->onlineEntryOf(self::OLIVIA), $limitMs + 30_000, 400);
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));
        self::assertNotNull($this->publish($limitMs + 600_000));

        $results = $this->publishedResults();
        self::assertNull($results->keptGoingSecondsOf($results->entry('participant_round:' . self::OLIVIA) ?? self::fail()));
        $this->publishEvent();
        $prefill = self::getContainer()->get(OfficialEntryTimePrefill::class)->forViewer(self::COMPETITION, 'participant_round:' . self::OLIVIA, PlayerFixture::PLAYER_REGULAR, null);
        self::assertNotNull($prefill);
        self::assertNull($prefill->keptGoingSeconds);
    }

    /**
     * A stop within the grace keeps the limit (Olivia); a host's "End now" inside the extra time ends Arthur's time there
     */
    public function testAStopAtTheLimitKeepsItAndEndNowEndsTheTimeSolved(): void
    {
        $this->setUpRound(extraMinutes: 10, publishesItself: true);
        $startMs = $this->startOnlineRound(71 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        $this->endOnlineRound(7 * 60);
        $this->stopped($this->onlineEntryOf(self::OLIVIA), $limitMs + 30_000, 400);
        $this->reportPieces($this->onlineEntryOf(self::ARTHUR), $limitMs + 250_000, 600);
        $this->handle(new AutoConfirmOnlineRound(self::COMPETITION, self::ROUND));
        self::assertNotNull($this->publish($limitMs + 240_000));

        $results = $this->publishedResults();
        self::assertSame(60 * 60, $results->unfinishedSeconds($results->entry('participant_round:' . self::OLIVIA) ?? self::fail(), 60));
        self::assertFalse($results->placedPastTheLimit($results->entry('participant_round:' . self::OLIVIA) ?? self::fail()), 'stopped at the limit: the limit\'s words');
        self::assertSame(64 * 60, $results->unfinishedSeconds($results->entry('participant_round:' . self::ARTHUR) ?? self::fail(), 60));
    }

    /**
     * A pair's pace is over the time it solved too - its stop stands on the captain row's entry. A pair whose phone wrote
     * nothing in the run (a mark a host set) has no known time: it keeps its pace over the limit.
     */
    public function testAPairsPaceIsOverTheTimeSolvedAndAnUnknownRunKeepsTheLimit(): void
    {
        $seeded = $this->seedTeam(RoundCategory::Duo, ['Ann Pair', 'Ben Pair']);
        $other = $this->seedAnotherTeam($seeded['roundId'], ['Cid Pair', 'Dee Pair']);
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound($seeded['roundId']);
        assert($onlineRound !== null);
        $onlineRound->changeExtraTime(10);
        $this->em()->flush();
        $startMs = $this->startRound($seeded['roundId'], 75 * 60);

        foreach ([[$seeded['teamId'], $seeded['members'][1]['rowId']], [$other['teamId'], $other['members'][0]['rowId']]] as [$teamId, $rowId]) {
            $team = $this->em()->find(CompetitionTeam::class, $teamId);
            $row = $this->em()->find(CompetitionParticipantRound::class, $rowId);
            assert($team instanceof CompetitionTeam && $row instanceof CompetitionParticipantRound);
            $team->claimOnlineCaptain($row);
        }

        $this->em()->flush();
        // The first pair said "I have not finished" 5 minutes after the limit; the other's phone has an entry, no event
        $this->phoneEvent($this->onlineEntryOf($seeded['members'][1]['rowId']), OnlineEventType::TimeUpStopped, $startMs + self::LIMIT_MS + 300_000);
        $this->onlineEntryOf($other['members'][0]['rowId']);

        $seconds = self::getContainer()->get(GetKeptGoingSolvedSeconds::class)->forRound($seeded['roundId'], [
            RoundEntryRef::team($seeded['teamId']),
            RoundEntryRef::team($other['teamId']),
        ]);

        self::assertSame([RoundEntryRef::team($seeded['teamId'])->toString() => 65 * 60], $seconds);
    }

    public function testTheMarkGoesWithARankedResultOnly(): void
    {
        $this->setUpRound(extraMinutes: 10);
        $olivia = RoundEntryRef::participantRound(self::OLIVIA);

        // Nothing to mark yet
        $refused = $this->record([$this->change($olivia, RoundResultField::ExtraTime, false, true)]);
        self::assertSame(RoundResultChangeStatus::Rejected, $refused->outcomes[0]->status);
        self::assertSame('extra_time_no_result', $refused->outcomes[0]->reason);

        // A result and its mark in one group, kept on a correction of the time
        $this->record([
            $this->change($olivia, RoundResultField::Result, RoundEntryResult::none(), RoundEntryResult::finished(3700)),
            $this->change($olivia, RoundResultField::ExtraTime, false, true),
        ]);
        self::assertSame([3700, true], $this->official(self::OLIVIA));
        $this->record([$this->change($olivia, RoundResultField::Result, RoundEntryResult::finished(3700), RoundEntryResult::finished(3710))]);
        self::assertSame([3710, true], $this->official(self::OLIVIA));

        // Did not start drops it
        $this->record([$this->change($olivia, RoundResultField::Result, RoundEntryResult::finished(3710), RoundEntryResult::didNotStart())]);
        self::assertFalse($this->mark(self::OLIVIA));

        // A desk switch off and on
        $this->record([$this->change($olivia, RoundResultField::Result, RoundEntryResult::didNotStart(), RoundEntryResult::unfinished(200))]);
        self::assertFalse($this->mark(self::OLIVIA));
        $this->record([$this->change($olivia, RoundResultField::ExtraTime, false, true)]);
        self::assertSame([200, true], $this->officialPieces(self::OLIVIA));
        $this->record([$this->change($olivia, RoundResultField::ExtraTime, true, false)]);
        self::assertSame([200, false], $this->officialPieces(self::OLIVIA));
    }

    /**
     * @return OnlineState
     */
    private function phoneState(): array
    {
        $this->entityManager()->clear();
        $access = self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);

        return self::getContainer()->get(OnlineRoundState::class)->forParticipant($access);
    }

    private function publishEvent(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::COMPETITION]);
    }

    private function publishedResults(): PublishedRoundResults
    {
        $this->entityManager()->clear();

        foreach (self::getContainer()->get(GetEditionRounds::class)->forCompetition(self::COMPETITION) as $round) {
            if ($round->id === self::ROUND) {
                $results = self::getContainer()->get(GetPublishedRoundResults::class)->forRound($round, null);
                self::assertNotNull($results);

                return $results;
            }
        }

        self::fail('No such round');
    }

    private function setUpRound(null|int $extraMinutes, bool $publishesItself = false): OnlineRound
    {
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);
        // The simple timer: no pictures needed for the automatic confirmation
        $onlineRound->changeTimingMode(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $onlineRound->changeExtraTime($extraMinutes);
        $onlineRound->changePublishing($publishesItself);
        $this->entityManager()->flush();

        return $onlineRound;
    }

    /**
     * "I have not finished" at $atMs, the pieces right after
     */
    private function stopped(OnlineEntry $onlineEntry, int $atMs, int $placed): void
    {
        $this->phoneEvent($onlineEntry, OnlineEventType::TimeUpStopped, $atMs);
        $this->reportPieces($onlineEntry, $atMs + 15_000, $placed);
    }

    private function reportPieces(OnlineEntry $onlineEntry, int $atMs, int $placed): void
    {
        $this->phoneEvent($onlineEntry, OnlineEventType::TimeUpPieces, $atMs, ['pieces' => $placed, 'measure' => 'placed']);
        $onlineEntry->reportedPieces = $placed;
        $onlineEntry->reportedMeasure = OnlineUnfinishedMeasure::PiecesPlaced;
        $this->entityManager()->flush();
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function send(string $participantId, string $deviceId, array $events): void
    {
        $recorded = self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordOnlineEntryEvents(
            participantId: $participantId,
            roundId: self::ROUND,
            deviceId: $deviceId,
            events: $events,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(RecordedOnlineEntryEvents::class, $recorded);
        self::assertSame([], $recorded->refused);
        $this->entityManager()->clear();
    }

    /**
     * @param array<string, mixed> $data
     * @return array{id: string, type: string, clientMs: int, offsetMs: float, rttMs: int, data: array<string, mixed>}
     */
    private static function input(string $type, int $clientMs, array $data = []): array
    {
        return ['id' => Uuid::uuid7()->toString(), 'type' => $type, 'clientMs' => $clientMs, 'offsetMs' => -3.25, 'rttMs' => 22, 'data' => $data];
    }

    private function reportedPieces(string $entryId): mixed
    {
        $pieces = self::getContainer()->get(Connection::class)->fetchOne('SELECT reported_pieces FROM online_entry WHERE entry_id = :entry', ['entry' => $entryId]);

        return $pieces === false ? null : $pieces;
    }

    private function handle(AutoConfirmOnlineRound $message): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message, [new ReceivedStamp('async')]);
        $this->entityManager()->clear();
    }

    private function publish(int $endsAtMs): mixed
    {
        $envelope = self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new PublishOnlineRoundWhenDone(self::COMPETITION, self::ROUND, $endsAtMs),
            [new ReceivedStamp('async')],
        );
        $this->entityManager()->clear();

        return $envelope->last(HandledStamp::class)?->getResult();
    }

    private function publishedAt(): mixed
    {
        $publishedAt = self::getContainer()->get(Connection::class)->fetchOne('SELECT results_published_at FROM competition_round WHERE id = :id', ['id' => self::ROUND]);

        return $publishedAt === false ? null : $publishedAt;
    }

    /**
     * @param list<RoundResultChange> $changes
     */
    private function record(array $changes): RecordedRoundResults
    {
        $recorded = self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            changes: $changes,
        ))->last(HandledStamp::class)?->getResult();
        $this->entityManager()->clear();
        self::assertInstanceOf(RecordedRoundResults::class, $recorded);

        return $recorded;
    }

    private function change(RoundEntryRef $ref, RoundResultField $field, RoundEntryResult|bool $from, RoundEntryResult|bool $to): RoundResultChange
    {
        return RoundResultChange::forEntry(clientChangeId: Uuid::uuid7()->toString(), entry: $ref, field: $field, from: $from, to: $to);
    }

    /**
     * @return array{null|int, bool} seconds, the mark
     */
    private function official(string $entryId): array
    {
        $row = $this->row($entryId);

        return [$row['result_seconds'], $row['result_in_extra_time']];
    }

    /**
     * @return array{null|int, bool} pieces placed, the mark
     */
    private function officialPieces(string $entryId): array
    {
        $row = $this->row($entryId);

        return [$row['result_pieces_placed'], $row['result_in_extra_time']];
    }

    private function mark(string $entryId): bool
    {
        return $this->row($entryId)['result_in_extra_time'];
    }

    /**
     * @return array{result_seconds: null|int, result_pieces_placed: null|int, result_in_extra_time: bool}
     */
    private function row(string $entryId): array
    {
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT result_seconds, result_pieces_placed, result_in_extra_time FROM competition_participant_round WHERE id = :id',
            ['id' => $entryId],
        );
        assert(is_array($row));

        /** @var array{result_seconds: null|int, result_pieces_placed: null|int, result_in_extra_time: bool} $row */
        return $row;
    }

    /**
     * @return array<string, RoundResultEntry> by entry id
     */
    private function deskEntries(): array
    {
        $this->entityManager()->clear();
        $entries = [];

        foreach (self::getContainer()->get(GetRoundResultEntries::class)->byRefs(self::ROUND, [RoundEntryRef::participantRound(self::OLIVIA)->toString(), RoundEntryRef::participantRound(self::ARTHUR)->toString()]) as $entry) {
            $entries[$entry->ref->id] = $entry;
        }

        return $entries;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(RoundResultEntry $entry): array
    {
        $json = json_decode((string) json_encode($entry), true);
        self::assertIsArray($json);

        /** @var array<string, mixed> $json */
        return $json;
    }

    /**
     * @param class-string $class
     *
     * @return list<Envelope>
     */
    private function queued(string $class): array
    {
        return array_values(array_filter(
            [...$this->transport()->getSent()],
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof $class,
        ));
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
