<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\CompetitionRound;

/**
 * The join page's "You're in" (docs/features/online-competitions/join-link.md §3.4 "After joining") - shown only to the
 * participant themselves (their browser's join cookie, or signed in as them).
 */
readonly final class OnlineJoinedState
{
    /**
     * @param list<OnlineJoinedPartner> $partners
     */
    public function __construct(
        public string $name,
        public CompetitionRound $round,
        // The personal link (`compete_link`) and its QR - null while waitlisted
        public null|string $competeUrl,
        public null|string $qrSvg,
        public bool $waitlisted,
        public bool $emailGiven,
        public null|string $teamName,
        public array $partners,
        // The round is over and they may still solve it offline (venue-parts.md §7): the last day, in the page's language
        public null|string $offlineUntil,
        // ... or those days have passed without them
        public bool $isOfflineOver,
    ) {
    }
}
