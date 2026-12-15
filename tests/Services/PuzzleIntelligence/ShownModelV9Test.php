<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\RepeatHistory;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelParametersProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionReconstructor;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\ReconstructionScopeProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\StatisticalInputsSql;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use SpeedPuzzling\Web\Value\RepeatCorrectionModel;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SolveConditions;

/**
 * The shown model switch at v9 (README "Candidate v9"): every test of v7 and v8 holds - v9's first tries are v7's, its
 * repeats build on v8's - and its repeats are v8's corrected by explicit terms (RepeatCorrectionModel) on every surface,
 * stored with version 9 next to v8's and v7's rows; a fit without the correction shows v8's repeats.
 */
class ShownModelV9Test extends ShownModelV8Test
{
    protected const string MODEL = 'v9';

    /** v9's inputs ride the candidate's one-puzzle statement v8 already runs - no statement of their own */
    protected const int REPEAT_PAGE_STATEMENTS = 5;

    protected const int REPEAT_VERSION = ShownPredictionModel::CORRECTED_REPEAT_VERSION;

    protected function adjustCandidateFit(CandidateModelParameters $fit): CandidateModelParameters
    {
        return parent::adjustCandidateFit($fit)->with(repeatCorrection: self::repeatCorrection());
    }

    public static function repeatCorrection(): RepeatCorrectionModel
    {
        $model = RepeatCorrectionModelTest::model();

        // A brand offset the fixtures' Ravensburger repeats read, and big enough terms to move every number
        return new RepeatCorrectionModel(
            // Big volume terms: one solve or pair / team result counted more or less moves the numbers by seconds
            [...$model->coefficients, RepeatCorrectionModel::INTERCEPT => 0.09, RepeatCorrectionModel::SOLO => -0.4, RepeatCorrectionModel::GROUP => 0.5],
            ['x|c0|pieces_500|glt30d' => 0.021, 'x|c1|pieces_500|glt30d' => 0.018],
            [ManufacturerFixture::MANUFACTURER_RAVENSBURGER => -0.043],
            $model->consistencyEdges,
            $model->spreadWeight,
            $model->constant,
            $model->gapTerms,
            $model->quantiles,
        );
    }

    public function testTheVersionsArePinnedEqual(): void
    {
        // The two constants agree: the stored rows (CandidatePredictionCalculator's) are what the shown columns say (ShownPredictionModel's) - testTheBackfillWritesTheV9RowsAndThenListsNobody
        self::assertContains(ShownPredictionModel::CORRECTED_REPEAT_VERSION, ShownPredictionModel::CANDIDATE_VERSIONS);
        self::assertSame(9, ShownPredictionModel::V9->versionOf(true));
        self::assertSame(ShownPredictionModel::CANDIDATE_VERSION, ShownPredictionModel::V9->versionOf(false), "v9's first tries are v7's");
        self::assertSame(ShownPredictionModel::V8, ShownPredictionModel::V9->effective(true, true, false));
        self::assertSame(ShownPredictionModel::V7, ShownPredictionModel::V9->effective(true, false, true));
        self::assertSame(ShownPredictionModel::V3, ShownPredictionModel::V9->effective(false));
    }

    /**
     * The page's v9 is v8's corrected: the same repeat, moved by the model's shift.
     */
    public function testThePuzzlePagesRepeatIsV8sCorrected(): void
    {
        $v9 = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        $v8 = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, model: ShownPredictionModel::V8);

        self::assertNotNull($v9);
        self::assertNotNull($v8);
        self::assertTrue($v9->isPersonalized);
        self::assertNotSame($v8->predictedSeconds, $v9->predictedSeconds, 'v9 moves the number');
        self::assertStringStartsWith('x|', (string) $v9->windowBucket);
    }

    /**
     * The reconstruction of a repeat as of now is the live one - v9 too (the player's solo and pair / team volume before
     * the solve, the brand, the days since the last attempt - counted by the live statement and by the reconstruction).
     */
    public function testAReconstructedV9RepeatAsOfNowIsTheLiveOne(): void
    {
        $this->pinGlobalRatioSnapshotToTheCurrentTable();
        $sideBySide = $this->getPlayerPrediction()->sideBySide(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        $live = $this->candidate()->forAddedTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, $sideBySide, new SolveConditions());
        self::assertNotNull($live);
        [, $skillRepeatOf, $correctedRepeatOf] = $live;
        self::assertNotNull($skillRepeatOf);
        self::assertNotNull($correctedRepeatOf);
        $skillRepeat = $skillRepeatOf();
        self::assertNotNull($skillRepeat);
        $liveV9 = $correctedRepeatOf($skillRepeat);
        self::assertNotNull($liveV9);

        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2340, new DateTimeImmutable(TestClock::FROZEN_NOW));
        /** @var PredictionReconstructor $reconstructor */
        $reconstructor = self::getContainer()->get(PredictionReconstructor::class);
        $reconstructed = $reconstructor->reconstructSideBySide(PlayerFixture::PLAYER_REGULAR, [$timeId])[$timeId] ?? null;

        self::assertNotNull($reconstructed?->correctedRepeat?->result);
        self::assertSame(CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION, $reconstructed->correctedRepeat->modelVersion);
        self::assertEquals($liveV9->result, $reconstructed->correctedRepeat->result);
    }

    /**
     * The daily fit counts what the live statement counts: a repeat's earlier solo solves, its pair / team results before
     * it and the brand - RepeatHistory::load(withVolumes: true) against StatisticalInputsSql::repeatVolumeColumns() as of
     * the same solve.
     */
    public function testTheFitCountsTheVolumesTheLiveStatementCounts(): void
    {
        // Repeats with stored predictions (what the history lists), one of them a few days back
        $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-2 days'));
        $this->backfill(recompute: false);
        $history = RepeatHistory::load($this->db(), 0.0, withVolumes: true, now: new DateTimeImmutable(TestClock::FROZEN_NOW));
        self::assertTrue($history->hasVolumes());
        $checked = 0;

        foreach ($history->player as $r => $playerId) {
            /** @var array{solvedAt: string, trackedAt: string} $moment */
            $moment = $this->db()->fetchAssociative(
                "SELECT to_char(to_timestamp(:solved) AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS \"solvedAt\", to_char(to_timestamp(:tracked) AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS \"trackedAt\"",
                ['solved' => $history->solved[$r], 'tracked' => $history->tracked[$r]],
            );
            /** @var array{repeat_solo_solves: int, repeat_group_solves: int} $live */
            $live = $this->db()->fetchAssociative('SELECT ' . StatisticalInputsSql::repeatVolumeColumns(before: true), ['playerId' => $playerId, ...$moment]);
            $inputs = $history->correctionInputs($r);

            self::assertSame((int) $live['repeat_solo_solves'], $inputs->soloSolves);
            self::assertSame((int) $live['repeat_group_solves'], $inputs->groupSolves);
            $checked++;
        }

        self::assertGreaterThan(0, $checked);
        self::assertGreaterThan(0, array_sum($history->groupSolves), 'Some repeat has pair / team results before it');
        self::assertContains(ManufacturerFixture::MANUFACTURER_RAVENSBURGER, $history->brands);

        // A puzzler who did not add the team's result counts it too (the containment arm)
        /** @var array{repeat_group_solves: int} $private */
        $private = $this->db()->fetchAssociative('SELECT ' . StatisticalInputsSql::repeatVolumeColumns(), ['playerId' => PlayerFixture::PLAYER_PRIVATE]);
        self::assertGreaterThan(0, (int) $private['repeat_group_solves']);
    }

    /**
     * The backfill writes a v9 row for every repeat with a v7 one, and then lists nobody.
     */
    public function testTheBackfillWritesTheV9RowsAndThenListsNobody(): void
    {
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-2 days'));
        $this->backfill(recompute: false);
        $v9 = $this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION);
        self::assertNotFalse($v9);
        // The shown one: v9's row (v10's at v10 - ShownModelV10Test)
        $shownRow = $this->sideRow($timeId, 'candidate', static::REPEAT_VERSION);
        self::assertNotFalse($shownRow);
        $shown = $this->shownColumns($timeId);
        self::assertSame([static::REPEAT_VERSION, 'reconstructed', $shownRow['predicted_seconds']], $shown);

        // A repeat with v7's and v8's rows only (written before the v9 correction): listed until its v9 row is there
        $this->db()->executeStatement('DELETE FROM solving_time_prediction WHERE predictor = :candidate AND model_version = :version', ['candidate' => 'candidate', 'version' => CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION]);
        self::assertContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        $this->backfill(recompute: false);
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        self::assertNotFalse($this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION));
        self::assertSame($shown, $this->shownColumns($timeId), 'The shown prediction stays frozen');
    }

    /**
     * Until a fit carries v9's correction, v9 shows v8's repeats (labelled 8) and nothing lists or writes v9 rows.
     */
    public function testAFitWithoutTheV9CorrectionShowsV8sRepeats(): void
    {
        $this->db()->executeStatement("UPDATE prediction_model_fit SET parameters = parameters - 'repeat_correction' WHERE model_version = :version", ['version' => CandidatePredictionCalculator::MODEL_VERSION]);
        $this->resetReaders();

        /** @var PredictionModelParametersProvider $provider */
        $provider = self::getContainer()->get(PredictionModelParametersProvider::class);
        self::assertFalse($provider->candidateHasCorrectedRepeats());
        self::assertTrue($provider->candidateHasSkillRepeats());
        /** @var ReconstructionScopeProvider $scopes */
        $scopes = self::getContainer()->get(ReconstructionScopeProvider::class);
        self::assertSame(ShownPredictionModel::V8, $scopes->current()->shown);

        $shown = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        $v8 = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, model: ShownPredictionModel::V8);
        self::assertNotNull($shown);
        self::assertEquals($v8, $shown);

        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');
        self::assertSame([ShownPredictionModel::REPEAT_SKILL_VERSION, 'live', $shown->predictedSeconds], $this->shownColumns($timeId));
        self::assertFalse($this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION));

        $this->backfill(recompute: false);
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        self::assertEquals(0, $this->db()->fetchOne('SELECT count(*) FROM solving_time_prediction WHERE predictor = :candidate AND model_version = :version', ['candidate' => 'candidate', 'version' => CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION]), 'No v9 row anywhere');
    }

    /**
     * With v8 shown and the v9 correction fitted (production after the deploy): an added repeat gets a v9 side row and
     * keeps v8's shown prediction - v9 is never shown by default.
     */
    public function testWithV8ShownAV9RowIsWrittenSideBySide(): void
    {
        $this->boot('v8');
        $expected = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        self::assertNotNull($expected);

        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');

        self::assertSame([ShownPredictionModel::REPEAT_SKILL_VERSION, 'live', $expected->predictedSeconds], $this->shownColumns($timeId));
        $v9 = $this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION);
        self::assertNotFalse($v9);
        self::assertSame('live', $v9['source']);
        self::assertNotSame($expected->predictedSeconds, $v9['predicted_seconds']);
    }

    /**
     * A repeat with v9's row gone and no v9 now (its earlier solves flagged since - a first try now): the backfill closes
     * it with a "not predictable" v9 row and the calibration of v9 counts v7's row in its place.
     */
    public function testARepeatWithoutV9NowIsClosedAndTheBackfillEnds(): void
    {
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-2 days'));
        $this->backfill(recompute: false);
        $this->db()->executeStatement('DELETE FROM solving_time_prediction WHERE time_id = :id AND predictor = :candidate AND model_version IN (:skill, :corrected)', ['id' => $timeId, 'candidate' => 'candidate', 'skill' => CandidatePredictionCalculator::REPEAT_SKILL_VERSION, 'corrected' => CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION]);
        $this->db()->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE player_id = :player AND puzzle_id = :puzzle AND id != :id', ['player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'id' => $timeId]);
        $shown = $this->shownColumns($timeId);
        self::assertContains(PlayerFixture::PLAYER_REGULAR, $this->pending());

        $this->backfill(recompute: false);

        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        self::assertSame(
            ['predictable' => false, 'source' => 'reconstructed'],
            $this->db()->fetchAssociative('SELECT predictable, source FROM solving_time_prediction WHERE time_id = :id AND predictor = :candidate AND model_version = :version', ['id' => $timeId, 'candidate' => 'candidate', 'version' => CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION]),
        );
        self::assertSame($shown, $this->shownColumns($timeId), 'The shown prediction stays frozen');
        $counted = $this->db()->fetchFirstColumn(
            "SELECT r.model_version FROM solving_time_prediction r WHERE r.time_id = :id AND r.predictor = 'candidate' AND r.predictable = true AND " . ShownPredictionModel::V9->shownRowsSql('r'),
            ['id' => $timeId],
        );
        self::assertEquals([CandidatePredictionCalculator::MODEL_VERSION], $counted);
    }

    /**
     * The calibration's rows of v9: a time's v9 row where it has a predictable one, else v8's, else v7's - exactly one.
     */
    public function testTheCalibrationCountsOneRowPerTime(): void
    {
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-2 days'));
        $this->backfill(recompute: false);
        $counted = fn (): array => $this->db()->fetchFirstColumn(
            "SELECT r.model_version FROM solving_time_prediction r WHERE r.time_id = :id AND r.predictor = 'candidate' AND r.predictable = true AND " . ShownPredictionModel::V9->shownRowsSql('r'),
            ['id' => $timeId],
        );

        self::assertEquals([CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION], $counted());
        $this->db()->executeStatement('UPDATE solving_time_prediction SET predictable = false WHERE time_id = :id AND model_version = :version', ['id' => $timeId, 'version' => CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION]);
        self::assertEquals([CandidatePredictionCalculator::REPEAT_SKILL_VERSION], $counted());
    }

    /**
     * Frozen: a repeat whose v8 prediction was shown - live, or reconstructed - keeps it after the switch to v9, through
     * the backfill and its recompute; only the v9 side row is added.
     */
    public function testSwitchingToV9RewritesNoStoredV8Repeat(): void
    {
        $this->boot('v8');
        $live = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');
        $reconstructed = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-3 days'));
        $this->backfill(recompute: false);
        $stored = [$live => $this->shownColumns($live), $reconstructed => $this->shownColumns($reconstructed)];
        self::assertSame(ShownPredictionModel::REPEAT_SKILL_VERSION, $stored[$live][0]);
        self::assertSame([ShownPredictionModel::REPEAT_SKILL_VERSION, 'reconstructed'], array_slice($stored[$reconstructed], 0, 2));

        $this->boot('v9');
        $this->backfill(recompute: false);
        $this->backfill(recompute: true);

        foreach ($stored as $timeId => $columns) {
            self::assertSame($columns, $this->shownColumns($timeId), 'A switch to v9 rewrites no stored shown prediction');
            self::assertNotFalse($this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::CORRECTED_REPEAT_VERSION));
        }
    }
}
