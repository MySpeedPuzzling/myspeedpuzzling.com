<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidateModelFitter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\RepeatHistory;
use SpeedPuzzling\Web\Value\CandidateFeatures;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use SpeedPuzzling\Web\Value\PiecesGroup;
use SpeedPuzzling\Web\Value\RepeatCorrectionInputs;
use SpeedPuzzling\Web\Value\RepeatCorrectionModel;

/**
 * v9's repeat correction (README "Candidate v9"): the term math, the fit recovering planted coefficients and offsets
 * from a synthetic window, the switches, and v8's model left exactly as it was.
 */
final class RepeatCorrectionModelTest extends TestCase
{
    private const float WINDOW_END = 1_800_000_000.0;

    public static function model(): RepeatCorrectionModel
    {
        return new RepeatCorrectionModel(
            [RepeatCorrectionModel::INTERCEPT => 0.012, RepeatCorrectionModel::ATTEMPTS => -0.021, RepeatCorrectionModel::DAYS => 0.004, RepeatCorrectionModel::SOLO => -0.006, RepeatCorrectionModel::GROUP => 0.003],
            ['x|c1|pieces_500|g1_2y' => 0.017],
            ['brand-a' => -0.031],
            [0.05, 0.08, 0.12],
            0.69,
            0.0039,
            ['1_3m' => 0.0006, '3_12m' => 0.0012, '1_2y' => 0.0029, 'gt2y' => 0.0058],
            ['x|glt30d' => [-1.29, -0.63, 0.7, 1.36], 'x' => [-1.24, -0.65, 0.68, 1.31]],
        );
    }

    public function testTheShiftAddsEveryTermTheBucketAndTheBrand(): void
    {
        $inputs = new RepeatCorrectionInputs(3, 400, 120, 9, 'brand-a', 0.07, PiecesGroup::FiveHundred, 0.0, 0.0);
        // 400 days: past FADE_FROM_DAYS, so (730 - 400) / 365 of the correction
        $expected = (0.012 - 0.021 * log(4) + 0.004 * log(401) - 0.006 * log(121) + 0.003 * log(10) + 0.017 - 0.031) * (330 / 365);

        self::assertSame('x|c1|pieces_500|g1_2y', RepeatCorrectionModel::bucketKey($inputs, [0.05, 0.08, 0.12]));
        self::assertEqualsWithDelta($expected, self::model()->shift($inputs), 1e-12);

        $secret = new RepeatCorrectionInputs(3, 10, 120, 9, null, 0.2, PiecesGroup::Thousand, 0.0, 0.0);
        self::assertEqualsWithDelta(0.012 - 0.021 * log(4) + 0.004 * log(11) - 0.006 * log(121) + 0.003 * log(10), self::model()->shift($secret), 1e-12, 'No brand, a bucket without an offset');
    }

    public function testLongGapsFadeToV8(): void
    {
        self::assertSame(1.0, RepeatCorrectionModel::fadeFor(0));
        self::assertSame(1.0, RepeatCorrectionModel::fadeFor(RepeatCorrectionModel::FADE_FROM_DAYS));
        self::assertEqualsWithDelta(0.5, RepeatCorrectionModel::fadeFor(547), 0.002);
        self::assertSame(0.0, RepeatCorrectionModel::fadeFor(RepeatCorrectionModel::FADE_TO_DAYS));
        self::assertSame(0.0, RepeatCorrectionModel::fadeFor(3000));

        $longGap = new RepeatCorrectionInputs(3, 900, 120, 9, 'brand-a', 0.07, PiecesGroup::FiveHundred, 0.0, 0.0);
        self::assertSame(0.0, self::model()->shift($longGap), 'Past FADE_TO_DAYS a repeat is exactly v8\'s');
    }

    public function testTheCorrectedRepeatMovesV8sCentreAndHasItsOwnWindow(): void
    {
        $calculator = new CandidatePredictionCalculator();
        $v8 = new TimePredictionResult(3000, 2800, 3200, 0.0, true, personalSolveCount: 2, predictedAttemptNumber: 3, lastTimeSeconds: 3100);
        $inputs = new RepeatCorrectionInputs(2, 45, 300, 0, null, 0.06, PiecesGroup::FiveHundred, 0.0, 0.0);
        $parameters = CandidateModelParameters::defaults()->with(repeatCorrection: self::model());

        $v9 = $calculator->correctedRepeat($v8, $inputs, $parameters);

        self::assertNotNull($v9);
        self::assertSame((int) round(3000 * exp(self::model()->shift($inputs))), $v9->predictedSeconds);
        self::assertSame('x|c1|pieces_500|g1_3m', $v9->windowBucket);
        self::assertSame([2, 3, 3100], [$v9->personalSolveCount, $v9->predictedAttemptNumber, $v9->lastTimeSeconds]);
        self::assertLessThan($v9->predictedSeconds, $v9->rangeLowSeconds);
        self::assertGreaterThan($v9->predictedSeconds, $v9->rangeHighSeconds);
        self::assertNull($calculator->correctedRepeat($v8, $inputs, CandidateModelParameters::defaults()), 'A fit without the v9 model');
    }

    public function testItRoundTripsInTheCandidatesFit(): void
    {
        $parameters = CandidateModelParameters::defaults()->with(repeatSkill: ShownModelV8Test::repeatSkill(), repeatCorrection: self::model());
        $json = json_decode(json_encode($parameters->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        self::assertEquals(self::model(), CandidateModelParameters::fromArray($json)->repeatCorrection);
        self::assertNull(CandidateModelParameters::fromArray(CandidateModelParameters::defaults()->toArray())->repeatCorrection, 'A fit from before it');
    }

    public function testTheFitRecoversThePlantedTermsAndOffsets(): void
    {
        [$history, $shifts] = self::syntheticWindow();
        $parameters = CandidateModelParameters::defaults()->with(repeatSkill: ShownModelV8Test::repeatSkill());

        [$fitted, $summary] = new CandidateModelFitter()->fitRepeatCorrection($history, $shifts, $parameters, CandidateFeatures::kept(), self::WINDOW_END);
        $model = $fitted->repeatCorrection;

        self::assertNotNull($model);
        self::assertSame($parameters->repeatSkill, $fitted->repeatSkill, "v8's model is left exactly as it was");
        self::assertEqualsWithDelta(-0.03, $model->coefficients[RepeatCorrectionModel::ATTEMPTS], 0.006);
        self::assertEqualsWithDelta(0.008, $model->coefficients[RepeatCorrectionModel::DAYS], 0.003);
        self::assertEqualsWithDelta(-0.01, $model->coefficients[RepeatCorrectionModel::SOLO], 0.003);
        self::assertEqualsWithDelta(0.006, $model->coefficients[RepeatCorrectionModel::GROUP], 0.003);
        self::assertEqualsWithDelta(0.05, $model->brandOffsets['brand-slow'] ?? 0.0, 0.012);
        self::assertEqualsWithDelta(-0.04, $model->brandOffsets['brand-fast'] ?? 0.0, 0.012);
        self::assertEqualsWithDelta(0.0, $model->brandOffsets['brand-plain'] ?? 0.0, 0.012);
        self::assertSame(count($shifts), $summary['repeat_correction_samples']);

        // What it predicts is the planted correction, within the noise's reach
        $error = 0.0;

        foreach ($shifts as $r => $shift) {
            $error += abs($model->shift($history->correctionInputs($r)) - self::planted($history, $r) * RepeatCorrectionModel::fadeFor($history->gapDays[$r]));
        }

        self::assertLessThan(0.01, $error / count($shifts));
        self::assertNotSame([], $model->quantiles, 'Its own window');
        self::assertGreaterThan(0.0, $model->sigma(0.07, 'lt30d'));
    }

    public function testASwitchedOffPartAddsNothing(): void
    {
        [$history, $shifts] = self::syntheticWindow();
        $parameters = CandidateModelParameters::defaults()->with(repeatSkill: ShownModelV8Test::repeatSkill());
        $fitter = new CandidateModelFitter();

        $model = $fitter->fitRepeatCorrection($history, $shifts, $parameters, CandidateFeatures::without(['v9_brand', 'v9_volume', 'v9_bucket']), self::WINDOW_END)[0]->repeatCorrection;

        self::assertNotNull($model);
        self::assertSame([RepeatCorrectionModel::INTERCEPT, RepeatCorrectionModel::ATTEMPTS, RepeatCorrectionModel::DAYS], array_keys($model->coefficients));
        self::assertSame([], $model->brandOffsets);
        self::assertSame([], $model->bucketOffsets);

        $flat = $fitter->fitRepeatCorrection($history, $shifts, $parameters, CandidateFeatures::without(['v9_recency']), self::WINDOW_END)[1];
        self::assertSame('flat', $flat['repeat_correction_recency']);

        $tooFew = $fitter->fitRepeatCorrection($history, array_slice($shifts, 0, 100, true), $parameters, CandidateFeatures::kept(), self::WINDOW_END)[0];
        self::assertNull($tooFew->repeatCorrection, 'Not enough repeats');
    }

    public function testV10FitsThePlayerTermsAndV9NeverDoes(): void
    {
        [$history, $shifts] = self::syntheticWindow(withPlayerTerms: true);
        $parameters = CandidateModelParameters::defaults()->with(repeatSkill: ShownModelV8Test::repeatSkill());
        $fitter = new CandidateModelFitter();

        [$v9, $v9Summary] = $fitter->fitRepeatCorrection($history, $shifts, $parameters, CandidateFeatures::kept(), self::WINDOW_END);
        [$v10, $v10Summary] = $fitter->fitRepeatCorrection($history, $shifts, $v9, CandidateFeatures::kept(), self::WINDOW_END, playerTerms: true);

        self::assertNotNull($v9->repeatCorrection);
        self::assertArrayNotHasKey(RepeatCorrectionModel::BIAS, $v9->repeatCorrection->coefficients, "v9's correction never has the player terms");
        self::assertArrayNotHasKey(RepeatCorrectionModel::LONG, $v9->repeatCorrection->coefficients);
        self::assertNull($v9->repeatCorrectionV10);

        $model = $v10->repeatCorrectionV10;
        self::assertNotNull($model);
        self::assertSame($v9->repeatCorrection, $v10->repeatCorrection, "v10's fit leaves v9's model exactly as it was");
        self::assertEqualsWithDelta(0.4, $model->coefficients[RepeatCorrectionModel::BIAS], 0.05);
        self::assertEqualsWithDelta(0.1, $model->coefficients[RepeatCorrectionModel::LONG], 0.02);
        self::assertEqualsWithDelta(-0.03, $model->coefficients[RepeatCorrectionModel::ATTEMPTS], 0.006);
        self::assertArrayHasKey('repeat_correction_terms', $v9Summary);
        self::assertArrayHasKey('repeat_correction_v10_terms', $v10Summary);
        self::assertArrayNotHasKey('repeat_correction_terms', $v10Summary, "v10's summary never overwrites v9's keys");

        $withoutLong = $fitter->fitRepeatCorrection($history, $shifts, $v9, CandidateFeatures::without(['v10_long']), self::WINDOW_END, playerTerms: true)[0]->repeatCorrectionV10;
        self::assertNotNull($withoutLong);
        self::assertArrayNotHasKey(RepeatCorrectionModel::LONG, $withoutLong->coefficients, 'A switched-off player term adds nothing');

        $inputs = new RepeatCorrectionInputs(2, 200, 300, 0, null, 0.06, PiecesGroup::FiveHundred, 0.1, -0.2);
        self::assertEqualsWithDelta(
            ($model->coefficients[RepeatCorrectionModel::BIAS] * 0.1 - $model->coefficients[RepeatCorrectionModel::LONG] * 0.2 * log(1 + 200 / 30)),
            $model->shift($inputs) - $model->shift(new RepeatCorrectionInputs(2, 200, 300, 0, null, 0.06, PiecesGroup::FiveHundred, 0.0, 0.0)),
            1e-12,
        );
        $v8 = new TimePredictionResult(3000, 2800, 3200, 0.0, true);
        self::assertSame((int) round(3000 * exp($model->shift($inputs))), new CandidatePredictionCalculator()->playerCorrectedRepeat($v8, $inputs, $v10)?->predictedSeconds);
        self::assertNull(new CandidatePredictionCalculator()->playerCorrectedRepeat($v8, $inputs, $v9), 'A fit without the v10 model');
    }

    public function testCountBeforeIsStrict(): void
    {
        self::assertSame(0, RepeatHistory::countBefore([], 5.0));
        self::assertSame(2, RepeatHistory::countBefore([1.0, 2.0, 5.0, 7.0], 5.0));
        self::assertSame(4, RepeatHistory::countBefore([1.0, 2.0, 5.0, 7.0], 8.0));
    }

    private static function planted(RepeatHistory $history, int $r): float
    {
        $inputs = $history->correctionInputs($r);
        $brand = $inputs->brandId !== null ? (['brand-slow' => 0.05, 'brand-fast' => -0.04][$inputs->brandId] ?? 0.0) : 0.0;

        return 0.02 - 0.03 * log(1 + $inputs->previousSolves) + 0.008 * log(1 + $inputs->gapDays) - 0.01 * log(1 + $inputs->soloSolves) + 0.006 * log(1 + $inputs->groupSolves) + $brand
            + 0.4 * $inputs->bias + 0.1 * $inputs->longMiss * log(1 + $inputs->gapDays / 30);
    }

    /**
     * @return array{0: RepeatHistory, 1: array<int, float>}
     */
    private static function syntheticWindow(bool $withPlayerTerms = false): array
    {
        $history = new RepeatHistory();
        $history->brands = ['brand-slow', 'brand-fast', 'brand-plain'];
        $shifts = [];

        // A seeded generator: every input independent of the others
        $random = new Randomizer(new Mt19937(20261212));
        $uniform = static fn (): float => $random->getFloat(0.0, 1.0);

        for ($r = 0; $r < 6000; $r++) {
            $history->solved[] = self::WINDOW_END - 86400.0 * $random->getInt(0, 359);
            $history->predicted[] = $random->getInt(2000, 5000);
            $history->spread[] = 0.03 + 0.1 * $uniform();
            $history->group[] = [PiecesGroup::UpTo300, PiecesGroup::FiveHundred, PiecesGroup::Thousand][$random->getInt(0, 2)];
            $history->gapDays[] = $random->getInt(0, 900);
            $history->player[] = 'player-' . $random->getInt(0, 39);
            $history->puzzle[] = 'puzzle-' . $r;
            $history->pieces[] = 500;
            $history->tracked[] = $history->solved[$r];
            $history->previousSolves[] = $random->getInt(1, 6);
            $history->previousSolved[] = null;
            $history->soloSolves[] = $random->getInt(0, 800);
            $history->groupSolves[] = $random->getInt(0, 60);
            $history->brand[] = $random->getInt(-1, 2);

            if ($withPlayerTerms) {
                $history->bias[] = 0.3 * ($uniform() - 0.5);
                $history->longMiss[] = 0.3 * ($uniform() - 0.5);
            }

            $shifts[$r] = 0.1 * ($uniform() - 0.5);
            // A few percent of noise and an outlier now and then
            $noise = 0.04 * ($uniform() + $uniform() + $uniform() - 1.5) + ($uniform() < 0.005 ? 0.8 : 0.0);
            $history->seconds[] = (int) round($history->predicted[$r] * exp($shifts[$r] + self::planted($history, $r) + $noise));
        }

        return [$history, $shifts];
    }
}
