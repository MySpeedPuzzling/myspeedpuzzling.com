<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

final class LeagueListItemResponse
{
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        // solo | duo | team
        public string $category,
        public null|string $description,
        public LeagueHomeResponse $home,
    ) {
    }
}
