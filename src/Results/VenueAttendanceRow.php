<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * One person of an event in the hosts' attendance view (GetVenueAttendance) - the organiser's name for them, never a
 * profile's identity
 */
readonly final class VenueAttendanceRow
{
    public function __construct(
        public string $participantId,
        public string $name,
        public null|DateTimeImmutable $checkedInAt,
        // Linked to a MySpeedPuzzling account (shown as a mark, never the profile)
        public bool $hasAccount,
        // Came without being on the organiser's list: the join link, or a check-in that made the row
        public bool $notOnList,
        // Who took over a round of theirs ("I'm playing instead of …"), and whose round this person took over
        public null|string $replacedBy = null,
        public null|string $insteadOf = null,
        // The rounds with online timing they are entered in, by start - only where a round changed hands
        public null|string $rounds = null,
    ) {
    }

    /**
     * Gave away every round they had: neither arrived nor missing - somebody else is there for them
     */
    public function isReplaced(): bool
    {
        return $this->replacedBy !== null && $this->rounds === null;
    }
}
