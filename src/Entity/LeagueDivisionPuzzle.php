<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * The organiser's choice whether a puzzle of the league's nights is shown under a division's "Puzzles this season"
 * (docs/features/leagues/README.md "Puzzles per division"): it wins over what LeagueDivisionPuzzles decides from the
 * nights and the results. No row = automatic. A choice for a puzzle no night of the league holds any more is ignored on
 * read and kept. Written only by SetLeagueDivisionPuzzles (under LeagueLock) - one row per division and puzzle, changed
 * in place (choose()), never deleted and inserted again in one flush. League side only: a division's, a league's or a
 * puzzle's delete cascades it.
 */
#[Entity]
#[UniqueConstraint(name: 'league_division_puzzle_unique', columns: ['league_division_id', 'puzzle_id'])]
class LeagueDivisionPuzzle
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public League $league,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public LeagueDivision $leagueDivision,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Puzzle $puzzle,
        // true = "Shown", false = "Not shown"
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public bool $shown,
    ) {
    }

    public function choose(bool $shown): void
    {
        $this->shown = $shown;
    }
}
