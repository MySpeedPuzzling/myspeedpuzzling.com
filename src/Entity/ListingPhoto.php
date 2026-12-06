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
use Doctrine\ORM\Mapping\Table;
use JetBrains\PhpStorm\Immutable;
use LogicException;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * A photo shown on a sell/swap listing (docs/features/collections/home-collection/README.md "On a listing", D3): a
 * PUBLIC copy (`players/<playerId>/listing-<listingId>-<random>.jpg`) of a private photo of the seller's own copy the
 * seller ticked. Publishing copies the object, never moves it: the private photo stays untouched, and unticking,
 * removing the listing or selling deletes only this public copy (after the commit). `copyPhoto` = the private photo it
 * was made from; the row goes with it (ON DELETE CASCADE).
 */
#[Entity]
#[Table(name: 'sell_swap_list_item_photo')]
#[Index(columns: ['listing_id', 'position'])]
class ListingPhoto
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(name: 'listing_id', nullable: false, onDelete: 'CASCADE')]
        public SellSwapListItem $listing,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        // CASCADE (Jan 2026-12-06: "deleting a photo must go off everywhere"): the public copy leaves the listing with
        // its private photo however that row goes - removed by hand, with its item, its collection, an import's Undo
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|CopyPhoto $copyPhoto,
        // The public object key - shown through the images host like every public picture (`|thumbnail`)
        #[Immutable]
        #[Column(type: Types::TEXT)]
        public string $path,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT)]
        public int $position,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
        if (str_starts_with(ltrim($path, '/'), 'private/')) {
            throw new LogicException('A listing shows only a public copy of a photo, never the private object.');
        }

        if ($copyPhoto !== null && $copyPhoto->player->id->equals($listing->player->id) === false) {
            throw new LogicException('A listing shows only photos of its own seller\'s copy.');
        }

        $this->position = max(0, $position);
    }

    public function changePosition(int $position): void
    {
        $this->position = max(0, $position);
    }
}
