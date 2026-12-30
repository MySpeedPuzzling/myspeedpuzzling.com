<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Query\GetPlayerBestSoloTimes;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetPuzzleDifficulty;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Query\GetTags;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Results\PopularPuzzle;
use SpeedPuzzling\Web\Results\PopularPuzzlesView;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Results\PuzzleDifficultyResult;
use SpeedPuzzling\Web\Results\PuzzleInBox;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\PuzzleTag;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use SpeedPuzzling\Web\Services\PuzzleFilterOptions;
use SpeedPuzzling\Web\Services\PuzzleSearchFallback;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SearchQueryRecorder;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\FallbackPuzzleSearch;
use SpeedPuzzling\Web\Value\FilterPill;
use SpeedPuzzling\Web\Value\KeptRows;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PopularWindow;
use SpeedPuzzling\Web\Value\PuzzleSearchCriteria;
use SpeedPuzzling\Web\Value\PuzzleSearchList;
use SpeedPuzzling\Web\Value\PuzzleSearchListKind;
use SpeedPuzzling\Web\Value\SearchSurface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\TwigComponent\Attribute\PostMount;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;

/**
 * The component always renders the first page; the "load more" button appends
 * further pages client-side via the puzzle_search_items endpoint (constant
 * per-click cost). Any filter or sort change re-renders page one, which
 * correctly discards the appended items.
 *
 * With no search term and no filter it is the "popular now" starting view (docs/features/puzzle-overview/popular-puzzles.md):
 * the window switch (`period`), the week / month ranking from PopularPuzzles (10 rows, "Show more" appends 20 at a time
 * from the cached top 100) or the most-solved list for All time, and the strips. A term or a filter ignores `period`.
 */
#[AsLiveComponent]
final class PuzzleSearch
{
    use DefaultActionTrait;
    use RemembersFilters;

    public const string FILTER_BRAND = 'brand';
    public const string FILTER_ARTIST = 'artist';
    public const string FILTER_EVENT = 'event';
    public const string FILTER_LIST = 'list';
    public const string FILTER_PIECES = 'pieces';
    public const string FILTER_DIFFICULTY = 'difficulty';

    public const string REMEMBERED_AS = 'puzzles';

    /** Rows of a popular window rendered with the page - "Show more" appends PuzzleSearchCriteria::PAGE_SIZE at a time */
    public const int POPULAR_FIRST_PAGE = 10;

    /** Boxes above the puzzles they were found by: one row on a computer, one box on a phone. "Show all 9 boxes" opens the others */
    public const int BOXES_IN_A_ROW = 3;

    #[LiveProp(writable: true, url: new UrlMapping(as: 'brand'))]
    public null|string $brandId = null;

    #[LiveProp(writable: true, url: true, onUpdated: 'onSearchUpdated')]
    public null|string $search = null;

    #[LiveProp(writable: true, url: true)]
    public null|string $pieces = null;

    /**
     * The custom from-to inputs. `pieces` stays the single source of truth:
     * typing composes it (onPiecesBoundsUpdated), every render derives the
     * bounds back from it, so a chip click refills the inputs.
     */
    #[LiveProp(writable: true, onUpdated: 'onPiecesBoundsUpdated')]
    public null|int $piecesMin = null;

    #[LiveProp(writable: true, onUpdated: 'onPiecesBoundsUpdated')]
    public null|int $piecesMax = null;

    #[LiveProp(writable: true, url: new UrlMapping(as: 'tag'))]
    public null|string $tagId = null;

    /**
     * One artist's puzzles (docs/features/artists/README.md "Filters") - the select loads its options remotely
     * (artist_filter_options), only the picked one is rendered with its label.
     */
    #[LiveProp(writable: true, url: new UrlMapping(as: 'artist'))]
    public null|string $artistId = null;

    /**
     * Declared list<string> on purpose: both URL query params and checkbox values
     * arrive as strings, and the framework's url-prop hydration type-checks array
     * elements. Values are normalized to ints inside PuzzleSearchCriteria.
     *
     * @var list<string>
     */
    #[LiveProp(writable: true, url: true)]
    public array $difficultyTiers = [];

    /**
     * The sort the visitor picked - null until they pick one: then the best match applies while a term is typed,
     * the most solved otherwise (PuzzleSearchCriteria). The URL carries a pick only.
     */
    #[LiveProp(writable: true, url: true)]
    public null|string $sortBy = null;

    /**
     * "Only puzzles from my ..." (see PuzzleSearchList) - signed-in players only,
     * member lists for members only; enforced by PuzzleSearchCriteria.
     */
    #[LiveProp(writable: true, url: true)]
    public null|string $list = null;

    /**
     * The window of the starting view the visitor picked (PopularWindow value) - null = not picked: the week, or its
     * thin-window fallback. A picked week that the default view would show anyway is stored as null, so the URL never
     * carries the default (`?period=week` stays only while the week is too thin to be the default). Cleared as soon as
     * a term or a filter is set - it means nothing there.
     */
    #[LiveProp(writable: true, url: true)]
    public null|string $period = null;

    /** @var list<PuzzleOverview> */
    public array $puzzles = [];

    public int $totalCount = 0;

    private PuzzleSearchCriteria $criteria;

    private UserPuzzleStatuses $puzzleStatuses;

    /**
     * The viewer's best solo time per listed puzzle, in seconds
     *
     * @var array<string, int>
     */
    private array $myTimes = [];

    /** @var array<string, array<PuzzleTag>> */
    private array $tags = [];

    /** @var array<string, int> */
    private array $offerCounts = [];

    /** @var array<string, PuzzleDifficultyResult> */
    private array $difficultyData = [];

    /**
     * The boxes named like the typed words with a puzzle the filters leave
     *
     * @var list<PuzzleBoxView>
     */
    private array $boxes = [];

    /**
     * The box a listed puzzle was found by
     *
     * @var array<string, PuzzleBoxView>
     */
    private array $foundInBox = [];

    /** How the typed text found something after all, when nothing was found as typed */
    private null|FallbackPuzzleSearch $fallback = null;

    private bool $dataLoaded = false;

    /**
     * The visitor changed the text in this request (onSearchUpdated) - only then is the search logged
     * (docs/features/search-query-log.md): never for a sort or filter change, a deep link or the starting view
     */
    private bool $searchTextChanged = false;

    /** @var null|list<CollectionOverview> */
    private null|array $ownCollections = null;

    /** @var array<string, null|string> */
    private array $artistLabels = [];

    /** The starting view (no term, no filter) - null for a search or a filtered list */
    private null|PopularPuzzlesView $popularView = null;

    /**
     * The rendered rows of a popular window, by puzzle id ("N puzzlers" + the chip on the row)
     *
     * @var array<string, PopularPuzzle>
     */
    private array $popularEntries = [];

    public function __construct(
        private readonly SearchPuzzle $searchPuzzle,
        private readonly GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private readonly GetPlayerBestSoloTimes $getPlayerBestSoloTimes,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetTags $getTags,
        private readonly PuzzleFilterOptions $puzzleFilterOptions,
        private readonly GetSellSwapListItems $getSellSwapListItems,
        private readonly GetPuzzleDifficulty $getPuzzleDifficulty,
        private readonly GetPlayerCollections $getPlayerCollections,
        private readonly GetArtists $getArtists,
        private readonly PopularPuzzles $popularPuzzles,
        private readonly SearchQueryRecorder $searchQueryRecorder,
        private readonly GetPuzzleBoxes $getPuzzleBoxes,
        private readonly PuzzleSearchFallback $puzzleSearchFallback,
        private readonly RequestedKeptRows $requestedKeptRows,
    ) {
        $this->puzzleStatuses = UserPuzzleStatuses::empty();
        $this->criteria = PuzzleSearchCriteria::fromUserInput(null, null, null, null, [], null, false);
    }

    public function onSearchUpdated(mixed $previousValue): void
    {
        $this->searchTextChanged = trim(is_string($previousValue) ? $previousValue : '') !== trim((string) $this->search);
    }

    public function onPiecesBoundsUpdated(): void
    {
        $this->pieces = PiecesRange::fromBounds($this->piecesMin, $this->piecesMax)?->toParam();
    }

    #[LiveAction]
    public function changeSortBy(#[LiveArg] string $sort): void
    {
        if (in_array($sort, PuzzleSearchCriteria::VALID_SORTS, true)) {
            $this->sortBy = $sort;
        }
    }

    /**
     * The window switch (This week | This month | All time) - an unknown value is no pick
     */
    #[LiveAction]
    public function changePeriod(#[LiveArg] string $period): void
    {
        $this->period = PopularWindow::tryFrom($period)?->value;
    }

    /**
     * The × of one chosen pill (getActiveFilters()) - `value` names the one difficulty tier of several
     */
    #[LiveAction]
    public function removeFilter(#[LiveArg] string $filter, #[LiveArg] null|string $value = null): void
    {
        switch ($filter) {
            case self::FILTER_BRAND:
                $this->brandId = null;
                break;
            case self::FILTER_ARTIST:
                $this->artistId = null;
                break;
            case self::FILTER_EVENT:
                $this->tagId = null;
                break;
            case self::FILTER_LIST:
                $this->list = null;
                break;
            case self::FILTER_PIECES:
                $this->pieces = null;
                $this->piecesMin = null;
                $this->piecesMax = null;
                break;
            case self::FILTER_DIFFICULTY:
                $this->difficultyTiers = array_values(array_filter(
                    $this->difficultyTiers,
                    static fn (string $tier): bool => $tier !== $value,
                ));
                break;
        }
    }

    /**
     * "Clear all" - every filter, never the typed term or the picked sort
     */
    #[LiveAction]
    public function clearFilters(): void
    {
        $this->brandId = null;
        $this->artistId = null;
        $this->tagId = null;
        $this->list = null;
        $this->pieces = null;
        $this->piecesMin = null;
        $this->piecesMax = null;
        $this->difficultyTiers = [];
    }

    /**
     * The default (criteria-less) view is rendered synchronously on the page
     * request so crawlers get page one as real HTML - it is served from the
     * app cache, so the synchronous render stays cheap. Filtered/search deep
     * links render with loading="defer" (see puzzles.html.twig): PostMount
     * skips them (their queries would run during the shell render for
     * nothing) and the deferred live request triggers PreReRender instead.
     *
     * What the viewer's browser remembers comes with the request of an address without filters, so nothing is deferred then.
     * Nor on Back: the old place has to be in the page's first answer (PuzzlesController).
     */
    #[PostMount]
    public function loadInitialData(): void
    {
        // Back: whether the line about last time stood there. The rows are the business of puzzle_load_more_controller.js
        $kept = $this->requestedKeptRows->of(self::REMEMBERED_AS);
        $this->openedList = $kept?->asLastTime === true ? $kept->list : '';
        $this->fromTheRequest = $this->requestedKeptRows->remembered(self::REMEMBERED_AS);
        $this->takeFiltersFromLastTime();

        // A list makes the view non-default, so its ownership check can wait for the deferred render
        $this->normalizeState(checkListOwnership: false);

        if ($this->opensAsLastTime || $kept !== null || $this->criteria->isDefault()) {
            $this->loadData();
        }
    }

    #[PreReRender]
    public function loadData(): void
    {
        if ($this->dataLoaded) {
            return;
        }

        $this->dataLoaded = true;
        $this->takeFiltersFromLastTime();
        $this->normalizeState();
        $fromCache = $this->loadPuzzles();
        $this->sayWhetherItIsAsLastTime();
        $this->loadUserData();

        if ($fromCache === false) {
            $this->loadPuzzleMetadata();
        }
    }

    private function takeFiltersFromLastTime(): void
    {
        if ($this->opensAsLastTime) {
            return;
        }

        $kept = $this->takeWhatWasRemembered();

        if ($kept === null) {
            return;
        }

        $this->brandId = $kept->textOrNull('brand');
        $this->pieces = $kept->textOrNull('pieces');
        $this->tagId = $kept->textOrNull('tag');
        $this->artistId = $kept->textOrNull('artist');
        $this->difficultyTiers = $kept->texts('difficultyTiers');
        $this->sortBy = $kept->textOrNull('sortBy');
        $this->list = $kept->textOrNull('list');
        $this->period = $kept->textOrNull('period');
    }

    private function rememberedAs(): string
    {
        return self::REMEMBERED_AS;
    }

    private function rememberedFor(): null|string
    {
        return $this->retrieveLoggedUserProfile->getProfile()?->playerId;
    }

    private function listNow(): string
    {
        return md5(serialize([$this->criteria->toQueryParameters(), $this->period]));
    }

    private function isSearched(): bool
    {
        return $this->criteria->hasSearchTerm();
    }

    /**
     * @return array<string, mixed>
     */
    private function filtersToRemember(): array
    {
        $filters = $this->criteria->toQueryParameters();
        unset($filters['search']);

        // Picked while something was searched, it is the order the list has anyway
        if (($filters['sortBy'] ?? null) === PuzzleSearchCriteria::MOST_SOLVED) {
            unset($filters['sortBy']);
        }

        return $this->period === null ? $filters : $filters + ['period' => $this->period];
    }

    /**
     * For Back (assets/kept_rows.js): a list with a filter comes with its rows then, and with the line about last time where it stood
     */
    public function getKeptRows(): null|string
    {
        return $this->criteria->isDefault() && !$this->isAsLastTime()
            ? null
            : new KeptRows($this->listNow(), 0, asLastTime: $this->isAsLastTime())->attribute(self::REMEMBERED_AS);
    }

    private function normalizeState(bool $checkListOwnership = true): void
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        $this->criteria = PuzzleSearchCriteria::fromUserInput(
            brandId: $this->brandId,
            search: $this->search,
            pieces: $this->pieces,
            tagId: $this->tagId,
            difficultyTiers: $this->difficultyTiers,
            sortBy: $this->sortBy,
            isMember: $profile?->activeMembership === true,
            list: $checkListOwnership === false || $this->isOwnList($this->list) ? $this->list : null,
            isLoggedIn: $profile !== null,
            // Like the list: an artist the filter does not offer (unknown, or only secret puzzles) is dropped - the
            // select could not show it, and nothing would be found anyway. A deep link waits for the deferred render
            artistId: $checkListOwnership === false || $this->isOfferedArtist($this->artistId) ? $this->artistId : null,
        );

        // Reflect the normalized values back into the props so the rendered
        // controls and the synced URL always match what was actually queried.
        $this->brandId = $this->criteria->brandId;
        $this->search = $this->criteria->search;
        $this->pieces = $this->criteria->pieces;
        $piecesRange = $this->criteria->piecesRange();
        $this->piecesMin = $piecesRange->minPieces;
        $this->piecesMax = $piecesRange->maxPieces;
        $this->tagId = $this->criteria->tagId;
        $this->artistId = $this->criteria->artistId;
        $this->difficultyTiers = array_map(strval(...), $this->criteria->difficultyTiers);
        $this->sortBy = $this->criteria->chosenSort;
        $this->list = $this->criteria->list?->value();
        // The window belongs to the starting view only
        $this->period = $this->criteria->isDefault() ? PopularWindow::tryFrom((string) $this->period)?->value : null;
    }

    private function isOfferedArtist(null|string $artistId): bool
    {
        return $artistId === null || $this->getSelectedArtistLabel() !== null;
    }

    /**
     * A collection that is not (or no longer) one of the viewer's would match
     * nothing while the select could not show it as selected - drop it instead.
     * Costs the collections query only when a collection is actually picked.
     */
    private function isOwnList(null|string $list): bool
    {
        $parsed = PuzzleSearchList::tryFrom($list);

        if ($parsed === null || $parsed->kind !== PuzzleSearchListKind::Collection) {
            return true;
        }

        foreach ($this->getOwnCollections() as $collection) {
            if ($collection->collectionId === $parsed->collectionId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<CollectionOverview>
     */
    private function getOwnCollections(): array
    {
        if ($this->ownCollections === null) {
            $profile = $this->retrieveLoggedUserProfile->getProfile();

            $this->ownCollections = $profile !== null && $profile->activeMembership
                ? array_values($this->getPlayerCollections->byPlayerId($profile->playerId))
                : [];
        }

        return $this->ownCollections;
    }

    /**
     * @return bool whether puzzles AND their metadata came from the cache
     */
    private function loadPuzzles(): bool
    {
        if ($this->criteria->isDefault()) {
            // The starting view's count (cached apart: week and month never compute All time's list) stays the sheet's
            // "Show N puzzles" in every window
            $this->totalCount = $this->popularPuzzles->startingCount();

            $chosen = PopularWindow::tryFrom((string) $this->period);
            $this->popularView = $this->popularPuzzles->view($chosen);
            $list = $this->popularView->list;

            // A picked week the default view shows anyway is no pick - the URL keeps no `period=week`
            if ($chosen === PopularWindow::Week && $list !== null && $list->count() >= PopularWindow::THIN_BELOW) {
                $this->period = null;
            }

            $allTime = $this->popularView->allTime;

            if ($list === null && $allTime !== null) {
                // All time: the most-solved list under the starting view's hard rule (no secret puzzle, docs "Secret
                // puzzles"), guarded at read time like the popular windows
                $this->puzzles = $allTime->puzzles;
                $this->tags = $allTime->tags;
                $this->offerCounts = $allTime->offerCounts;
                $this->difficultyData = $allTime->difficultyData;

                return true;
            }

            if ($list === null) {
                return true;
            }

            $this->puzzles = [];

            foreach ($list->slice(0, self::POPULAR_FIRST_PAGE) as $entry) {
                $this->puzzles[] = $entry->puzzle;
                $this->popularEntries[$entry->puzzle->puzzleId] = $entry;
            }

            $this->tags = $list->tags;
            $this->offerCounts = $list->offerCounts;
            $this->difficultyData = $list->difficultyData;

            return true;
        }

        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $piecesFilter = $this->criteria->piecesRange();

        $this->totalCount = $this->searchPuzzle->countByUserInput(
            $this->criteria->brandId,
            $this->criteria->search,
            $piecesFilter,
            $this->criteria->tagId,
            $this->criteria->difficultyTiers,
            $this->criteria->list,
            $playerId,
            $this->criteria->artistId,
        );

        if ($this->totalCount === 0 && $this->criteria->hasSearchTerm()) {
            $this->fallback = $this->puzzleSearchFallback->find((string) $this->criteria->search, fn (array $texts, bool $inAnyOrder): array => $this->searchPuzzle->countEach(
                $texts,
                $inAnyOrder,
                $this->criteria->brandId,
                $piecesFilter,
                $this->criteria->tagId,
                $this->criteria->difficultyTiers,
                $this->criteria->list,
                $playerId,
                $this->criteria->artistId,
            ));
            $this->totalCount = $this->fallback->puzzlesCount ?? 0;
        }

        $this->puzzles = $this->totalCount === 0 ? [] : $this->searchPuzzle->byUserInput(
            $this->criteria->brandId,
            $this->getSearchedText(),
            $piecesFilter,
            $this->criteria->tagId,
            $this->criteria->sortBy,
            offset: 0,
            limit: PuzzleSearchCriteria::PAGE_SIZE,
            difficultyTiers: $this->criteria->difficultyTiers,
            list: $this->criteria->list,
            listPlayerId: $playerId,
            artistId: $this->criteria->artistId,
            inAnyOrder: $this->fallback->inAnyOrder ?? false,
        );

        // Nothing found = no box found either; a box is never found by its words in another order
        if ($this->puzzles !== [] && $this->fallback?->inAnyOrder !== true) {
            $this->loadBoxes($playerId);
        }

        if ($this->searchTextChanged && $this->criteria->hasSearchTerm()) {
            $this->searchQueryRecorder->record(SearchSurface::PuzzleSearch, (string) $this->criteria->search, $this->getCorrectedQuery() !== null ? 0 : $this->totalCount);
        }

        return false;
    }

    private function loadBoxes(null|string $playerId): void
    {
        $boxes = $this->getPuzzleBoxes->named((string) $this->getSearchedText());
        $this->foundInBox = PuzzleBoxView::byPuzzle($boxes);

        if ($boxes === [] || $this->criteria->hasFilters() === false) {
            $this->boxes = $boxes;

            return;
        }

        $passing = array_fill_keys($this->searchPuzzle->passingAmong(
            array_keys($this->foundInBox),
            $this->criteria->brandId,
            $this->criteria->piecesRange(),
            $this->criteria->tagId,
            $this->criteria->difficultyTiers,
            $this->criteria->list,
            $playerId,
            $this->criteria->artistId,
        ), true);
        $this->boxes = array_values(array_filter($boxes, static fn (PuzzleBoxView $box): bool => array_any(
            [...$box->puzzles, ...$box->wholes],
            static fn (PuzzleInBox $puzzle): bool => isset($passing[$puzzle->puzzleId]),
        )));
    }

    /**
     * The text the list is for, when the typed one found nothing and a typing mistake in it was repaired
     */
    public function getCorrectedQuery(): null|string
    {
        return $this->fallback?->correctedQuery;
    }

    /**
     * What to search and to mark in the names: the repaired text, else the typed one
     */
    public function getSearchedText(): null|string
    {
        return $this->getCorrectedQuery() ?? $this->criteria->search;
    }

    /**
     * @return list<PuzzleBoxView>
     */
    public function getBoxes(): array
    {
        return $this->boxes;
    }

    /**
     * @return array<string, PuzzleBoxView>
     */
    public function getFoundInBox(): array
    {
        return $this->foundInBox;
    }

    private function loadUserData(): void
    {
        $playerProfile = $this->retrieveLoggedUserProfile->getProfile();

        $this->puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($playerProfile?->playerId);

        // Not a rank on every puzzle the viewer ever solved - the cards show their best time only
        $this->myTimes = $playerProfile !== null
            ? $this->getPlayerBestSoloTimes->forPuzzles($playerProfile->playerId, array_map(
                static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId,
                $this->puzzles,
            ))
            : [];
    }

    private function loadPuzzleMetadata(): void
    {
        $puzzleIds = array_map(
            static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId,
            $this->puzzles,
        );

        $this->tags = $this->getTags->allGroupedPerPuzzle($puzzleIds);
        $this->offerCounts = $this->getSellSwapListItems->countByPuzzleIds($puzzleIds);
        $this->difficultyData = $this->getPuzzleDifficulty->forPuzzleList($puzzleIds);
    }

    public function hasMore(): bool
    {
        return $this->totalCount > PuzzleSearchCriteria::PAGE_SIZE;
    }

    /**
     * @return array<string, mixed>
     */
    public function getLoadMoreUrlParameters(): array
    {
        $corrected = $this->getCorrectedQuery();

        return ($corrected !== null ? ['search' => $corrected] : []) + $this->criteria->toQueryParameters() + ['offset' => PuzzleSearchCriteria::PAGE_SIZE];
    }

    /**
     * The starting view (window shown, its ranking, the strips) - null for a search or a filtered list
     */
    public function getPopularView(): null|PopularPuzzlesView
    {
        return $this->popularView;
    }

    /**
     * The window the switch marks - the one shown (after the thin-window fallback), null outside the starting view
     */
    public function getShownPeriod(): null|PopularWindow
    {
        return $this->popularView?->window;
    }

    /**
     * @return array<string, PopularPuzzle>
     */
    public function getPopularEntries(): array
    {
        return $this->popularEntries;
    }

    public function getPopularCount(): int
    {
        return $this->popularView?->list?->count() ?? 0;
    }

    public function getPopularRemainingCount(): int
    {
        return max(0, $this->getPopularCount() - self::POPULAR_FIRST_PAGE);
    }

    /**
     * "Show more" of a popular window: the window actually shown, never the fallback's null
     *
     * @return array<string, mixed>
     */
    public function getPopularLoadMoreUrlParameters(): array
    {
        return ['period' => $this->popularView?->window->value, 'offset' => self::POPULAR_FIRST_PAGE];
    }

    /**
     * The switch: every window, its label and its link (the default week links the plain page)
     *
     * @return list<array{window: PopularWindow, label: string, parameters: array<string, string>}>
     */
    public function getPeriodOptions(): array
    {
        return array_map(
            static fn (PopularWindow $window): array => [
                'window' => $window,
                'label' => 'popular_puzzles.period.' . str_replace('-', '_', $window->value),
                'parameters' => $window === PopularWindow::Week ? [] : ['period' => $window->value],
            ],
            PopularWindow::cases(),
        );
    }

    public function getPuzzleStatuses(): UserPuzzleStatuses
    {
        return $this->puzzleStatuses;
    }

    /**
     * @return array<string, int>
     */
    public function getMyTimes(): array
    {
        return $this->myTimes;
    }

    /**
     * @return array<string, array<PuzzleTag>>
     */
    public function getTags(): array
    {
        return $this->tags;
    }

    public function getSelectedBrandLabel(): null|string
    {
        if ($this->brandId === null) {
            return null;
        }

        return $this->puzzleFilterOptions->manufacturerLabel($this->brandId);
    }

    /**
     * Only an artist the public filter offers is named (GetArtists::forFilterLabel()) - one with no puzzle that is
     * not kept secret matches nothing and shows no name
     */
    public function getSelectedArtistLabel(): null|string
    {
        if ($this->artistId === null || Uuid::isValid($this->artistId) === false) {
            return null;
        }

        // Once per render: the normalisation asks, the template asks again
        $artistId = strtolower($this->artistId);

        if (array_key_exists($artistId, $this->artistLabels) === false) {
            $this->artistLabels[$artistId] = $this->getArtists->forFilterLabel($artistId)?->name;
        }

        return $this->artistLabels[$artistId];
    }

    public function getSelectedTagLabel(): null|string
    {
        if ($this->tagId === null) {
            return null;
        }

        return $this->puzzleFilterOptions->tagLabel($this->tagId);
    }

    /**
     * @return array<string, int>
     */
    public function getOfferCounts(): array
    {
        return $this->offerCounts;
    }

    /**
     * @return array<string, PuzzleDifficultyResult>
     */
    public function getDifficultyData(): array
    {
        return $this->difficultyData;
    }

    /**
     * The order that applies - the picked one, or the default for the typed term
     */
    public function getActiveSort(): string
    {
        return $this->criteria->sortBy;
    }

    /**
     * "Best match" only while a term is typed
     *
     * @return list<array{value: string, label: string, premium: bool}>
     */
    public function getSortOptions(): array
    {
        $sorts = $this->criteria->hasSearchTerm()
            ? PuzzleSearchCriteria::VALID_SORTS
            : array_values(array_diff(PuzzleSearchCriteria::VALID_SORTS, [PuzzleSearchCriteria::BEST_MATCH]));

        return array_map(
            static fn (string $sort): array => [
                'value' => $sort,
                'label' => 'sorting.' . str_replace('-', '_', $sort),
                'premium' => in_array($sort, PuzzleSearchCriteria::PREMIUM_SORTS, true),
            ],
            $sorts,
        );
    }

    /**
     * The viewer's lists for the "My list" select - empty for guests (no select,
     * no query). Members additionally get their custom collections and the
     * lending / sell-swap lists; labels are translation keys unless `translate`
     * is false (collection names).
     *
     * @return list<array{group: null|string, options: list<array{value: string, label: string, translate: bool}>}>
     */
    public function getListOptions(): array
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return [];
        }

        $option = static fn (PuzzleSearchListKind $kind, string $label): array => [
            'value' => $kind->value,
            'label' => $label,
            'translate' => true,
        ];

        $groups = [[
            'group' => null,
            'options' => [
                $option(PuzzleSearchListKind::Library, 'collections.system_name'),
                $option(PuzzleSearchListKind::Wishlist, 'puzzle_search.list.wishlist'),
                $option(PuzzleSearchListKind::Unsolved, 'puzzle_search.list.unsolved'),
                $option(PuzzleSearchListKind::Solved, 'puzzle_search.list.solved'),
            ],
        ]];

        if ($profile->activeMembership === false) {
            return $groups;
        }

        $collections = array_map(
            static fn (CollectionOverview $collection): array => [
                'value' => PuzzleSearchList::collection((string) $collection->collectionId)->value(),
                'label' => $collection->name,
                'translate' => false,
            ],
            array_values(array_filter(
                $this->getOwnCollections(),
                static fn (CollectionOverview $collection): bool => $collection->collectionId !== null,
            )),
        );

        if ($collections !== []) {
            $groups[] = ['group' => 'puzzle_search.list.group_collections', 'options' => $collections];
        }

        $groups[] = [
            'group' => 'puzzle_search.list.group_members',
            'options' => [
                $option(PuzzleSearchListKind::Borrowed, 'puzzle_search.list.borrowed'),
                $option(PuzzleSearchListKind::Lent, 'puzzle_search.list.lent'),
                $option(PuzzleSearchListKind::SellSwap, 'puzzle_search.list.sell_swap'),
            ],
        ];

        return $groups;
    }

    /**
     * The row above the list (filters/_bar.html.twig): what is chosen, and a pill for every filter with nothing chosen yet.
     * "My list" needs a player, the difficulty a membership - a visitor without one has it as a locked line in the sheet.
     *
     * @return list<FilterPill>
     */
    public function getFilterPills(): array
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $pills = $this->getActiveFilters();
        $chosen = array_map(static fn (FilterPill $pill): string => $pill->key, $pills);

        $offered = [
            FilterPill::opens(self::FILTER_PIECES, 'pieces', 'puzzle_search.filters.pieces'),
            FilterPill::opens(self::FILTER_BRAND, 'brand', 'forms.brand'),
            FilterPill::opens(self::FILTER_ARTIST, 'artist', 'artists.filter.label'),
            FilterPill::opens(self::FILTER_EVENT, 'event', 'filters.event'),
        ];

        if ($profile !== null) {
            $offered[] = FilterPill::opens(self::FILTER_LIST, 'list', 'puzzle_search.list.placeholder');
        }

        if ($profile !== null && $profile->activeMembership) {
            $offered[] = FilterPill::opens(self::FILTER_DIFFICULTY, 'difficulty', 'puzzle_intelligence.difficulty.filter_label');
        }

        foreach ($offered as $pill) {
            if (in_array($pill->key, $chosen, true) === false) {
                $pills[] = $pill;
            }
        }

        return $pills;
    }

    /**
     * The filters narrowing the list now, one pill each (× = removeFilter) and the count on the "Filters" button - read
     * from the normalised criteria, so a value the search dropped never shows.
     *
     * @return list<FilterPill>
     */
    public function getActiveFilters(): array
    {
        $pills = [];
        $piecesRange = PiecesRange::parse($this->criteria->pieces);

        if ($piecesRange !== null && $piecesRange->isUnbounded() === false) {
            $pills[] = FilterPill::chosen(self::FILTER_PIECES, 'pieces', 'puzzle_search.chips.pieces', ['%pieces%' => $piecesRange->label()]);
        }

        if ($this->criteria->brandId !== null) {
            // The picker's label counts the brand's puzzles ("Ravensburger (1234)") - the pill names the brand only
            $label = $this->getSelectedBrandLabel();
            $pills[] = FilterPill::chosen(
                self::FILTER_BRAND,
                'brand',
                $label !== null ? (string) preg_replace('/ \(\d+\)$/', '', $label) : 'forms.brand',
                isName: $label !== null,
            );
        }

        if ($this->criteria->artistId !== null) {
            $label = $this->getSelectedArtistLabel();
            $pills[] = FilterPill::chosen(self::FILTER_ARTIST, 'artist', $label ?? 'artists.filter.label', isName: $label !== null);
        }

        if ($this->criteria->tagId !== null) {
            $label = $this->getSelectedTagLabel();
            $pills[] = FilterPill::chosen(self::FILTER_EVENT, 'event', $label ?? 'filters.event', isName: $label !== null);
        }

        if ($this->criteria->list !== null) {
            $listValue = $this->criteria->list->value();
            $listPill = FilterPill::chosen(self::FILTER_LIST, 'list', 'puzzle_search.list.placeholder');

            foreach ($this->getListOptions() as $group) {
                foreach ($group['options'] as $option) {
                    if ($option['value'] === $listValue) {
                        $listPill = FilterPill::chosen(self::FILTER_LIST, 'list', $option['label'], isName: $option['translate'] === false);
                    }
                }
            }

            $pills[] = $listPill;
        }

        foreach ($this->getDifficultyTierOptions() as $option) {
            if (in_array($option['value'], $this->criteria->difficultyTiers, true)) {
                $pills[] = FilterPill::difficulty(DifficultyTier::tryFrom($option['value']));
            }
        }

        return $pills;
    }

    /**
     * @return list<array{value: int, label: string, icon: string}>
     */
    public function getDifficultyTierOptions(): array
    {
        $options = array_map(
            static fn (DifficultyTier $tier): array => [
                'value' => $tier->value,
                'label' => $tier->translationKey(),
                'icon' => $tier->icon(),
            ],
            DifficultyTier::cases(),
        );

        $options[] = [
            'value' => PuzzleSearchCriteria::UNRATED_DIFFICULTY,
            'label' => 'puzzle_intelligence.difficulty.tiers.unknown',
            'icon' => 'diff-unknown',
        ];

        return $options;
    }
}
