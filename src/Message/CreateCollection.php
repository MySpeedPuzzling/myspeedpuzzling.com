<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;

readonly final class CreateCollection
{
    public function __construct(
        public string $collectionId,
        public string $playerId,
        public string $name,
        public null|string $description,
        public CollectionVisibility $visibility,
        public CollectionType $type = CollectionType::Owned,
        // Null = what the type brings (CollectionLook)
        public null|CollectionIcon $icon = null,
        public null|CollectionColor $color = null,
    ) {
    }
}
