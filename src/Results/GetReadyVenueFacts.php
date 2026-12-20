<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The online venue people check in at for an event. The passcode is the organisation's team's (ORGANIZATION_EDIT) -
 * VenueAddressItem decides who reads it.
 */
readonly final class GetReadyVenueFacts
{
    public function __construct(
        public string $organizationId,
        public string $slug,
        public string $passcode,
        public bool $isOpen,
        // The two halves of IsCompetitionPubliclyVisible, an edition's series included - the venue lists nothing else
        public bool $isEventApproved,
        public bool $isEventDraft,
    ) {
    }
}
