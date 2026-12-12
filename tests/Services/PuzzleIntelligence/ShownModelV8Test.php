<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use DateTimeImmutable;
use SpeedPuzzling\Web\Query\GetPlayersWithPendingPredictions;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionModelParametersProvider;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionReconstructor;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\ReconstructionScopeProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use SpeedPuzzling\Web\Value\RepeatSkillModel;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SolveConditions;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The shown model switch at v8 (README "Candidate v8"): every test of v7 holds - v8's first tries are v7's - and its
 * repeats are the v8 ones (RepeatSkillModel) on every surface, stored with version 8 next to v7's row; a fit from before
 * the v8 repeat model shows v7's repeats (ShownPredictionModel::effective()).
 */
final class ShownModelV8Test extends ShownModelV7Test
{
    protected const string MODEL = 'v8';

    /** The repeat's first-try view: the candidate's one-puzzle statement */
    protected const int REPEAT_PAGE_STATEMENTS = 5;

    protected function adjustCandidateFit(CandidateModelParameters $fit): CandidateModelParameters
    {
        return $fit->with(repeatSkill: self::repeatSkill());
    }

    public static function repeatSkill(): RepeatSkillModel
    {
        return new RepeatSkillModel(
            [RepeatSkillModel::FIRST => [-0.031, 0.004, 0.37, 0.11], RepeatSkillModel::LATER => [-0.058, 0.007, 0.21, 0.12]],
            0.71,
            0.0041,
            ['1_3m' => 0.0007, '3_12m' => 0.0013, '1_2y' => 0.0031, 'gt2y' => 0.0062],
            [0.05, 0.08, 0.12],
            ['x|glt30d' => [-1.31, -0.62, 0.71, 1.37], 'x' => [-1.25, -0.66, 0.69, 1.3]],
        );
    }

    /**
     * An added repeat stores v8's prediction as its shown one (version 8) next to v7's and the statistical model's rows -
     * the puzzle page's number before it.
     */
    public function testAnAddedRepeatStoresTheV8Prediction(): void
    {
        $expected = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        self::assertNotNull($expected);
        self::assertTrue($expected->isPersonalized);
        self::assertStringStartsWith('x|', (string) $expected->windowBucket);

        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');

        self::assertSame([ShownPredictionModel::REPEAT_SKILL_VERSION, 'live', $expected->predictedSeconds], $this->shownColumns($timeId));
        self::assertSame($expected->predictedSeconds, $this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::REPEAT_SKILL_VERSION)['predicted_seconds'] ?? null);
        self::assertNotFalse($this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::MODEL_VERSION), 'v7 keeps its own row');
    }

    /**
     * The reconstruction of a repeat as of now is the live one: the first-try view from the puzzle's solvers' first
     * attempts before it equals the one from the stored evidence. The monthly global-ratio snapshot is the statistical
     * repeat's one documented approximation (PredictionReconstructorTest), so it is pinned to the current table.
     */
    public function testAReconstructedRepeatAsOfNowIsTheLiveOne(): void
    {
        $this->pinGlobalRatioSnapshotToTheCurrentTable();
        $sideBySide = $this->getPlayerPrediction()->sideBySide(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        $live = $this->candidate()->forAddedTime(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, $sideBySide, new SolveConditions());
        self::assertNotNull($live[1] ?? null);

        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2340, new DateTimeImmutable(TestClock::FROZEN_NOW));
        /** @var PredictionReconstructor $reconstructor */
        $reconstructor = self::getContainer()->get(PredictionReconstructor::class);
        $reconstructed = $reconstructor->reconstructSideBySide(PlayerFixture::PLAYER_REGULAR, [$timeId])[$timeId] ?? null;

        self::assertNotNull($reconstructed?->skillRepeat?->result);
        self::assertEquals($live[1]->result, $reconstructed->skillRepeat->result);
    }

    /**
     * The backfill writes a v8 row for every repeat with a v7 one, and then lists nobody: nothing is relisted forever.
     */
    public function testTheBackfillWritesTheV8RowsAndThenListsNobody(): void
    {
        $timeId = $this->persistSoloTime(PuzzleFixture::PUZZLE_500_02, 2400, new DateTimeImmutable(TestClock::FROZEN_NOW)->modify('-2 days'));
        $this->backfill(recompute: false);

        $v8 = $this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::REPEAT_SKILL_VERSION);
        self::assertNotFalse($v8);
        self::assertSame('reconstructed', $v8['source']);
        self::assertSame([ShownPredictionModel::REPEAT_SKILL_VERSION, 'reconstructed', $v8['predicted_seconds']], $this->shownColumns($timeId));

        // A repeat with v7's row only (written before the v8 model): listed until its v8 row is there
        $this->db()->executeStatement('DELETE FROM solving_time_prediction WHERE predictor = :candidate AND model_version = :version', ['candidate' => 'candidate', 'version' => CandidatePredictionCalculator::REPEAT_SKILL_VERSION]);
        self::assertContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        $this->backfill(recompute: false);
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        self::assertSame([ShownPredictionModel::REPEAT_SKILL_VERSION, 'reconstructed', $v8['predicted_seconds']], $this->shownColumns($timeId), 'The shown prediction stays frozen');
    }

    /**
     * Until a fit carries the v8 repeat model (the deploy, before the first fit with it) v8 shows v7's repeats - labelled
     * 7, what they are - and nothing lists v8 rows.
     */
    public function testAFitWithoutTheV8RepeatModelShowsV7sRepeats(): void
    {
        /** @var PredictionModelParametersProvider $provider */
        $provider = self::getContainer()->get(PredictionModelParametersProvider::class);
        $fit = $provider->candidate();
        self::assertNotNull($fit);
        $this->db()->executeStatement("UPDATE prediction_model_fit SET parameters = parameters - 'repeat_skill' WHERE model_version = :version", ['version' => CandidatePredictionCalculator::MODEL_VERSION]);
        $this->resetReaders();

        self::assertFalse($provider->candidateHasSkillRepeats());
        /** @var ReconstructionScopeProvider $scopes */
        $scopes = self::getContainer()->get(ReconstructionScopeProvider::class);
        self::assertSame(ShownPredictionModel::V7, $scopes->current()->shown);

        $shown = $this->getPlayerPrediction()->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02);
        self::assertNotNull($shown);
        self::assertStringStartsWith('w|', (string) $shown->windowBucket);

        $timeId = $this->addSoloTime(PuzzleFixture::PUZZLE_500_02, '00:39:00');
        self::assertSame([ShownPredictionModel::CANDIDATE_VERSION, 'live', $shown->predictedSeconds], $this->shownColumns($timeId));
        self::assertFalse($this->sideRow($timeId, 'candidate', CandidatePredictionCalculator::REPEAT_SKILL_VERSION));

        // The backfill writes no v8 row either, and lists the player no more after it (no v8 row is missing)
        $this->backfill(recompute: false);
        self::assertNotContains(PlayerFixture::PLAYER_REGULAR, $this->pending());
        self::assertEquals(0, $this->db()->fetchOne('SELECT count(*) FROM solving_time_prediction WHERE predictor = :candidate AND model_version = :version', ['candidate' => 'candidate', 'version' => CandidatePredictionCalculator::REPEAT_SKILL_VERSION]), 'No v8 row anywhere');
    }

    private function pinGlobalRatioSnapshotToTheCurrentTable(): void
    {
        /** @var list<array{pieces_count: int, from_attempt: int, gap_bucket: string, median_ratio: float}> $rows */
        $rows = $this->db()->fetchAllAssociative('SELECT pieces_count, from_attempt, gap_bucket, median_ratio FROM global_improvement_ratio');
        $snapshot = [];

        foreach ($rows as $row) {
            $snapshot[$row['pieces_count']][$row['from_attempt']][$row['gap_bucket']] = (float) $row['median_ratio'];
        }

        /** @var CacheInterface $cache */
        $cache = self::getContainer()->get('global_improvement_ratio_snapshot_cache');
        $cache->get('global_ratios_before_' . new DateTimeImmutable(TestClock::FROZEN_NOW)->format('Y-m'), static fn (): array => $snapshot);
    }

    /**
     * @return list<string>
     */
    private function pending(): array
    {
        /** @var GetPlayersWithPendingPredictions $query */
        $query = self::getContainer()->get(GetPlayersWithPendingPredictions::class);
        /** @var PredictionModelParametersProvider $provider */
        $provider = self::getContainer()->get(PredictionModelParametersProvider::class);

        return $query->all(null, withSideRows: true, withCandidateRows: true, withSkillRepeatRows: $provider->candidateHasSkillRepeats());
    }
}
