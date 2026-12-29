<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultPhotos;

/**
 * A photo of a finished puzzle shows the picture that the others of an online round without the box picture (Unboxed)
 * still have to do without. Until such a round is over for everybody, ResultPhotosVisibility keeps the photos of its
 * results from everybody but the result's own people (docs/features/result-photos.md §4). They come into view at the same
 * moment as the tables (LoungeAccess::roundsKeepingCameras()); the tables are kept from shortly before the start only,
 * the photos from the moment a start is set.
 *
 * Read from the round's clock each time, nothing is stored: a round lengthened while it runs keeps them longer, one the
 * organiser ends lets them go at once. It is RoundClock in SQL (UnboxedRoundPhotosHoldTest compares the two):
 * - held from the moment a start is set (the countdown too) until the time limit plus the round's extra time;
 * - not held: no start yet, stopped, a round without a time limit once it has started (never timed).
 */
final class UnboxedRoundPhotosHold
{
    /**
     * Boolean SQL, never NULL: the photos of `$pstAlias` (a puzzle_solving_time alias) are held now. Asks nothing for a
     * result of no round. Bind :now ('Y-m-d H:i:s').
     */
    public static function sqlHeld(string $pstAlias, string $nowParameter = ':now'): string
    {
        // The seconds on the clock against the seconds the round gives; before the start they are negative
        return "({$pstAlias}.competition_round_id IS NOT NULL AND EXISTS (SELECT 1"
            . ' FROM online_round photo_online JOIN competition_round photo_round ON photo_round.id = photo_online.round_id'
            . " WHERE photo_online.round_id = {$pstAlias}.competition_round_id"
            . " AND photo_round.stopwatch_status IN ('scheduled', 'running')"
            . " AND EXTRACT(EPOCH FROM {$nowParameter}::timestamp - photo_round.stopwatch_started_at)"
            . ' < 60 * (COALESCE(photo_round.minutes_limit, 0)'
            . ' + CASE WHEN photo_round.minutes_limit > 0 THEN COALESCE(photo_online.extra_minutes, 0) ELSE 0 END)'
            . ' AND (photo_round.unboxed OR EXISTS (SELECT 1 FROM competition_round_puzzle photo_round_puzzle'
            . ' WHERE photo_round_puzzle.round_id = photo_round.id AND photo_round_puzzle.unboxed))))';
    }
}
