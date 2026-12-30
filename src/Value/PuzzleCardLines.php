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
    private const string PICTURE_SECRET = 'picture_secret';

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
     * SELECT expression for a statement that lists puzzles anyway: every kind of time the player bound as `$player` has on the
     * puzzle `$puzzleId` (a column) and whether its picture is still secret, one short text for ofListed(). Bind :now as
     * 'Y-m-d H:i:s'. A page that loads its list otherwise asks once for all of it: puzzle_card_lines() in Twig.
     *
     * The player's times are read once for the whole statement, so the inner query must not know the row: asked per row, a
     * popular puzzle's thousand results or all of somebody's pair times would be read again for every puzzle of the list.
     */
    public static function sqlListed(string $puzzleId, string $player = ':playerId'): string
    {
        $kindOfTime = self::sqlKindOfTime('card_time');
        $pictureIsSecret = self::sqlPictureIsSecret($puzzleId);
        $pictureSecret = self::PICTURE_SECRET;

        return <<<SQL
CONCAT_WS(
    ',',
    (
        SELECT JSONB_OBJECT_AGG(card_times.puzzle_id, card_times.kinds)
        FROM (
            SELECT card_time.puzzle_id, STRING_AGG(DISTINCT {$kindOfTime}, ',') AS kinds
            FROM puzzle_solving_time card_time
            WHERE card_time.seconds_to_solve IS NOT NULL
                AND (
                    card_time.player_id = {$player}
                    OR (card_time.team IS NOT NULL AND (card_time.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST({$player} AS UUID))))
                )
            GROUP BY card_time.puzzle_id
        ) card_times
    ) ->> CAST({$puzzleId} AS TEXT),
    CASE WHEN {$pictureIsSecret} THEN '{$pictureSecret}' END
)
SQL;
    }

    /**
     * @param null|string $listed what sqlListed() selected
     *
     * @return null|self null: no time of theirs on the puzzle
     */
    public static function ofListed(null|string $listed): null|self
    {
        $kinds = array_fill_keys(array_filter(explode(',', (string) $listed)), true);
        $pictureIsSecret = isset($kinds[self::PICTURE_SECRET]);
        unset($kinds[self::PICTURE_SECRET]);

        return $kinds === [] ? null : self::of($kinds, $pictureIsSecret);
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
