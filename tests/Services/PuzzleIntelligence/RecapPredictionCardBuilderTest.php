<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\RecapPredictionCard;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapPredictionCardBuilder;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\DifficultySource;
use SpeedPuzzling\Web\Value\PaceSource;
use SpeedPuzzling\Web\Value\PredictionBasis;
use SpeedPuzzling\Web\Value\PredictionWindow;
use SpeedPuzzling\Web\Value\RecapPredictionOutcome;
use SpeedPuzzling\Web\Value\ShownPredictionModel;

final class RecapPredictionCardBuilderTest extends TestCase
{
    private RecapPredictionCardBuilder $builder;

    protected function setUp(): void
    {
        $timeFormatter = new PuzzlingTimeFormatter();
        $this->builder = new RecapPredictionCardBuilder(new PredictionWindowFormatter($timeFormatter), $timeFormatter);
    }

    public function testTheStrongBandSitsInsideTheBarAndTheDotIsClamped(): void
    {
        // 31-36 min window, 28-40 min 80 % range, a time far outside both
        [$left50, $width50, $left80, $width80, $dot] = RecapPredictionCardBuilder::bar(
            PredictionWindow::rounded(1860, 2160),
            PredictionWindow::rounded(1680, 2400),
            9000,
        );

        self::assertNotNull($left80);
        self::assertNotNull($width80);
        self::assertGreaterThanOrEqual($left80, $left50);
        self::assertLessThanOrEqual($left80 + $width80, $left50 + $width50);
        self::assertGreaterThan(0.0, $left80);
        self::assertLessThan(100.0, $left80 + $width80);
        self::assertSame(RecapPredictionCardBuilder::DOT_MAX, $dot);

        [, , , , $dot] = RecapPredictionCardBuilder::bar(PredictionWindow::rounded(1860, 2160), null, 10);
        self::assertSame(RecapPredictionCardBuilder::DOT_MIN, $dot);
    }

    public function testThe80RangeRoundedInsideTheWindowStillHoldsIt(): void
    {
        // Rounded on different grids the 80 % range can end inside the shown window: the scale holds both
        [$left50, $width50, $left80, $width80] = RecapPredictionCardBuilder::bar(
            PredictionWindow::rounded(1860, 2160),
            PredictionWindow::rounded(1900, 2100),
            2000,
        );

        self::assertNotNull($left80);
        self::assertNotNull($width80);
        self::assertGreaterThan(0.0, $left50);
        self::assertLessThan(100.0, $left50 + $width50);
    }

    public function testOutcomes(): void
    {
        $prediction = new TimePredictionResult(2040, 1860, 2160, 1.0);

        self::assertSame(RecapPredictionOutcome::Inside, $this->card($prediction, 2122)->outcome);
        self::assertSame(RecapPredictionOutcome::Ahead, $this->card($prediction, 1700)->outcome);
        $past = $this->card($prediction, 2203);
        self::assertSame(RecapPredictionOutcome::Past, $past->outcome);
        self::assertSame('43s', $past->marginText);
        self::assertSame('36 min', $past->highLabel);
        self::assertSame('31', $past->lowLabel);
        self::assertFalse($past->farPast);
        self::assertTrue($this->card($prediction, 3000)->farPast);
        self::assertSame(RecapPredictionOutcome::BackThen, $this->card($prediction, 3000, backDated: true)->outcome);
    }

    public function testBasisFollowsWhatThePredictionRestedOn(): void
    {
        $firstTry = new TimePredictionResult(2040, 1860, 2160, 1.0);

        self::assertSame(
            ['recap_prediction.basis.solves', ['%pieces%' => 500, '%count%' => 9]],
            RecapPredictionCardBuilder::basis($firstTry, new PredictionBasis(3, DifficultySource::Solves, 9, PaceSource::Own, 1.0), 500),
        );
        self::assertSame(
            ['recap_prediction.basis.shrunk_other_sizes', []],
            RecapPredictionCardBuilder::basis($firstTry, new PredictionBasis(3, DifficultySource::Shrunk, 2, PaceSource::Interpolated, 1.0), 500),
        );
        self::assertSame(
            ['recap_prediction.basis.general', []],
            RecapPredictionCardBuilder::basis($firstTry, PredictionBasis::none(), 500),
        );
        self::assertSame(
            ['recap_prediction.basis.personal', ['%count%' => 3]],
            RecapPredictionCardBuilder::basis(new TimePredictionResult(2040, 1860, 2160, 1.0, isPersonalized: true, personalSolveCount: 3, predictedAttemptNumber: 4), PredictionBasis::none(), 500),
        );
    }

    public function testOnlyTheCandidatesFirstTriesAreTuned(): void
    {
        $candidate = new PredictionBasis(ShownPredictionModel::CANDIDATE_VERSION, DifficultySource::Solves, 9, PaceSource::Own, 1.0);

        self::assertTrue($this->card(new TimePredictionResult(2040, 1860, 2160, 1.0), 2000, basis: $candidate)->tuned);
        self::assertFalse($this->card(new TimePredictionResult(2040, 1860, 2160, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2), 2000, basis: $candidate)->tuned);
        self::assertFalse($this->card(new TimePredictionResult(2040, 1860, 2160, 1.0), 2000, basis: new PredictionBasis(3, DifficultySource::Solves, 9, PaceSource::Own, 1.0))->tuned);
    }

    public function testAnUncalibratedWindowMakesNoHalfClaim(): void
    {
        $basis = new PredictionBasis(2, DifficultySource::Solves, 9, PaceSource::Own, 1.2);
        $labels = static fn (RecapPredictionCard $card): array => array_map(static fn ($fact): string => $fact->labelKey, $card->facts);

        self::assertSame(['recap_prediction.fact.harder'], $labels($this->card(new TimePredictionResult(2040, 1860, 2160, 1.2, calibratedWindow: false), 2000, basis: $basis)));
        self::assertSame(['recap_prediction.fact.harder', 'recap_prediction.fact.half'], $labels($this->card(new TimePredictionResult(2040, 1860, 2160, 1.2), 2000, basis: $basis)));
    }

    private function card(TimePredictionResult $prediction, int $time, bool $backDated = false, null|PredictionBasis $basis = null): RecapPredictionCard
    {
        return $this->builder->build($prediction, $time, 500, $backDated, $basis ?? PredictionBasis::none());
    }
}
