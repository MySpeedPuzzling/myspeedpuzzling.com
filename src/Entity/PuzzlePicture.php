<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\PuzzlePictureKind;
use SpeedPuzzling\Web\Value\StoredPicture;

/**
 * A picture of a puzzle beside its main one, which stays `Puzzle::$image` (docs/features/puzzle-pictures.md).
 *
 * Read for a page only through GetPuzzlePictures, which gives nothing while the puzzle or its picture is kept secret
 * (PuzzlePicturesReadInOnePlaceTest). One box picture per puzzle: `custom_puzzle_picture_one_box`. So a new box picture
 * takes the row of the old one (replaceWith()) - Doctrine writes new rows before it deletes old ones.
 */
#[Entity]
class PuzzlePicture
{
    // Further pictures (PuzzlePictureKind::Other) of one puzzle
    public const int MAX_OTHERS = 4;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Puzzle $puzzle,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, length: 16, enumType: PuzzlePictureKind::class)]
        public PuzzlePictureKind $kind,
        // A key in the object storage, always a random name: the puzzle may become secret later (PuzzlePictureStorage)
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public string $path,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::FLOAT, nullable: true)]
        public null|float $ratio,
        // The order of the further pictures, 0 for the box
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT)]
        public int $position,
        // For moderators only - empty once the account is deleted
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $addedBy,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $addedAt,
    ) {
    }

    /**
     * Another picture in its place - the file of the old one stays, the puzzle's history names it.
     */
    public function replaceWith(StoredPicture $picture, null|Player $addedBy, DateTimeImmutable $now): void
    {
        $this->path = $picture->path;
        $this->ratio = $picture->ratio;
        $this->addedBy = $addedBy;
        $this->addedAt = $now;
    }

    /**
     * A merge or its revert: the picture goes to the other puzzle, there as its box or as a further one.
     */
    public function moveTo(Puzzle $puzzle, PuzzlePictureKind $kind, int $position): void
    {
        $this->puzzle = $puzzle;
        $this->kind = $kind;
        $this->position = $position;
    }
}
