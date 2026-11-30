<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * When an unfinished result would have been finished (docs/features/competitions-management/unfinished-results-plan.md,
 * "Estimated finish time"): the time limit + the pieces left at the result's **own** pace within the limit
 * (limit ÷ pieces placed), scaled down for the end phase - the last pieces go fastest. Something to compare a second
 * try against: never ranked, never stored, never a time - a range, shown only while no later total is known.
 *
 * The factors come from a back-test on the four production results that had a real later total (2026-11-30):
 * 473/500 in 120 min (+3:08 real), 480/500 in 120 min (+4:04), 469/500 in 75 min (+2:00) land in or at the edge of
 * [0.3, 0.8] × own pace; the player's average pace overshot every one of them and a fixed 5-10 s/piece missed two.
 * Tune them here once more results carry a later total.
 */
final readonly class UnfinishedFinishEstimate
{
    public const float LOW_FACTOR = 0.3;
    public const float HIGH_FACTOR = 0.8;

    private function __construct(
        // Both rounded to the whole minute, outwards (low down, high up) - an estimate never pretends to the second
        public int $lowSeconds,
        public int $highSeconds,
        public int $piecesLeft,
    ) {
    }

    public static function from(int $piecesPlaced, int $piecesTotal, null|int $timeLimitSeconds): null|self
    {
        if ($timeLimitSeconds === null || $timeLimitSeconds < 1 || $piecesPlaced < 1 || $piecesPlaced >= $piecesTotal) {
            return null;
        }

        $piecesLeft = $piecesTotal - $piecesPlaced;
        $secondsPerPiece = $timeLimitSeconds / $piecesPlaced;

        $low = $timeLimitSeconds + $piecesLeft * self::LOW_FACTOR * $secondsPerPiece;
        $high = $timeLimitSeconds + $piecesLeft * self::HIGH_FACTOR * $secondsPerPiece;

        return new self(
            lowSeconds: (int) floor($low / 60) * 60,
            highSeconds: (int) ceil($high / 60) * 60,
            piecesLeft: $piecesLeft,
        );
    }

    /**
     * The estimate a stored result shows: only an unfinished one with a known limit and no later total (with one, the
     * real "finished in …" is shown instead).
     */
    public static function forResult(
        null|int $piecesPlaced,
        int $piecesTotal,
        null|int $timeLimitSeconds,
        null|int $finishedLaterSeconds,
    ): null|self {
        if ($piecesPlaced === null || $finishedLaterSeconds !== null) {
            return null;
        }

        return self::from($piecesPlaced, $piecesTotal, $timeLimitSeconds);
    }
}
