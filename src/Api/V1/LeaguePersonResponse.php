<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

final class LeaguePersonResponse
{
    public function __construct(
        public string $name,
        public null|string $country,
        // null for a private profile or a person without one
        public null|string $playerCode,
    ) {
    }
}
