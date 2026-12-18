<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What a typed name matched among an event's participants (VenueNameMatcher): the same name (also with first and last
 * name swapped) and names that are only similar
 */
readonly final class VenueNameMatches
{
    /**
     * @param list<VenueNameCandidate> $exact
     * @param list<VenueNameCandidate> $similar
     */
    public function __construct(
        public array $exact,
        public array $similar,
    ) {
    }

    /**
     * Exactly one participant has this name, nobody has a similar one, and the name is free - the guest is in at once
     */
    public function theOneFree(): null|VenueNameCandidate
    {
        if (count($this->exact) !== 1 || $this->similar !== []) {
            return null;
        }

        return $this->exact[0]->isFree() ? $this->exact[0] : null;
    }

    public function isEmpty(): bool
    {
        return $this->exact === [] && $this->similar === [];
    }

    /**
     * The one participant a host is asked about - null when there are several or only similar names
     */
    public function single(): null|VenueNameCandidate
    {
        return count($this->exact) === 1 ? $this->exact[0] : null;
    }

    /**
     * @return list<VenueNameCandidate> exact first
     */
    public function all(): array
    {
        return [...$this->exact, ...$this->similar];
    }
}
