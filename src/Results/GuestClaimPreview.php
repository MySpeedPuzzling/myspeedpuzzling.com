<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What asking about one guest would change, before the player asks.
 */
readonly final class GuestClaimPreview
{
    public function __construct(
        public string $partnerId,
        public string $partnerLabel,
        public string $guestKey,
        public string $guestName,
        /** @var list<PuzzlingTeamTime> */
        public array $results,
        /** @var list<GuestLinkDouble> */
        public array $doubles,
        public bool $pending,
    ) {
    }
}
