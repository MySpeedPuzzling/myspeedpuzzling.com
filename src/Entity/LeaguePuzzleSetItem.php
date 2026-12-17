<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use Doctrine\DBAL\Types\Types;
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
 * One puzzle of a league's puzzle set (docs/features/leagues/puzzle-plan.md): how many copies of it the organiser has on
 * a night. A set is simply the rows of one division - or, with `league_division` null, the one set the whole league
 * plays; never both (SetLeaguePuzzleSets, under LeagueLock). `position` gives the plan's letter (1 = A). The set is
 * organiser-only, whoever sees the plan: no public page, JSON, embed or API v1 reads it. Changed in place - Doctrine inserts before it deletes, so a pair is
 * never deleted and inserted again in one flush.
 */
#[Entity]
#[UniqueConstraint(name: 'league_puzzle_set_item_unique', columns: ['league_id', 'league_division_id', 'puzzle_id'])]
class LeaguePuzzleSetItem
{
    public const int DEFAULT_COPIES = 3;
    public const int MAX_COPIES = 99;
    public const int MAX_PUZZLES = 40;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public League $league,
        // Null = the whole league plays this set
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|LeagueDivision $leagueDivision,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Puzzle $puzzle,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT)]
        public int $copies,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT)]
        public int $position,
    ) {
    }

    public function change(int $copies, int $position): void
    {
        $this->copies = $copies;
        $this->position = $position;
    }

    /**
     * Puzzle merge (and its revert): the set means the surviving puzzle now.
     */
    public function puzzleMergedInto(Puzzle $puzzle): void
    {
        $this->puzzle = $puzzle;
    }
}
