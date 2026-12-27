<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How high the viewer's box on the puzzle's card is, one line or two (docs/features/puzzle-card.md "Two lines or one") -
 * the one rule for the list that opens the card and for the card itself, so nothing moves when the card arrives:
 * - a time of their own to predict the next try from (alone, with the picture, not waiting for verification): the next try
 *   stands under it, unless they switched the predictions off;
 * - no such time, but one together with somebody and one alone that waits for verification: the waiting one stands under it.
 */
enum PuzzleCardLines
{
    case One;
    case TwoWithPredictions;
    case Two;

    public const string SOLO = 'solo';
    public const string SOLO_UNBOXED = 'solo_unboxed';
    public const string SOLO_WAITING = 'solo_waiting';
    public const string GROUP = 'group';
    public const string GROUP_WAITING = 'group_waiting';

    /**
     * SELECT expression: what kind of a time the row of `$alias` (a puzzle_solving_time the player took part in) is, NULL
     * for a solve without a time
     */
    public static function sqlKindOfTime(string $alias): string
    {
        return "CASE WHEN {$alias}.seconds_to_solve IS NULL THEN NULL"
            . " WHEN {$alias}.puzzling_type <> 'solo' THEN CASE WHEN {$alias}.suspicious THEN '" . self::GROUP_WAITING . "' ELSE '" . self::GROUP . "' END"
            . " WHEN {$alias}.suspicious THEN '" . self::SOLO_WAITING . "'"
            . " WHEN {$alias}.unboxed THEN '" . self::SOLO_UNBOXED . "'"
            . " ELSE '" . self::SOLO . "' END";
    }

    /**
     * @param array<string, true> $kinds the kinds of times (sqlKindOfTime()) the player has on the puzzle
     */
    public static function of(array $kinds): self
    {
        return match (true) {
            isset($kinds[self::SOLO]) => self::TwoWithPredictions,
            isset($kinds[self::SOLO_UNBOXED]) => self::One,
            isset($kinds[self::GROUP], $kinds[self::SOLO_WAITING]) => self::Two,
            default => self::One,
        };
    }

    public function areTwo(bool $predictionsOff): bool
    {
        return match ($this) {
            self::One => false,
            self::TwoWithPredictions => $predictionsOff === false,
            self::Two => true,
        };
    }
}
