<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * Where a league lives: a series or an organization (`kind`).
 */
final class LeagueHomeResponse
{
    public function __construct(
        public string $kind,
        public string $id,
        public string $name,
        public null|string $slug,
        public null|string $organizationName,
    ) {
    }
}
