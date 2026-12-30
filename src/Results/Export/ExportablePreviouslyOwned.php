<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Export;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Results\OfferedBox;
use SpeedPuzzling\Web\Value\HowPuzzleLeft;

/**
 * One "Previously owned" entry in the library export (docs/features/data-export.md, section `previously_owned`): what
 * a puzzle that left home kept, with the sale it links to (price, currency and buyer as `sold_swapped` words them - null once that
 * row is gone). The owner's own values come as extra columns (OwnCustomValuesInExport); the photos only as a count.
 */
readonly final class ExportablePreviouslyOwned
{
    public const array COLUMNS = [
        'previously_owned_id',
        'left_at',
        'how',
        'copies',
        'comment',
        'collections',
        'owned_since',
        'sold_swapped_item_id',
        'price',
        'buyer_name',
        'buyer_code',
        'buyer_is_registered',
        'photos',
        'currency',
    ];

    /**
     * @param list<string> $collectionNames the main collection as Collection::SYSTEM_ID
     */
    public function __construct(
        public string $previouslyOwnedId,
        public DateTimeImmutable $leftAt,
        public HowPuzzleLeft $how,
        public int $copies,
        public null|string $comment,
        public array $collectionNames,
        public null|DateTimeImmutable $ownedSince,
        public null|string $soldSwappedItemId,
        public null|float $price,
        public null|string $buyerName,
        public null|string $buyerCode,
        public bool $buyerRegistered,
        public int $photos,
        public null|string $currency,
        public null|ExportablePuzzle $puzzle,
        public null|OfferedBox $box = null,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, OfferedBox> $boxes by sale
     */
    public static function fromDatabaseRow(array $row, string $uploadedAssetsBaseUrl, array $boxes = []): self
    {
        /** @var array{previously_owned_id: string, left_at: string, how: string, copies: int|string, comment: null|string, collection_names: null|string, owned_since: null|string, sold_swapped_item_id: null|string, price: null|float|string, buyer_name: null|string, buyer_code: null|string, buyer_registered: bool, photos: int|string, currency: null|string} $row */
        $names = $row['collection_names'] !== null ? json_decode($row['collection_names'], true) : [];

        return new self(
            previouslyOwnedId: $row['previously_owned_id'],
            leftAt: new DateTimeImmutable($row['left_at']),
            how: HowPuzzleLeft::tryFrom($row['how']) ?? HowPuzzleLeft::Sold,
            copies: (int) $row['copies'],
            comment: $row['comment'],
            collectionNames: is_array($names) ? array_values(array_filter($names, is_string(...))) : [],
            ownedSince: $row['owned_since'] !== null ? new DateTimeImmutable($row['owned_since']) : null,
            soldSwappedItemId: $row['sold_swapped_item_id'],
            price: $row['price'] === null ? null : (float) $row['price'],
            buyerName: $row['buyer_name'],
            buyerCode: $row['buyer_code'],
            buyerRegistered: $row['buyer_registered'],
            photos: (int) $row['photos'],
            currency: $row['currency'],
            puzzle: ExportablePuzzle::fromDatabaseRow($row, $uploadedAssetsBaseUrl),
            box: $boxes[$row['sold_swapped_item_id'] ?? ''] ?? null,
        );
    }

    /**
     * @return array<string, scalar|null>
     */
    public function toColumns(string $systemCollectionName): array
    {
        return [
            'previously_owned_id' => $this->previouslyOwnedId,
            'left_at' => $this->leftAt->format('Y-m-d H:i:s'),
            'how' => $this->how->value,
            'copies' => $this->copies,
            'comment' => $this->comment,
            'collections' => implode('; ', array_map(
                static fn (string $name): string => $name === Collection::SYSTEM_ID ? $systemCollectionName : $name,
                $this->collectionNames,
            )),
            'owned_since' => $this->ownedSince?->format('Y-m-d H:i:s'),
            'sold_swapped_item_id' => $this->soldSwappedItemId,
            'price' => $this->price,
            'buyer_name' => $this->buyerName,
            'buyer_code' => $this->buyerCode,
            'buyer_is_registered' => $this->buyerRegistered,
            'photos' => $this->photos,
            'currency' => $this->currency,
        ];
    }
}
