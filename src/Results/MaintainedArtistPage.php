<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * An artist page a player looks after (docs/features/artists/README.md "P6") - the player header's "Artist" link and
 * "Your artist pages" on For artists.
 */
readonly final class MaintainedArtistPage
{
    public function __construct(
        public string $artistId,
        public string $name,
        public string $slug,
    ) {
    }

    /**
     * The json_agg of GetArtistMaintainers::sqlPagesOf() - anything else is left out.
     *
     * @return list<self>
     */
    public static function listFromJson(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : $json;

        if (is_array($decoded) === false) {
            return [];
        }

        $pages = [];

        foreach ($decoded as $row) {
            if (is_array($row) && is_string($row['id'] ?? null) && is_string($row['name'] ?? null) && is_string($row['slug'] ?? null)) {
                $pages[] = new self($row['id'], $row['name'], $row['slug']);
            }
        }

        return $pages;
    }
}
