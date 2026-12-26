<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which time of a subject on a puzzle is compared ("Which try", members, docs/features/player-comparison.md): the fastest,
 * the first try, the second or third one, or the fastest without the first. The other filters apply before it is picked:
 * the fastest is the fastest within them - only the number of a try counts every valid time, whatever the period.
 */
enum ComparisonTimes: string
{
    case Best = 'best';
    case FirstTries = 'first';
    case SecondTries = 'second';
    case ThirdTries = 'third';
    case Repeats = 'repeats';

    /**
     * The place of a time among all tries decides, so they are numbered before the period drops any (GetComparisonResults)
     */
    public function needsNumbers(): bool
    {
        return match ($this) {
            self::Best, self::FirstTries => false,
            self::SecondTries, self::ThirdTries, self::Repeats => true,
        };
    }

    /**
     * A translation key: the name of the choice in the filter and on its pill
     */
    public function label(): string
    {
        return $this === self::FirstTries ? 'first_attempt' : 'comparison.times.' . $this->value;
    }
}
