<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidateModelFitter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Model\CandidatePredictionCalculator;
use SpeedPuzzling\Web\Value\CandidateModelParameters;
use SpeedPuzzling\Web\Value\PiecesGroup;
use SpeedPuzzling\Web\Value\RepeatSkillModel;

final class RepeatSkillModelTest extends TestCase
{
    public function testTheGapBucketsSplitV7sLastOneInTwo(): void
    {
        self::assertSame('lt30d', RepeatSkillModel::gapBucket(29));
        self::assertSame('1_3m', RepeatSkillModel::gapBucket(30));
        self::assertSame('3_12m', RepeatSkillModel::gapBucket(364));
        self::assertSame('1_2y', RepeatSkillModel::gapBucket(365));
        self::assertSame('1_2y', RepeatSkillModel::gapBucket(729));
        self::assertSame('gt2y', RepeatSkillModel::gapBucket(730));
        self::assertSame(RepeatSkillModel::FIRST, RepeatSkillModel::attemptGroup(1));
        self::assertSame(RepeatSkillModel::LATER, RepeatSkillModel::attemptGroup(2));
    }

    public function testTheCentreMovesTowardTheFirstTryViewMoreTheLongerTheGap(): void
    {
        $model = ShownModelV8Test::repeatSkill();
        $g = RepeatSkillModel::gapFeature(400);
        [$c0, $c1, $b0, $b1] = $model->coefficients[RepeatSkillModel::FIRST];

        self::assertEqualsWithDelta($c0 + $c1 * $g + ($b0 + $b1 * $g) * -0.3, $model->shift(-0.3, 400, 1), 1e-12);
        self::assertGreaterThan($model->weight(10, 1), $model->weight(400, 1));
        self::assertGreaterThan($model->weight(400, 1), $model->weight(1000, 1));
        self::assertSame(0.7, RepeatSkillModel::difference(2.0, 0.5), 'Clipped');

        $unclamped = new RepeatSkillModel([RepeatSkillModel::FIRST => [0.0, 0.0, 0.9, 0.5]], 0.0, 0.0, [], [0.05, 0.08, 0.12], []);
        self::assertSame(1.0, $unclamped->weight(3000, 1), 'Never past the first-try view');
        self::assertNull($unclamped->shift(0.1, 100, 3), 'No coefficients for later repeats');
    }

    public function testItRoundTripsInTheCandidatesFit(): void
    {
        $parameters = CandidateModelParameters::defaults()->with(repeatSkill: ShownModelV8Test::repeatSkill());
        $json = json_decode(json_encode($parameters->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        $restored = CandidateModelParameters::fromArray($json);

        self::assertEquals(ShownModelV8Test::repeatSkill(), $restored->repeatSkill);
        self::assertNull(CandidateModelParameters::fromArray(CandidateModelParameters::defaults()->toArray())->repeatSkill, 'A fit from before it');
    }

    public function testWithoutAFirstTryViewARepeatIsV7s(): void
    {
        $calculator = new CandidatePredictionCalculator();
        $parameters = CandidateModelParameters::defaults()->with(repeatGapOffsets: ['gt12m' => 0.05], repeatSkill: ShownModelV8Test::repeatSkill());
        $shown = new TimePredictionResult(3000, 2800, 3200, 0.0, true, personalSolveCount: 1);

        self::assertEquals(
            $calculator->repeatWindow($shown, 0.07, PiecesGroup::FiveHundred, 500, $parameters),
            $calculator->skillRepeat($shown, null, 0.07, PiecesGroup::FiveHundred, 500, 1, $parameters),
        );
        self::assertNull($calculator->skillRepeat($shown, null, 0.07, PiecesGroup::FiveHundred, 500, 1, CandidateModelParameters::defaults()));

        $view = new TimePredictionResult(2400, 2200, 2600, 1.0, false);
        $skill = $calculator->skillRepeat($shown, $view, 0.07, PiecesGroup::FiveHundred, 500, 1, $parameters);
        $shift = ShownModelV8Test::repeatSkill()->shift(log(2400 / 3000), 500, 1);
        self::assertNotNull($skill);
        self::assertNotNull($shift);
        self::assertSame((int) round(3000 * exp($shift)), $skill->predictedSeconds);
        self::assertSame('x|c1|pieces_500|g1_2y', $skill->windowBucket);
        self::assertLessThan($skill->predictedSeconds, $skill->rangeLowSeconds + 1);
        self::assertGreaterThan($skill->predictedSeconds, $skill->rangeHighSeconds);
    }

    public function testTheRobustFitRecoversTheCoefficientsDespiteOutliers(): void
    {
        $design = [];
        $targets = [];

        for ($n = 0; $n < 2000; $n++) {
            $g = ($n % 50) / 10.0;
            $d = (($n * 7919) % 101) / 100.0 - 0.5;
            $design[] = [1.0, $g, $d, $d * $g];
            $targets[] = -0.04 + 0.01 * $g + (0.2 + 0.1 * $g) * $d + ($n % 97 === 0 ? 0.9 : 0.0);
        }

        $beta = CandidateModelFitter::huber($design, $targets);

        self::assertEqualsWithDelta(-0.04, $beta[0], 0.005);
        self::assertEqualsWithDelta(0.01, $beta[1], 0.002);
        self::assertEqualsWithDelta(0.2, $beta[2], 0.01);
        self::assertEqualsWithDelta(0.1, $beta[3], 0.005);
    }
}
