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
use LogicException;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\InvalidCopyPhotoCaption;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;

/**
 * A photo of the player's own copy of a puzzle (docs/features/collections/home-collection/README.md "Photos of your
 * copy", D2/D3): two private objects - the photo and its thumbnail - under the player's `private/copies/<playerId>/`,
 * never served through the images host. A row belongs to exactly one parent: a collection item, or the "Previously
 * owned" entry the item became when the puzzle left.
 *
 * The objects are shared: copying an item to another collection makes new rows on the same objects, so an object is
 * deleted only when no row references it any more (DeleteUnreferencedStoredFiles / GetStoredFileReferences).
 *
 * Indexes (migration, custom - partial): `custom_copy_photo_item_position` (collection_item_id, position) and
 * `custom_copy_photo_fk_previously_owned` (previously_owned_puzzle_id), both WHERE the column IS NOT NULL.
 */
#[Entity]
class CopyPhoto
{
    #[Id]
    #[Immutable]
    #[Column(type: UuidType::NAME, unique: true)]
    public UuidInterface $id;

    #[Immutable]
    #[ManyToOne]
    #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Player $player;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public null|CollectionItem $collectionItem = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public null|PreviouslyOwnedPuzzle $previouslyOwnedPuzzle = null;

    /** The photo's object key (≤ 2000 px JPEG), under CopyPhotoLimits::directoryOf() of its player */
    #[Immutable]
    #[Column(type: Types::TEXT)]
    public string $path;

    /** The thumbnail's object key, under the same directory */
    #[Immutable]
    #[Column(type: Types::TEXT)]
    public string $thumbnailPath;

    /** Order among the parent's photos, ascending - not unique: two items becoming one append, ties keep the id order */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT)]
    public int $position;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: CopyPhotoLimits::CAPTION_MAX, nullable: true)]
    public null|string $caption = null;

    /**
     * What the photo's file carried when it was uploaded, UploadedImageMetadata::toArray() - read it as uploadMetadata()
     *
     * @var null|array<string, mixed>
     */
    #[Immutable]
    #[Column(type: Types::JSONB, nullable: true)]
    public null|array $uploadMetadata = null;

    #[Immutable]
    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $createdAt;

    /**
     * @throws InvalidCopyPhotoCaption
     */
    public function __construct(
        UuidInterface $id,
        CollectionItem|PreviouslyOwnedPuzzle $belongsTo,
        string $path,
        string $thumbnailPath,
        int $position,
        null|string $caption,
        null|UploadedImageMetadata $uploadMetadata,
        DateTimeImmutable $createdAt,
    ) {
        $this->id = $id;
        $this->player = $belongsTo->player;
        $this->path = $path;
        $this->thumbnailPath = $thumbnailPath;
        $this->uploadMetadata = $uploadMetadata?->toArray();
        $this->createdAt = $createdAt;

        $directory = CopyPhotoLimits::directoryOf($this->player->id->toString());

        if (str_starts_with($path, $directory) === false || str_starts_with($thumbnailPath, $directory) === false) {
            throw new LogicException('A photo of a copy is stored only under its own player\'s private directory.');
        }

        $this->attachTo($belongsTo, $position);
        $this->changeCaption($caption);
    }

    /**
     * Copy to another collection (CollectionItemRows::copy()): a new row on the same objects, for the copy - with the
     * same place, caption and date. The objects stay as long as either row references them.
     */
    public function copyFor(CollectionItem $copy, UuidInterface $id): self
    {
        if ($this->collectionItem === null) {
            throw new LogicException('Only a photo of a collection item is copied with it.');
        }

        return new self(
            id: $id,
            belongsTo: $copy,
            path: $this->path,
            thumbnailPath: $this->thumbnailPath,
            position: $this->position,
            caption: $this->caption,
            uploadMetadata: $this->uploadMetadata(),
            createdAt: $this->createdAt,
        );
    }

    /**
     * Two items of one player become one (CollectionItemRows::becomeOne()): the leaving item's photo goes to the
     * staying item - before the leaving item is deleted, whose foreign key would cascade it away.
     */
    public function moveToItem(CollectionItem $item, int $position): void
    {
        $this->attachTo($item, $position);
    }

    /**
     * The puzzle left the player's home (sold or swapped): the photo stays with its "Previously owned" entry.
     */
    public function moveToPreviouslyOwned(PreviouslyOwnedPuzzle $entry, int $position): void
    {
        $this->attachTo($entry, $position);
    }

    public function changePosition(int $position): void
    {
        $this->position = max(0, $position);
    }

    /**
     * @throws InvalidCopyPhotoCaption
     */
    public function changeCaption(null|string $caption): void
    {
        $caption = $caption !== null ? trim($caption) : null;

        if ($caption === null || $caption === '') {
            $this->caption = null;

            return;
        }

        if (mb_check_encoding($caption, 'UTF-8') === false || preg_match('/[\x00-\x1F\x7F]/u', $caption) === 1 || mb_strlen($caption) > CopyPhotoLimits::CAPTION_MAX) {
            throw new InvalidCopyPhotoCaption();
        }

        $this->caption = $caption;
    }

    public function uploadMetadata(): null|UploadedImageMetadata
    {
        return UploadedImageMetadata::fromArray($this->uploadMetadata);
    }

    /**
     * Exactly one parent, always of the photo's own player.
     */
    private function attachTo(CollectionItem|PreviouslyOwnedPuzzle $parent, int $position): void
    {
        if ($parent->player->id->equals($this->player->id) === false) {
            throw new LogicException('A photo of a copy never moves between two players.');
        }

        if ($parent instanceof CollectionItem) {
            $this->collectionItem = $parent;
            $this->previouslyOwnedPuzzle = null;
        } else {
            $this->previouslyOwnedPuzzle = $parent;
            $this->collectionItem = null;
        }

        $this->changePosition($position);
    }
}
