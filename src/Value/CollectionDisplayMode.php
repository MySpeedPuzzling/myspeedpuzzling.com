<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a signed-in viewer sees next to every item of a collection page
 * (system or custom, own or somebody else's public one): nothing, or their own
 * times on each puzzle. Persisted per player, applied to every collection page
 * they open. A member's personal time estimate on each row does not depend on it
 * (docs/features/insights/estimates.md) - it follows the time-predictions switch.
 */
enum CollectionDisplayMode: string
{
    case Off = 'off';
    case Times = 'times';
    /**
     * Retired 2026-12-10: "My times + predictions" showed a prediction pill, which the personal estimate line
     * replaced at the Insights launch, so it looked exactly like "My times". Kept only so the players who picked it
     * still load (the entity's column) - read as {@see self::Times} through {@see self::effective()}, never offered.
     */
    case TimesPredictions = 'times_predictions';

    public function effective(): self
    {
        return $this === self::TimesPredictions ? self::Times : $this;
    }

    public function showsTimes(): bool
    {
        return $this->effective() !== self::Off;
    }
}
