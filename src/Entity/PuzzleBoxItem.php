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
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;

/**
 * The place of one puzzle in a box (docs/features/multi-box/README.md). A puzzle can be in several boxes. Changed in
 * place - Doctrine inserts before it deletes, so a pair is never deleted and inserted again in one flush.
 */
#[Entity]
#[UniqueConstraint(name: 'puzzle_box_item_unique', columns: ['puzzle_box_id', 'puzzle_id'])]
class PuzzleBoxItem
{
    public const int LABEL_MAX_LENGTH = 60;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public PuzzleBox $puzzleBox,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Puzzle $puzzle,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT)]
        public int $position,
        // What the box calls it - "Day 7". Two puzzles of one box with different labels are never a duplicate
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::LABEL_MAX_LENGTH, nullable: true)]
        public null|string $label = null,
        // All the puzzles of the box put together as one picture - an entry of its own, never one of the puzzles inside
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => false])]
        public bool $wholeAsOne = false,
    ) {
    }

    public function place(): PuzzleBoxPlace
    {
        return new PuzzleBoxPlace($this->puzzle->id->toString(), $this->label, $this->wholeAsOne);
    }

    public function change(int $position, null|string $label, bool $wholeAsOne): void
    {
        $this->position = $position;
        $this->label = $label;
        $this->wholeAsOne = $wholeAsOne;
    }

    /**
     * The box turned out to be two (SplitPuzzleBox).
     */
    public function moveToBox(PuzzleBox $puzzleBox, int $position): void
    {
        $this->puzzleBox = $puzzleBox;
        $this->position = $position;
    }

    /**
     * Puzzle merge (and its revert): the place in the box is the surviving puzzle's now.
     */
    public function puzzleMergedInto(Puzzle $puzzle): void
    {
        $this->puzzle = $puzzle;
    }
}
