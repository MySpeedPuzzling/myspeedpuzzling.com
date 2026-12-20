<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

/**
 * When a person last tapped "Get ready for …" on the page of a round that is over (docs/features/online-competitions/
 * README.md §5.4, OnlineAccess::roundToStayOn()): from then on their link opens the next round, after a reload and in every
 * browser. One moment per person, believed only for rounds that ended before it - so it never speaks of a later round nor of
 * a round run again after a Reset.
 *
 * A choice about a page, not a fact of the event: it lives in redis-state. Lost (or not readable), the page is the result
 * with its button again until it is time to get ready - no start is missed.
 */
interface NextRoundTaps
{
    public function record(string $participantId, int $atMs): void;

    /**
     * @return null|int epoch ms, the server's clock
     */
    public function lastOf(string $participantId): null|int;
}
