<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\RepeatHistory;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerRepeatTerms;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelParametersProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionReconstructor;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\ReconstructionScopeProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RepeatResiduals;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\StatisticalInputsSql;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use SpeedPuzzling\Web\Value\PredictionInputSolve;
use SpeedPuzzling\Web\Value\RepeatCorrectionModel;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SolveConditions;

/**
 * The shown model switch at v10 (README "Candidate v10"): every test of v7, v8 and v9 holds - v10's first tries are
 * v7's, its repeats are v9's correction with the player's own terms (their recent miss and their miss after long breaks,
 * PlayerRepeatTerms) - stored with version 10 next to v9's, v8's and v7's rows; a fit without v10's correction shows
 * v9's repeats. The two terms are one definition in three places: the fit (RepeatHistory), the live statements
 * (RepeatResiduals + StatisticalInputsSql::repeatLongMissColumn()) and the reconstruction.
 */
class ShownModelV10Test extends ShownModelV9Test
{
    protected const string MODEL = 'v10';

    /** v10's long-break residuals ride the candidate's one-puzzle statement v8 already runs - no statement of their own */
    protected const int REPEAT_PAGE_STATEMENTS = 5;

    protected const int REPEAT_VERSION = ShownPredictionModel::PLAYER_CORRECTED_REPEAT_VERSION;

    protected function adjustCandidateFit(CandidateModelParameters $fit): CandidateModelParameters
    {
        return parent::adjustCandidateFit($fit)->with(repeatCorrectionV10: self::playerCorrection());
    }

    public static function playerCorrection(): RepeatCorrectionModel
    {
        $model = self::repeatCorrection();

        // v9's terms with an intercept of its own (a reader that falls back to v9 fails every inherited parity test, even
        // where the fixtures' player terms are 0) and big player terms: a residual more or less moves the numbers by seconds
        return new RepeatCorrectionModel(
            [...$model->coefficients, RepeatCorrectionModel::INTERCEPT => 0.13, RepeatCorrectionModel::BIAS => 2.5, RepeatCorrectionModel::LONG => 1.5],
            $model->bucketOffsets,
            $model->brandOffsets,
            $model->consistencyEdges,
            $model->spreadWeight,
            $model->constant,
            $model->gapTerms,
            $model->quantiles,
        );
    }

    public function testTheVersionsArePinnedEqual(): void
    {
        // CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION = ShownPredictionModel's: the stored rows are what the
        // shown columns say - testTheBackfillWritesTheV9RowsAndThenListsNobody stores one and reads the other
        self::assertContains(ShownPredictionModel::PLAYER_CORRECTED_REPEAT_VERSION, ShownPredictionModel::CANDIDATE_VERSIONS);
        self::assertContains(ShownPredictionModel::PLAYER_CORRECTED_REPEAT_VERSION, ShownPredictionModel::BREAK_COUNTING_VERSIONS, 'Its cards say the break was counted');
        self::assertSame(10, ShownPredictionModel::V10->versionOf(true));
        self::assertSame(ShownPredictionModel::CANDIDATE_VERSION, ShownPredictionModel::V10->versionOf(false), "v10's first tries are v7's");
        self::assertSame(ShownPredictionModel::V10, ShownPredictionModel::V10->effective(true, true, true, true));
        self::assertSame(ShownPredictionModel::V9, ShownPredictionModel::V10->effective(true, true, true, false));
        self::assertSame(ShownPredictionModel::V8, ShownPredictionModel::V10->effective(true, true, false, false));
        self::assertSame(ShownPredictionModel::V7, ShownPredictionModel::V10->effective(true, false, true, true));
        self::assertSame(ShownPredictionModel::V3, ShownPredictionModel::V10->effective(false));
        self::assertSame(ShownPredictionModel::V10, ShownPredictionModel::fromSetting('v10'));
        self::assertSame(ShownPredictionModel::V9, ShownPredictionModel::V9->effective(true, true, true, true), 'v10 is never shown at v9');
    }

    /**
     * The reconstruction of a repeat as of now is the live one - v10 too (the player's own terms counted by the live
     * statements and by the reconstruction's one pass).
     */
    public function testAReconstructedV10RepeatAsOfNowIsTheLiveOne(): void
    {
        // The fixtures' repeats with their stored predictions: both player terms are not 0
        $this->pinGlobalRatioSnapshotToTheCurrentTable();
        $this->giveThePlayerRepeatResiduals();
        $sideBySide = $this->getPlayerPrediction()->sideBySide(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        $live = $this->candidate()->forAddedTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, $sideBySide, new SolveConditions());
        self::assertNotNull($live);
        [, $skillRepeatOf, $correctedRepeatOf, $playerCorrectedRepeatOf] = $live;
        self::assertNotNull($skillRepeatOf);
        self::assertNotNull($correctedRepeatOf);
        self::assertNotNull($playerCorrectedRepeatOf);
        $skillRepeat = $skillRepeatOf();
        self::assertNotNull($skillRepeat);
        $liveV10 = $playerCorrectedRepeatOf($skillRepeat);
        self::assertNotNull($liveV10);
        /** @var array{repeats: null|string} $terms */
        $terms = $this->db()->fetchAssociative('SELECT (' . RepeatResiduals::sql(excludeTime: false, before: false) . ') AS repeats', ['playerId' => PlayerFixture::PLAYER_REGULAR]);
        self::assertNotSame(0.0, PlayerRepeatTerms::bias(RepeatResiduals::fromJson($terms['repeats'])), 'The bias is not 0 here');
        self::assertSame(CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION, $liveV10->modelVersion);

        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2340, new DateTimeImmutable(TestClock::FROZEN_NOW));
        /** @var PredictionReconstructor $reconstructor */
        $reconstructor = self::getContainer()->get(PredictionReconstructor::class);
        $reconstructed = $reconstructor->reconstructSideBySide(PlayerFixture::PLAYER_REGULAR, [$timeId])[$timeId] ?? null;

        self::assertNotNull($reconstructed?->playerCorrectedRepeat?->result);
        self::assertSame(CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION, $reconstructed->playerCorrectedRepeat->modelVersion);
        self::assertEquals($liveV10->result, $reconstructed->playerCorrectedRepeat->result);
        self::assertEquals($liveV10->result, $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, excludeTimeId: $timeId, model: ShownPredictionModel::V10), "The puzzle page's number at v10");
    }

    /**
     * With the player terms not 0 (the fixtures' repeats with stored predictions), every reader still shows the puzzle
     * page's number - the bulk readers read the long-break residuals from their player row and the bias from their own
     * residuals.
     */
    public function testEveryReaderShowsThePuzzlePagesNumbersWithThePlayerTerms(): void
    {
        $this->giveThePlayerRepeatResiduals();
        $this->testEveryReaderShowsThePuzzlePagesNumbers();
    }

    /**
     * One definition in three places: for every repeat of the fit's history, its bias and long miss are exactly what the
     * live statements read as of that solve and what the reconstruction's one pass gives - with a break of exactly 60
     * days (long), one of 59 (not), two solves of the very same moment (they do not see each other) and more than 20
     * residuals before the last ones.
     */
    public function testTheFitTheLiveStatementsAndTheReconstructionReadTheSameTerms(): void
    {
        $now = new DateTimeImmutable(TestClock::FROZEN_NOW);

        foreach ([[PuzzleFixture::PUZZLE_1500_01, 500], [PuzzleFixture::PUZZLE_1500_02, 480], [PuzzleFixture::PUZZLE_1500_01, 420], [PuzzleFixture::PUZZLE_1500_02, 420], [PuzzleFixture::PUZZLE_1500_01, 361], [PuzzleFixture::PUZZLE_1500_02, 200]] as $i => [$puzzleId, $daysAgo]) {
            $this->persistSoloTime($puzzleId, 5400 + 300 * $i, $now->modify("-{$daysAgo} days"));
        }

        // An unboxed solve 50 days before the one 420 days ago: no "previous solve" - that one stays 80 days after its last
        $unboxed = $this->persistSoloTime(PuzzleFixture::PUZZLE_1500_01, 5000, $now->modify('-470 days'));
        $this->db()->executeStatement('UPDATE puzzle_solving_time SET unboxed = true WHERE id = :id', ['id' => $unboxed]);

        for ($day = 150; $day >= 10; $day -= 5) {
            $this->persistSoloTime(PuzzleFixture::PUZZLE_1000_01, 2700 + 37 * ($day % 7), $now->modify("-{$day} days"));
        }

        $this->backfill(recompute: false);
        $history = RepeatHistory::load($this->db(), 0.0, withVolumes: true, now: $now);
        /** @var PredictionReconstructor $reconstructor */
        $reconstructor = self::getContainer()->get(PredictionReconstructor::class);
        $solves = $reconstructor->fetchPlayerSolves(PlayerFixture::PLAYER_REGULAR);
        $reconstructed = PlayerRepeatTerms::beforeEverySolve($solves);
        $checked = 0;
        $long = 0;

        foreach ($history->player as $r => $playerId) {
            if ($playerId !== PlayerFixture::PLAYER_REGULAR) {
                continue;
            }

            /** @var array{solvedAt: string, trackedAt: string} $moment */
            $moment = $this->db()->fetchAssociative(
                "SELECT to_char(to_timestamp(:solved) AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS \"solvedAt\", to_char(to_timestamp(:tracked) AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS \"trackedAt\"",
                ['solved' => $history->solved[$r], 'tracked' => $history->tracked[$r]],
            );
            /** @var array{repeats: null|string, repeat_long_pairs: null|string} $live */
            $live = $this->db()->fetchAssociative(
                'SELECT (' . RepeatResiduals::sql(excludeTime: false, before: true) . ') AS repeats, ' . StatisticalInputsSql::repeatLongMissColumn(before: true),
                ['playerId' => $playerId, ...$moment],
            );
            $solve = array_values(array_filter($solves, static fn (PredictionInputSolve $solve): bool => $solve->puzzleId === $history->puzzle[$r] && $solve->solved === $history->solved[$r] && $solve->tracked === $history->tracked[$r]));
            self::assertCount(1, $solve);

            self::assertSame(PlayerRepeatTerms::bias(RepeatResiduals::fromJson($live['repeats'])), $history->bias[$r], 'The bias: fit = live');
            self::assertSame(PlayerRepeatTerms::longMissFromJson($live['repeat_long_pairs']), $history->longMiss[$r], 'The long miss: fit = live');
            self::assertSame([$history->bias[$r], $history->longMiss[$r]], $reconstructed[$solve[0]->id], 'fit = reconstruction');
            $checked++;
            $long += $history->longMiss[$r] !== 0.0 ? 1 : 0;
        }

        self::assertGreaterThan(20, $checked);
        self::assertGreaterThan(0, $long, 'Some repeat has a long break before it');

        // An edit's live read (the time left out, no moment - excludeTime without before): the player's latest solve
        $last = $solves[count($solves) - 1];
        self::assertTrue($solves[count($solves) - 2]->isBefore($last), 'Nothing else at its moment');
        /** @var array{repeats: null|string, repeat_long_pairs: null|string} $edit */
        $edit = $this->db()->fetchAssociative(
            'SELECT (' . RepeatResiduals::sql(excludeTime: true, before: false) . ') AS repeats, ' . StatisticalInputsSql::repeatLongMissColumn(excludeTime: true),
            ['playerId' => PlayerFixture::PLAYER_REGULAR, 'excludeTimeId' => $last->id],
        );
        self::assertSame($reconstructed[$last->id], [PlayerRepeatTerms::bias(RepeatResiduals::fromJson($edit['repeats'])), PlayerRepeatTerms::longMissFromJson($edit['repeat_long_pairs'])]);
    }

    /**
     * Until a fit carries v10's correction, v10 shows v9's repeats (labelled 9) and nothing lists or writes v10 rows.
     */
    public function testAFitWithoutTheV10CorrectionShowsV9sRepeats(): void
    {
        $this->db()->executeStatement("UPDATE prediction_model_fit SET parameters = parameters - 'repeat_correction_v10' WHERE model_version = :version", ['version' => CandidatePredictionCalculator::MODEL_VERSION]);
        $this->resetReaders();

        /** @var PredictionModelParametersProvider $provider */
        $provider = self::getContainer()->get(PredictionModelParametersProvider::class);
        self::assertFalse($provider->candidateHasPlayerCorrectedRepeats());
        self::assertTrue($provider->candidateHasCorrectedRepeats());
        /** @var ReconstructionScopeProvider $scopes */
        $scopes = self::getContainer()->get(ReconstructionScopeProvider::class);
        self::assertSame(ShownPredictionModel::V9, $scopes->current()->shown);

        $shown = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        $v9 = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, model: ShownPredictionModel::V9);
        self::assertNotNull($shown);
        self::assertEquals($v9, $shown);

        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');
        self::assertSame([ShownPredictionModel::CORRECTED_REPEAT_VERSION, 'live', $shown->predictedSeconds], $this->shownColumns($timeId));
        self::assertFalse($this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION));

        $this->backfill(recompute: false);
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        self::assertEquals(0, $this->db()->fetchOne('SELECT count(*) FROM solving_time_prediction WHERE predictor = :candidate AND model_version = :version', ['candidate' => 'candidate', 'version' => CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION]), 'No v10 row anywhere');
    }

    /**
     * v9's test at v10: a fit with neither v9's nor v10's correction shows v8's repeats (v10's would show without v9's).
     */
    public function testAFitWithoutTheV9CorrectionShowsV8sRepeats(): void
    {
        $this->db()->executeStatement("UPDATE prediction_model_fit SET parameters = parameters - 'repeat_correction_v10' WHERE model_version = :version", ['version' => CandidatePredictionCalculator::MODEL_VERSION]);
        parent::testAFitWithoutTheV9CorrectionShowsV8sRepeats();
    }

    /**
     * With v9 shown and v10's correction fitted (production after the deploy): an added repeat gets a v10 side row and
     * keeps v9's shown prediction - v10 is never shown by default.
     */
    public function testWithV9ShownAV10RowIsWrittenSideBySide(): void
    {
        $this->boot('v9');
        $this->giveThePlayerRepeatResiduals();
        $expected = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        self::assertNotNull($expected);

        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');

        self::assertSame([ShownPredictionModel::CORRECTED_REPEAT_VERSION, 'live', $expected->predictedSeconds], $this->shownColumns($timeId));
        $v10 = $this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION);
        self::assertNotFalse($v10);
        self::assertSame('live', $v10['source']);
        self::assertNotSame($expected->predictedSeconds, $v10['predicted_seconds'], 'The player terms move the number');
    }

    /**
     * The calibration's rows of v10: a time's v10 row where it has a predictable one, else v9's, v8's, v7's - exactly one.
     */
    public function testTheCalibrationCountsOneV10RowPerTime(): void
    {
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-2 days'));
        $this->backfill(recompute: false);
        $counted = fn (): array => $this->db()->fetchFirstColumn(
            "SELECT r.model_version FROM solving_time_prediction r WHERE r.time_id = :id AND r.predictor = 'candidate' AND r.predictable = true AND " . ShownPredictionModel::V10->shownRowsSql('r'),
            ['id' => $timeId],
        );

        self::assertEquals([CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION], $counted());

        foreach ([CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION => CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION, CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION => CandidatePredictionCalculator::REPEAT_SKILL_VERSION, CandidatePredictionCalculator::REPEAT_SKILL_VERSION => CandidatePredictionCalculator::MODEL_VERSION] as $closed => $next) {
            $this->db()->executeStatement('UPDATE solving_time_prediction SET predictable = false WHERE time_id = :id AND model_version = :version', ['id' => $timeId, 'version' => $closed]);
            self::assertEquals([$next], $counted());
        }
    }

    /**
     * Frozen: a repeat whose v9 prediction was shown - live, or reconstructed - keeps it after the switch to v10, through
     * the backfill and its recompute; only the v10 side row is added.
     */
    public function testSwitchingToV10RewritesNoStoredV9Repeat(): void
    {
        $this->boot('v9');
        $live = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');
        $reconstructed = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-3 days'));
        $this->backfill(recompute: false);
        $stored = [$live => $this->shownColumns($live), $reconstructed => $this->shownColumns($reconstructed)];
        self::assertSame(ShownPredictionModel::CORRECTED_REPEAT_VERSION, $stored[$live][0]);
        self::assertSame([ShownPredictionModel::CORRECTED_REPEAT_VERSION, 'reconstructed'], array_slice($stored[$reconstructed], 0, 2));

        $this->boot('v10');
        $this->backfill(recompute: false);
        $this->backfill(recompute: true);

        foreach ($stored as $timeId => $columns) {
            self::assertSame($columns, $this->shownColumns($timeId), 'A switch to v10 rewrites no stored shown prediction');
            self::assertNotFalse($this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::PLAYER_CORRECTED_REPEAT_VERSION));
        }
    }

    /**
     * The fixtures' repeats get their stored predictions - without them the player has no residuals and both player
     * terms are 0.
     */
    protected function giveThePlayerRepeatResiduals(): void
    {
        $this->backfill(recompute: false);
        $this->resetReaders();
    }
}
