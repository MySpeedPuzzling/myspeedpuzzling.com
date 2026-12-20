<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The pictures around a Finished tap of a camera round (docs/features/online-competitions/venue.md §4): such a finish
 * becomes the result by itself only with its own picture (the full photo or the burst made for that tap), or a periodic
 * one at most MAX_AGE_MS older than the tap. A camera phone that died - of one device or of two - leaves neither: the
 * result then waits for a host. Only pictures the server found in its store count (OnlineEntryMedia::$verifiedBytes).
 */
final readonly class OnlineFinishPictures
{
    // Periodic pictures come every 30 s while the round runs (compete_flow.js periodicGapMs()) - two may get lost
    public const int MAX_AGE_MS = 90_000;

    public function __construct(
        // The finish has its own picture
        public bool $own,
        // The moment of the latest periodic picture not later than the tap - null: none
        public null|int $lastPeriodicMs,
    ) {
    }

    public function areEnough(int $momentMs): bool
    {
        return $this->own || ($this->lastPeriodicMs !== null && $momentMs - $this->lastPeriodicMs <= self::MAX_AGE_MS);
    }
}
