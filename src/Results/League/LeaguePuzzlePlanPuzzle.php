<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * One puzzle of a set on the puzzle plan. `id` is for the server only: a puzzle the site still keeps secret is told by
 * its letter alone - pages, print and API write `key` (the puzzle's id, for a secret one the id of its place on a
 * night) and `name` / `image` / `pieces` are null then.
 */
final readonly class LeaguePuzzlePlanPuzzle
{
    public function __construct(
        public string $id,
        public string $key,
        public string $letter,
        // 0 = on the nights but not in the set
        public int $copies,
        public bool $secret,
        public null|string $name,
        public null|string $image,
        public null|int $pieces,
        public null|string $brand,
        // 1..12, the chip's colour
        public int $colour,
    ) {
    }
}
