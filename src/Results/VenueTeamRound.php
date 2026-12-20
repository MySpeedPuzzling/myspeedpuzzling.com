<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\OnlineJoinPartnerSlots;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * A pair or team round of a venue's event that has not started (GetVenueEvents): the check-in form asks for the partners
 * (docs/features/online-competitions/venue-parts.md §9)
 */
readonly final class VenueTeamRound
{
    public function __construct(
        public string $id,
        public string $name,
        public RoundCategory $category,
        public null|int $teamSize,
    ) {
    }

    public function isPair(): bool
    {
        return $this->category === RoundCategory::Duo;
    }

    public function slots(): OnlineJoinPartnerSlots
    {
        return OnlineJoinPartnerSlots::ofCategory($this->category, $this->teamSize);
    }
}
