<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;

readonly final class CollectionOverview
{
    public function __construct(
        public string $playerId,
        public null|string $collectionId,
        public string $name,
        public null|string $description,
        public CollectionVisibility $visibility,
        // Null = the main collection or another built-in list
        public null|CollectionType $type = null,
        // Null = what the type brings (look())
        public null|CollectionIcon $icon = null,
        public null|CollectionColor $color = null,
        // Stands above the main collection (CollectionOrder)
        public bool $beforeMain = false,
        // The organization it belongs to (organization-collections.md) - read only for its holder and its team
        public null|string $organizationId = null,
        public null|string $organizationName = null,
    ) {
    }

    public function belongsToOrganization(): bool
    {
        return $this->organizationId !== null;
    }

    /**
     * Does it hold the player's own puzzles (OwnedCollectionItem)? Only those have copies, photos of them and labels,
     * and can be lent or sold from here.
     */
    public function look(): CollectionLook
    {
        return CollectionLook::of($this->type ?? CollectionType::Owned, $this->icon, $this->color);
    }

    public function countsAsOwned(): bool
    {
        return OwnedCollectionItem::in($this->type, $this->organizationId !== null);
    }
}
