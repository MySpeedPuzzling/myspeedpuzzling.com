<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class NotifiedStopwatch
{
    /**
     * @param null|string $name the player's own name of it - its puzzle is not named, it may be secret
     */
    public function __construct(
        public string $id,
        public null|string $name,
    ) {
    }
}
