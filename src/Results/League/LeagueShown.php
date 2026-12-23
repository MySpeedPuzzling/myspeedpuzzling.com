<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * What of a league shown in parts a public answer shows (side-tables.md): the part's key and, in the table of
 * everybody, one date by its position. Both null for every other league. Made by LeaguePublicRenderer::shown().
 */
readonly final class LeagueShown
{
    public function __construct(
        public null|string $table = null,
        public null|int $round = null,
    ) {
    }

    /**
     * Its share of a guest cache key - '' for a league without parts, whose keys stay as they were.
     */
    public function cacheKey(): string
    {
        return $this->table === null ? '' : '_' . sha1($this->table) . '_' . $this->round;
    }
}
