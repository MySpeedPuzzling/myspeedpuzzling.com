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
 * One more puzzle of an offer of a whole box (docs/features/multi-box/README.md "Offering a whole box"): the box's first
 * puzzle is SellSwapListItem::$puzzle, every other one the seller listed has a row here. An offer of one puzzle has none.
 */
#[Entity]
#[UniqueConstraint(name: 'sell_swap_list_item_box_puzzle_unique', columns: ['listing_id', 'puzzle_id'])]
class SellSwapListItemBoxPuzzle
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public SellSwapListItem $listing,
        // No cascade: a puzzle that goes while it is offered is a mistake to hear about, like SellSwapListItem::$puzzle
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Puzzle $puzzle,
        // The order of the box when it was offered
        #[Immutable]
        #[Column(type: Types::SMALLINT)]
        public int $position,
    ) {
    }

    /**
     * Puzzle merge (and its revert): the offer holds the surviving puzzle now.
     */
    public function puzzleMergedInto(Puzzle $puzzle): void
    {
        $this->puzzle = $puzzle;
    }
}
