<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;

readonly final class CollectionOverviewWithCount
{
    public function __construct(
        public null|string $collectionId,
        public string $name,
        public null|string $description,
        public CollectionVisibility $visibility,
        public DateTimeImmutable $createdAt,
        public int $itemCount,
        public bool $isSystemCollection,
        public bool $isUnsolvedPuzzles = false,
        public bool $isWishList = false,
        public bool $isSellSwapList = false,
        public bool $isLendBorrowList = false,
        public bool $isSolvedPuzzles = false,
        public int $lentCount = 0,
        public int $borrowedCount = 0,
        // Null = a built-in list
        public null|CollectionType $type = null,
        // Null = what the type brings (look())
        public null|CollectionIcon $icon = null,
        public null|CollectionColor $color = null,
        // Stands above the main collection (CollectionOrder)
        public bool $beforeMain = false,
        // The organization it belongs to (organization-collections.md) - listed only to its holder
        public null|string $organizationId = null,
        public null|string $organizationName = null,
    ) {
    }

    public function belongsToOrganization(): bool
    {
        return $this->organizationId !== null;
    }

    /**
     * Custom collections and the main one (`isSystemCollection`, its look from the player); null = a built-in list,
     * which keeps its own look
     */
    public function look(): null|CollectionLook
    {
        if ($this->type === null && $this->isSystemCollection === false) {
            return null;
        }

        return CollectionLook::of($this->type ?? CollectionType::Owned, $this->icon, $this->color);
    }

    public function isPublic(): bool
    {
        return $this->visibility === CollectionVisibility::Public;
    }
}
