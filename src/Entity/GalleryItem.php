<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\GallerySource;

/**
 * One finish in an album (docs/features/galleries.md §2.3, D13): a result, never a photo path or position - a result's
 * photos move between its cover and photos 2-5 and are renumbered, so the item shows whatever photos the result has
 * now, cover first. Deleting the result deletes the item (cascade); whether the result is still the owner's is checked
 * on every read for others (D3).
 */
#[Entity]
#[UniqueConstraint(columns: ['gallery_id', 'puzzle_solving_time_id'])]
#[Index(columns: ['gallery_id', 'sort'])]
#[Index(columns: ['puzzle_solving_time_id'])]
class GalleryItem
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Gallery $gallery,
        // Changes only when a duplicate copy is merged into the kept result (movedToResult())
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public PuzzleSolvingTime $puzzleSolvingTime,
        /** 1..n - appended at max + 1 under the gallery's lock, renumbered by a reorder */
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::INTEGER)]
        public int $sort,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $addedAt,
    ) {
        if ($gallery->source !== GallerySource::Album) {
            throw new \LogicException('Only an album has items - the photo wall reads the owner\'s results.');
        }
    }

    public function moveTo(int $sort): void
    {
        $this->sort = $sort;
    }

    /**
     * The duplicate this item pointed at was deleted in favour of the kept result (KeepDuplicateCopyHandler)
     */
    public function movedToResult(PuzzleSolvingTime $kept): void
    {
        $this->puzzleSolvingTime = $kept;
    }
}
