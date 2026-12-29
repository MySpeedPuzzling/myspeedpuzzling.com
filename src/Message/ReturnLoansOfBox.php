<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A loan comes back together with the other ones of its box between the same two people - all of them or none.
 */
readonly final class ReturnLoansOfBox
{
    /**
     * @param string $lentPuzzleId any of them
     * @param int $count how many the player was asked about
     */
    public function __construct(
        public string $actingPlayerId,
        public string $lentPuzzleId,
        public int $count,
    ) {
    }
}
