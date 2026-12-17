<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionVisibility;

readonly final class EditSystemCollection
{
    public function __construct(
        public string $playerId,
        public CollectionVisibility $visibility,
        // Null = the look of "My puzzles" (CollectionLook::ofMainCollection())
        public null|CollectionIcon $icon = null,
        public null|CollectionColor $color = null,
    ) {
    }
}
