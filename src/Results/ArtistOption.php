<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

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
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        $id = $row['id'];
        $name = $row['name'];
        $slug = $row['slug'];
        assert(is_string($id) && is_string($name) && is_string($slug));

        return new self(
            id: $id,
            name: $name,
            slug: $slug,
            puzzlesCount: is_numeric($row['puzzles_count'] ?? null) ? (int) $row['puzzles_count'] : 0,
            allPuzzlesCount: is_numeric($row['all_puzzles_count'] ?? null) ? (int) $row['all_puzzles_count'] : 0,
        );
    }

    /**
     * @return array{id: string, name: string, count: int}
     */
    public function toJson(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'count' => $this->puzzlesCount,
        ];
    }
}
