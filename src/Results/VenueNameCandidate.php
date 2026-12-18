<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A participant of the event whose name matches what somebody typed at the online venue (VenueNameMatcher). Never
 * shown to the guest - the host's attendance view names them.
 */
readonly final class VenueNameCandidate
{
    public function __construct(
        public string $participantId,
        public string $name,
        // Linked to a MySpeedPuzzling account - a name alone never opens it
        public bool $linked,
        // Already used: checked in, the link confirmed, an online entry, a check-in taken back / declined before, or every round
        // given to a substitute
        public bool $used,
        // Going (not removed, not on the waitlist)
        public bool $going,
    ) {
    }

    /**
     * The one case a typed name lets somebody in at once (venue.md §3): not linked, not used, going
     */
    public function isFree(): bool
    {
        return $this->linked === false && $this->used === false && $this->going;
    }
}
