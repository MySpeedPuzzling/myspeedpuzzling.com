<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use Closure;
use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Query\GetCollectionPuzzleIds;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetRanking;
use SpeedPuzzling\Web\Query\GetTimesOnListedPuzzles;
use SpeedPuzzling\Web\Results\CollectionPuzzleIds;
use SpeedPuzzling\Web\Results\PlayerRanking;
use SpeedPuzzling\Web\Results\PuzzleDifficultyRating;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Results\TimesOnListedPuzzle;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\DifficultyFilter;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\FilterPill;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PlacingFilter;
use SpeedPuzzling\Web\Value\PlacingSummary;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\PuzzleArtists;
use SpeedPuzzling\Web\Value\PuzzleCardLines;
use SpeedPuzzling\Web\Value\PuzzleSearchCriteria;
use SpeedPuzzling\Web\Value\PuzzleSearchKeys;
use SpeedPuzzling\Web\Value\RememberedFilters;
use SpeedPuzzling\Web\Value\Puzzler;
use SpeedPuzzling\Web\Value\SearchText;
use SpeedPuzzling\Web\Value\ShowAll;
use SpeedPuzzling\Web\Services\EditedResultInList;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Services\PersonalBests;
use SpeedPuzzling\Web\Services\PuzzlesSorter;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Services\ResolveDifficultyTiers;
use SpeedPuzzling\Web\Results\BestTimeOfPuzzle;
use SpeedPuzzling\Web\Results\OwnFieldFilter\OwnFieldFilterSetup;
use SpeedPuzzling\Web\Services\OwnFieldFilter\OwnFieldFilterOptions;
use SpeedPuzzling\Web\Services\OwnFieldFilter\OwnFieldFilterSql;
use SpeedPuzzling\Web\Services\OwnFieldFilter\OwnFieldMatches;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\KeptRows;
use SpeedPuzzling\Web\Value\OwnFieldFilter;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;
use Symfony\UX\TwigComponent\Attribute\PostMount;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsLiveComponent]
final class PlayerSolvedPuzzles
{
    use DefaultActionTrait;

    private const array SORTS = ['fastest', 'slowest', 'newest', 'oldest', 'fastest_ppm', 'slowest_ppm'];

    /**
     * The order of a list nobody ordered: the best times, as people look for them here. What was solved last stands on the profile.
     * An address that names an order keeps it
     */
    private const string DEFAULT_SORT = 'fastest';

    /** For a link to what was just added (an import, official times) */
    public const string LATEST_FIRST = 'newest';

    // The player's rank on each puzzle's leaderboard - solo results only, free like the rank chips (feature request #292)
    public const array PLACING_SORTS = ['best_rank', 'worst_rank', 'best_share', 'worst_share'];

    // Members only, like the difficulty filter
    private const array DIFFICULTY_SORTS = ['easiest', 'hardest'];

    // Members only (Insights), and only while the player shows predictions: the latest attempt against its prediction
    public const array PREDICTION_SORTS = ['ahead_of_prediction', 'behind_prediction'];

    /**
     * Rows rendered at first and added by every "Show more". Filters and sorts still run over the whole history in PHP;
     * only the rows on screen are rendered - the heaviest profile (2,159 puzzles) rendered 6 MB of HTML in ~1 s
     * (docs/features/navigation PROF-05b settles on 50)
     */
    public const int PAGE_SIZE = 50;

    // The collection filter's values besides a collection's id (docs/features/collections/solved-puzzles-collection-filter.md)
    public const string COLLECTION_MAIN = 'main';

    public const string COLLECTION_NONE = 'none';

    // A shorter history has no search, filters or order above it, like the lists of the library
    private const int WORTH_FILTERING_FROM = 4;

    // The pairs and teams offered as a filter, most results first
    private const int TEAMS_UP_TO = 30;

    // Up to this many options the collection filter is chips with each collection's tile, above it one select (a few
    // players keep dozens of collections - production 2026-12-22: 184 of 191 players with custom ones have 8 or fewer)
    public const int COLLECTION_CHIPS_UP_TO = 10;

    #[LiveProp]
    public null|string $playerId = null;

    /**
     * The rows shown of the tab's list: "Show more" says it from the browser (puzzle_load_more_controller.js), and it goes back
     * to the start whenever the list changes ($pagedList)
     */
    #[LiveProp(writable: true)]
    public int $limit = self::PAGE_SIZE;

    /**
     * The list the shown rows belong to - the tab, every filter and the sort (keepTheShownRowsOfTheSameList()). Another
     * list starts from its top again, the same list keeps its rows, whatever a request carries.
     *
     * Never reset the limit in a filter's onUpdated hook: after every render Live reads each <select data-model> back and
     * re-sends whatever differs from the prop - the brand select says "" for "All brands" while the prop is null - so such
     * a hook runs on every request and would undo each "Show more" (PuzzleTimes::$pagedList, the same bug Comparison had)
     */
    #[LiveProp]
    public string $pagedList = '';

    // '' = nobody named a kind (no ?category=, no filter of one kind): the first one with results opens, see populate()
    #[LiveProp(writable: true, url: true)]
    public string $category = '';

    #[LiveProp(writable: true, url: new UrlMapping(as: 'first_try'))]
    public bool $onlyFirstTries = false;

    #[LiveProp(writable: true, url: new UrlMapping(as: 'unboxed'))]
    public bool $onlyUnboxed = false;

    #[LiveProp(writable: true, url: new UrlMapping(as: 'sort'))]
    public string $sortBy = self::DEFAULT_SORT;

    // The profile's player turned time predictions off (docs/features/opt-out.md): no prediction sorts on their profile
    #[LiveProp]
    public bool $predictionsOptedOut = false;

    // A PlacingFilter value - solo results only
    #[LiveProp(writable: true, url: true)]
    public null|string $placing = null;

    // "" is every brand, never null, the same for the artist: their picker has the empty option as "", and with null Live
    // leaves no option chosen, the browser then shows the first one and Live sends it back as a choice
    #[LiveProp(writable: true, url: new UrlMapping(as: 'brand'))]
    public string $manufacturer = '';

    // An artist's id: only puzzles naming this artist (docs/features/artists/README.md "Filters")
    #[LiveProp(writable: true, url: true)]
    public string $artist = '';

    /**
     * The owner's own collections (the owner alone - a visitor's page never reads, offers or applies them):
     * COLLECTION_MAIN, COLLECTION_NONE ("not in any of my collections") or a custom collection's id (members).
     * Private, so never in the page's address, unlike the other filters - the same for the own fields below. Back brings
     * both again (getKeptRows())
     */
    #[LiveProp(writable: true)]
    public null|string $collection = null;

    // A PiecesRange param (chip or custom from-to), the single source of truth for the two bounds below
    #[LiveProp(writable: true, url: new UrlMapping(as: 'pieces'))]
    public null|string $piecesCountRange = null;

    #[LiveProp(writable: true, onUpdated: 'onPiecesBoundsUpdated')]
    public null|int $piecesMin = null;

    #[LiveProp(writable: true, onUpdated: 'onPiecesBoundsUpdated')]
    public null|int $piecesMax = null;

    // Id of one pair/team: only what the player solved with exactly these people
    #[LiveProp(writable: true, url: true)]
    public null|string $team = null;

    #[LiveProp(writable: true, url: new UrlMapping(as: 'search'))]
    public null|string $searchQuery = null;

    #[LiveProp(writable: true, url: new UrlMapping(as: 'relax'))]
    public bool $onlyRelax = false;

    // Both days as 2026-12-24
    #[LiveProp(writable: true, url: new UrlMapping(as: 'from'))]
    public null|string $dateFrom = null;

    #[LiveProp(writable: true, url: new UrlMapping(as: 'to'))]
    public null|string $dateTo = null;

    #[LiveProp(writable: true, url: new UrlMapping(as: 'speed'))]
    public null|float $speedValue = null;

    #[LiveProp(writable: true, url: new UrlMapping(as: 'than'))]
    public string $speedComparison = 'faster';

    #[LiveProp(writable: true, url: new UrlMapping(as: 'unit'))]
    public string $speedUnit = 'ppm';

    /**
     * Difficulty tiers (members) as the checkboxes send them; "0" = not rated yet, like on the puzzle search
     *
     * @var list<string>
     */
    #[LiveProp(writable: true, url: true)]
    public array $difficulty = [];

    /**
     * The owner's own fields (docs/features/own-field-filters.md F1): field id => spec. Changed only by toggleOwn() and
     * cleared for anybody but the signed-in owner - a visitor's page never reads, offers or applies them
     *
     * @var array<string, string>
     */
    #[LiveProp]
    public array $own = [];

    /**
     * The owner opened "My fields" in the filters: only then are their fields read - the profile pays no statement for
     * them before (PlayerProfileQueryBudgetTest)
     */
    #[LiveProp]
    public bool $ownFieldsOpen = false;

    /**
     * "Remember my filters" (docs/design-system/filters.md): what the owner's browser kept, handed over once by a page it loaded itself
     * (remembered_list_controller.js) and emptied as soon as it is read. A visit inside the site has it in the page's request
     */
    #[LiveProp(writable: true)]
    public string $toOpen = '';

    /** The list ($pagedList) that opened with the filters from last time: the page says so while it is this one */
    #[LiveProp]
    public string $openedList = '';

    private null|RememberedFilters $remembered = null;

    /** The owner's fields offered as filters, null until "My fields" is opened (or for anybody but the owner) */
    public null|OwnFieldFilterSetup $ownSetup = null;

    /** @var null|array<string, true> the ids of the results the owner's own fields keep, null = no such filter */
    private null|array $ownMatches = null;

    /** @var array<array<SolvedPuzzle>> */
    public array $teamSolvedPuzzles = [];

    /** @var array<array<SolvedPuzzle>> */
    public array $duoSolvedPuzzles = [];

    /** @var array<array<SolvedPuzzle>> */
    public array $soloSolvedPuzzles = [];

    /** Results, not puzzles, as many as the filters leave: the numbers of the switch (docs/features/player-results-page.md) */
    public int $soloResultsCount = 0;

    public int $duoResultsCount = 0;

    public int $teamResultsCount = 0;

    /**
     * The player's rank on the puzzle of every shown solo row, by puzzle id (GetRanking::forPuzzles())
     *
     * @var array<string, PlayerRanking>
     */
    public array $ranking = [];

    // The viewer is a member: the tiers are loaded and shown on the thumbnails, the difficulty filter applies
    public bool $withDifficulty = false;

    /**
     * Every rank of the player, by puzzle id - loaded only for a placing sort or the placing filter on the solo tab,
     * null otherwise (the shown rows' ranks are then all $ranking has)
     *
     * @var null|array<string, PlayerRanking>
     */
    private null|array $allRanks = null;

    /**
     * Tier of every rated puzzle in the player's results (members only); a puzzle missing here is not rated yet
     *
     * @var array<string, DifficultyTier>
     */
    public array $difficultyTiers = [];

    /**
     * Difficulty score of every rated puzzle in the player's results (members only), for the difficulty sorts
     *
     * @var array<string, float>
     */
    private array $difficultyScores = [];

    /**
     * The artists of every puzzle in the player's results, by puzzle id - one statement for the whole history (the
     * filter, its options and the text search run over all of it); a secret puzzle has none here
     *
     * @var array<string, PuzzleArtists>
     */
    private array $puzzleArtists = [];

    /**
     * The owner's collections holding a puzzle, in their order - empty for anybody but the signed-in owner
     *
     * @var list<CollectionPuzzleIds>
     */
    private array $ownCollections = [];

    /** @var null|array<string, true> the puzzles of the chosen collection (or of every collection for "none"), null = no such filter */
    private null|array $collectionPuzzles = null;

    /** @var array<SolvedPuzzle> */
    private array $allSoloPuzzles = [];

    /** @var array<SolvedPuzzle> */
    private array $allDuoPuzzles = [];

    /** @var array<SolvedPuzzle> */
    private array $allTeamPuzzles = [];

    private PersonalBests $personalBests;

    /** @var null|list<FilterPill> built once per render */
    private null|array $filterPills = null;

    /** @var null|array{list<string>, array<string, TimesOnListedPuzzle>} the shown puzzles and the viewer's times on them */
    private null|array $viewersTimes = null;

    /** Where the rows of one answer of player_results_rows start, null on the page itself: it shows them from the first ($limit) */
    private null|int $offset = null;

    private bool $isRestAsked = false;

    public function __construct(
        readonly private PuzzlesSorter $puzzlesSorter,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetRanking $getRanking,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ResolveDifficultyTiers $resolveDifficultyTiers,
        readonly private GetArtists $getArtists,
        readonly private OwnFieldFilterOptions $ownFieldFilterOptions,
        readonly private OwnFieldMatches $ownFieldMatches,
        readonly private GetCollectionPuzzleIds $getCollectionPuzzleIds,
        readonly private TranslatorInterface $translator,
        readonly private EventsPageDates $dates,
        readonly private RequestedKeptRows $requestedKeptRows,
        readonly private EditedResultInList $editedResultInList,
        readonly private GetTimesOnListedPuzzles $getTimesOnListedPuzzles,
        readonly private UrlGeneratorInterface $urlGenerator,
    ) {
        $this->personalBests = new PersonalBests();
    }

    // Back: as many rows as were shown and the private filters - populate() checks them like those of a tap. Another list
    // (keepTheShownRowsOfTheSameList()) starts from its top
    #[PostMount(priority: 30)]
    public function openAsItWasLeft(): void
    {
        $kept = $this->requestedKeptRows->of('results');

        if ($kept !== null) {
            $this->pagedList = $kept->list;
            $this->limit = max(self::PAGE_SIZE, $kept->rows);
            $this->collection = $kept->collection;
            $this->own = $kept->ownFields;
            $this->openedList = $kept->asLastTime ? $kept->list : '';

            // A page from before January 2027 was newest first without a word of it in its address. The list's own key says it
            // (keepTheShownRowsOfTheSameList()), and populate() checks it
            if ($this->sortBy === self::DEFAULT_SORT) {
                $this->sortBy = explode('|', $kept->list)[1] ?? self::DEFAULT_SORT;
            }
        } else {
            $this->remembered = $this->requestedKeptRows->remembered('results');
        }
    }

    /**
     * What Back asks for again, null while nothing more was shown, no private filter is on and no line about last time stands
     * there (assets/kept_rows.js)
     */
    public function getKeptRows(): null|string
    {
        if ($this->limit === self::PAGE_SIZE && $this->collection === null && $this->own === [] && !$this->isAsLastTime()) {
            return null;
        }

        return $this->rowsToKeep();
    }

    /**
     * The same after the next rows came, said by their own answer
     */
    public function rowsToKeep(): string
    {
        return new KeptRows($this->pagedList, $this->limit, collection: $this->collection, ownFields: $this->own, asLastTime: $this->isAsLastTime())->attribute('results');
    }

    /**
     * Only the rows after the first $offset, of the list an address describes: "Show more" brings these and leaves the ones that are
     * shown alone (Controller\PlayerResultsRowsController). What is private of the owner's list comes in the request's header, as on
     * Back
     *
     * @param array<mixed> $query as getNextRowsUrl() writes it, checked like any address
     *
     * @return bool false: the address is of another list than this viewer has now
     */
    public function openNextRows(array $query): bool
    {
        $address = RememberedFilters::ofAddress($query);
        $kept = $this->requestedKeptRows->of('results');
        $this->takeFilters($address);
        $this->searchQuery = $address->textOrNull('search');
        $this->collection = $kept?->collection;
        $this->own = $kept->ownFields ?? [];
        $this->offset = $address->wholeNumber('offset') ?? 0;
        $this->isRestAsked = $address->isOn('all');
        $this->populate();

        $isSameList = in_array($address->textOrNull('list'), [null, $this->nameOfTheList()], true);
        $shown = $isSameList ? $this->getShownCount() : $this->getRowsBefore() + self::PAGE_SIZE;
        $this->limit = self::PAGE_SIZE * max(1, (int) ceil($shown / self::PAGE_SIZE));

        return $isSameList;
    }

    public function getNextRowsUrl(bool $all = false): string
    {
        return $this->urlGenerator->generate('player_results_rows', [
            'playerId' => $this->playerId,
            ...$this->filtersInTheAddress(),
            'category' => $this->category,
            ...(trim($this->searchQuery ?? '') !== '' ? ['search' => $this->searchQuery] : []),
            'list' => $this->nameOfTheList(),
            'offset' => $this->getShownCount(),
            ...($all ? ['all' => 1] : []),
        ]);
    }

    /**
     * The address does not say the whole list: a private filter is not in it, some are only for members, and the owner has rows
     * nobody else sees
     */
    private function nameOfTheList(): string
    {
        return substr(hash('sha256', $this->pagedList . '|' . $this->retrieveLoggedUserProfile->getProfile()?->playerId), 0, 12);
    }

    /**
     * The signed-in player is the profile's player - the only one who filters by their own fields
     */
    public function isOwner(): bool
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        return $profile !== null && $this->playerId !== null && $profile->playerId === $this->playerId;
    }

    /**
     * Not one result, whatever the tab and the filters: a new player's profile
     */
    public function isNothingSolved(): bool
    {
        return $this->allSoloPuzzles === [] && $this->allDuoPuzzles === [] && $this->allTeamPuzzles === [];
    }

    /**
     * Whether the search, the filters and the order stand above the list - always while something is chosen or typed
     */
    public function isWorthFiltering(): bool
    {
        return trim($this->searchQuery ?? '') !== ''
            || $this->getActiveFiltersCount() > 0
            || count([...$this->allSoloPuzzles, ...$this->allDuoPuzzles, ...$this->allTeamPuzzles]) >= self::WORTH_FILTERING_FROM;
    }

    #[LiveAction]
    public function openOwnFields(): void
    {
        $this->ownFieldsOpen = $this->isOwner();
    }

    /**
     * A value of one of the owner's fields: added to the field's filter, or taken away
     */
    #[LiveAction]
    public function toggleOwn(#[LiveArg] string $field, #[LiveArg] string $token): void
    {
        if ($this->isOwner() === false) {
            return;
        }

        $this->ownFieldsOpen = true;
        $this->own = OwnFieldFilter::fromUserInput($this->own)->toggled($field, $token)->specs();
    }

    private function hasMembership(): bool
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        return $player !== null && $player->activeMembership;
    }

    public function onPiecesBoundsUpdated(): void
    {
        $this->piecesCountRange = PiecesRange::fromBounds($this->piecesMin, $this->piecesMax)?->toParam();
    }

    #[LiveAction]
    public function changeResultsCategory(#[LiveArg] string $category): void
    {
        if (in_array($category, ['solo', 'duo', 'group'], true)) {
            $this->category = $category;
        }
    }

    // These two: only a tab opened before the rows came one page at a time still asks for them (docs/TODO.md)
    #[LiveAction]
    public function showMore(): void
    {
        $this->limit += self::PAGE_SIZE;
    }

    #[LiveAction]
    public function showAllRows(): void
    {
        $this->limit = max($this->limit, ShowAll::UP_TO);
    }

    #[LiveAction]
    public function changeSortBy(#[LiveArg] string $sort): void
    {
        if (
            in_array($sort, self::SORTS, true)
            || in_array($sort, self::PLACING_SORTS, true)
            || (in_array($sort, self::DIFFICULTY_SORTS, true) && $this->hasMembership())
            || (in_array($sort, self::PREDICTION_SORTS, true) && $this->canSortByPrediction())
        ) {
            $this->sortBy = $sort;
        }
    }

    public function canSortByPrediction(): bool
    {
        return $this->predictionsOptedOut === false && $this->hasMembership();
    }

    /**
     * "Clear all": the filters, never the typed search and never the order
     */
    #[LiveAction]
    public function resetFilters(): void
    {
        foreach (['collection', 'brand', 'artist', 'team', 'pieces', 'placing', 'period', 'speed'] as $filter) {
            $this->removeFilter($filter);
        }

        $this->difficulty = [];
        $this->own = [];
        $this->onlyRelax = false;
        $this->onlyFirstTries = false;
        $this->onlyUnboxed = false;
    }

    /**
     * A yes or no pill
     */
    #[LiveAction]
    public function toggleFilter(#[LiveArg] string $filter): void
    {
        match ($filter) {
            'first' => $this->onlyFirstTries = $this->onlyFirstTries === false,
            'unboxed' => $this->onlyUnboxed = $this->onlyUnboxed === false,
            'relax' => $this->onlyRelax = $this->onlyRelax === false,
            default => null,
        };
    }

    /**
     * The × of a chosen pill - `value` names the one difficulty or the own field of several
     */
    #[LiveAction]
    public function removeFilter(#[LiveArg] string $filter, #[LiveArg] null|string $value = null): void
    {
        switch ($filter) {
            case 'collection':
                $this->collection = null;
                break;
            case 'brand':
                $this->manufacturer = '';
                break;
            case 'artist':
                $this->artist = '';
                break;
            case 'team':
                $this->team = null;
                break;
            case 'pieces':
                $this->piecesCountRange = null;
                $this->piecesMin = null;
                $this->piecesMax = null;
                break;
            case 'placing':
                $this->placing = null;
                break;
            case 'period':
                $this->dateFrom = null;
                $this->dateTo = null;
                break;
            case 'speed':
                $this->speedValue = null;
                $this->speedComparison = 'faster';
                $this->speedUnit = 'ppm';
                break;
            case 'difficulty':
                $this->difficulty = array_values(array_filter($this->difficulty, static fn (string $level): bool => $level !== $value));
                break;
            case 'own':
                unset($this->own[$value ?? '']);
                break;
        }
    }

    #[PostMount]
    #[PreReRender]
    public function populate(): void
    {
        $playerId = $this->playerId;
        assert($playerId !== null);
        $this->allRanks = null;
        $this->filterPills = null;
        $this->limit = max(self::PAGE_SIZE, $this->limit);

        // Fetch all puzzles (unfiltered)
        $this->allSoloPuzzles = $this->getPlayerSolvedPuzzles->soloByPlayerId($playerId);
        ['duo' => $this->allDuoPuzzles, 'team' => $this->allTeamPuzzles] = $this->getPlayerSolvedPuzzles->groupByPlayerId($playerId);
        $opensAsLastTime = $this->takeWhatWasRemembered();

        // Comes from the URL (?team=) as well as from the filter select
        if ($this->team !== null && Uuid::isValid($this->team) === false) {
            $this->team = null;
        }

        $this->artist = strtolower($this->artist);

        $piecesRange = PiecesRange::parse($this->piecesCountRange);
        $this->piecesCountRange = $piecesRange?->toParam();
        $this->piecesMin = $piecesRange?->minPieces;
        $this->piecesMax = $piecesRange?->maxPieces;

        $this->dateFrom = self::day($this->dateFrom)?->format('Y-m-d');
        $this->dateTo = self::day($this->dateTo)?->format('Y-m-d');
        $this->speedValue = $this->speedValue !== null && $this->speedValue > 0 ? $this->speedValue : null;
        $this->speedComparison = $this->speedComparison === 'slower' ? 'slower' : 'faster';
        $this->speedUnit = $this->speedUnit === 'min' ? 'min' : 'ppm';

        // The filters for members, of every tab: whatever the address or a request says, nobody else has them
        if ($this->hasMembership() === false) {
            $this->onlyFirstTries = false;
            $this->onlyUnboxed = false;
            $this->onlyRelax = false;
            $this->difficulty = [];
            $this->removeFilter('period');
            $this->removeFilter('speed');
        }

        $this->difficulty = DifficultyFilter::normalize($this->difficulty);
        $placing = PlacingFilter::tryFrom($this->placing ?? '');
        $this->placing = $placing?->value;

        $this->loadOwnFields();
        $this->loadOwnCollections();

        if (in_array($this->category, ['solo', 'duo', 'group'], true) === false) {
            $this->category = $this->firstKindWithResults();
        }

        $this->personalBests = new PersonalBests([...$this->allSoloPuzzles, ...$this->allDuoPuzzles, ...$this->allTeamPuzzles]);

        $this->puzzleArtists = $this->getArtists->ofPuzzles(array_map(
            static fn(SolvedPuzzle $puzzle): string => $puzzle->puzzleId,
            [...$this->allSoloPuzzles, ...$this->allDuoPuzzles, ...$this->allTeamPuzzles],
        ));

        $this->dropWhatThePlayerDoesNotHave();

        // Difficulty is members-only: for everyone else it is not even queried. The whole history, not just the
        // shown rows - the filter needs every tier
        $difficultyRatings = $this->resolveDifficultyTiers->ratingsForViewer(
            $this->retrieveLoggedUserProfile->getProfile(),
            array_map(
                static fn(SolvedPuzzle $puzzle): string => $puzzle->puzzleId,
                [...$this->allSoloPuzzles, ...$this->allDuoPuzzles, ...$this->allTeamPuzzles],
            ),
        );
        $this->withDifficulty = $difficultyRatings !== null;
        $this->difficultyTiers = array_map(static fn(PuzzleDifficultyRating $rating): DifficultyTier => $rating->tier, $difficultyRatings ?? []);
        $this->difficultyScores = array_map(static fn(PuzzleDifficultyRating $rating): float => $rating->score, $difficultyRatings ?? []);

        // sortBy is writable: a difficulty sort without membership (sent, or left over from a lapsed one) falls back
        if ($this->withDifficulty === false && in_array($this->sortBy, self::DIFFICULTY_SORTS, true)) {
            $this->sortBy = self::DEFAULT_SORT;
        }

        // The same for a prediction sort - and every sort nobody offers, sortBy being writable
        $knownSort = in_array($this->sortBy, [...self::SORTS, ...self::PLACING_SORTS, ...self::DIFFICULTY_SORTS], true)
            || (in_array($this->sortBy, self::PREDICTION_SORTS, true) && $this->canSortByPrediction());

        if ($knownSort === false) {
            $this->sortBy = self::DEFAULT_SORT;
        }

        // Apply filters - the pair/team filter narrows only the pair and team lists, solo results belong to none
        $soloSolvedPuzzles = $this->applyFilters($this->allSoloPuzzles, withTeamFilter: false);
        $duoSolvedPuzzles = $this->applyFilters($this->allDuoPuzzles, withTeamFilter: true);
        $teamSolvedPuzzles = $this->applyFilters($this->allTeamPuzzles, withTeamFilter: true);

        // Group solo puzzles; first tries / unboxed keep the puzzles with such an attempt, and it leads the row
        $soloSolvedPuzzlesGrouped = $this->puzzlesSorter->groupPuzzles($soloSolvedPuzzles, withReordering: false);
        $soloSolvedPuzzlesGrouped = $this->puzzlesSorter->filterGroupedByAttempt($soloSolvedPuzzlesGrouped, $this->onlyFirstTries, $this->onlyUnboxed);

        // Every rank only when the placings decide the list: the placing filter (it narrows the solo list, whose count is on
        // its tab whichever tab is open) or a placing sort while the solo tab is shown - pairs and teams have no ranks.
        // One statement, kept for two minutes: each chip and "Show more" re-renders the whole list
        if ($placing !== null || ($this->category === 'solo' && in_array($this->sortBy, self::PLACING_SORTS, true))) {
            $this->allRanks = $this->getRanking->allForPlayerCached($playerId, self::resultsFingerprint($this->allSoloPuzzles), firstTries: $this->onlyFirstTries, unboxed: $this->onlyUnboxed);
        }

        if ($placing !== null) {
            $allRanks = $this->allRanks;
            $soloSolvedPuzzlesGrouped = array_filter(
                $soloSolvedPuzzlesGrouped,
                static fn (array $group): bool => $placing->matches($allRanks[$group[array_key_first($group)]->puzzleId] ?? null),
            );
        }

        // Apply sorting
        $soloSolvedPuzzlesGrouped = $this->applySortingGrouped($soloSolvedPuzzlesGrouped);
        $duoSolvedPuzzles = $this->applySorting($duoSolvedPuzzles);
        $teamSolvedPuzzles = $this->applySorting($teamSolvedPuzzles);

        $this->soloSolvedPuzzles = $soloSolvedPuzzlesGrouped;
        // One row per puzzle and pair/team: the row opens the result detail, which shows exactly those people. A pair's
        // first try is everybody's (docs/features/first-try-integrity.md), so its own flag is all the filter reads
        $this->duoSolvedPuzzles = $this->puzzlesSorter->groupPuzzlesByTeam($duoSolvedPuzzles, $this->onlyFirstTries, $this->onlyUnboxed);
        $this->teamSolvedPuzzles = $this->puzzlesSorter->groupPuzzlesByTeam($teamSolvedPuzzles, $this->onlyFirstTries, $this->onlyUnboxed);
        // A place belongs to the fastest time alone, so under that filter every puzzle is one result
        $this->soloResultsCount = $placing !== null ? count($this->soloSolvedPuzzles) : $this->resultsCount($this->soloSolvedPuzzles);
        $this->duoResultsCount = $this->resultsCount($this->duoSolvedPuzzles);
        $this->teamResultsCount = $this->resultsCount($this->teamSolvedPuzzles);

        $this->keepTheShownRowsOfTheSameList();
        // Changed and changed back is no longer the list from last time
        $this->openedList = $opensAsLastTime || $this->openedList === $this->pagedList ? $this->pagedList : '';
        $this->sayWhenTheEditedResultIsLeftOut();

        // Ranks only for the rows on screen - a solo row shows its rank, pair/team rows none (_player_solvings)
        $shownPuzzleIds = [];

        if ($this->category === 'solo') {
            foreach ($this->getShownRows() as $group) {
                foreach ($group as $solvedPuzzle) {
                    $shownPuzzleIds[] = $solvedPuzzle->puzzleId;
                    break;
                }
            }
        }

        // Under "first tries only" / "unboxed only" the rows show those attempts, so they rank on that board
        $this->ranking = $this->getRanking->forPuzzles($playerId, $shownPuzzleIds, firstTries: $this->onlyFirstTries, unboxed: $this->onlyUnboxed);
    }

    /**
     * The filters the owner's browser kept from last time, before anything is checked: populate() checks them like those of a tap
     */
    private function takeWhatWasRemembered(): bool
    {
        $kept = $this->remembered ?? ($this->toOpen === '' ? null : RememberedFilters::fromJson($this->toOpen));
        $this->remembered = null;
        $this->toOpen = '';
        $remember = $this->getRemember();

        if ($kept === null || $remember === null || $kept->isFromBefore($remember['seen'])) {
            return false;
        }

        $this->takeFilters($kept);
        $this->collection = $kept->collection;
        $this->own = $kept->ownFields;

        return $kept->again === false;
    }

    private function takeFilters(RememberedFilters $kept): void
    {
        $this->category = $kept->text('category');
        $this->sortBy = $kept->textOrNull('sort') ?? self::DEFAULT_SORT;
        $this->onlyFirstTries = $kept->isOn('first_try');
        $this->onlyUnboxed = $kept->isOn('unboxed');
        $this->onlyRelax = $kept->isOn('relax');
        $this->placing = $kept->textOrNull('placing');
        $this->manufacturer = $kept->text('brand');
        $this->artist = $kept->text('artist');
        $this->piecesCountRange = $kept->textOrNull('pieces');
        $this->team = $kept->textOrNull('team');
        $this->dateFrom = $kept->textOrNull('from');
        $this->dateTo = $kept->textOrNull('to');
        $this->speedValue = $kept->number('speed');
        $this->speedComparison = $kept->text('than');
        $this->speedUnit = $kept->text('unit');
        $this->difficulty = $kept->texts('difficulty');
    }

    /**
     * Whose list the browser may remember and what it has now, null = somebody else's. After a result was added the list opens whole
     * once: its newest day of saving or their number went up. A history too short for filters remembers nothing
     *
     * @return null|array{player: string, list: string, seen: array{newest: string, rows: int}}
     */
    public function getRemember(): null|array
    {
        if ($this->playerId === null || $this->isOwner() === false) {
            return null;
        }

        $results = [...$this->allSoloPuzzles, ...$this->allDuoPuzzles, ...$this->allTeamPuzzles];

        if (count($results) < self::WORTH_FILTERING_FROM) {
            return null;
        }

        $days = array_map(static fn (SolvedPuzzle $result): string => $result->trackedAt->format('Y-m-d\TH:i:s'), $results);

        return ['player' => $this->playerId, 'list' => 'results', 'seen' => ['newest' => max($days), 'rows' => count($results)]];
    }

    /**
     * What the owner's browser keeps when they change something: `chosen` as the page's address says it, without what was typed;
     * `private` the filters that are never in it
     *
     * @return array{chosen: string, private: null|array{collection: null|string, own: array<string, string>}, opened: bool}
     */
    public function getRememberedState(): array
    {
        return [
            'chosen' => http_build_query($this->filtersInTheAddress()),
            'private' => $this->collection === null && $this->own === [] ? null : ['collection' => $this->collection, 'own' => $this->own],
            'opened' => $this->isAsLastTime(),
        ];
    }

    /**
     * @return array<string, string|list<string>>
     */
    private function filtersInTheAddress(): array
    {
        return array_filter([
            'category' => $this->category === $this->firstKindWithResults() ? null : $this->category,
            'first_try' => $this->onlyFirstTries ? '1' : null,
            'unboxed' => $this->onlyUnboxed ? '1' : null,
            'relax' => $this->onlyRelax ? '1' : null,
            'sort' => $this->sortBy === self::DEFAULT_SORT ? null : $this->sortBy,
            'placing' => $this->placing,
            'brand' => $this->manufacturer,
            'artist' => $this->artist,
            'pieces' => $this->piecesCountRange,
            'team' => $this->team,
            'from' => $this->dateFrom,
            'to' => $this->dateTo,
            'speed' => $this->speedValue === null ? null : (string) $this->speedValue,
            'than' => $this->speedValue !== null && $this->speedComparison === 'slower' ? 'slower' : null,
            'unit' => $this->speedValue !== null && $this->speedUnit === 'min' ? 'min' : null,
            'difficulty' => $this->difficulty,
        ], static fn (null|string|array $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    public function isAsLastTime(): bool
    {
        return $this->openedList !== '' && $this->openedList === $this->pagedList;
    }

    /**
     * How many results the open tab has without any filter
     */
    public function getAllResultsCount(): int
    {
        return count(match ($this->category) {
            'duo' => $this->allDuoPuzzles,
            'group' => $this->allTeamPuzzles,
            default => $this->allSoloPuzzles,
        });
    }

    /**
     * Back from the edit window: a result that is still the player's, but not one of what the filters leave
     */
    private function sayWhenTheEditedResultIsLeftOut(): void
    {
        $edited = $this->editedResultInList->timeId();
        $isEdited = static fn (SolvedPuzzle $result): bool => $result->timeId === $edited;

        if ($edited === null || array_any([...$this->allSoloPuzzles, ...$this->allDuoPuzzles, ...$this->allTeamPuzzles], $isEdited) === false) {
            return;
        }

        foreach ([...array_values($this->soloSolvedPuzzles), ...array_values($this->duoSolvedPuzzles), ...array_values($this->teamSolvedPuzzles)] as $row) {
            if (array_any($row, $isEdited)) {
                return;
            }
        }

        $this->editedResultInList->leftOutByFilter();
    }

    /**
     * The place this very time has on its puzzle's board: a place belongs to the player's fastest time, so a row that shows a
     * slower one (newest first shows the last attempt) has none
     */
    public function placeOf(SolvedPuzzle $shown): null|PlayerRanking
    {
        $place = $shown->players === null && $shown->suspicious === false ? $this->ranking[$shown->puzzleId] ?? null : null;

        return $place !== null && $place->time === $shown->time ? $place : null;
    }

    /**
     * What the row leaves out when it shows another attempt than the best one - newest first shows the last: a place and a time
     * the list can be sorted by. Null when the row shows the best itself, or when there is no counted time.
     *
     * @param array<SolvedPuzzle> $attempts
     */
    public function bestOf(SolvedPuzzle $shown, array $attempts): null|BestTimeOfPuzzle
    {
        $place = $shown->players === null ? $this->ranking[$shown->puzzleId] ?? null : null;
        $seconds = $place?->time;

        if ($seconds === null) {
            foreach ($attempts as $attempt) {
                if ($attempt->time !== null && $attempt->suspicious === false) {
                    $seconds = min($seconds ?? $attempt->time, $attempt->time);
                }
            }
        }

        if ($seconds === null || ($shown->time === $seconds && $shown->suspicious === false)) {
            return null;
        }

        return new BestTimeOfPuzzle($seconds, $place);
    }

    /**
     * Somebody who only puzzles in a pair does not open on an empty Solo. Placings exist for solo results alone, so that
     * filter names its kind
     */
    private function firstKindWithResults(): string
    {
        return match (true) {
            $this->placing !== null, $this->allSoloPuzzles !== [] => 'solo',
            $this->allDuoPuzzles !== [] => 'duo',
            $this->allTeamPuzzles !== [] => 'group',
            default => 'solo',
        };
    }

    /**
     * A brand, an artist or a pair from an old or a typed address, with not one result of this player: no filter
     */
    private function dropWhatThePlayerDoesNotHave(): void
    {
        if ($this->manufacturer !== '' && isset($this->getAvailableManufacturers()[$this->manufacturer]) === false) {
            $this->manufacturer = '';
        }

        if ($this->artist !== '' && in_array($this->artist, array_column($this->getAvailableArtists(), 'id'), true) === false) {
            $this->artist = '';
        }

        if ($this->team !== null && in_array($this->team, array_column($this->getAvailableTeams(), 'teamId'), true) === false) {
            $this->team = null;
        }
    }

    private static function day(null|string $day): null|DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day ?? '');

        return $date !== false && $date->format('Y-m-d') === $day ? $date : null;
    }

    /**
     * The owner's own fields: read only for the signed-in owner, once they opened "My fields" or filter by one. The
     * values never reach this component - only the ids of the results the filter keeps (OwnFieldMatches)
     */
    private function loadOwnFields(): void
    {
        $this->ownSetup = null;
        $this->ownMatches = null;

        if ($this->isOwner() === false) {
            $this->own = [];
            $this->ownFieldsOpen = false;

            return;
        }

        if ($this->ownFieldsOpen === false && $this->own === []) {
            return;
        }

        $this->ownSetup = $this->ownFieldFilterOptions->onResultsOfSignedInViewer();
        $filter = $this->ownSetup->normalised(OwnFieldFilter::fromUserInput($this->own));
        $this->own = $filter->specs();

        if ($filter->isEmpty() === false) {
            $this->ownMatches = $this->ownFieldMatches->resultsOfSignedInViewer(OwnFieldFilterSql::onResults($filter, $this->ownSetup, null));
        }
    }

    /**
     * The owner's collections and the chosen one: read only for the signed-in owner. A custom collection is a members'
     * filter (as on the puzzle search's "My list"); "none" means in none of them at all, a custom one too.
     */
    private function loadOwnCollections(): void
    {
        $this->ownCollections = [];
        $this->collectionPuzzles = null;

        if ($this->isOwner() === false) {
            $this->collection = null;

            return;
        }

        $playerId = $this->playerId;
        assert($playerId !== null);
        $this->ownCollections = $this->getCollectionPuzzleIds->ofOwner($playerId);

        $chosen = $this->collection === null ? '' : strtolower($this->collection);
        $this->collection = null;

        if ($chosen === self::COLLECTION_NONE) {
            $this->collection = $chosen;
            $this->collectionPuzzles = [];

            foreach ($this->ownCollections as $ownCollection) {
                $this->collectionPuzzles += array_fill_keys($ownCollection->puzzleIds, true);
            }

            return;
        }

        foreach ($this->offeredCollections() as $ownCollection) {
            if ($chosen === ($ownCollection->collectionId ?? self::COLLECTION_MAIN)) {
                $this->collection = $chosen;
                $this->collectionPuzzles = array_fill_keys($ownCollection->puzzleIds, true);
            }
        }
    }

    /**
     * The collections the owner may filter by: the main one, the custom ones for members
     *
     * @return list<CollectionPuzzleIds>
     */
    private function offeredCollections(): array
    {
        if ($this->hasMembership()) {
            return $this->ownCollections;
        }

        return array_values(array_filter($this->ownCollections, static fn (CollectionPuzzleIds $collection): bool => $collection->isMain()));
    }

    /**
     * The collection filter's options with how many of the solved puzzles (all tabs, each puzzle once) each holds - only
     * those holding one. Empty = no filter: anybody but the owner, or an owner whose collections hold none of them.
     *
     * @return list<array{value: string, name: null|string, look: null|CollectionLook, count: int}>
     */
    public function getCollectionFilterOptions(): array
    {
        if ($this->ownCollections === []) {
            return [];
        }

        $solved = [];

        foreach ([...$this->allSoloPuzzles, ...$this->allDuoPuzzles, ...$this->allTeamPuzzles] as $puzzle) {
            $solved[strtolower($puzzle->puzzleId)] = true;
        }

        $options = [];
        $inAny = [];

        foreach ($this->ownCollections as $ownCollection) {
            $inAny += array_fill_keys($ownCollection->puzzleIds, true);
        }

        foreach ($this->offeredCollections() as $ownCollection) {
            $count = count(array_intersect_key(array_fill_keys($ownCollection->puzzleIds, true), $solved));

            if ($count > 0) {
                $options[] = [
                    'value' => $ownCollection->collectionId ?? self::COLLECTION_MAIN,
                    'name' => $ownCollection->name,
                    'look' => $ownCollection->look,
                    'count' => $count,
                ];
            }
        }

        if ($options === []) {
            return [];
        }

        $outside = count(array_diff_key($solved, $inAny));

        if ($outside > 0 || $this->collection === self::COLLECTION_NONE) {
            $options[] = ['value' => self::COLLECTION_NONE, 'name' => null, 'look' => null, 'count' => $outside];
        }

        return $options;
    }

    /**
     * The owner's countable fields as chips for the filters: field, and each value with whether it is chosen
     *
     * @return list<array{id: string, label: string, chips: list<array{token: string, label: string, active: bool}>}>
     */
    public function getOwnFieldChips(): array
    {
        if ($this->ownSetup === null) {
            return [];
        }

        $filter = OwnFieldFilter::fromUserInput($this->own);
        $lines = [];

        foreach ($this->ownSetup->countable() as $field) {
            $condition = $filter->of($field->id());
            $chips = [];

            foreach ($field->options as $option) {
                $chips[] = ['token' => $option->token, 'label' => $option->label, 'active' => $condition?->has($option->token) === true];
            }

            $lines[] = ['id' => $field->id(), 'label' => $field->label, 'chips' => $chips];
        }

        return $lines;
    }

    /**
     * Runs after the action of the request (populate() is the PreReRender hook), so a tab switched by
     * changeResultsCategory() or a sort picked by changeSortBy() counts as another list as well. populate() has made one
     * value of "" and null, and dropped what is not the viewer's, so a select Live re-sends with the same meaning never
     * counts as another list.
     */
    private function keepTheShownRowsOfTheSameList(): void
    {
        $difficulty = $this->difficulty;
        sort($difficulty);

        $listKey = implode('|', [
            $this->category,
            $this->sortBy,
            $this->manufacturer,
            $this->artist,
            $this->collection ?? '',
            $this->team ?? '',
            $this->piecesCountRange ?? '',
            SearchText::fold($this->searchQuery ?? ''),
            $this->onlyFirstTries ? 'first-tries' : '',
            $this->onlyUnboxed ? 'unboxed' : '',
            $this->onlyRelax ? 'relax' : '',
            $this->dateFrom ?? '',
            $this->dateTo ?? '',
            $this->speedValue !== null ? $this->speedComparison . $this->speedValue . $this->speedUnit : '',
            implode(',', $difficulty),
            $this->placing ?? '',
            http_build_query($this->own),
        ]);

        if ($this->pagedList !== '' && $this->pagedList !== $listKey) {
            $this->limit = self::PAGE_SIZE;
        }

        $this->pagedList = $listKey;
    }

    /**
     * The rows of the shown tab, after the filters and the sort
     *
     * @return array<array<SolvedPuzzle>>
     */
    private function tabRows(): array
    {
        return match ($this->category) {
            'duo' => $this->duoSolvedPuzzles,
            'group' => $this->teamSolvedPuzzles,
            default => $this->soloSolvedPuzzles,
        };
    }

    /**
     * "Median placing: top 23 % across 412 puzzles" over the whole filtered list - while every rank is loaded
     */
    public function getPlacingSummary(): null|PlacingSummary
    {
        if ($this->allRanks === null || $this->category !== 'solo') {
            return null;
        }

        $rankings = [];

        foreach ($this->soloSolvedPuzzles as $group) {
            $first = reset($group);
            $ranking = $first !== false ? ($this->allRanks[$first->puzzleId] ?? null) : null;

            if ($ranking !== null) {
                $rankings[] = $ranking;
            }
        }

        return PlacingSummary::of($rankings);
    }

    public function isPredictionSort(): bool
    {
        return in_array($this->sortBy, self::PREDICTION_SORTS, true);
    }

    /**
     * How the puzzle's latest attempt went against its prediction, in whole percent: -12 = 12 % faster than predicted;
     * null when it was not predicted
     *
     * @param array<SolvedPuzzle> $group
     */
    public function getLatestAttemptPredictionPercent(array $group): null|int
    {
        $ratio = PuzzlesSorter::predictionRatio(PuzzlesSorter::latestAttempt($group));

        return $ratio === null ? null : (int) round(($ratio - 1) * 100);
    }

    /**
     * Among all their attempts, not only those the filters keep
     */
    public function isPersonalBest(SolvedPuzzle $result): bool
    {
        return $this->personalBests->includes($result);
    }

    /**
     * Changes whenever one of the player's own solo results is added, removed or changed in a way that moves a rank
     *
     * @param array<SolvedPuzzle> $soloPuzzles
     */
    private static function resultsFingerprint(array $soloPuzzles): string
    {
        $lines = array_map(
            static fn (SolvedPuzzle $puzzle): string => $puzzle->timeId . ':' . $puzzle->puzzleId . ':' . ($puzzle->time ?? '') . ':' . ($puzzle->suspicious ? 1 : 0) . ':' . ($puzzle->firstAttempt ? 1 : 0) . ':' . ($puzzle->unboxed ? 1 : 0),
            $soloPuzzles,
        );
        sort($lines);

        return sha1(implode("\n", $lines));
    }

    /**
     * The rows rendered: the first $limit rows of the shown tab, or the ones of this answer alone
     *
     * @return array<array<SolvedPuzzle>>
     */
    public function getShownRows(): array
    {
        $rows = match (true) {
            $this->offset === null => $this->limit,
            $this->isRestAsked && $this->getRowsCount() <= ShowAll::UP_TO => ShowAll::UP_TO,
            default => self::PAGE_SIZE,
        };

        return array_slice($this->tabRows(), $this->offset ?? 0, $rows, preserve_keys: true);
    }

    /**
     * How many rows stand above the rendered ones
     */
    public function getRowsBefore(): int
    {
        return min($this->offset ?? 0, $this->getRowsCount());
    }

    /**
     * How far down the list the rendered rows end
     */
    public function getShownCount(): int
    {
        return $this->getRowsBefore() + count($this->getShownRows());
    }

    /**
     * The columns of the computer's table that only some lists fill: the place (solo only) and the PPM - a list of relaxed
     * solves has neither - and the ⋯ of whoever may change a result. Asked of the whole list, not of the rows on screen:
     * "Show 50 more" never adds a column
     *
     * @return array{place: bool, ppm: bool, menu: bool}
     */
    public function getFilledColumns(): array
    {
        $viewerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $timed = false;
        $paced = false;
        $menu = false;

        foreach ($this->tabRows() as $group) {
            $shown = $group[0] ?? null;

            if ($shown === null) {
                continue;
            }

            $timed = $timed || $shown->time !== null;
            $paced = $paced || $shown->time !== null || ($shown->isUnfinished() && $shown->placedInSeconds() !== null);
            $menu = $menu || $shown->isEditableBy($viewerId) || $shown->isReleasableBy($viewerId);
        }

        return ['place' => $timed && $this->category === 'solo', 'ppm' => $paced, 'menu' => $menu];
    }

    /**
     * The result each rendered row links (its first attempt - the one the row shows and opens) - the row's compact
     * applause + comments control is that result's (docs/features/home-feed/phase-3-reactions-share.md "Everywhere"):
     * one statement each for every row shown, never per row
     *
     * @return list<string>
     */
    public function getShownTimeIds(): array
    {
        $timeIds = [];

        foreach ($this->getShownRows() as $group) {
            $shown = $group[0] ?? null;

            if ($shown !== null) {
                $timeIds[] = $shown->timeId;
            }
        }

        return $timeIds;
    }

    public function getRowsCount(): int
    {
        return count($this->tabRows());
    }

    public function getShowMoreCount(): int
    {
        return min(self::PAGE_SIZE, $this->getRowsCount() - $this->getShownCount());
    }

    /**
     * Every attempt of the listed puzzles; under "first tries" and "unboxed" only those that are one
     *
     * @param array<array<SolvedPuzzle>> $groupedPuzzles
     */
    private function resultsCount(array $groupedPuzzles): int
    {
        return array_sum(array_map(
            fn(array $group): int => count(array_filter($group, fn(SolvedPuzzle $result): bool
                => ($this->onlyFirstTries === false || $result->firstAttempt) && ($this->onlyUnboxed === false || $result->unboxed))),
            $groupedPuzzles,
        ));
    }

    /**
     * @param array<SolvedPuzzle> $puzzles
     * @return array<SolvedPuzzle>
     */
    private function applyFilters(array $puzzles, bool $withTeamFilter): array
    {
        $piecesRange = PiecesRange::parse($this->piecesCountRange);
        $matchesSearch = $this->searchMatcher($puzzles);

        return array_filter($puzzles, function (SolvedPuzzle $puzzle) use ($piecesRange, $matchesSearch, $withTeamFilter): bool {
            // The owner's own fields (free, the owner only)
            if ($this->ownMatches !== null && isset($this->ownMatches[$puzzle->timeId]) === false) {
                return false;
            }

            // The owner's own collections (the owner only; a custom one for members - loadOwnCollections())
            if ($this->collectionPuzzles !== null) {
                $inChosen = isset($this->collectionPuzzles[strtolower($puzzle->puzzleId)]);

                if ($inChosen === ($this->collection === self::COLLECTION_NONE)) {
                    return false;
                }
            }

            // Manufacturer filter
            if ($this->manufacturer !== '' && $puzzle->manufacturerName !== $this->manufacturer) {
                return false;
            }

            // Artist filter: one of the puzzle's artists
            if ($this->artist !== '' && in_array($this->artist, $this->artistsOf($puzzle)->ids(), true) === false) {
                return false;
            }

            // Pair/team filter
            if ($withTeamFilter && $this->team !== null && $puzzle->teamId !== $this->team) {
                return false;
            }

            // Pieces count range filter
            if ($piecesRange !== null && $piecesRange->contains($puzzle->piecesCount) === false) {
                return false;
            }

            // Search: every name of the puzzle and its brand code, folded like what was typed
            if ($matchesSearch($puzzle) === false) {
                return false;
            }

            // Relax filter: no time, and no unfinished result either (an unfinished result has no time but is no
            // relax solve - docs/features/competitions-management/unfinished-results-plan.md)
            if ($this->onlyRelax && $puzzle->isRelax() === false) {
                return false;
            }

            if ($this->matchesDateRange($puzzle->finishedAt ?? $puzzle->trackedAt) === false) {
                return false;
            }

            // Time in minutes or PPM
            if ($this->matchesSpeedFilter($puzzle->time, $puzzle->piecesCount) === false) {
                return false;
            }

            if ($this->difficulty !== [] && in_array((string) $this->difficultyOf($puzzle), $this->difficulty, true) === false) {
                return false;
            }

            return true;
        });
    }

    /**
     * What was typed stands in one line of a puzzle. Only when no puzzle of the list has it: a brand and a name typed together
     * ("trefl lake"), either one first, the brand from the start of one of its words - the browser's lists do the same
     * (`brandAndRest` in assets/list_rows.js)
     *
     * @param array<SolvedPuzzle> $puzzles
     * @return Closure(SolvedPuzzle): bool
     */
    private function searchMatcher(array $puzzles): Closure
    {
        $search = SearchText::fold($this->searchQuery ?? '');

        if ($search === '') {
            return static fn (SolvedPuzzle $puzzle): bool => true;
        }

        // A puzzle comes back once per result - its names are folded once
        $texts = [];
        $holds = function (SolvedPuzzle $puzzle, string $words) use (&$texts): bool {
            return str_contains($texts[$puzzle->puzzleId] ??= $this->searchableText($puzzle), $words);
        };
        $asTyped = static fn (SolvedPuzzle $puzzle): bool => $holds($puzzle, $search);

        if (array_any($puzzles, $asTyped)) {
            return $asTyped;
        }

        $words = explode(' ', $search);
        $ways = [];

        for ($index = 1; $index < count($words); $index++) {
            $first = implode(' ', array_slice($words, 0, $index));
            $last = implode(' ', array_slice($words, $index));
            array_push($ways, [$first, $last], [$last, $first]);
        }

        return static function (SolvedPuzzle $puzzle) use ($ways, $holds): bool {
            $brand = ' ' . SearchText::fold($puzzle->manufacturerName);

            return array_any($ways, static fn (array $way): bool => str_contains($brand, ' ' . $way[0]) && $holds($puzzle, $way[1]));
        };
    }

    /**
     * The tier value, PuzzleSearchCriteria::UNRATED_DIFFICULTY for a puzzle without one yet
     */
    private function difficultyOf(SolvedPuzzle $puzzle): int
    {
        return $this->difficultyTiers[$puzzle->puzzleId]->value ?? PuzzleSearchCriteria::UNRATED_DIFFICULTY;
    }

    /**
     * One line per name (main title first), the brand code as printed, the brand and each artist's name, each folded
     * (SearchText) - a typed text never matches across two of them.
     */
    private function searchableText(SolvedPuzzle $puzzle): string
    {
        return PuzzleSearchKeys::names($puzzle->puzzleName, $puzzle->puzzleAlternativeNames)
            . SearchText::fold($puzzle->puzzleIdentificationNumber ?? '') . "\n"
            . SearchText::fold($puzzle->manufacturerName) . "\n"
            . $this->artistsOf($puzzle)->searchLines();
    }

    private function artistsOf(SolvedPuzzle $puzzle): PuzzleArtists
    {
        return $this->puzzleArtists[strtolower($puzzle->puzzleId)] ?? new PuzzleArtists();
    }

    private function matchesDateRange(DateTimeImmutable $finishedAt): bool
    {
        $from = self::day($this->dateFrom);
        $to = self::day($this->dateTo);

        if ($from !== null && $finishedAt < $from) {
            return false;
        }

        if ($to !== null && $finishedAt > $to->setTime(23, 59, 59)) {
            return false;
        }

        return true;
    }

    private function matchesSpeedFilter(null|int $time, int $piecesCount): bool
    {
        if ($this->speedValue === null) {
            return true;
        }

        // If filtering by speed and puzzle has no time, exclude it
        if ($time === null) {
            return false;
        }

        if ($this->speedUnit === 'min') {
            // Filter by time in minutes
            $timeMinutes = $time / 60;

            if ($this->speedComparison === 'faster') {
                return $timeMinutes < $this->speedValue;
            }

            return $timeMinutes > $this->speedValue;
        }

        // Filter by PPM (pieces per minute)
        // PPM = piecesCount / (time in minutes) = piecesCount * 60 / time
        $puzzlePpm = ($piecesCount * 60) / $time;

        if ($this->speedComparison === 'faster') {
            return $puzzlePpm > $this->speedValue;
        }

        return $puzzlePpm < $this->speedValue;
    }

    /**
     * @param array<SolvedPuzzle> $puzzles
     * @return array<SolvedPuzzle>
     */
    private function applySorting(array $puzzles): array
    {
        return match ($this->sortBy) {
            'fastest' => $this->puzzlesSorter->sortByFastest($puzzles),
            'slowest' => $this->puzzlesSorter->sortTeamResultsBySlowest($puzzles, byPpm: false, onlyFirstTries: $this->onlyFirstTries, onlyUnboxed: $this->onlyUnboxed),
            'newest' => $this->puzzlesSorter->sortByNewest($puzzles),
            'oldest' => $this->puzzlesSorter->sortByOldest($puzzles),
            'fastest_ppm' => $this->puzzlesSorter->sortByFastestPpm($puzzles),
            'slowest_ppm' => $this->puzzlesSorter->sortTeamResultsBySlowest($puzzles, byPpm: true, onlyFirstTries: $this->onlyFirstTries, onlyUnboxed: $this->onlyUnboxed),
            'easiest' => $this->puzzlesSorter->sortByDifficulty($puzzles, $this->difficultyScores, hardestFirst: false),
            'hardest' => $this->puzzlesSorter->sortByDifficulty($puzzles, $this->difficultyScores, hardestFirst: true),
            // Pairs and teams have no ranks nor predictions: their placing and prediction sorts are the fastest first
            default => $this->puzzlesSorter->sortByFastest($puzzles),
        };
    }

    /**
     * @param array<array<SolvedPuzzle>> $groupedPuzzles
     * @return array<array<SolvedPuzzle>>
     */
    private function applySortingGrouped(array $groupedPuzzles): array
    {
        return match ($this->sortBy) {
            'fastest' => $this->puzzlesSorter->sortGroupedByFastest($groupedPuzzles, $this->onlyFirstTries, $this->onlyUnboxed),
            'slowest' => $this->puzzlesSorter->sortGoupedBySlowest($groupedPuzzles, $this->onlyFirstTries, $this->onlyUnboxed),
            'newest' => $this->puzzlesSorter->sortGroupedByNewest($groupedPuzzles, $this->onlyFirstTries, $this->onlyUnboxed),
            'oldest' => $this->puzzlesSorter->sortGroupedByOldest($groupedPuzzles, $this->onlyFirstTries, $this->onlyUnboxed),
            'fastest_ppm' => $this->puzzlesSorter->sortGroupedByFastestPpm($groupedPuzzles, $this->onlyFirstTries, $this->onlyUnboxed),
            'slowest_ppm' => $this->puzzlesSorter->sortGroupedBySlowestPpm($groupedPuzzles, $this->onlyFirstTries, $this->onlyUnboxed),
            'easiest' => $this->puzzlesSorter->sortGroupedByDifficulty($groupedPuzzles, $this->difficultyScores, false, $this->onlyFirstTries, $this->onlyUnboxed),
            'hardest' => $this->puzzlesSorter->sortGroupedByDifficulty($groupedPuzzles, $this->difficultyScores, true, $this->onlyFirstTries, $this->onlyUnboxed),
            'best_rank' => $this->puzzlesSorter->sortGroupedByPlacing($groupedPuzzles, $this->allRanks ?? [], byShare: false, worstFirst: false, onlyFirstTries: $this->onlyFirstTries, onlyUnboxed: $this->onlyUnboxed),
            'worst_rank' => $this->puzzlesSorter->sortGroupedByPlacing($groupedPuzzles, $this->allRanks ?? [], byShare: false, worstFirst: true, onlyFirstTries: $this->onlyFirstTries, onlyUnboxed: $this->onlyUnboxed),
            'best_share' => $this->puzzlesSorter->sortGroupedByPlacing($groupedPuzzles, $this->allRanks ?? [], byShare: true, worstFirst: false, onlyFirstTries: $this->onlyFirstTries, onlyUnboxed: $this->onlyUnboxed),
            'worst_share' => $this->puzzlesSorter->sortGroupedByPlacing($groupedPuzzles, $this->allRanks ?? [], byShare: true, worstFirst: true, onlyFirstTries: $this->onlyFirstTries, onlyUnboxed: $this->onlyUnboxed),
            'ahead_of_prediction' => $this->puzzlesSorter->sortGroupedByPrediction($groupedPuzzles, aheadFirst: true, onlyFirstTries: $this->onlyFirstTries, onlyUnboxed: $this->onlyUnboxed),
            'behind_prediction' => $this->puzzlesSorter->sortGroupedByPrediction($groupedPuzzles, aheadFirst: false, onlyFirstTries: $this->onlyFirstTries, onlyUnboxed: $this->onlyUnboxed),
            default => $groupedPuzzles,
        };
    }

    /**
     * @return array<string, int>
     */
    public function getAvailableManufacturers(): array
    {
        $manufacturers = [];
        $seenPuzzles = [];

        $allPuzzles = array_merge($this->allSoloPuzzles, $this->allDuoPuzzles, $this->allTeamPuzzles);

        // Count unique puzzles per manufacturer (not individual solving times)
        foreach ($allPuzzles as $puzzle) {
            $puzzleKey = $puzzle->puzzleId;
            if (!isset($seenPuzzles[$puzzleKey])) {
                $seenPuzzles[$puzzleKey] = true;
                $name = $puzzle->manufacturerName;
                $manufacturers[$name] = ($manufacturers[$name] ?? 0) + 1;
            }
        }

        // Sort by count descending
        arsort($manufacturers);

        return $manufacturers;
    }

    /**
     * The artists of the player's solved puzzles (distinct puzzles counted), most puzzles first, then by name. Empty:
     * no select. An artist no puzzle names has no option - the select then sends "" and the filter is gone.
     *
     * @return list<array{id: string, name: string, count: int}>
     */
    public function getAvailableArtists(): array
    {
        $artists = [];
        $seenPuzzles = [];

        foreach ([...$this->allSoloPuzzles, ...$this->allDuoPuzzles, ...$this->allTeamPuzzles] as $puzzle) {
            if (isset($seenPuzzles[$puzzle->puzzleId])) {
                continue;
            }

            $seenPuzzles[$puzzle->puzzleId] = true;

            foreach ($this->artistsOf($puzzle)->artists as $artist) {
                $artists[$artist['id']] ??= ['id' => $artist['id'], 'name' => $artist['name'], 'count' => 0];
                $artists[$artist['id']]['count']++;
            }
        }

        $artists = array_values($artists);
        usort($artists, static fn(array $a, array $b): int => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return $artists;
    }

    /**
     * The pairs and teams the player has results with, most results first - and the chosen one, however few it has. An
     * unnamed one is called by its other members, each the way this viewer may see them.
     *
     * @return list<array{teamId: string, name: string, isPair: bool, count: int}>
     */
    public function getAvailableTeams(): array
    {
        $teams = [];

        foreach (array_merge($this->allDuoPuzzles, $this->allTeamPuzzles) as $puzzle) {
            if ($puzzle->teamId === null) {
                continue;
            }

            $teams[$puzzle->teamId] ??= [
                'teamId' => $puzzle->teamId,
                'name' => $puzzle->teamName ?? $this->namesOf($puzzle->players ?? []),
                'isPair' => count($puzzle->players ?? []) === 2,
                'count' => 0,
            ];
            $teams[$puzzle->teamId]['count']++;
        }

        usort($teams, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);

        return array_values(array_filter(
            $teams,
            fn(array $team, int $position): bool => $position < self::TEAMS_UP_TO || $team['teamId'] === $this->team,
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /**
     * @param array<Puzzler> $players
     */
    private function namesOf(array $players): string
    {
        $viewerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $names = [];

        foreach ($players as $puzzler) {
            if ($puzzler->playerId === $this->playerId) {
                continue;
            }

            $names[] = $puzzler->isPrivate && $puzzler->playerId !== $viewerId
                ? $this->translator->trans('secret_puzzler_name')
                : PlayerDisplayName::orNull($puzzler->playerName, $puzzler->playerCode);
        }

        return implode(', ', array_filter($names));
    }

    /**
     * Piece-count chips the player has at least one result for - plus the
     * active one, so a selection never hides its own chip.
     *
     * @return list<PiecesRange>
     */
    public function getAvailablePiecePresets(): array
    {
        $allPuzzles = array_merge($this->allSoloPuzzles, $this->allDuoPuzzles, $this->allTeamPuzzles);

        return array_values(array_filter(PiecesRange::presets(), function (PiecesRange $preset) use ($allPuzzles): bool {
            if ($preset->toParam() === $this->piecesCountRange) {
                return true;
            }

            foreach ($allPuzzles as $puzzle) {
                if ($preset->contains($puzzle->piecesCount)) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Difficulty chips. Members get only the tiers the player has a result in (+ "not rated yet") - plus the
     * selected ones, so a selection never hides its own chip, like the piece-count chips. Everyone else sees
     * all of them, locked.
     *
     * @return list<array{value: string, tier: null|DifficultyTier}>
     */
    public function getDifficultyOptions(): array
    {
        $present = null;

        if ($this->withDifficulty) {
            $present = array_flip($this->difficulty);

            foreach ([...$this->allSoloPuzzles, ...$this->allDuoPuzzles, ...$this->allTeamPuzzles] as $puzzle) {
                $present[(string) $this->difficultyOf($puzzle)] = true;
            }
        }

        return array_values(array_filter(
            DifficultyFilter::options(),
            static fn (array $option): bool => $present === null || isset($present[$option['value']]),
        ));
    }

    /**
     * How many results the open tab has now, the number of its tab
     */
    public function getResultsCount(): int
    {
        return match ($this->category) {
            'duo' => $this->duoResultsCount,
            'group' => $this->teamResultsCount,
            default => $this->soloResultsCount,
        };
    }

    /**
     * The viewer's own best time on the listed puzzles, beside somebody else's results - solo only, as those times are
     *
     * @return array<string, int> seconds keyed by puzzle id
     */
    public function getMyBestTimes(): array
    {
        return $this->category === 'solo'
            ? array_filter(array_map(static fn (TimesOnListedPuzzle $times): null|int => $times->bestSolo, $this->viewersTimes()), static fn (null|int $seconds): bool => $seconds !== null)
            : [];
    }

    /**
     * The viewer's own times on the shown puzzles of somebody else, asked for once
     *
     * @return array<string, TimesOnListedPuzzle> by puzzle id
     */
    private function viewersTimes(): array
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->isOwner()) {
            return [];
        }

        $puzzleIds = [];

        foreach ($this->getShownRows() as $group) {
            foreach ($group as $shown) {
                $puzzleIds[] = $shown->puzzleId;
                break;
            }
        }

        // An action before the render may change what is shown
        if ($this->viewersTimes === null || $this->viewersTimes[0] !== $puzzleIds) {
            $this->viewersTimes = [$puzzleIds, $this->getTimesOnListedPuzzles->ofPlayer($viewer->playerId, $puzzleIds)];
        }

        return $this->viewersTimes[1];
    }

    /**
     * How high the viewer's box on a puzzle's card is (docs/features/puzzle-card.md "What a list says"): the owner's results are
     * all here
     *
     * @return array<string, PuzzleCardLines> by puzzle id
     */
    public function getCardLines(): array
    {
        return $this->isOwner()
            ? PuzzleCardLines::byPuzzle([...$this->allSoloPuzzles, ...$this->allDuoPuzzles, ...$this->allTeamPuzzles])
            : array_map(static fn (TimesOnListedPuzzle $times): PuzzleCardLines => $times->cardLines, $this->viewersTimes());
    }

    public function getActiveFiltersCount(): int
    {
        return count(array_filter($this->getFilterPills(), static fn (FilterPill $pill): bool => $pill->isOn));
    }

    /**
     * The filters above the list (docs/design-system/filters.md). One that could take nothing away is not there, nor one
     * that is about the other tabs - a chosen one always is, with its ×. The ones for members only for members: everybody
     * else sees them locked in the sheet.
     *
     * @return list<FilterPill>
     */
    public function getFilterPills(): array
    {
        if ($this->filterPills !== null) {
            return $this->filterPills;
        }

        $isSolo = $this->category === 'solo';
        $isMember = $this->hasMembership();
        $results = [...$this->allSoloPuzzles, ...$this->allDuoPuzzles, ...$this->allTeamPuzzles];
        $some = static fn (callable $fits): bool => array_any($results, $fits);

        $offered = [
            count(array_unique(array_column($results, 'piecesCount'))) > 1 ? FilterPill::opens('pieces', 'pieces', 'puzzle_search.filters.pieces') : null,
            count($this->getAvailableManufacturers()) > 1 ? FilterPill::opens('brand', 'brand', 'forms.brand') : null,
            $this->getCollectionFilterOptions() !== [] ? FilterPill::opens('collection', 'list', 'filters.collection.label') : null,
            $isMember && ($this->onlyFirstTries || $some(static fn (SolvedPuzzle $result): bool => $result->firstAttempt)) ? new FilterPill('first', 'first', 'filters.first_tries', $this->onlyFirstTries) : null,
            $isMember && ($this->onlyUnboxed || $some(static fn (SolvedPuzzle $result): bool => $result->unboxed)) ? new FilterPill('unboxed', 'unboxed', 'filters.unboxed', $this->onlyUnboxed) : null,
            $isMember && ($this->onlyRelax || $some(static fn (SolvedPuzzle $result): bool => $result->isRelax())) ? new FilterPill('relax', 'relax', 'filters.relax', $this->onlyRelax) : null,
            $isSolo ? FilterPill::opens('placing', 'place', 'filters.placing.label') : null,
            $isSolo === false && $this->getAvailableTeams() !== [] ? FilterPill::opens('team', 'team', 'filters.pair_or_team') : null,
            $isMember ? FilterPill::opens('period', 'period', 'filters.custom_dates') : null,
            $isMember && count($this->getDifficultyOptions()) > 1 ? FilterPill::opens('difficulty', 'difficulty', 'puzzle_intelligence.difficulty.filter_label') : null,
            $isMember ? FilterPill::opens('speed', 'time', 'filters.time_filter') : null,
            $this->getAvailableArtists() !== [] ? FilterPill::opens('artist', 'artist', 'artists.filter.label') : null,
            $this->isOwner() ? FilterPill::opens('own', 'data', 'own_field_filter.heading') : null,
        ];

        $chosen = $this->chosenPills();
        $pills = [];

        foreach (array_filter($offered) as $pill) {
            if (isset($chosen[$pill->key]) === false) {
                $pills[] = $pill;
            }
        }

        return $this->filterPills = [...array_merge(...array_values($chosen)), ...$pills];
    }

    /**
     * What is chosen, by the filter's key - several pills only for the difficulty and the own fields
     *
     * @return array<string, non-empty-list<FilterPill>>
     */
    private function chosenPills(): array
    {
        $name = static fn (string $key, string $icon, string $name, null|string $value = null): FilterPill => FilterPill::chosen($key, $icon, $name, isName: true, value: $value);
        $pills = [];

        if ($this->piecesCountRange !== null) {
            $pills['pieces'] = [FilterPill::chosen('pieces', 'pieces', 'puzzle_search.chips.pieces', ['%pieces%' => PiecesRange::parse($this->piecesCountRange)?->label() ?? $this->piecesCountRange])];
        }

        if ($this->manufacturer !== '') {
            $pills['brand'] = [$name('brand', 'brand', $this->manufacturer)];
        }

        if ($this->collection !== null) {
            $pills['collection'] = [$name('collection', 'list', $this->collectionName())];
        }

        if ($this->placing !== null) {
            $pills['placing'] = [FilterPill::chosen('placing', 'place', 'filters.placing.' . $this->placing)];
        }

        foreach ($this->team === null ? [] : $this->getAvailableTeams() as $team) {
            if ($team['teamId'] === $this->team) {
                $pills['team'] = [$name('team', $team['isPair'] ? 'pair' : 'team', $team['name'])];
            }
        }

        $period = $this->periodPill();

        if ($period !== null) {
            $pills['period'] = [$period];
        }

        foreach ($this->difficulty as $level) {
            $pills['difficulty'][] = FilterPill::difficulty(DifficultyTier::tryFrom((int) $level));
        }

        if ($this->speedValue !== null) {
            $pills['speed'] = [FilterPill::chosen('speed', 'time', 'filters.speed_' . $this->speedComparison, [
                '%value%' => $this->speedValue . ' ' . ($this->speedUnit === 'min' ? $this->translator->trans('filters.minutes') : 'PPM'),
            ])];
        }

        if ($this->artist !== '') {
            $pills['artist'] = [$name('artist', 'artist', array_column($this->getAvailableArtists(), 'name', 'id')[$this->artist] ?? '')];
        }

        foreach ($this->getOwnFieldChips() as $field) {
            $values = array_column(array_filter($field['chips'], static fn (array $chip): bool => $chip['active']), 'label');

            if ($values !== []) {
                $pills['own'][] = $name('own', 'data', $field['label'] . ': ' . implode(', ', $values), $field['id']);
            }
        }

        return $pills;
    }

    private function collectionName(): string
    {
        if ($this->collection === self::COLLECTION_NONE) {
            return $this->translator->trans('filters.collection.none');
        }

        foreach ($this->offeredCollections() as $collection) {
            if ($collection->collectionId === $this->collection && $collection->name !== null) {
                return $collection->name;
            }
        }

        return $this->translator->trans('collections.system_name');
    }

    private function periodPill(): null|FilterPill
    {
        $from = self::day($this->dateFrom);
        $to = self::day($this->dateTo);

        return match (true) {
            $from !== null && $to !== null => FilterPill::chosen('period', 'period', $this->dates->range($from, $to, 'yMMMd'), isName: true),
            $from !== null => FilterPill::chosen('period', 'period', 'filters.date_since', ['%date%' => $this->dates->format($from, 'yMMMd')]),
            $to !== null => FilterPill::chosen('period', 'period', 'filters.date_until', ['%date%' => $this->dates->format($to, 'yMMMd')]),
            default => null,
        };
    }
}
