<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Results\PersonalEstimate;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\EstimateTime;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `estimate|estimate_time` → the personal (or a line-up's, docs/features/pair-team-predictions/README.md) estimate's time as shown ("55 min", "3 h 10 min" - EstimateTime's rounding, with
 * a space like the ranges beside it); the templates put "≈" in front (docs/features/insights/estimates.md). A bare number of
 * seconds an estimate is made of (Insights "How you do together": what the paces predict) reads the same way, without a
 * window to respect. Its windows go
 * through prediction_window_range like every other window: `estimate.window|prediction_window_range`.
 * `estimate|estimate_range` → what a place with room for one number shows: the likely range in its short form ("53–58 min",
 * "1:50–2:02 h" - PredictionWindowFormatter::compact()), the wider one for a rough line-up, and "≈ 55 min" for the typical
 * time of a size, which has no range (docs/features/insights/prediction-feel.md, decision 15).
 */
final class PersonalEstimateTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PuzzlingTimeFormatter $timeFormatter,
        readonly private PredictionWindowFormatter $windowFormatter,
    ) {
    }

    /**
     * @return array<TwigFilter>
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('estimate_time', $this->time(...)),
            new TwigFilter('estimate_range', $this->range(...)),
        ];
    }

    public function range(PersonalEstimate|LineUpEstimate $estimate): string
    {
        $window = $estimate instanceof LineUpEstimate && $estimate->rough ? $estimate->range80() : $estimate->window();

        return $window !== null ? $this->windowFormatter->compact($window) : "≈\u{00A0}" . $this->time($estimate);
    }

    public function time(PersonalEstimate|LineUpEstimate|int $estimate): string
    {
        $seconds = is_int($estimate) ? EstimateTime::rounded($estimate) : $estimate->roundedSeconds();

        return (string) preg_replace(['/ /', '/(?<=\d)(?=[a-z])/'], "\u{00A0}", $this->timeFormatter->compactTime($seconds));
    }
}
