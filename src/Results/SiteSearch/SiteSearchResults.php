<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\SiteSearch;

use SpeedPuzzling\Web\Results\ArtistOption;
use SpeedPuzzling\Web\Results\PlayerIdentification;
use SpeedPuzzling\Web\Results\PuzzleOverview;

/**
 * What the site search answers for a typed text (SiteSearch): the groups and the order to show them in - the group
 * holding the best name match first.
 */
readonly final class SiteSearchResults
{
    public const string PUZZLES = 'puzzles';
    public const string PLAYERS = 'players';
    public const string ORGANIZERS = 'organizers';
    public const string BRANDS = 'brands';
    public const string EVENTS = 'events';
    public const string ARTISTS = 'artists';

    /**
     * The order of groups that match equally well
     */
    public const array DEFAULT_ORDER = [self::PUZZLES, self::PLAYERS, self::ORGANIZERS, self::BRANDS, self::EVENTS, self::ARTISTS];

    /**
     * @param list<PuzzleOverview> $puzzles
     * @param list<PlayerIdentification> $players
     * @param list<SiteSearchOrganizer> $organizers
     * @param list<SiteSearchBrand> $brands
     * @param list<SiteSearchEvent> $events
     * @param list<ArtistOption> $artists
     * @param list<string> $order every group name once
     */
    public function __construct(
        public string $query,
        public array $puzzles,
        public int $puzzlesCount,
        public array $players,
        public array $organizers,
        public array $brands,
        public array $events,
        public array $artists,
        public array $order,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->puzzles === []
            && $this->players === []
            && $this->organizers === []
            && $this->brands === []
            && $this->events === []
            && $this->artists === [];
    }
}
