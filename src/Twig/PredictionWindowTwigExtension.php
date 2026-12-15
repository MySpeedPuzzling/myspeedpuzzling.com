<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Services\PredictionWindowFormatter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PredictionZoneBarFactory;
use SpeedPuzzling\Web\Value\PredictionWindow;
use SpeedPuzzling\Web\Value\PredictionZones;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * How prediction windows are shown (PredictionWindow = the rounding, PredictionWindowFormatter = the text):
 * `prediction_window(prediction)` → the shown 50 % "likely" window of a TimePredictionResult,
 * `prediction_range80(prediction)` → the shown 80 % range, null when the prediction has none (stored before model v3),
 * `window|prediction_window_range` → "57–64 min",
 * `prediction_window_ranges(window, range80)` → both texts in one style, for where they sit together.
 * `prediction_zones(window, range80)` → the friendly zones (PredictionZones), `prediction_zone_bar(zones)` → their bar,
 * `seconds|prediction_limit(zones)` → one line of them in a sentence ("57 min", "1h 51min"), `prediction_pace(zones)` →
 * the likely window in the same style,
 * `prediction_record_bar()` → the bar without numbers, under the dots of "Why?".
 */
final class PredictionWindowTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PredictionWindowFormatter $formatter,
        readonly private PredictionZoneBarFactory $zoneBarFactory,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('prediction_window', self::windowOf(...)),
            new TwigFunction('prediction_range80', self::range80Of(...)),
            new TwigFunction('prediction_window_ranges', $this->formatter->ranges(...)),
            new TwigFunction('prediction_pace', fn (PredictionZones $zones): string => $this->formatter->range($zones->window, PredictionWindowFormatter::inMinutes($zones))),
            new TwigFunction('prediction_zones', PredictionZones::of(...)),
            new TwigFunction('prediction_zone_bar', $this->zoneBarFactory->create(...)),
            new TwigFunction('prediction_record_bar', PredictionZoneBarFactory::withoutNumbers(...)),
        ];
    }

    /**
     * @return array<TwigFilter>
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('prediction_window_range', $this->formatter->range(...)),
            new TwigFilter('prediction_limit', $this->formatter->limit(...)),
        ];
    }

    public static function windowOf(TimePredictionResult $prediction): PredictionWindow
    {
        return PredictionWindow::rounded(
            $prediction->rangeLowSeconds,
            $prediction->rangeHighSeconds,
            $prediction->predictedSeconds,
        );
    }

    public static function range80Of(TimePredictionResult $prediction): null|PredictionWindow
    {
        if ($prediction->range80LowSeconds === null || $prediction->range80HighSeconds === null) {
            return null;
        }

        return PredictionWindow::rounded(
            $prediction->range80LowSeconds,
            $prediction->range80HighSeconds,
            $prediction->predictedSeconds,
        );
    }
}
