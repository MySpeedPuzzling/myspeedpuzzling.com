<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A new private address for solving a round in advance (docs/features/online-competitions/venue-parts.md §7) - the one
 * before opens nothing any more; whoever was let in through it keeps their permission.
 */
readonly final class RenewAdvanceAddress
{
    public function __construct(
        public string $competitionId,
        public string $roundId,
    ) {
    }
}
