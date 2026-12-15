<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use JsonException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use ReflectionProperty;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidateFitProgress;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidateModelFitter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\RepeatHistory;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecentPuzzleTimes;
use SpeedPuzzling\Web\Value\CandidateFeatures;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use SpeedPuzzling\Web\Value\PiecesGroup;
use SpeedPuzzling\Web\Value\RepeatRefinementInputs;
use SpeedPuzzling\Web\Value\RepeatRefinementModel;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use TypeError;

/**
 * v11's refinement of v10's repeat (README "Candidate v11"): the term math, the fit recovering planted coefficients per
 * gap group from a synthetic window, the switches, and v10's model left exactly as it was.
 */
final class RepeatRefinementModelTest extends TestCase
{
    private const float WINDOW_END = 1_800_000_000.0;

    private const array PLANTED = [
        'lt30d' => [RepeatRefinementModel::INTERCEPT => -0.05, RepeatRefinementModel::DAYS => 0.015, RepeatRefinementModel::RECENT => 0.4, RepeatRefinementModel::RECENT_FAST => 0.0, RepeatRefinementModel::PACE => -0.04, RepeatRefinementModel::CLOSE => 0.01],
        '30_59d' => [RepeatRefinementModel::INTERCEPT => 0.02, RepeatRefinementModel::DAYS => 0.0, RepeatRefinementModel::RECENT => 0.2, RepeatRefinementModel::RECENT_FAST => 0.2, RepeatRefinementModel::PACE => -0.03, RepeatRefinementModel::CLOSE => 0.02],
        '60d' => [RepeatRefinementModel::INTERCEPT => 0.04, RepeatRefinementModel::DAYS => -0.01, RepeatRefinementModel::RECENT => 0.1, RepeatRefinementModel::RECENT_FAST => 0.4, RepeatRefinementModel::PACE => -0.02, RepeatRefinementModel::CLOSE => 0.0],
    ];

    public static function model(): RepeatRefinementModel
    {
        return new RepeatRefinementModel(
            self::PLANTED,
            [0.05, 0.08, 0.12],
            0.6,
            0.0035,
            ['1_3m' => 0.0006, '3_12m' => 0.0012, '1_2y' => 0.0029, 'gt2y' => 0.0058],
            ['x|glt30d' => [-1.29, -0.63, 0.7, 1.36], 'x' => [-1.24, -0.65, 0.68, 1.31]],
        );
    }

    public function testTheTerms(): void
    {
        $centre = log(3000);
        $terms = static fn (float $recentSeconds, null|float $previousGap, int $gapDays): array => RepeatRefinementModel::terms(new RepeatRefinementInputs(log($recentSeconds), $previousGap, 3500, $gapDays, 500, 0.07, PiecesGroup::FiveHundred), $centre);

        $plain = $terms(2700, 40.0, 10);
        self::assertEqualsWithDelta(log(0.9), $plain[RepeatRefinementModel::RECENT], 1e-12);
        self::assertEqualsWithDelta(log(0.9) - 0.08, $plain[RepeatRefinementModel::RECENT_FAST], 1e-12);
        self::assertEqualsWithDelta(log(11), $plain[RepeatRefinementModel::DAYS], 1e-12);
        self::assertEqualsWithDelta(log(7) - 1.9, $plain[RepeatRefinementModel::PACE], 1e-12, 'The pace of the statistical centre');
        self::assertSame(0.0, $plain[RepeatRefinementModel::CLOSE], 'The last two 40 days apart');

        self::assertSame(0.4, $terms(9000, 40.0, 10)[RepeatRefinementModel::RECENT], 'Clipped');
        self::assertSame(-0.4, $terms(900, 40.0, 10)[RepeatRefinementModel::RECENT]);
        self::assertSame(0.0, $terms(3300, 40.0, 10)[RepeatRefinementModel::RECENT_FAST], 'Recent times slower than the centre');
        self::assertSame(0.0, $terms(2700, null, 10)[RepeatRefinementModel::CLOSE], 'One earlier solve');

        // Two solves on one day, then: a week later their times count in full, after a long break not at all
        self::assertEqualsWithDelta(log(15), $terms(2700, 0.0, 7)[RepeatRefinementModel::CLOSE], 1e-12);
        self::assertEqualsWithDelta(log(0.9), $terms(2700, 0.0, 59)[RepeatRefinementModel::RECENT], 1e-12);
        self::assertEqualsWithDelta(0.0, $terms(2700, 0.0, 60)[RepeatRefinementModel::RECENT], 1e-12);
        self::assertEqualsWithDelta(0.0, $terms(2700, 0.0, 200)[RepeatRefinementModel::RECENT_FAST], 1e-12);
        // ... three days apart: partly; two weeks or one solve only: in full
        self::assertEqualsWithDelta(log(0.9) * log(4) / log(15), $terms(2700, 3.0, 200)[RepeatRefinementModel::RECENT], 1e-12);
        self::assertEqualsWithDelta(log(0.9), $terms(2700, 14.0, 200)[RepeatRefinementModel::RECENT], 1e-12);
        self::assertEqualsWithDelta(log(0.9), $terms(2700, null, 200)[RepeatRefinementModel::RECENT], 1e-12);
    }

    public function testTheRefinedRepeatMovesV10sCentreAndHasItsOwnWindow(): void
    {
        $calculator = new CandidatePredictionCalculator();
        $v10 = new TimePredictionResult(3000, 2800, 3200, 0.0, true, personalSolveCount: 2, predictedAttemptNumber: 3, lastTimeSeconds: 3100);
        $inputs = new RepeatRefinementInputs(log(2700), 5.0, 3100, 45, 500, 0.06, PiecesGroup::FiveHundred);
        $parameters = CandidateModelParameters::defaults()->with(repeatRefinement: self::model());
        $expected = 0.02 + 0.2 * log(0.9) + 0.2 * (log(0.9) - 0.08) - 0.03 * (log(6.2) - 1.9) + 0.02 * log(15 / 6);
        self::assertEqualsWithDelta($expected, self::model()->shift($inputs, log(3000)), 1e-12);

        $v11 = $calculator->refinedRepeat($v10, $inputs, $parameters);

        self::assertNotNull($v11);
        self::assertSame((int) round(3000 * exp($expected)), $v11->predictedSeconds);
        self::assertSame('x|c1|pieces_500|g1_3m', $v11->windowBucket);
        self::assertSame([2, 3, 3100], [$v11->personalSolveCount, $v11->predictedAttemptNumber, $v11->lastTimeSeconds]);
        self::assertLessThan($v11->predictedSeconds, $v11->rangeLowSeconds);
        self::assertGreaterThan($v11->predictedSeconds, $v11->rangeHighSeconds);
        self::assertNull($calculator->refinedRepeat($v10, $inputs, CandidateModelParameters::defaults()), 'A fit without the v11 model');
        self::assertSame(0.0, new RepeatRefinementModel(['lt30d' => self::PLANTED['lt30d']], [0.05, 0.08, 0.12])->shift($inputs, log(3000)), 'A gap group without coefficients is v10\'s');
    }

    public function testItRoundTripsInTheCandidatesFit(): void
    {
        $json = json_decode(json_encode(CandidateModelParameters::defaults()->with(repeatRefinement: self::model())->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        self::assertEquals(self::model(), CandidateModelParameters::fromArray($json)->repeatRefinement);
        self::assertNull(CandidateModelParameters::fromArray(CandidateModelParameters::defaults()->toArray())->repeatRefinement, 'A fit from before it');
        self::assertNull(RepeatRefinementModel::fromArray(['coefficients' => []]), 'No coefficients: no v11');
    }

    public function testTheFitRecoversThePlantedTermsOfEveryGapGroup(): void
    {
        [$history, $shifts, $v10] = self::syntheticWindow();
        $fitter = new CandidateModelFitter();

        [$fitted, $summary] = $fitter->fitRepeatRefinement($history, $shifts, $v10, CandidateFeatures::kept(), self::WINDOW_END);
        $model = $fitted->repeatRefinement;

        self::assertNotNull($model);
        self::assertSame($v10->repeatCorrectionV10, $fitted->repeatCorrectionV10, "v10's model is left exactly as it was");
        self::assertSame(RepeatRefinementModel::GAP_GROUPS, array_keys($model->coefficients));

        foreach (self::PLANTED as $group => $planted) {
            foreach ([RepeatRefinementModel::RECENT => 0.04, RepeatRefinementModel::RECENT_FAST => 0.06, RepeatRefinementModel::PACE => 0.01, RepeatRefinementModel::CLOSE => 0.006] as $term => $within) {
                self::assertEqualsWithDelta($planted[$term], $model->coefficients[$group][$term], $within, $group . ' ' . $term);
            }

            self::assertArrayHasKey('repeat_refinement_' . $group, $summary);
        }

        self::assertNotSame([], $model->quantiles, 'Its own window');
        self::assertGreaterThan(0.0, $model->sigma(0.07, 'lt30d'));

        $without = $fitter->fitRepeatRefinement($history, $shifts, $v10, CandidateFeatures::without(['v11_recent']), self::WINDOW_END)[0]->repeatRefinement;
        self::assertNotNull($without);
        self::assertSame([RepeatRefinementModel::INTERCEPT, RepeatRefinementModel::DAYS, RepeatRefinementModel::PACE, RepeatRefinementModel::CLOSE], array_keys($without->coefficients['60d']), 'A switched-off term is not fitted');

        self::assertNull($fitter->fitRepeatRefinement($history, array_slice($shifts, 0, 100, true), $v10, CandidateFeatures::kept(), self::WINDOW_END)[0]->repeatRefinement, 'Not enough repeats');
        self::assertNull($fitter->fitRepeatRefinement($history, $shifts, CandidateModelParameters::defaults(), CandidateFeatures::kept(), self::WINDOW_END)[0]->repeatRefinement, 'No v10 to refine');
    }

    /**
     * The daily fit is one transaction: a repeat model that throws is left out of it with a warning, the others stay.
     */
    public function testAFailingRefinementCostsOnlyItself(): void
    {
        [$history, $shifts] = self::syntheticWindow();
        $logs = new TestHandler();
        $fitter = new CandidateModelFitter(logger: new Logger('test', [$logs]));
        $whole = $fitter->fitRepeatModels(self::progress(), $history, $shifts, CandidateModelParameters::defaults()->with(repeatSkill: ShownModelV8Test::repeatSkill()));
        self::assertNotNull($whole->repeatRefinement);
        self::assertSame([], self::failures($logs));

        // Only v11 reads it, and its inputs take a number
        (new ReflectionProperty($history, 'recentLog'))->setValue($history, ['not a number', ...array_slice($history->recentLog, 1)]);
        $progress = self::progress();
        $fitted = $fitter->fitRepeatModels($progress, $history, $shifts, CandidateModelParameters::defaults()->with(repeatSkill: ShownModelV8Test::repeatSkill()));

        self::assertNull($fitted->repeatRefinement);
        self::assertEquals($whole->repeatCorrection, $fitted->repeatCorrection);
        self::assertEquals($whole->repeatCorrectionV10, $fitted->repeatCorrectionV10);
        self::assertSame(ShownPredictionModel::V10, ShownPredictionModel::V11->effective(true, true, $fitted->repeatCorrection !== null, $fitted->repeatCorrectionV10 !== null, false));
        self::assertArrayHasKey('repeat_refinement_failed', $progress->summary);
        self::assertSame([['repeat_refinement', TypeError::class]], self::failures($logs));
    }

    /**
     * A coefficient that is no number cannot be stored (json_encode): that model is left out, the fit is still storable.
     */
    public function testANumberThatCannotBeStoredIsNeverInTheFit(): void
    {
        [$history, $shifts] = self::syntheticWindow();
        $history->bias[0] = NAN;
        $logs = new TestHandler();
        $progress = self::progress();

        $fitted = new CandidateModelFitter(logger: new Logger('test', [$logs]))->fitRepeatModels($progress, $history, $shifts, CandidateModelParameters::defaults()->with(repeatSkill: ShownModelV8Test::repeatSkill()));

        self::assertNotNull($fitted->repeatCorrection, 'v9 has no bias');
        self::assertNull($fitted->repeatCorrectionV10);
        self::assertNull($fitted->repeatRefinement, 'Nothing to refine without v10');
        self::assertSame([['repeat_correction_v10', JsonException::class]], self::failures($logs));
        self::assertJson(json_encode($fitted->with(summary: $progress->summary)->toArray(), JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array{0: mixed, 1: string}> [the model left out, what it failed with]
     */
    private static function failures(TestHandler $logs): array
    {
        return array_values(array_map(static fn (LogRecord $record): array => [$record->context['model'], get_debug_type($record->context['exception'])], $logs->getRecords()));
    }

    private static function progress(): CandidateFitProgress
    {
        return new CandidateFitProgress(CandidateModelParameters::defaults(), CandidateFeatures::kept(), self::WINDOW_END - 365 * 86400.0, self::WINDOW_END);
    }

    public function testARepeatWithoutAnEarlierSolveLeftIsNoInput(): void
    {
        [$history] = self::syntheticWindow(10);
        self::assertNotNull($history->refinementInputs(0));
        $history->recentLog[0] = null;
        self::assertNull($history->refinementInputs(0));
    }

    public function testTheRecentTimes(): void
    {
        self::assertNull(RecentPuzzleTimes::recentLog([]));
        self::assertEqualsWithDelta(log(3000), RecentPuzzleTimes::recentLog([3000]), 1e-12);
        self::assertEqualsWithDelta((log(2000) + log(2500) + log(3000)) / 3, RecentPuzzleTimes::recentLog([9000, 2000, 2500, 3000]), 1e-12, 'The last three');
        self::assertNull(RecentPuzzleTimes::gapDays(null, 86400.0));
        self::assertSame(1.5, RecentPuzzleTimes::gapDays(86400.0, 216000.0));
        self::assertSame(1_785_542_400.0, RecentPuzzleTimes::epoch('2026-08-01 00:00:00'), 'The wall time');
    }

    /**
     * @return array{0: RepeatHistory, 1: array<int, float>, 2: CandidateModelParameters}
     */
    private static function syntheticWindow(int $repeats = 9000): array
    {
        $history = new RepeatHistory();
        $v10 = RepeatCorrectionModelTest::model();
        $planted = self::model();
        $shifts = [];
        $random = new Randomizer(new Mt19937(20261215));
        $uniform = static fn (): float => $random->getFloat(0.0, 1.0);

        for ($r = 0; $r < $repeats; $r++) {
            $history->solved[] = self::WINDOW_END - 86400.0 * $random->getInt(0, 359);
            $history->predicted[] = $random->getInt(2000, 6000);
            $history->spread[] = 0.03 + 0.1 * $uniform();
            $history->group[] = PiecesGroup::FiveHundred;
            $history->gapDays[] = [$random->getInt(0, 29), $random->getInt(30, 59), $random->getInt(60, 700)][$r % 3];
            $history->player[] = 'player-' . $random->getInt(0, 39);
            $history->puzzle[] = 'puzzle-' . $r;
            $history->pieces[] = 500;
            $history->tracked[] = $history->solved[$r];
            $history->previousSolves[] = 2;
            $history->previousSolved[] = null;
            $history->soloSolves[] = $random->getInt(0, 800);
            $history->groupSolves[] = $random->getInt(0, 60);
            $history->brand[] = -1;
            $history->bias[] = 0.0;
            $history->longMiss[] = 0.0;
            $shifts[$r] = 0.1 * ($uniform() - 0.5);
            $logCentre = log($history->predicted[$r]) + $shifts[$r] + $v10->shift($history->correctionInputs($r));
            $history->recentLog[] = $logCentre + 0.6 * ($uniform() - 0.5);
            $history->previousGap[] = 60.0 * $uniform() ** 2;
            $inputs = $history->refinementInputs($r);
            self::assertNotNull($inputs);
            $history->seconds[] = (int) round(exp($logCentre + $planted->shift($inputs, $logCentre) + 0.1 * ($uniform() - 0.5)));
        }

        return [$history, $shifts, CandidateModelParameters::defaults()->with(repeatCorrectionV10: $v10)];
    }
}
