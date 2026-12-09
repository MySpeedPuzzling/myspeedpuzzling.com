<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The eight "Puzzled" personalities (docs/features/puzzled-2026.md): each praises one habit of the year, read
 * from YearRecapPersonResults::sqlHabits(). The case order is the fixed tie order - when two habits rank equally high,
 * the earlier case wins (PersonalityCalculator). Never reorder the cases; a new one goes at the end.
 *
 * "The Polisher" (`perfectionist`, the share of solves that were not a 1st try) was the first case until Jan dropped
 * it on 2026-12-09: it rested on the "1st try" box, which many players never tick, so it mislabelled them. Removing it
 * kept the others' order. Nothing hydrates a stored value into this enum (the pick is computed on read), and an older
 * payload's `perfectionist` habit or count is simply never asked for (GetYearRecap).
 */
enum PuzzledPersonality: string
{
    case Weekender = 'weekender';
    case Explorer = 'explorer';
    case EventRegular = 'event_regular';
    case NoPeeking = 'no_peeking';
    case TeamPlayer = 'team_player';
    case Zen = 'zen';
    case Steady = 'steady';
    case Marathoner = 'marathoner';

    /**
     * The habit the personality is read from, as a short machine name (docs, the payload's `habits` keys = the case
     * values).
     */
    public function habit(): string
    {
        return match ($this) {
            self::Weekender => 'share_on_weekends',
            self::Explorer => 'brands_per_root_of_solves',
            self::EventRegular => 'share_at_events',
            self::NoPeeking => 'share_unboxed',
            self::TeamPlayer => 'share_in_pairs_and_teams',
            self::Zen => 'share_without_a_clock',
            self::Steady => 'active_months',
            self::Marathoner => 'share_of_1000_plus_pieces',
        };
    }

    /**
     * A habit the player does not have at all (ratio 0) ranks nobody: its percentile is 0, whatever the share of
     * players without it (otherwise "never at an event" would rank high in a year when most were not).
     */
    public function zeroRanksNobody(): bool
    {
        return match ($this) {
            self::EventRegular, self::TeamPlayer, self::Marathoner, self::Zen, self::NoPeeking => true,
            default => false,
        };
    }
}
