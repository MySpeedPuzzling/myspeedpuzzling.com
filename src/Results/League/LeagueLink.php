<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * A link to a public league from an event, edition, series or organization page (leagues PUB) - read in the page's own
 * statement (GetLeaguePublicHead::sqlPublicLeaguesJson()): published leagues with a publicly visible home only.
 */
readonly final class LeagueLink
{
    public function __construct(
        public string $name,
        public string $slug,
    ) {
    }

    /**
     * @return list<self>
     */
    public static function listFromJson(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }

        $items = json_decode($json, true);
        $links = [];

        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && is_string($item['name'] ?? null) && is_string($item['slug'] ?? null)) {
                $links[] = new self($item['name'], $item['slug']);
            }
        }

        return $links;
    }
}
