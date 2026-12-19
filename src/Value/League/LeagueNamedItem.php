<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * A division or a side in SetLeagueDivisions / SetLeagueGroups: an existing one by its id (renamed in place), or a new
 * one (id null). The list's order is their order. A division's `shortName` (its mark, moving-divisions.md Part 1): a text
 * or null = set it (empty = none), false = keep it as it is (sides have none).
 */
final readonly class LeagueNamedItem
{
    public function __construct(
        public null|string $id,
        public string $name,
        public false|null|string $shortName = false,
    ) {
    }
}
