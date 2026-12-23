<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CollectionLevel;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * A collection somebody shared with the viewer ("Shared with you" on the viewer's own library). `collectionId` null =
 * the owner's main collection.
 */
readonly final class SharedCollectionOverview
{
    public function __construct(
        public string $ownerId,
        public string $ownerCode,
        public null|string $ownerName,
        public null|CountryCode $ownerCountry,
        public null|string $ownerAvatar,
        public null|string $collectionId,
        public null|string $collectionName,
        public int $itemCount,
        public CollectionLook $look,
        // What the viewer may do there right now (CollectionAccess)
        public CollectionLevel $level = CollectionLevel::See,
        // An organization's collection: shown in place of the owner, who holds it and stays unnamed (organization-collections.md O13)
        public null|string $organizationName = null,
    ) {
    }
}
