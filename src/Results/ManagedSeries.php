<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A series the player may add dates to (GetManagedSeries) - the wizard's entry and Review
 */
readonly final class ManagedSeries
{
    public function __construct(
        public string $id,
        public string $name,
        public null|string $logo,
        public null|string $organizationName,
        public int $datesCount,
        public bool $isDraft,
        public bool $isApproved,
        // "An online evening" offers only the online series of its organisation (an edition is online, and belongs to an
        // organisation, by its series)
        public null|string $organizationId = null,
        public bool $isOnline = false,
    ) {
    }
}
