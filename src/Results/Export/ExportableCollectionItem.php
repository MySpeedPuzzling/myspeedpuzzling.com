<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Export;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Collection;

readonly final class ExportableCollectionItem
{
    // `copies` and `photos` came later (home collection) - new columns at the end of the item's own ones, FORMAT_VERSION
    // unchanged. `photos` = how many photos of the copy the player keeps on the item - a count, never a URL: the photos
    // are private objects reached only by short-lived URLs minted for their owner.
    // `done_at` (1b, docs/features/collections/types-and-look.md): when a To do, Ordered or Wishlist item was done, else empty.
    // `added_by` (4, types-and-look.md "Adding together"): somebody the collection is shared with put it there - as the owner
    // sees them (a masked or former player without a name); empty = the owner.
    public const array COLUMNS = ['collection_item_id', 'collection_id', 'collection_name', 'added_at', 'comment', 'copies', 'photos', 'done_at', 'added_by'];

    public function __construct(
        public string $collectionItemId,
        public null|string $collectionId,
        public null|string $collectionName,
        public DateTimeImmutable $addedAt,
        public null|string $comment,
        public null|ExportablePuzzle $puzzle,
        public int $copies = 1,
        public int $photos = 0,
        public null|DateTimeImmutable $doneAt = null,
        public bool $addedBySomeoneElse = false,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromDatabaseRow(array $row, string $uploadedAssetsBaseUrl): self
    {
        /** @var array{collection_item_id: string, collection_id: null|string, collection_name: null|string, added_at: string, comment: null|string, copies: int, photos?: int|string, done_at?: null|string, added_by_someone_else?: bool} $row */
        return new self(
            collectionItemId: $row['collection_item_id'],
            collectionId: $row['collection_id'],
            collectionName: $row['collection_name'],
            addedAt: new DateTimeImmutable($row['added_at']),
            comment: $row['comment'],
            puzzle: ExportablePuzzle::fromDatabaseRow($row, $uploadedAssetsBaseUrl),
            copies: $row['copies'],
            photos: (int) ($row['photos'] ?? 0),
            doneAt: isset($row['done_at']) ? new DateTimeImmutable($row['done_at']) : null,
            addedBySomeoneElse: $row['added_by_someone_else'] ?? false,
        );
    }

    /**
     * The system collection has no row of its own: its id is Collection::SYSTEM_ID so items join to it.
     *
     * @return array<string, scalar|null>
     */
    public function toColumns(string $systemCollectionName, null|string $addedBy): array
    {
        return [
            'collection_item_id' => $this->collectionItemId,
            'collection_id' => $this->collectionId ?? Collection::SYSTEM_ID,
            'collection_name' => $this->collectionId === null ? $systemCollectionName : $this->collectionName,
            'added_at' => $this->addedAt->format('Y-m-d H:i:s'),
            'comment' => $this->comment,
            'copies' => $this->copies,
            'photos' => $this->photos,
            'done_at' => $this->doneAt?->format('Y-m-d H:i:s'),
            'added_by' => $addedBy,
        ];
    }
}
