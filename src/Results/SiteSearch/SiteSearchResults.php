<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\SiteSearch;

use SpeedPuzzling\Web\Results\ArtistOption;
use SpeedPuzzling\Web\Results\OwnCopy;
use SpeedPuzzling\Web\Results\OwnPuzzleMarks;
use SpeedPuzzling\Web\Results\PlayerIdentification;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Results\PuzzleDifficultyResult;
use SpeedPuzzling\Web\Results\PuzzleOverview;

/**
 * What the site search answers for a typed text (SiteSearch): the groups and the order to show them in - the group
 * holding the best name match first -, every group's real total (the filter chips' numbers, counted by the very
 * statements that read the rows) and the type shown: `all` (the mixed view) or one group with up to
 * SiteSearch::TYPE_LIMIT rows.
 */
readonly final class SiteSearchResults
{
    public const string ALL = 'all';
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
     * @param array<string, int> $counts every group's total, by group name
     * @param string $type self::ALL or one group name
     * @param array<string, OwnCopy> $ownCopies the signed-in viewer's own copies of the puzzles shown, by puzzle id
     * @param list<PuzzleBoxView> $boxes boxes named like the text, above the puzzles - in no number of the chips
     * @param null|string $correctedQuery the text the results are for, when the typed one found nothing and a typing mistake
     *     in it was repaired
     * @param null|OwnPuzzleMarks $marks the signed-in viewer's ticks and hearts of the puzzles shown, null for a guest
     * @param array<string, int> $myTimes the viewer's best solo times of the puzzles shown, seconds by puzzle id
     * @param null|array<string, PuzzleDifficultyResult> $difficulties of the puzzles shown, by puzzle id - null: not a member
     */
    public function __construct(
        public string $query,
        public array $puzzles,
        public array $players,
        public array $organizers,
        public array $brands,
        public array $events,
        public array $artists,
        public array $order,
        public array $counts = [],
        public string $type = self::ALL,
        public array $ownCopies = [],
        public array $boxes = [],
        public null|string $correctedQuery = null,
        public null|OwnPuzzleMarks $marks = null,
        public array $myTimes = [],
        public null|array $difficulties = null,
    ) {
    }

    /**
     * The text to mark in the names and to open the lists with
     */
    public function searchedQuery(): string
    {
        return $this->correctedQuery ?? $this->query;
    }

    /**
     * A requested type as one the search knows - anything else is the mixed view
     */
    public static function type(mixed $requested): string
    {
        return is_string($requested) && in_array($requested, self::DEFAULT_ORDER, true) ? $requested : self::ALL;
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

    /**
     * The difficulty is for members; a puzzle not rated yet says so
     */
    public function showsDifficulty(): bool
    {
        return $this->difficulties !== null;
    }

    public function ownCopyOf(string $puzzleId): null|OwnCopy
    {
        return $this->ownCopies[$puzzleId] ?? null;
    }

    public function count(string $group): int
    {
        return $this->counts[$group] ?? 0;
    }

    public function puzzlesCount(): int
    {
        return $this->count(self::PUZZLES);
    }

    /**
     * The groups with any result, in the order they are shown
     *
     * @return list<string>
     */
    public function types(): array
    {
        return array_values(array_filter($this->order, fn (string $group): bool => $this->count($group) > 0));
    }

    /**
     * The chip row shows only when there is something to choose from: at least two kinds of results
     */
    public function showsFilters(): bool
    {
        return count($this->types()) >= 2;
    }

    /**
     * The groups shown: all of them in the mixed view, the one chosen otherwise
     *
     * @return list<string>
     */
    public function shownGroups(): array
    {
        return $this->type === self::ALL ? $this->order : [$this->type];
    }
}
