<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What a check-in at the online venue did (CheckInToVenue): the person is in ($onlineToken = their personal link), or
 * waits for a host ($waitToken = the waiting browser's secret)
 */
readonly final class VenueCheckInOutcome
{
    /**
     * @param list<string> $changedTokens the links of a pair/team this check-in changed - the caller forgets their cached
     *                                    heartbeat lookups once committed (OnlineAccessLight::forget())
     * @param int $newPartners people nobody had on the list, made for the partners' names (OnlineVenueAttempts::partnersCame())
     */
    public function __construct(
        public string $checkInId,
        public null|string $participantId = null,
        public null|string $onlineToken = null,
        public null|string $waitToken = null,
        // A guest's own row - the browser may keep its link (OnlineVenueCookie); never a row linked to an account
        public bool $guestRow = false,
        public array $changedTokens = [],
        public int $newPartners = 0,
    ) {
    }

    public function isIn(): bool
    {
        return $this->onlineToken !== null;
    }
}
