<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * A check-in waiting for a host in the attendance view (GetVenueAttendance), with the participants it may be
 */
readonly final class VenueWaitingCheckIn
{
    /**
     * @param list<VenueNameCandidate> $candidates who the typed name may be (exact first) - or, for "instead of", who
     *                                             they may replace
     */
    public function __construct(
        public string $id,
        public string $typedName,
        public bool $signedIn,
        public null|string $insteadOfName,
        public array $candidates,
        public DateTimeImmutable $createdAt,
    ) {
    }

    public function isSubstitution(): bool
    {
        return $this->insteadOfName !== null;
    }

    /**
     * A guest typed the name of somebody on the list who has an account: they can only come in as a new person
     */
    public function belongsToAnAccount(): bool
    {
        return $this->signedIn === false
            && $this->insteadOfName === null
            && array_any($this->candidates, static fn (VenueNameCandidate $candidate): bool => $candidate->linked);
    }
}
