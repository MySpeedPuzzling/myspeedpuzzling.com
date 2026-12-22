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
 * One puzzle of a PuzzleBoxSeparation: it comes in a box of its own, not together with the others of the group.
 */
#[Entity]
#[UniqueConstraint(name: 'puzzle_box_separation_item_unique', columns: ['separation_id', 'puzzle_id'])]
class PuzzleBoxSeparationItem
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public PuzzleBoxSeparation $separation,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Puzzle $puzzle,
    ) {
    }

    /**
     * Puzzle merge (and its revert): the answer is about the surviving puzzle now.
     */
    public function puzzleMergedInto(Puzzle $puzzle): void
    {
        $this->puzzle = $puzzle;
    }
}
