<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Query\GetOrganizations;
use SpeedPuzzling\Web\Query\GetOwnCopiesOfPuzzles;
use SpeedPuzzling\Web\Query\GetOwnMarksOnPuzzles;
use SpeedPuzzling\Web\Query\GetPlayerBestSoloTimes;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetPuzzleDifficulty;
use SpeedPuzzling\Web\Query\SearchBrands;
use SpeedPuzzling\Web\Query\SearchEvents;
use SpeedPuzzling\Web\Query\SearchPlayers;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchEvent;
use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchOrganizer;
use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchResults;
use SpeedPuzzling\Web\Value\ArtistName;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\EventsTextQuery;
use SpeedPuzzling\Web\Value\FallbackPuzzleSearch;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PuzzleSearchCriteria;
use SpeedPuzzling\Web\Value\PuzzleSearchQuery;
use SpeedPuzzling\Web\Value\SearchText;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The site search (docs/features/site-search.md): the web overlay, the search page and the apps' native search screen
 * all ask this one service. Every group reads through the read side's rules:
 * - puzzles: SearchPuzzle (PuzzleTextSearch - hidden puzzles stay hidden); the boxes named like the text above them
 *   (GetPuzzleBoxes::named() - never by, nor with, a puzzle that is hidden);
 * - players: SearchPlayers::fulltext() - blocked players never (HiddenPlayers), a private player only by the exact code
 *   and then masked (PrivateProfileAccess);
 * - organizers: the organizations directory's own rows (IsOrganizationPubliclyVisible) - the events page's text rule;
 * - events: SearchEvents (publicly visible only - never a draft, unapproved or rejected) - the events page's text rule,
 *   a series found by its name keeps its editions out;
 * - brands: SearchBrands; artists: GetArtists::forFilter() (as the old search).
 * The group holding the best name match comes first: a name equal to the text, then one starting with it, then one
 * holding every typed word; equal groups keep SiteSearchResults::DEFAULT_ORDER. An organizer or a brand named exactly as
 * typed outranks even an exact puzzle or player match ("Ravensburger" → the brand's page, not a puzzle of that name) and
 * is the first item of its group.
 *
 * When no group has anything, the puzzles are tried once more (PuzzleSearchFallback): the words in any order, then the
 * text with its typing mistakes repaired - with the brands and artists of the repaired text, never people, organizers or
 * events. A search for people is answered as typed: a repair would say something about who is here.
 */
readonly final class SiteSearch
{
    public const int PUZZLES_LIMIT = 8;
    public const int PLAYERS_LIMIT = 4;
    public const int ORGANIZERS_LIMIT = 3;
    public const int BRANDS_LIMIT = 3;
    public const int EVENTS_LIMIT = 5;
    public const int ARTISTS_LIMIT = 3;
    /** Boxes found by their name, above the puzzles - the puzzles' chip shows up to TYPE_LIMIT of them */
    public const int BOXES_LIMIT = 3;
    /** A chosen filter chip shows up to this many of its type (puzzles then "Show all N puzzles") */
    public const int TYPE_LIMIT = 30;

    /** Longer text is cut - nobody types a paragraph into a search field */
    public const int MAX_LENGTH = 100;

    private const int TIER_NONE = 0;
    private const int TIER_WORDS = 1;
    private const int TIER_START = 2;
    private const int TIER_EXACT = 3;
    /** An organizer or a brand named exactly as typed - its page is where the person is going */
    private const int TIER_EXACT_DESTINATION = 4;

    public function __construct(
        private SearchPuzzle $searchPuzzle,
        private SearchPlayers $searchPlayers,
        private GetArtists $getArtists,
        private SearchBrands $searchBrands,
        private GetOrganizations $getOrganizations,
        private SearchEvents $searchEvents,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
        private SiteSearchFolds $folds,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private GetOwnCopiesOfPuzzles $getOwnCopiesOfPuzzles,
        private GetOwnMarksOnPuzzles $getOwnMarksOnPuzzles,
        private GetPlayerBestSoloTimes $getPlayerBestSoloTimes,
        private GetPuzzleDifficulty $getPuzzleDifficulty,
        private GetPuzzleBoxes $getPuzzleBoxes,
        private PuzzleSearchFallback $puzzleSearchFallback,
    ) {
    }

    public static function normalize(string $query): string
    {
        return trim(mb_substr(trim($query), 0, self::MAX_LENGTH));
    }

    /**
     * @param string $type SiteSearchResults::ALL (the mixed view, each group capped) or one group - that group up to
     *                     TYPE_LIMIT rows; a type with nothing for this text answers the mixed view
     */
    public function search(string $query, string $locale, string $type = SiteSearchResults::ALL): SiteSearchResults
    {
        $query = self::normalize($query);
        $textQuery = EventsTextQuery::fromUserInput($query);
        $type = SiteSearchResults::type($type);

        if ($query === '' || $textQuery->isEmpty()) {
            return new SiteSearchResults($query, [], [], [], [], [], [], SiteSearchResults::DEFAULT_ORDER);
        }

        $results = $this->read($query, $textQuery, $locale, $type);

        if ($results->isEmpty() === false || $type === SiteSearchResults::PLAYERS) {
            return $results;
        }

        $fallback = $this->puzzleSearchFallback->find($query, $this->searchPuzzle->countEach(...));

        return $fallback === null
            ? $results
            : $this->read($query, EventsTextQuery::fromUserInput($fallback->text), $locale, $type, $fallback);
    }

    private function read(string $typed, EventsTextQuery $textQuery, string $locale, string $type, null|FallbackPuzzleSearch $fallback = null): SiteSearchResults
    {
        $query = $fallback->text ?? $typed;
        $isTyped = $fallback === null;
        $inAnyOrder = $fallback !== null && $fallback->inAnyOrder;

        // The chosen group reads more rows; every other one its usual few. The counts come from the same statements
        $limit = static fn (string $group, int $default): int => $type === $group ? self::TYPE_LIMIT : $default;

        $puzzles = [];
        $puzzlesCount = 0;

        // Nothing that folds to a term (spaces, invisible characters) would list the whole catalogue
        if (PuzzleSearchQuery::fromUserInput($query)->isEmpty() === false) {
            $puzzlesLimit = $limit(SiteSearchResults::PUZZLES, self::PUZZLES_LIMIT);
            $puzzles = $this->searchPuzzle->byUserInput(
                brandId: null,
                search: $query,
                pieces: PiecesRange::any(),
                tag: null,
                sortBy: PuzzleSearchCriteria::BEST_MATCH,
                limit: $puzzlesLimit,
                inAnyOrder: $inAnyOrder,
            );
            $puzzlesCount = count($puzzles) < $puzzlesLimit
                ? count($puzzles)
                : $fallback->puzzlesCount ?? $this->searchPuzzle->countByUserInput(brandId: null, search: $query, pieces: PiecesRange::any(), tag: null);
        }

        // The name of a box finds its puzzles too (PuzzleTextSearch::boxTest()): without a puzzle there is no box to ask for
        $boxes = $puzzles === [] || $inAnyOrder ? [] : array_slice($this->getPuzzleBoxes->named($query), 0, $limit(SiteSearchResults::PUZZLES, self::BOXES_LIMIT));

        // "#PLAYER2" is how a code is shown - the code itself has no "#"
        $playerQuery = ltrim($query, '#');
        [$players, $playersCount] = $playerQuery === '' || $isTyped === false
            ? [[], 0]
            : $this->searchPlayers->fulltextCounted($playerQuery, $limit(SiteSearchResults::PLAYERS, self::PLAYERS_LIMIT));
        [$artists, $artistsCount] = ArtistName::key($query) === '' || $inAnyOrder
            ? [[], 0]
            : $this->getArtists->forFilterCounted($query, $limit(SiteSearchResults::ARTISTS, self::ARTISTS_LIMIT));
        // SearchBrands puts an exact name first by Postgres' fold - the same by SearchText::fold() (apostrophes, ß…)
        [$brands, $brandsCount] = $inAnyOrder ? [[], 0] : $this->searchBrands->byName($query, $limit(SiteSearchResults::BRANDS, self::BRANDS_LIMIT));
        $exactFirst = static fn ($a, $b): int => (self::tier($query, $textQuery, $b->name) === self::TIER_EXACT) <=> (self::tier($query, $textQuery, $a->name) === self::TIER_EXACT);
        // The mixed view's brands: the statement's first ones, an exact name among them first. With the Brands chip
        // chosen, an exact name further down comes first in the list - but the order of the groups (the chips) is
        // decided by the mixed view's rows, never by one a chip brought up
        $mixedViewBrands = array_slice($brands, 0, self::BRANDS_LIMIT);
        usort($mixedViewBrands, $exactFirst);
        usort($brands, $exactFirst);
        [$organizers, $organizersCount] = $isTyped === false ? [[], 0] : $this->organizers($query, $textQuery, $locale, $limit(SiteSearchResults::ORGANIZERS, self::ORGANIZERS_LIMIT));
        [$events, $eventsCount] = $isTyped === false ? [[], 0] : $this->events($query, $textQuery, $locale, $limit(SiteSearchResults::EVENTS, self::EVENTS_LIMIT));

        // The order is decided by the rows the mixed view shows - choosing a chip never reorders the chips
        $shownPuzzles = array_slice($puzzles, 0, self::PUZZLES_LIMIT);
        $shownBoxes = array_slice($boxes, 0, self::BOXES_LIMIT);
        $shownPlayers = array_slice($players, 0, self::PLAYERS_LIMIT);
        $tiers = [
            SiteSearchResults::PUZZLES => $this->bestTier($query, $textQuery, array_merge(...array_map(self::puzzleNames(...), $shownPuzzles), ...array_map(self::boxNames(...), $shownBoxes))),
            SiteSearchResults::PLAYERS => max(
                $this->bestTier($query, $textQuery, array_map(static fn ($player): null|string => $player->playerName, $shownPlayers)),
                $this->bestTier($playerQuery, $textQuery, array_map(static fn ($player): string => $player->playerCode, $shownPlayers)),
            ),
            SiteSearchResults::ORGANIZERS => $this->bestTier($query, $textQuery, array_map(static fn (SiteSearchOrganizer $organizer): string => $organizer->name, array_slice($organizers, 0, self::ORGANIZERS_LIMIT))),
            SiteSearchResults::BRANDS => $this->bestTier($query, $textQuery, array_map(static fn ($brand): string => $brand->name, $mixedViewBrands)),
            SiteSearchResults::EVENTS => $this->bestTier($query, $textQuery, array_map(static fn (SiteSearchEvent $event): string => $event->name, array_slice($events, 0, self::EVENTS_LIMIT))),
            // Every name of an artist counts - "Tom Shifter Wood" typed is an exact match of Tom Wood
            SiteSearchResults::ARTISTS => $this->bestTier($query, $textQuery, array_merge(...array_map(static fn ($artist): array => [$artist->name, ...$artist->otherNames], array_slice($artists, 0, self::ARTISTS_LIMIT)))),
        ];

        // A scanned or typed code of a shown puzzle is the best match there is
        if ($this->isCodeOfAny($query, $shownPuzzles)) {
            $tiers[SiteSearchResults::PUZZLES] = self::TIER_EXACT;
        }

        foreach ([SiteSearchResults::ORGANIZERS, SiteSearchResults::BRANDS] as $group) {
            if ($tiers[$group] === self::TIER_EXACT) {
                $tiers[$group] = self::TIER_EXACT_DESTINATION;
            }
        }

        $counts = [
            SiteSearchResults::PUZZLES => $puzzlesCount,
            SiteSearchResults::PLAYERS => $playersCount,
            SiteSearchResults::ORGANIZERS => $organizersCount,
            SiteSearchResults::BRANDS => $brandsCount,
            SiteSearchResults::EVENTS => $eventsCount,
            SiteSearchResults::ARTISTS => $artistsCount,
        ];

        // The chosen type has nothing for this text: the mixed view (its other groups were read with their usual limits)
        if ($type !== SiteSearchResults::ALL && $counts[$type] === 0) {
            $type = SiteSearchResults::ALL;
        }

        // What a puzzle's row says to the signed-in viewer: "You own this", the tick or the heart, their best time and for
        // members the difficulty. One statement each about the puzzles shown, none without a puzzle - never a read of
        // everything the player has: this runs with every typed letter
        $viewer = $puzzles !== [] ? $this->retrieveLoggedUserProfile->getProfile() : null;
        $puzzleIds = array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $puzzles);

        return new SiteSearchResults(
            query: $typed,
            puzzles: $puzzles,
            players: $players,
            organizers: $organizers,
            brands: $brands,
            events: $events,
            artists: $artists,
            order: self::order($tiers),
            counts: $counts,
            type: $type,
            ownCopies: $viewer !== null ? $this->getOwnCopiesOfPuzzles->ofPlayer($viewer->playerId, $puzzleIds) : [],
            boxes: $boxes,
            correctedQuery: $fallback?->correctedQuery,
            marks: $viewer !== null ? $this->getOwnMarksOnPuzzles->ofPlayer($viewer->playerId, $puzzleIds) : null,
            myTimes: $viewer !== null ? $this->getPlayerBestSoloTimes->forPuzzles($viewer->playerId, $puzzleIds) : [],
            difficulties: $viewer !== null && $viewer->activeMembership ? $this->getPuzzleDifficulty->forPuzzleList($puzzleIds) : null,
        );
    }

    /**
     * @param array<string, int> $tiers
     * @return list<string>
     */
    public static function order(array $tiers): array
    {
        $order = SiteSearchResults::DEFAULT_ORDER;
        $position = array_flip(SiteSearchResults::DEFAULT_ORDER);

        usort($order, static fn (string $a, string $b): int => [-($tiers[$a] ?? 0), $position[$a]] <=> [-($tiers[$b] ?? 0), $position[$b]]);

        return $order;
    }

    /**
     * How well a name matches: equal to the text (folded), starting with it, holding every typed word, or not at all
     */
    public static function tier(string $query, EventsTextQuery $textQuery, null|string $name): int
    {
        if ($name === null || $name === '') {
            return self::TIER_NONE;
        }

        $folded = SearchText::fold($name);
        $foldedQuery = SearchText::fold($query);

        return match (true) {
            $foldedQuery === '' => self::TIER_NONE,
            $folded === $foldedQuery => self::TIER_EXACT,
            str_starts_with($folded, $foldedQuery) => self::TIER_START,
            $textQuery->matches($folded) => self::TIER_WORDS,
            default => self::TIER_NONE,
        };
    }

    /**
     * @param list<null|string> $names
     */
    private function bestTier(string $query, EventsTextQuery $textQuery, array $names): int
    {
        $best = self::TIER_NONE;

        foreach ($names as $name) {
            $best = max($best, self::tier($query, $textQuery, $name));
        }

        return $best;
    }

    /**
     * @return list<string>
     */
    private static function puzzleNames(PuzzleOverview $puzzle): array
    {
        return [$puzzle->puzzleName, ...array_map(static fn ($name): string => $name->name, $puzzle->puzzleAlternativeNames->all())];
    }

    /**
     * @return list<string>
     */
    private static function boxNames(PuzzleBoxView $box): array
    {
        return [$box->name, ...array_map(static fn ($name): string => $name->name, $box->alternativeNames->all())];
    }

    /**
     * @param list<PuzzleOverview> $puzzles
     */
    private function isCodeOfAny(string $query, array $puzzles): bool
    {
        $code = SearchText::code($query);
        $searchQuery = PuzzleSearchQuery::fromUserInput($query);

        if ($code === '') {
            return false;
        }

        foreach ($puzzles as $puzzle) {
            // "RAVENSBURGER" in the brand code field of a Ravensburger puzzle is no code
            if ($searchQuery->isBrand($puzzle->manufacturerName)) {
                continue;
            }

            $codes = [...EanList::fromStored($puzzle->puzzleEan)->codes(), ...BrandCodeList::fromStored($puzzle->puzzleIdentificationNumber)->codes()];

            foreach ($codes as $puzzleCode) {
                if (ltrim(SearchText::code($puzzleCode), '0') === ltrim($code, '0')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The organizations directory's rows (publicly visible only) whose name, short name, region or country holds every
     * typed word; the best name match first, then the busiest - the first $limit and how many there are in all
     *
     * @return array{list<SiteSearchOrganizer>, int}
     */
    private function organizers(string $query, EventsTextQuery $textQuery, string $locale, int $limit): array
    {
        $rows = $this->getOrganizations->publicDirectory();
        $texts = $this->folds->foldAll('organizers_' . $locale, array_map(static fn ($row): string => implode(' ', array_filter([
            $row->name,
            $row->shortName,
            $row->region,
            $row->countryCode?->localizedName($locale),
            $row->countryCode?->value,
        ], static fn (null|string $part): bool => $part !== null && $part !== '')), $rows));
        $found = [];

        foreach ($rows as $index => $row) {
            $text = $texts[$index];

            if ($textQuery->matches($text) === false) {
                continue;
            }

            $found[] = [
                'tier' => max(self::tier($query, $textQuery, $row->name), self::tier($query, $textQuery, $row->shortName)),
                'organizer' => new SiteSearchOrganizer(
                    name: $row->name,
                    slug: $row->slug,
                    logo: $row->logo,
                    countryCode: $row->countryCode,
                    region: $row->region,
                    seriesCount: $row->seriesCount,
                    eventsCount: $row->eventCount,
                ),
            ];
        }

        usort($found, static fn (array $a, array $b): int => [$b['tier'], $b['organizer']->seriesCount + $b['organizer']->eventsCount, $a['organizer']->name]
            <=> [$a['tier'], $a['organizer']->seriesCount + $a['organizer']->eventsCount, $b['organizer']->name]);

        return [array_map(static fn (array $item): SiteSearchOrganizer => $item['organizer'], array_slice($found, 0, $limit)), count($found)];
    }

    /**
     * Publicly visible series and events whose name, series name, place, country or organizer holds every typed word:
     * series first (an event of a series found by its name stays out - the series page lists it), then upcoming ones
     * (running today and not dated yet included) soonest first, then past ones latest first - the first $limit and how
     * many there are in all (what the list would show without a limit: a series' editions kept out are not counted)
     *
     * @return array{list<SiteSearchEvent>, int}
     */
    private function events(string $query, EventsTextQuery $textQuery, string $locale, int $limit): array
    {
        $today = $this->clock->now()->format('Y-m-d');
        $series = [];
        $upcoming = [];
        $past = [];
        $seriesFound = [];
        $candidates = [];

        $rows = $this->searchEvents->allPublic();
        $texts = $this->folds->foldAll('events_' . $locale, array_map(static fn (array $row): string => implode(' ', array_filter([
            $row['name'],
            $row['seriesName'],
            $row['location'],
            $row['countryCode']?->localizedName($locale),
            $row['countryCode']?->value,
            $row['isOnline'] ? 'online' : null,
            $row['organizerName'],
            $row['organizerShortName'],
        ], static fn (null|string $part): bool => $part !== null && $part !== '')), $rows));

        foreach ($rows as $index => $row) {
            $text = $texts[$index];

            if ($textQuery->matches($text) === false) {
                continue;
            }

            if ($row['kind'] === 'series') {
                if ($row['slug'] === null) {
                    continue;
                }

                $seriesFound[$row['id']] = true;
                $series[] = [
                    'name' => $row['name'],
                    'tier' => self::tier($query, $textQuery, $row['name']),
                    'event' => new SiteSearchEvent(
                        name: $row['name'],
                        url: $this->urlGenerator->generate('competition_series_detail', ['slug' => $row['slug']]),
                        isSeries: true,
                        isUpcoming: false,
                        dateFrom: null,
                        dateTo: null,
                        location: $row['location'],
                        countryCode: $row['countryCode'],
                        isOnline: $row['isOnline'],
                    ),
                ];

                continue;
            }

            $candidates[] = $row;
        }

        foreach ($candidates as $row) {
            if ($row['seriesId'] !== null && isset($seriesFound[$row['seriesId']])) {
                continue;
            }

            $reference = new CompetitionReference(
                name: $row['name'],
                slug: $row['slug'],
                seriesName: $row['seriesName'],
                seriesSlug: $row['seriesSlug'],
            );
            $route = $reference->routeName();

            if ($route === null) {
                continue;
            }

            $ends = ($row['dateTo'] ?? $row['dateFrom'])?->format('Y-m-d');
            $event = new SiteSearchEvent(
                name: $reference->displayName(),
                url: $this->urlGenerator->generate($route, $reference->routeParameters()),
                isSeries: false,
                isUpcoming: $ends === null || $ends >= $today,
                dateFrom: $row['dateFrom'],
                dateTo: $row['dateTo'],
                location: $row['location'],
                countryCode: $row['countryCode'],
                isOnline: $row['isOnline'],
            );

            if ($event->isUpcoming) {
                $upcoming[] = $event;
            } else {
                $past[] = $event;
            }
        }

        // Series: the best name match first, then by name
        usort($series, static fn (array $a, array $b): int => [$b['tier'], SearchText::fold($a['name'])] <=> [$a['tier'], SearchText::fold($b['name'])]);
        // Upcoming: soonest first, not dated yet last; past: latest first
        usort($upcoming, static fn (SiteSearchEvent $a, SiteSearchEvent $b): int => [$a->dateFrom === null, $a->dateFrom?->format('Y-m-d') ?? '', $a->name] <=> [$b->dateFrom === null, $b->dateFrom?->format('Y-m-d') ?? '', $b->name]);
        usort($past, static fn (SiteSearchEvent $a, SiteSearchEvent $b): int => [$b->dateFrom?->format('Y-m-d') ?? '', $a->name] <=> [$a->dateFrom?->format('Y-m-d') ?? '', $b->name]);

        $all = [
            ...array_map(static fn (array $item): SiteSearchEvent => $item['event'], $series),
            ...$upcoming,
            ...$past,
        ];

        return [array_slice($all, 0, $limit), count($all)];
    }
}
