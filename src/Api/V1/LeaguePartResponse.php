<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

/**
 * One part of a league shown in parts (leagues/side-tables.md): `key` is what `?table=` takes, `kind` = `everybody` |
 * `side` | `divisions`, `name` null = the site's own word for it.
 */
final readonly class LeaguePartResponse
{
    public function __construct(
        public string $key,
        public string $kind,
        public null|string $name,
    ) {
    }
}
