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
        // Named as a partner by somebody who checked in (venue-parts.md §9) - who, while they have not come themselves
        public null|string $cameWith = null,
        // The pair and team rounds that have not started where they are entered, or said "I don't know yet", and have nobody to
        // play with
        /** @var list<array{id: string, name: string, startsAt: string}> */
        public array $withoutPartner = [],
        // The account picked for this place said yes after somebody else had come to it: the organiser decides on the
        // participants sheet (AnswerCompetitionJoinInviteHandler)
        public bool $accountAsks = false,
        // How they got in (venue.md §3 "As built: the door"): a VenueCheckInVia value, VIA_PERSONAL_LINK, or null (not
        // in, or a check-in from before the door's switches)
        public null|string $cameVia = null,
        // ... with their own "Yes, I'm …" to this free name of the list (signed in, VenueDoorSignedIn::PickOrJoin)
        public bool $pickedTheirName = false,
    ) {
    }

    public const string VIA_PERSONAL_LINK = 'personal_link';

    /**
     * Checked in themselves, or somebody who did brought them along
     */
    public function isHere(): bool
    {
        return $this->checkedInAt !== null || $this->cameWith !== null;
    }

    /**
     * Gave away every round they had: neither arrived nor missing - somebody else is there for them
     */
    public function isReplaced(): bool
    {
        return $this->replacedBy !== null && $this->rounds === null;
    }
}
