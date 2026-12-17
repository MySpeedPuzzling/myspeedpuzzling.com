<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Export;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;

readonly final class ExportableCollection
{
    public function __construct(
        public string $collectionId,
        public string $name,
        public null|string $description,
        public CollectionVisibility $visibility,
        public DateTimeImmutable $createdAt,
        public CollectionType $type = CollectionType::Owned,
        public null|CollectionLook $look = null,
        // Stands above the main collection (CollectionOrder)
        public bool $beforeMain = false,
    ) {
    }

    /**
     * @param array{collection_id: string, name: string, description: null|string, visibility: string, created_at: string, type: string, icon: null|string, color: null|string, before_main: bool} $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            collectionId: $row['collection_id'],
            name: $row['name'],
            description: $row['description'],
            visibility: CollectionVisibility::from($row['visibility']),
            createdAt: new DateTimeImmutable($row['created_at']),
            type: CollectionType::from($row['type']),
            look: CollectionLook::fromStored($row['type'], $row['icon'], $row['color']),
            beforeMain: $row['before_main'],
        );
    }
}
