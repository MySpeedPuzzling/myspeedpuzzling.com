<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;

/**
 * One artist of a puzzle, in its place (docs/features/artists/README.md). Created, moved and removed only by
 * Puzzle::changeArtists() - never by SQL, never by a repository. The (artist_id, puzzle_id) index serves an artist's
 * puzzles, counts and merges; the primary key serves a puzzle's artists.
 */
#[Entity]
#[Index(columns: ['artist_id', 'puzzle_id'])]
class PuzzleArtist
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[ManyToOne(inversedBy: 'puzzleArtists')]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Puzzle $puzzle,
        #[Id]
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Artist $artist,
        // 0-based order of the artists of one puzzle - changed in place by Puzzle::changeArtists()
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public int $position,
    ) {
    }

    public function moveTo(int $position): void
    {
        $this->position = $position;
    }
}
