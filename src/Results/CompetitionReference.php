<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\EditionName;

/**
 * A competition a page links to: a standalone event, an edition of a series, or a whole series (a tag moves
 * to the series when its competition is converted into one). Puzzle pages link the publicly visible ones;
 * joining or leaving a competition returns to its page (CompetitionDetailUrl).
 *
 * Routing follows templates/_competition_badge.html.twig: standalone → event_detail, edition →
 * edition_detail (an edition slug is only unique within its series), whole series →
 * competition_series_detail. Without the slugs a route needs there is no link, only the name.
 */
readonly final class CompetitionReference
{
    public function __construct(
        public string $name,
        public null|string $slug,
        public null|string $seriesName = null,
        public null|string $seriesSlug = null,
        public bool $isSeries = false,
    ) {
    }

    /**
     * Full names, never shortcuts: this is prose ("Used at World Jigsaw Puzzle Championship 2024"), the words
     * people search for. An edition carries its series name once: not when it is named like the series, and an
     * edition name starting with it loses that start ("Euro Jigsaw Jam · #168", EditionName).
     */
    public function displayName(): string
    {
        if ($this->seriesName === null) {
            return $this->name;
        }

        $editionName = EditionName::withoutSeries($this->name, $this->seriesName);

        return $editionName === null ? $this->name : $this->seriesName . ' · ' . $editionName;
    }

    public function routeName(): null|string
    {
        if ($this->slug === null) {
            return null;
        }

        if ($this->isSeries) {
            return 'competition_series_detail';
        }

        if ($this->seriesName !== null) {
            return $this->seriesSlug !== null ? 'edition_detail' : null;
        }

        return 'event_detail';
    }

    /**
     * The page of one round's results - its `roundSlug` goes with routeParameters()
     */
    public function roundResultsRouteName(): null|string
    {
        return match ($this->routeName()) {
            'event_detail' => 'event_round_results',
            'edition_detail' => 'edition_round_results',
            default => null,
        };
    }

    /**
     * @return array<string, string>
     */
    public function routeParameters(): array
    {
        return match ($this->routeName()) {
            'event_detail', 'competition_series_detail' => ['slug' => (string) $this->slug],
            'edition_detail' => ['seriesSlug' => (string) $this->seriesSlug, 'editionSlug' => (string) $this->slug],
            default => [],
        };
    }
}
