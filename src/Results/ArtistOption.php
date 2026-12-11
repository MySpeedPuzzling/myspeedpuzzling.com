<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\ArtistName;

/**
 * An artist in the picker (artist_autocomplete) and the moderators' artist list: its puzzles counted without the
 * secret ones (GetArtists).
 */
readonly final class ArtistOption
{
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public int $puzzlesCount,
        // Every puzzle, the secret ones too - the moderators' list only (a merge and a delete must know them)
        public int $allPuzzlesCount = 0,
        /** @var list<string> Other names of the artist (docs/features/artists/other-names.md) */
        public array $otherNames = [],
        // The other name a search found it by, when the main name does not hold the query - shown as "also: …"
        public null|string $matchedOtherName = null,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromDatabaseRow(array $row, string $query = ''): self
    {
        $id = $row['id'];
        $name = $row['name'];
        $slug = $row['slug'];
        assert(is_string($id) && is_string($name) && is_string($slug));

        $otherNames = [];
        $decoded = is_string($row['other_names'] ?? null) ? json_decode($row['other_names'], true) : null;

        if (is_array($decoded)) {
            $otherNames = array_values(array_filter($decoded, is_string(...)));
        }

        return new self(
            id: $id,
            name: $name,
            slug: $slug,
            puzzlesCount: is_numeric($row['puzzles_count'] ?? null) ? (int) $row['puzzles_count'] : 0,
            allPuzzlesCount: is_numeric($row['all_puzzles_count'] ?? null) ? (int) $row['all_puzzles_count'] : 0,
            otherNames: $otherNames,
            matchedOtherName: ArtistName::matchedOtherName($name, $otherNames, $query),
        );
    }

    /**
     * @return array{id: string, name: string, count: int, otherNames: list<string>, matched: null|string}
     */
    public function toJson(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'count' => $this->puzzlesCount,
            // The picker never offers "Add new" for a name an option has, and says which other name it matched
            'otherNames' => $this->otherNames,
            'matched' => $this->matchedOtherName,
        ];
    }
}
