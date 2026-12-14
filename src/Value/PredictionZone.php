<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where a time lands against its prediction (docs/features/insights/prediction-feel.md): only the fast side and the
 * player's own pace have a name on the bar - a slower time is never graded.
 */
enum PredictionZone: string
{
    case Wow = 'wow';
    case Great = 'great';
    case Pace = 'pace';
    // Slower than the likely window, still inside the 80 % range
    case Within = 'within';
    // Slower than the whole range
    case Long = 'long';

    public function hasName(): bool
    {
        return match ($this) {
            self::Wow, self::Great, self::Pace => true,
            self::Within, self::Long => false,
        };
    }

    /**
     * Faster than predicted or on the predicted pace
     */
    public function isOnPaceOrFaster(): bool
    {
        return $this->hasName();
    }
}
