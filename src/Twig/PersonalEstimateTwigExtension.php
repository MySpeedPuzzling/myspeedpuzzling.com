<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Results\PersonalEstimate;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\EstimateTime;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `estimate|estimate_time` → the personal (or a line-up's, docs/features/pair-team-predictions/README.md) estimate's time as shown ("55min", "3h 10min" - EstimateTime's rounding, in
 * the site's compact format); the templates put "≈" in front (docs/features/insights/estimates.md). A bare number of
 * seconds an estimate is made of (Insights "How you do together": what the paces predict) reads the same way, without a
 * window to respect. Its windows go
 * through prediction_window_range like every other window: `estimate.window|prediction_window_range`.
 */
final class PersonalEstimateTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PuzzlingTimeFormatter $timeFormatter,
    ) {
    }

    /**
     * @return array<TwigFilter>
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('estimate_time', $this->time(...)),
        ];
    }

    public function time(PersonalEstimate|LineUpEstimate|int $estimate): string
    {
        $seconds = is_int($estimate) ? EstimateTime::rounded($estimate) : $estimate->roundedSeconds();

        return $this->timeFormatter->compactTime($seconds);
    }
}
