<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\DeletedNames;

/**
 * Everywhere a person's name was found.
 */
readonly final class PlacesOfName
{
    /**
     * @param list<NamePlace> $places what the deletion can reach, the person's own row first
     * @param list<array{id: string, name: string}> $accounts players of that name: their own account, never touched
     * @param bool $isInPageText the event's own page mentions the name in a text only a person can rewrite
     * @param bool $isOneWord "Anna", "Anna K.": many people's name, so only what is certainly theirs is ticked beforehand
     */
    public function __construct(
        public array $places,
        public array $accounts,
        public bool $isInPageText,
        public bool $isOneWord,
    ) {
    }

    /**
     * The places to delete the name from: the ticked ones that are still there, and those that are certainly theirs
     *
     * @param list<string> $references
     *
     * @return list<NamePlace>
     */
    public function ticked(array $references): array
    {
        return array_values(array_filter(
            $this->places,
            static fn (NamePlace $place): bool => $place->isTheirs || in_array($place->reference(), $references, true),
        ));
    }

    /**
     * Exactly these places, nothing that goes without asking; null when one of them is not there (any more)
     *
     * @param list<string> $references
     *
     * @return null|list<NamePlace>
     */
    public function only(array $references): null|array
    {
        $chosen = array_values(array_filter($this->places, static fn (NamePlace $place): bool => in_array($place->reference(), $references, true)));

        return count($chosen) === count(array_unique($references)) ? $chosen : null;
    }

    /**
     * Another one as soon as a place is added, gone or written differently: what somebody agreed to is no longer what is there
     */
    public function fingerprint(): string
    {
        $places = array_map(static fn (NamePlace $place): string => $place->reference() . '|' . hash('sha256', $place->name), $this->places);
        sort($places, SORT_STRING);

        return substr(hash('sha256', implode("\n", $places)), 0, 32);
    }
}
