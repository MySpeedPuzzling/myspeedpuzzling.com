<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CollectionType;

final class CollectionResponse
{
    /** "owned" for the default collection (docs/features/collections/types-and-look.md) */
    public string $type;

    /** The icon it shows - its own pick, else the type's (a Bootstrap Icons name) */
    public string $icon;

    /** The colour it shows - its own pick, else the type's */
    public string $color;

    public string $colorHex;

    public function __construct(
        public string $collectionId,
        public string $name,
        public null|string $description,
        public string $visibility,
        null|CollectionType $collectionType = null,
        null|CollectionLook $look = null,
    ) {
        $collectionType ??= CollectionType::Owned;
        $look ??= CollectionLook::of($collectionType, null, null);
        $this->type = $collectionType->value;
        $this->icon = $look->icon->value;
        $this->color = $look->color->value;
        $this->colorHex = $look->color->hex();
    }
}
