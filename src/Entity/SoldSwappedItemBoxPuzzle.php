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
 * One more puzzle of a box that was sold or swapped as a whole: one sale, one price, one rating each, and here what was
 * in it besides SoldSwappedItem::$puzzle (docs/features/multi-box/README.md "Offering a whole box").
 */
#[Entity]
#[UniqueConstraint(name: 'sold_swapped_item_box_puzzle_unique', columns: ['sale_id', 'puzzle_id'])]
class SoldSwappedItemBoxPuzzle
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public SoldSwappedItem $sale,
        // No cascade, like SoldSwappedItem::$puzzle
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Puzzle $puzzle,
        #[Immutable]
        #[Column(type: Types::SMALLINT)]
        public int $position,
    ) {
    }

    /**
     * Puzzle merge (and its revert): the sale is of the surviving puzzle now.
     */
    public function puzzleMergedInto(Puzzle $puzzle): void
    {
        $this->puzzle = $puzzle;
    }
}
