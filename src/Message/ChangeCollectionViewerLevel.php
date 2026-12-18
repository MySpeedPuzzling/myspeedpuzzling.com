<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\CollectionLevel;

readonly final class ChangeCollectionViewerLevel
{
    public function __construct(
        public string $ownerId,
        public string $collectionId,
        public string $viewerId,
        public CollectionLevel $level,
    ) {
    }
}
