<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoardSignal;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The live board's answer (docs/features/online-competitions/venue-parts.md §2 "Live results: what counts",
 * OnlineBoard): official, just now, waiting for the host (review mode, a late Done), the pieces reported at time-up
 * after every time, nothing for an undone tap; the places of the official ranking; participant ids only, no name; the
 * same answer for everybody, 2 statements cold and none warm, forgotten by the signal.
 */
final class OnlineBoardTest extends KernelTestCase
{
    use OnlineReviewSeeding;

    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->board()->forget(self::ROUND);
    }

    protected function tearDown(): void
    {
        // Cached for 2 s in files, outside the rolled-back database - the next test would read it
        $this->board()->forget(self::ROUND);
        parent::tearDown();
    }

    public function testBeforeTheStartNobodyHasARowAndTheCountsSayWhoIsEntered(): void
    {
        $board = $this->fresh();

        self::assertSame(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $board['roundId']);
        self::assertSame('waiting', $board['status']);
        self::assertSame([], $board['rows']);
        self::assertSame(2, $board['counts']['total']);
        self::assertSame(0, $board['counts']['finished']);
    }

    public function testAFinishNotOfficialYetIsJustNowAndTakesItsPlaceAmongTheOfficialOnes(): void
    {
        $this->mode(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 1_000_345);
        $this->official(OnlineRoundsFixture::ENTRY_ANONYMOUS, RoundEntryResult::finished(900));

        $board = $this->fresh();

        self::assertSame('running', $board['status']);
        // Olivia's phone said ready (the fixture's device.ready), Arthur's never
        self::assertSame(['total' => 2, 'ready' => 1, 'joined' => 1, 'finished' => 2, 'unfinished' => 0, 'puzzling' => 0], $board['counts']);
        self::assertSame([
            ['ids' => [OnlineRoundsFixture::PARTICIPANT_ANONYMOUS], 'state' => 'official', 'place' => 1, 'seconds' => 900, 'pieces' => null],
            ['ids' => [OnlineRoundsFixture::PARTICIPANT_CONNECTED], 'state' => 'just_now', 'place' => 2, 'seconds' => 1000, 'pieces' => null],
        ], $board['rows']);
    }

    public function testInReviewModeAFinishWaitsForTheHostWithoutAPlace(): void
    {
        $this->mode(OnlineConfirmation::Review);
        $startMs = $this->startOnlineRound();
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 700_000);

        $board = $this->fresh();

        self::assertTrue($board['review']);
        self::assertSame([['ids' => [OnlineRoundsFixture::PARTICIPANT_CONNECTED], 'state' => 'waiting', 'place' => null, 'seconds' => 700, 'pieces' => null]], $board['rows']);
        self::assertSame(1, $board['counts']['finished']);
        self::assertSame(1, $board['counts']['puzzling']);
    }

    public function testALateDoneWaitsForTheHost(): void
    {
        $this->mode(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        // The server heard of it 20 s after the moment it claims - a host decides (OnlineLateReport)
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 700_000, $startMs + 720_000);

        self::assertSame('waiting', $this->fresh()['rows'][0]['state'] ?? null);
    }

    /**
     * A tap that says it happened after it reached the server (a wrong phone clock, the review's `clock_ahead`) is never
     * recorded by itself: the board shows its time waiting for the host, without a place - one rule with the automatic
     * confirmation (OnlineReviewAssessment::isClockAhead(), OnlineWaitsForHost::CLOCK); the puzzler's page keeps its words
     */
    public function testATapAheadOfItsArrivalWaitsForTheHost(): void
    {
        $this->mode(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 700_000, $startMs + 695_000);

        self::assertSame([['ids' => [OnlineRoundsFixture::PARTICIPANT_CONNECTED], 'state' => 'waiting', 'place' => null, 'seconds' => 700, 'pieces' => null]], $this->fresh()['rows']);

        // Less than a second ahead is a clock that is right enough
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM online_entry_event WHERE type = :type', ['type' => 'finish.button']);
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 700_000, $startMs + 699_500);
        self::assertSame('just_now', $this->fresh()['rows'][0]['state'] ?? null);
    }

    public function testAnUndoneTapHasNoRow(): void
    {
        $this->mode(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $tapId = $this->finishTap($onlineEntry, $startMs + 700_000);
        $this->undoTap($onlineEntry, $tapId, $startMs + 703_000);

        $board = $this->fresh();

        self::assertSame([], $board['rows']);
        self::assertSame(2, $board['counts']['puzzling']);
    }

    public function testThePiecesReportedAtTimeUpComeAfterEveryTimeOnceTheRoundEnded(): void
    {
        $this->mode(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound(3700);
        $other = $this->enterParticipant('Tina Timer');
        $otherOnline = $this->onlineEntryOf($other->id->toString());
        $this->phoneEvent($otherOnline, OnlineEventType::TimeUpPieces, $startMs + 3_600_000, ['pieces' => 40, 'measure' => 'left']);
        $otherOnline->reportedPieces = 40;
        $otherOnline->reportedMeasure = OnlineUnfinishedMeasure::PiecesLeft;
        $this->entityManager()->flush();
        $this->official(OnlineRoundsFixture::ENTRY_ANONYMOUS, RoundEntryResult::finished(3000));

        $board = $this->fresh();

        self::assertSame('ended', $board['status']);
        self::assertCount(2, $board['rows']);
        self::assertSame('official', $board['rows'][0]['state']);
        self::assertSame(['ids' => [$other->participant->id->toString()], 'state' => 'unfinished', 'place' => 2], array_intersect_key($board['rows'][1], ['ids' => 0, 'state' => 0, 'place' => 0]));
        self::assertNull($board['rows'][1]['seconds']);
        self::assertIsInt($board['rows'][1]['pieces']);
        // Tina's phone reported the pieces: joined, never ready
        self::assertSame(['total' => 3, 'ready' => 1, 'joined' => 2, 'finished' => 1, 'unfinished' => 1, 'puzzling' => 1], $board['counts']);
    }

    /**
     * A pair / team round has an entry per pair / team: the answer says so, so the lobby never says "1 of 6 people" for
     * pairs (demo rehearsal 2026-12-21)
     */
    public function testAPairsRoundCountsItsPairsATeamsRoundItsTeams(): void
    {
        $connection = $this->entityManager()->getConnection();

        foreach (['duo' => 'pairs', 'team' => 'teams'] as $category => $unit) {
            $connection->executeStatement('UPDATE competition_round SET category = :category WHERE id = :id', ['category' => $category, 'id' => self::ROUND]);
            self::assertSame($unit, $this->fresh()['unit'], $category);
        }
    }

    public function testTheAnswerHoldsParticipantIdsOnlyNeverANameOrAPlayer(): void
    {
        $this->mode(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 1_000_345);
        $this->official(OnlineRoundsFixture::ENTRY_ANONYMOUS, RoundEntryResult::finished(900));

        $board = $this->fresh();
        $json = json_encode($board, JSON_THROW_ON_ERROR);

        foreach (['Olivia', 'Arthur', 'Online', 'Anonymous', PlayerFixture::PLAYER_REGULAR, '"cz"', '"gb"', 'name', 'country', 'avatar', 'puzzle'] as $never) {
            self::assertStringNotContainsStringIgnoringCase($never, $json);
        }

        self::assertSame(['roundId', 'asOfMs', 'status', 'review', 'counts', 'unit', 'rows', 'didNotStart'], array_keys($board));
        // A solo round counts people (a pairs round its pairs - testAPairsRoundCountsItsPairs())
        self::assertSame('people', $board['unit']);

        foreach ($board['rows'] as $row) {
            self::assertSame(['ids', 'state', 'place', 'seconds', 'pieces'], array_keys($row));
        }
    }

    public function testTheSameAnswerIsKeptForEverybodyTwoStatementsColdNoneWarmUntilTheSignalForgetsIt(): void
    {
        $this->mode(OnlineConfirmation::Automatic);
        $startMs = $this->startOnlineRound();
        /** @var DebugDataHolder $debugData */
        $debugData = self::getContainer()->get('doctrine.debug_data_holder');

        $debugData->reset();
        $first = $this->board()->of(self::ROUND);
        self::assertSame(2, self::statementCount($debugData), 'cold');

        $debugData->reset();
        self::assertSame($first, $this->board()->of(strtoupper(self::ROUND)), 'the next page gets the same answer');
        self::assertSame(0, self::statementCount($debugData), 'warm');

        // A tap is written: kept as it was until the signal (its write path sends it after the commit)
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 600_000);
        $before = $this->board()->of(self::ROUND);
        self::assertSame([], $before['rows'] ?? null);

        self::getContainer()->get(OnlineBoardSignal::class)->changed(self::ROUND);
        $after = $this->board()->of(self::ROUND);
        self::assertSame('just_now', $after['rows'][0]['state'] ?? null);

        self::assertNull($this->board()->of('not-a-round'));
        self::assertNull($this->board()->of(Uuid::uuid7()->toString()));
    }

    private function board(): OnlineBoard
    {
        return self::getContainer()->get(OnlineBoard::class);
    }

    /**
     * @phpstan-impure
     *
     * @return array{roundId: string, asOfMs: int, status: string, review: bool, counts: array{total: int, ready: int, joined: int, finished: int, unfinished: int, puzzling: int, stillGoing?: int}, unit: string, rows: list<array{ids: list<string>, state: string, place: null|int, seconds: null|int, pieces: null|int, inExtraTime?: true, solvedOffline?: true}>, didNotStart: list<string>}
     */
    private function fresh(): array
    {
        $this->entityManager()->clear();
        $board = $this->board()->fresh(self::ROUND);
        self::assertIsArray($board);

        return $board;
    }

    private function mode(OnlineConfirmation $confirmation): void
    {
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);
        $onlineRound->changeTimingMode(OnlineCameraMode::None, $confirmation);
        $this->entityManager()->flush();
    }

    private function official(string $entryId, RoundEntryResult $result): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
            competitionId: OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
            roundId: self::ROUND,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            changes: [RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: RoundEntryRef::participantRound($entryId),
                field: RoundResultField::Result,
                from: RoundEntryResult::none(),
                to: $result,
            )],
        ));
    }

    private static function statementCount(DebugDataHolder $debugData): int
    {
        $count = 0;

        foreach ($debugData->getData() as $queries) {
            $count += is_array($queries) ? count($queries) : 0;
        }

        return $count;
    }
}
