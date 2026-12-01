<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use SpeedPuzzling\Web\Value\PuzzleArtists;

/**
 * An artist of a puzzle's picture (docs/features/artists/README.md) on a puzzle card - "artists" lists them in order,
 * empty for a puzzle without artists and for a secret one (its artists are masked like its codes). The id filters
 * GET /api/v1/puzzles?artist=.
 */
final class PuzzleArtistResponse
{
    public function __construct(
        public string $id,
        public string $name,
    ) {
    }

    /**
     * @return list<self>
     */
    public static function listFrom(null|PuzzleArtists $artists): array
    {
        if ($artists === null) {
            return [];
        }

        return array_map(
            static fn (array $artist): self => new self(id: $artist['id'], name: $artist['name']),
            $artists->artists,
        );
    }
}
