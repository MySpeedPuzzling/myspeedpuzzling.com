<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * What of a league shown in parts a public answer shows (side-tables.md): the part's key and, in the table of
 * everybody, one date by its position. Both null for every other league. Made by LeaguePublicRenderer::shown().
 *
 * `division`: the table the page opens (`?division=`: its number in the organiser's order, `overall`), null = the viewer's own
 * or the first. Only the page asks for it: the other tables are in the answer too, the browser switches between them.
 */
readonly final class LeagueShown
{
    public function __construct(
        public null|string $table = null,
        public null|int $round = null,
        public null|string $division = null,
    ) {
    }

    /**
     * Its share of a guest cache key - '' for a whole league opened as usual, whose keys stay as they were.
     */
    public function cacheKey(): string
    {
        return ($this->table === null ? '' : '_' . sha1($this->table) . '_' . $this->round) . ($this->division === null ? '' : '_d' . $this->division);
    }
}
