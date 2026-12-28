<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\RecentActivityItem;
use SpeedPuzzling\Web\Results\SolvedPuzzle;

/**
 * How high the viewer's box on the puzzle's card is, one line or two (docs/features/puzzle-card.md "Two lines or one") -
 * the one rule for the list that opens the card and for the card itself, so nothing moves when the card arrives:
 * - a time of theirs, whichever: what is likely for them alone stands under it, unless they switched the predictions off or the
 *   puzzle's picture is still kept secret - then nobody gets a prediction, and a lock would promise one;
 * - a best time together with somebody and one alone that waits for verification: the waiting one stands there, always.
 */
enum PuzzleCardLines
{
    case One;
    case TwoWithPredictions;
    case Two;

    public const string SOLO = 'solo';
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
            . " ELSE '" . self::SOLO . "' END";
    }

    /**
     * SQL condition: the picture of the puzzle `$puzzleId` (a column) is still kept secret. Bind :now as 'Y-m-d H:i:s'. The few
     * hidden ones are read once for the statement (custom_puzzle_hidden), so a list pays no join for them.
     */
    public static function sqlPictureIsSecret(string $puzzleId): string
    {
        return "{$puzzleId} IN (SELECT hidden.id FROM puzzle hidden WHERE hidden.hide_image_until IS NOT NULL AND hidden.hide_image_until > :now::timestamp)";
    }

    /**
     * The same from results a page has loaded anyway: all of one player's, or the ones it knows - a time it does not know counts
     * as none. A secret picture is not known here.
     *
     * @param iterable<SolvedPuzzle|RecentActivityItem> $results the VIEWER's own
     *
     * @return array<string, self> by puzzle id, of the puzzles with a time
     */
    public static function byPuzzle(iterable $results): array
    {
        $kinds = [];

        foreach ($results as $result) {
            if ($result->time === null) {
                continue;
            }

            $kinds[$result->puzzleId][match (true) {
                $result->players !== null => $result->suspicious ? self::GROUP_WAITING : self::GROUP,
                $result->suspicious => self::SOLO_WAITING,
                default => self::SOLO,
            }] = true;
        }

        return array_map(static fn (array $kindsOnIt): self => self::of($kindsOnIt), $kinds);
    }

    /**
     * @param array<string, true> $kinds the kinds of times (sqlKindOfTime()) the player has on the puzzle
     */
    public static function of(array $kinds, bool $pictureIsSecret = false): self
    {
        return match (true) {
            isset($kinds[self::SOLO]) === false && isset($kinds[self::GROUP], $kinds[self::SOLO_WAITING]) => self::Two,
            $pictureIsSecret, $kinds === [] => self::One,
            default => self::TwoWithPredictions,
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
