<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\DriverException;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\BackfillSolvingTimePredictions;
use SpeedPuzzling\Web\Query\GetCandidatePrediction;
use SpeedPuzzling\Web\Query\GetPersonalEstimates;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\RepeatHistory;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelParametersProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionReconstructor;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecentPuzzleTimes;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\ReconstructionScopeProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use SpeedPuzzling\Web\Value\PredictionInputSolve;
use SpeedPuzzling\Web\Value\RepeatRefinementModel;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SolveConditions;
use SpeedPuzzling\Web\Value\SolveMoment;
use SpeedPuzzling\Web\Value\SolvingTimePrediction;

/**
 * The shown model switch at v11 (README "Candidate v11"): every test of v7 - v10 holds - v11's first tries are v7's, its
 * repeats are v10's moved by the player's own last times on the puzzle (RecentPuzzleTimes, RepeatRefinementModel) -
 * stored with version 11 next to the other rows; a fit without the refinement (or without v10's correction) shows v10's
 * (v9's) repeats.
 */
class ShownModelV11Test extends ShownModelV10Test
{
    protected const string MODEL = 'v11';

    /** v11 reads the times the page's own statement already has - no statement of its own */
    protected const int REPEAT_PAGE_STATEMENTS = 5;

    protected const int REPEAT_VERSION = ShownPredictionModel::REFINED_REPEAT_VERSION;

    protected function adjustCandidateFit(CandidateModelParameters $fit): CandidateModelParameters
    {
        return parent::adjustCandidateFit($fit)->with(repeatRefinement: self::refinement());
    }

    /**
     * Big terms, different in every gap group: another recent time or gap moves the numbers by seconds, and a reader that
     * falls back to v10 fails every inherited parity test.
     */
    private static function refinement(): RepeatRefinementModel
    {
        $model = RepeatRefinementModelTest::model();
        $coefficients = [];

        foreach (RepeatRefinementModel::GAP_GROUPS as $index => $group) {
            $coefficients[$group] = [
                RepeatRefinementModel::INTERCEPT => -0.11 + 0.03 * $index,
                RepeatRefinementModel::DAYS => 0.02,
                RepeatRefinementModel::RECENT => 0.8,
                RepeatRefinementModel::RECENT_FAST => 0.3,
                RepeatRefinementModel::PACE => -0.2,
                RepeatRefinementModel::CLOSE => 0.15,
            ];
        }

        return new RepeatRefinementModel($coefficients, $model->consistencyEdges, $model->spreadWeight, $model->constant, $model->gapTerms, $model->quantiles);
    }

    public function testTheVersionsArePinnedEqual(): void
    {
        // CandidatePredictionCalculator::REFINED_REPEAT_VERSION = ShownPredictionModel's: the stored rows are what the shown
        // columns say - testTheBackfillWritesTheV9RowsAndThenListsNobody stores one and reads the other
        self::assertContains(ShownPredictionModel::REFINED_REPEAT_VERSION, ShownPredictionModel::CANDIDATE_VERSIONS);
        self::assertContains(ShownPredictionModel::REFINED_REPEAT_VERSION, ShownPredictionModel::BREAK_COUNTING_VERSIONS, 'Its cards say the break was counted');
        self::assertSame(11, ShownPredictionModel::V11->versionOf(true));
        self::assertSame(ShownPredictionModel::CANDIDATE_VERSION, ShownPredictionModel::V11->versionOf(false), "v11's first tries are v7's");
        self::assertSame(ShownPredictionModel::V11, ShownPredictionModel::fromSetting('v11'));
        self::assertSame(ShownPredictionModel::V11, ShownPredictionModel::V11->effective(true, true, true, true, true));
        self::assertSame(ShownPredictionModel::V10, ShownPredictionModel::V11->effective(true, true, true, true, false));
        self::assertSame(ShownPredictionModel::V9, ShownPredictionModel::V11->effective(true, true, true, false, true), 'v11 moves v10: nothing without it');
        self::assertSame(ShownPredictionModel::V8, ShownPredictionModel::V11->effective(true, true, false, false, true));
        self::assertSame(ShownPredictionModel::V7, ShownPredictionModel::V11->effective(true, false, true, true, true));
        self::assertSame(ShownPredictionModel::V3, ShownPredictionModel::V11->effective(false));
        self::assertSame(ShownPredictionModel::V10, ShownPredictionModel::V10->effective(true, true, true, true, true), 'v11 is never shown at v10');
    }

    /**
     * The live add, the puzzle page and the reconstruction give one number: with five earlier solves (only the last three
     * count), the last two close together, an unboxed one between, another solve of the same puzzle at the very moment of
     * the added one (none of them sees it) - after a short and after a long break.
     */
    #[TestWith(['2026-10-14 12:00:00'])]
    #[TestWith(['2026-11-20 12:00:00'])]
    #[TestWith(['2026-12-30 12:00:00'])]
    public function testAReconstructedV11RepeatIsTheLiveOne(string $solvedAt): void
    {
        $this->pinGlobalRatioSnapshotToTheCurrentTable();
        $now = new DateTimeImmutable(TestClock::FROZEN_NOW);

        // Repeats only, after the fixtures' (20, 15 and 10 days ago): the tables the live readers use stay what they are
        $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2100, $now->modify('-8 days'));
        $this->db()->executeStatement('UPDATE puzzle_solving_time SET unboxed = true WHERE id = :id', ['id' => $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 900, $now->modify('-7 days'))]);
        $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 1600, $now->modify('-6 days'));
        // Added last, solved between the others: every reader orders by the moment of the solve
        $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 1950, $now->modify('-12 days'));
        $this->giveThePlayerRepeatResiduals();

        $puzzle = PuzzleFixture::PUZZLE_500_02;
        $now = new DateTimeImmutable($solvedAt);
        $before = new SolveMoment($now, $now);
        $this->persistSoloTime($puzzle, 1000, $now);
        $sideBySide = $this->getPlayerPrediction()->sideBySide(PlayerFixture::PLAYER_REGULAR, $puzzle, before: $before);
        $live = $this->candidate()->forAddedTime(PlayerFixture::PLAYER_REGULAR, $puzzle, $sideBySide, new SolveConditions(), before: $before);
        [$v10, $v11] = self::lastTwo($live);
        self::assertNotSame($v10->predictedSeconds, $v11->predictedSeconds, 'v11 moves the number');
        $gapGroup = RepeatRefinementModel::gapGroup(intdiv($now->getTimestamp() - new DateTimeImmutable('2026-10-08 12:00:00')->getTimestamp(), 86400));
        self::assertSame(['2026-10-14' => 'lt30d', '2026-11-20' => '30_59d', '2026-12-30' => '60d'][$now->format('Y-m-d')], $gapGroup);
        // Before the time is saved: its PuzzleSolved recalculates the player's ratios
        self::assertEquals($v11, $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, $puzzle, before: $before, model: ShownPredictionModel::V11), "The puzzle page's number");

        $timeId = $this->persistSoloTime($puzzle, 6100, $now);
        /** @var PredictionReconstructor $reconstructor */
        $reconstructor = self::getContainer()->get(PredictionReconstructor::class);
        $reconstructed = $reconstructor->reconstructSideBySide(PlayerFixture::PLAYER_REGULAR, [$timeId])[$timeId] ?? null;

        self::assertNotNull($reconstructed?->refinedRepeat?->result);
        self::assertSame(CandidatePredictionCalculator::REFINED_REPEAT_VERSION, $reconstructed->refinedRepeat->modelVersion);
        self::assertEquals($v10, $reconstructed->playerCorrectedRepeat?->result);
        self::assertEquals($v11, $reconstructed->refinedRepeat->result);
    }

    /**
     * The lists and the estimates read the recent times on statements of their own: the same number as the puzzle page
     * with six earlier solves, an unboxed one between and one added out of order.
     */
    public function testTheListsReadTheSameRecentTimes(): void
    {
        $now = new DateTimeImmutable(TestClock::FROZEN_NOW);
        $puzzle = PuzzleFixture::PUZZLE_500_02;
        $this->persistSoloTime($puzzle, 2100, $now->modify('-8 days'));
        $this->db()->executeStatement('UPDATE puzzle_solving_time SET unboxed = true WHERE id = :id', ['id' => $this->persistSoloTime($puzzle, 900, $now->modify('-7 days'))]);
        $this->persistSoloTime($puzzle, 1600, $now->modify('-6 days'));
        $this->persistSoloTime($puzzle, 1950, $now->modify('-12 days'));
        $this->giveThePlayerRepeatResiduals();
        $this->resetReaders();

        $page = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, $puzzle);
        self::assertNotNull($page);
        self::assertNotEquals($this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, $puzzle, model: ShownPredictionModel::V10), $page);
        self::assertEquals($page, $this->getPlayerPredictions()->forPuzzles(PlayerFixture::PLAYER_REGULAR, [$puzzle])[$puzzle] ?? null);
        /** @var GetPersonalEstimates $estimates */
        $estimates = self::getContainer()->get(GetPersonalEstimates::class);
        self::assertEquals($page, ($estimates->forPuzzles(PlayerFixture::PLAYER_REGULAR, [$puzzle], static fn (): bool => true)[$puzzle] ?? null)?->prediction);
    }

    /**
     * v11's statement fails in the database while v10 is shown: the time is saved with v10's shown prediction and every
     * row up to v10's, only v11's is missing, and its own warning carries the exception.
     */
    public function testAFailingV11CostsOnlyItsRow(): void
    {
        $this->boot('v10');
        $expected = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        self::assertNotNull($expected);
        $this->boot('v10');
        self::getContainer()->set(GetCandidatePrediction::class, new GetCandidatePrediction(new FailingRecentTimesConnection($this->db()), self::getContainer()->get(ClockInterface::class)));
        $logs = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($logs);

        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');

        self::assertSame([ShownPredictionModel::PLAYER_CORRECTED_REPEAT_VERSION, 'live', $expected->predictedSeconds], $this->shownColumns($timeId));

        foreach ([7, 8, 9, 10] as $version) {
            self::assertNotFalse($this->sideRow($timeId, 'candidate', $version), 'v' . $version);
        }

        self::assertFalse($this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::REFINED_REPEAT_VERSION));
        $warnings = array_values(array_filter($logs->getRecords(), static fn (LogRecord $record): bool => str_contains($record->message, 'repeat prediction of an added solving time')));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('v11', $warnings[0]->message);
        self::assertInstanceOf(DriverException::class, $warnings[0]->context['exception'] ?? null);

        // The backfill writes it later
        $this->boot('v10');
        $this->backfill(recompute: false);
        self::assertNotFalse($this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::REFINED_REPEAT_VERSION));
    }

    /**
     * A repeat whose v10 or v11 fails in the reconstruction: no row says "not predictable", the next run lists it again and
     * writes it. While the failing model is the shown one the time stays pending - the live add's rule - and never gets the
     * number of the model before it for good.
     */
    #[TestWith(['v11', 11, null, 11])]
    #[TestWith(['v10', 11, 10, 10])]
    #[TestWith(['v11', 10, null, 11])]
    #[TestWith(['v10', 10, null, 10])]
    public function testAFailedReconstructionIsTriedAgain(string $shownModel, int $failingVersion, null|int $shownMeanwhile, int $shownInTheEnd): void
    {
        $this->bootFailing($shownModel, $failingVersion);
        $logs = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($logs);
        $now = new DateTimeImmutable(TestClock::FROZEN_NOW);
        // Two of them: one warning for the pass, not one per time
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, $now->modify('-3 days'));
        $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2300, $now->modify('-2 days'));
        $this->backfill(recompute: false);

        self::assertSame($shownMeanwhile, $this->shownColumns($timeId)[0]);
        self::assertNotFalse($this->sideRow($timeId, 'candidate', 9));
        self::assertSame($failingVersion === 11, $this->sideRow($timeId, 'candidate', 10) !== false);
        self::assertFalse($this->sideRow($timeId, 'candidate', 11), 'Failed, not "not predictable"');
        self::assertContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        $warnings = array_filter($logs->getRecords(), static fn (LogRecord $record): bool => str_contains($record->message, 'Could not reconstruct the v' . $failingVersion));
        self::assertCount(1, $warnings);

        $this->boot($shownModel);
        $this->backfill(recompute: false);

        self::assertSame($shownInTheEnd, $this->shownColumns($timeId)[0]);

        foreach ([10, 11] as $version) {
            $row = $this->sideRow($timeId, 'candidate', $version);
            self::assertNotFalse($row);
            self::assertSame('personal', $row['method'], 'Predicted, not closed');
        }

        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
    }

    /**
     * The live add and the reconstruction agree on a failing shown v11: the time is saved and stays pending.
     */
    public function testAFailingShownV11LeavesTheAddedTimePending(): void
    {
        $this->bootFailing('v11', 11);
        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');

        self::assertNull($this->shownColumns($timeId)[0]);
        self::assertFalse($this->sideRow($timeId, 'candidate', 11));

        $this->boot('v11');
        $this->backfill(recompute: false);
        self::assertSame(11, $this->shownColumns($timeId)[0]);
    }

    /**
     * An edit made the stored v11 row obsolete and its new one fails: the old row goes, so the next run writes a new one.
     */
    public function testAFailedReevaluationDropsTheObsoleteRow(): void
    {
        $this->boot('v10');
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-3 days'));
        $this->backfill(recompute: false);
        self::assertNotFalse($this->sideRow($timeId, 'candidate', 11));

        $this->bootFailing('v10', 11);
        $this->bus()->dispatch(new BackfillSolvingTimePredictions(PlayerFixture::PLAYER_REGULAR, reevaluateTimeIds: [$timeId], invalidatedAt: new DateTimeImmutable(TestClock::FROZEN_NOW)));
        self::assertFalse($this->sideRow($timeId, 'candidate', 11));
        self::assertContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
    }

    protected function bootFailing(string $shownModel, int $failingVersion): void
    {
        $this->boot($shownModel);
        self::getContainer()->set(CandidatePredictionCalculator::class, new FailingRepeatCalculator($failingVersion));
    }

    /**
     * @param null|array{0: SolvingTimePrediction, 1: null|\Closure(): (null|SolvingTimePrediction), 2: null|\Closure(SolvingTimePrediction): (null|SolvingTimePrediction), 3: null|\Closure(SolvingTimePrediction): (null|SolvingTimePrediction), 4: null|\Closure(SolvingTimePrediction): (null|SolvingTimePrediction)} $live
     * @return array{0: TimePredictionResult, 1: TimePredictionResult} v10's and v11's
     */
    private static function lastTwo(null|array $live): array
    {
        self::assertNotNull($live);
        self::assertNotNull($live[1]);
        self::assertNotNull($live[3]);
        self::assertNotNull($live[4]);
        $v8 = ($live[1])();
        self::assertNotNull($v8);
        $v10 = ($live[3])($v8);
        self::assertNotNull($v10?->result);
        $v11 = ($live[4])($v10);
        self::assertNotNull($v11?->result);
        self::assertSame(CandidatePredictionCalculator::REFINED_REPEAT_VERSION, $v11->modelVersion);

        return [$v10->result, $v11->result];
    }

    /**
     * An edit's live read leaves the edited time out without a "before": the same number as before it was there.
     */
    public function testTheEditedTimeIsLeftOut(): void
    {
        $read = function (null|string $excludeTimeId): TimePredictionResult {
            $sideBySide = $this->getPlayerPrediction()->sideBySide(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, excludeTimeId: $excludeTimeId);

            return self::lastTwo($this->candidate()->forAddedTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, $sideBySide, new SolveConditions(), excludeTimeId: $excludeTimeId))[1];
        };
        $expected = $read(null);
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 1500, new DateTimeImmutable(TestClock::FROZEN_NOW));

        self::assertEquals($expected, $read($timeId));
        self::assertNotEquals($expected, $read(null), 'It would move the number');
    }

    /**
     * The daily fit reads the recent times and the previous gap the reconstruction reads (and it the live readers' -
     * testAReconstructedV11RepeatIsTheLiveOne()) - for every repeat of its history.
     */
    public function testTheFitReadsTheSameRecentTimes(): void
    {
        $now = new DateTimeImmutable(TestClock::FROZEN_NOW);

        foreach ([[300, 9100], [200, 7600], [103, 7000], [101, 6400], [9, 6200]] as [$daysAgo, $seconds]) {
            $this->persistSoloTime(PuzzleFixture::PUZZLE_1500_02, $seconds, $now->modify("-{$daysAgo} days"));
        }

        $this->db()->executeStatement('UPDATE puzzle_solving_time SET unboxed = true WHERE id = :id', ['id' => $this->persistSoloTime(PuzzleFixture::PUZZLE_1500_02, 5000, $now->modify('-102 days'))]);
        $this->backfill(recompute: false);
        $history = RepeatHistory::load($this->db(), 0.0, withVolumes: true, now: $now);
        /** @var PredictionReconstructor $reconstructor */
        $reconstructor = self::getContainer()->get(PredictionReconstructor::class);
        $solves = $reconstructor->fetchPlayerSolves(PlayerFixture::PLAYER_REGULAR);
        $checked = [];

        foreach ($history->player as $r => $playerId) {
            if ($playerId !== PlayerFixture::PLAYER_REGULAR) {
                continue;
            }

            $prior = array_values(array_filter($solves, static fn (PredictionInputSolve $solve): bool => $solve->qualifying && $solve->puzzleId === $history->puzzle[$r] && [$solve->solved, $solve->tracked] < [$history->solved[$r], $history->tracked[$r]]));
            $inputs = $history->refinementInputs($r);
            self::assertNotNull($inputs);
            self::assertEqualsWithDelta(RecentPuzzleTimes::recentLog(array_map(static fn (PredictionInputSolve $solve): int => $solve->seconds, $prior)), $inputs->recentLog, 1e-9);
            self::assertEqualsWithDelta(RecentPuzzleTimes::gapDays($prior[count($prior) - 2]->solved ?? null, $prior[count($prior) - 1]->solved), $inputs->previousGapDays, 1e-9);
            $checked[] = $inputs->previousGapDays;
        }

        self::assertContains(null, $checked, 'A second solve: no previous gap');
        self::assertContains(2.0, $checked, 'Two solves two days apart, the unboxed one between left out');
    }

    /**
     * Until a fit carries v11's refinement, v11 shows v10's repeats (labelled 10) and nothing lists or writes v11 rows.
     */
    public function testAFitWithoutTheRefinementShowsV10sRepeats(): void
    {
        $this->db()->executeStatement("UPDATE prediction_model_fit SET parameters = parameters - 'repeat_refinement' WHERE model_version = :version", ['version' => CandidatePredictionCalculator::MODEL_VERSION]);
        $this->resetReaders();

        /** @var PredictionModelParametersProvider $provider */
        $provider = self::getContainer()->get(PredictionModelParametersProvider::class);
        self::assertFalse($provider->candidateHasRefinedRepeats());
        self::assertTrue($provider->candidateHasPlayerCorrectedRepeats());
        /** @var ReconstructionScopeProvider $scopes */
        $scopes = self::getContainer()->get(ReconstructionScopeProvider::class);
        self::assertSame(ShownPredictionModel::V10, $scopes->current()->shown);

        $shown = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        self::assertNotNull($shown);
        self::assertEquals($this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, model: ShownPredictionModel::V10), $shown);

        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');
        self::assertSame([ShownPredictionModel::PLAYER_CORRECTED_REPEAT_VERSION, 'live', $shown->predictedSeconds], $this->shownColumns($timeId));

        $this->backfill(recompute: false);
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        self::assertEquals(0, $this->db()->fetchOne('SELECT count(*) FROM solving_time_prediction WHERE predictor = :candidate AND model_version = :version', ['candidate' => 'candidate', 'version' => CandidatePredictionCalculator::REFINED_REPEAT_VERSION]), 'No v11 row anywhere');
    }

    /**
     * With v10 shown and the refinement fitted (production after the deploy): an added repeat gets a v11 side row and keeps
     * v10's shown prediction; a later switch to v11 rewrites no stored one.
     */
    public function testWithV10ShownAV11RowIsWrittenSideBySideAndTheSwitchRewritesNothing(): void
    {
        $this->boot('v10');
        $this->giveThePlayerRepeatResiduals();
        $expected = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        self::assertNotNull($expected);

        $live = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');
        $reconstructed = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-3 days'));
        $this->backfill(recompute: false);
        $stored = [$live => $this->shownColumns($live), $reconstructed => $this->shownColumns($reconstructed)];

        self::assertSame([ShownPredictionModel::PLAYER_CORRECTED_REPEAT_VERSION, 'live', $expected->predictedSeconds], $stored[$live]);
        self::assertSame([ShownPredictionModel::PLAYER_CORRECTED_REPEAT_VERSION, 'reconstructed'], array_slice($stored[$reconstructed], 0, 2));
        $v11 = $this->sideRow($live, 'candidate', CandidatePredictionCalculator::REFINED_REPEAT_VERSION);
        self::assertNotFalse($v11);
        self::assertSame('live', $v11['source']);
        self::assertNotSame($expected->predictedSeconds, $v11['predicted_seconds'], 'The recent times move the number');

        $this->boot('v11');
        $this->backfill(recompute: false);
        $this->backfill(recompute: true);

        foreach ($stored as $timeId => $columns) {
            self::assertSame($columns, $this->shownColumns($timeId), 'A switch to v11 rewrites no stored shown prediction');
            self::assertNotFalse($this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::REFINED_REPEAT_VERSION));
        }
    }

    /**
     * The calibration's rows of v11: a time's v11 row where it has a predictable one, else v10's, v9's, v8's, v7's.
     */
    public function testTheCalibrationCountsOneV11RowPerTime(): void
    {
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-2 days'));
        $this->backfill(recompute: false);
        $counted = fn (): array => $this->db()->fetchFirstColumn(
            "SELECT r.model_version FROM solving_time_prediction r WHERE r.time_id = :id AND r.predictor = 'candidate' AND r.predictable = true AND " . ShownPredictionModel::V11->shownRowsSql('r'),
            ['id' => $timeId],
        );

        foreach ([11, 10, 9, 8, 7] as $version) {
            self::assertEquals([$version], $counted());
            $this->db()->executeStatement('UPDATE solving_time_prediction SET predictable = false WHERE time_id = :id AND model_version = :version', ['id' => $timeId, 'version' => $version]);
        }
    }
}
