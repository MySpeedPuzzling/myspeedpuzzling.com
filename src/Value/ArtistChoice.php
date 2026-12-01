<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One value of ArtistChoices: an existing artist's id, or a typed name (cleaned, not yet an artist).
 */
readonly final class ArtistChoice
{
    private function __construct(
        public null|string $artistId,
        public null|string $name,
    ) {
    }

    public static function existing(string $artistId): self
    {
        return new self(strtolower($artistId), null);
    }

    /**
     * Null for a name that is empty once cleaned or folded.
     */
    public static function named(string $name): null|self
    {
        $name = ArtistName::clean($name);

        if ($name === '' || ArtistName::key($name) === '') {
            return null;
        }

        return new self(null, $name);
    }

    /**
     * What tells two choices apart: the id, or the folded name.
     */
    public function key(): string
    {
        return $this->artistId !== null ? 'id:' . $this->artistId : 'name:' . ArtistName::key((string) $this->name);
    }

    public function toSubmitted(): string
    {
        return $this->artistId ?? ArtistChoices::NEW_PREFIX . $this->name;
    }
}
