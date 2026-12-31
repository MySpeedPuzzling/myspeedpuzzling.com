<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use SpeedPuzzling\Web\Message\ChangeLeaderboardChartView;
use SpeedPuzzling\Web\Query\GetHiddenResults;
use SpeedPuzzling\Web\Query\GetMyRelaxSolves;
use SpeedPuzzling\Web\Query\GetMyWaitingTimes;
use SpeedPuzzling\Web\Query\GetPuzzleSolvers;
use SpeedPuzzling\Web\Query\GetResultPhotoCounts;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\EstimateCard;
use SpeedPuzzling\Web\Results\HiddenResultRow;
use SpeedPuzzling\Web\Results\MyRelaxSolve;
use SpeedPuzzling\Web\Results\MyWaitingTime;
use SpeedPuzzling\Web\Results\PuzzleSolver;
use SpeedPuzzling\Web\Results\PuzzleSolversGroup;
use SpeedPuzzling\Web\Results\RelaxPuzzleSolve;
use SpeedPuzzling\Web\Results\UnfinishedPuzzleResult;
use SpeedPuzzling\Web\Services\CountryFilterOptions;
use SpeedPuzzling\Web\Services\PuzzlesSorter;
use SpeedPuzzling\Web\Services\PuzzleTimesInSteps;
use SpeedPuzzling\Web\Services\PuzzleTimesList;
use SpeedPuzzling\Web\Services\RelaxSolvesBoard;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UnfinishedResultsBoard;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\FilterPill;
use SpeedPuzzling\Web\Value\KeptRows;
use SpeedPuzzling\Web\Value\LeaderboardChartView;
use SpeedPuzzling\Web\Value\LineUpKind;
use SpeedPuzzling\Web\Value\LeaderboardPosition;
use SpeedPuzzling\Web\Value\LeaderboardWindow;
use SpeedPuzzling\Web\Value\OwnBestOutlook;
use SpeedPuzzling\Web\Value\PuzzleTimesFilter;
use LogicException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;
use Symfony\UX\TwigComponent\Attribute\PostMount;

#[AsLiveComponent]
final class PuzzleTimes
{
    use DefaultActionTrait;
    use RemembersFilters;

    // One switch for the times of every puzzle (assets/remembered_lists.js)
    private const string REMEMBERED_AS = 'times';

    /**
     * Rows rendered in the table until the visitor asks for more. The page used to carry the
     * whole leaderboard (up to ~1,700 rows / 8 MB of HTML on popular puzzles); everyone stays
     * reachable through the "show more" / "show all" actions (buttons, not crawlable links).
     */
    public const int DEFAULT_LIMIT = LeaderboardWindow::DEFAULT_LIMIT;

    /**
     * Rows shown above and below the viewer's own row when it lies beyond the top rows - so they always see
     * where they stand and who is right around them (docs/features/puzzle-leaderboard-chart.md). "Show more" adds further
     * rows below it ($belowOwnRow), the "⋯ N more" row the rows above it. Which rows show is LeaderboardWindow's rule,
     * shared with every leaderboard.
     */
    public const int NEIGHBOURS = LeaderboardWindow::NEIGHBOURS;

    /**
     * From this many times on the fastest, the median, the average, the chart and the filters say more than the list right
     * below them. With one to four times the list itself comes up (docs/features/puzzle-page.md "A few times")
     */
    public const int MANY_TIMES = 5;

    #[LiveProp]
    public null|string $puzzleId = null;

    #[LiveProp]
    public null|int $piecesCount = null;

    #[LiveProp]
    public string $category = 'solo';

    /**
     * The prediction card the page built (EstimateCardBuilder), printed under the switch by the first render only: its box is
     * `data-live-ignore`, so no later render touches it - nor builds it again. The switch changes it by itself, as a form
     * into the card's frame (puzzle_kind_switch_controller.js, docs/features/insights/estimates.md "One switch")
     */
    public null|EstimateCard $estimateCard = null;

    // The page has a card: its box is there in every render
    #[LiveProp]
    public bool $hasEstimateCard = false;

    // The card has something to say about every kind, so a tab without results can be opened too
    #[LiveProp]
    public bool $cardHasKinds = false;

    /**
     * How the prediction stands next to the viewer's own best (solo): it decides what leads in the card about them. Kept over
     * the renders, as the prediction itself is there in the first one only. Null for everybody who gets no prediction
     */
    #[LiveProp]
    public null|OwnBestOutlook $ownBestOutlook = null;

    // Nothing to predict from: that sentence never stands before a result of the viewer's own
    #[LiveProp]
    public bool $nothingToPredict = false;

    /**
     * The viewer has a time on the puzzle that waits for verification. From their statuses, which the page has read anyway: only
     * then is it asked for, so nobody else pays a statement. Kept over the renders, which do not read the statuses
     */
    #[LiveProp]
    public bool $hasWaitingTime = false;

    /**
     * The top rows shown. Not writable, like $belowOwnRow: changed only by the actions below, and back to the start
     * whenever the list changes ($pagedList)
     */
    #[LiveProp]
    public int $limit = self::DEFAULT_LIMIT;

    /**
     * Rows shown below the viewer's own row: its NEIGHBOURS, plus what "Show more" added while the viewer lies beyond the
     * top rows. Two separate things below the top rows: the "⋯ N more" row fills the gap above the viewer's rows
     * (revealGap()), the button under the table continues after them (showMore()).
     */
    #[LiveProp]
    public int $belowOwnRow = self::NEIGHBOURS;

    /** Rows shown above the viewer's own row: more than its NEIGHBOURS once the gap was opened from their side ($inSteps) */
    #[LiveProp]
    public int $aboveOwnRow = self::NEIGHBOURS;

    /**
     * A tap brings only its new rows (PuzzleTimesRowsController), the ones that stand here are not drawn again. This component
     * then draws the list as it opens, and anew after another tab, filter or chart (assets/controllers/times_board_controller.js)
     */
    private null|bool $inSteps = null;

    /** Counts the charts chosen: with it the answer to an earlier tap finds no list to go into ($listMark) */
    #[LiveProp]
    public int $chartsChosen = 0;

    /**
     * The list the revealed rows belong to - the tab and its filters (keepTheRevealedRowsOfTheSameList()). Another list
     * starts from its top again, the same list keeps the rows revealed, whatever a request carries.
     *
     * Never reset the limit in a filter's onUpdated hook: after every render Live reads each <select data-model> back and
     * re-sends whatever differs from the prop - the members' country select says "" for "All countries" while the prop
     * is null - so such a hook runs on every request. It used to undo each "Show more" after the first one (2026-10-09:
     * the table stuck at 200 rows, the "⋯ N more" row did nothing), the same bug Comparison had.
     */
    #[LiveProp]
    public string $pagedList = '';

    // The filters are in the address, so Back brings them again (docs/design-system/filters.md). An address can be typed or
    // sent: the members' ones are dropped for everybody else, and "favorites" are always the ones of whoever looks
    #[LiveProp(writable: true, url: new UrlMapping(as: 'first_try'))]
    public bool $onlyFirstTries = false;

    #[LiveProp(writable: true, url: new UrlMapping(as: 'unboxed'))]
    public bool $onlyUnboxed = false;

    #[LiveProp(writable: true, url: new UrlMapping(as: 'favorites'))]
    public bool $onlyFavoritePlayers = false;

    // Pair / team tabs only: the results the viewer took part in
    #[LiveProp(writable: true, url: new UrlMapping(as: 'mine'))]
    public bool $onlyMyTeams = false;

    #[LiveProp(writable: true, url: true)]
    public null|string $country = null;

    /**
     * The members' chart: the distribution or the ranking (docs/features/puzzle-leaderboard-chart.md). Starts from the
     * viewer's stored choice and is changed only by changeChartView() - the profile may already be loaded (and cached)
     * when the action runs, so the render after it could not rely on the profile
     */
    #[LiveProp]
    public LeaderboardChartView $chartView = LeaderboardChartView::Distribution;

    // The rank the viewer's row shows in the list on screen: a time equal to the row above shares its rank
    public null|int $myRank = null;

    /**
     * Everybody on the list of this tab before the viewer's filters, and the viewer's place among them: what the card about
     * the viewer says. A filter changes the list below, never where they stand
     */
    public int $everybodyCount = 0;
    public null|int $myPlace = null;

    // The nearest milestone place above the viewer (RANK_MILESTONES) and how far behind its time they are
    public null|int $myTargetRank = null;
    public null|int $myTargetGap = null;

    public null|int $averageTime = null;
    public null|int $medianTime = null;
    public int $soloTimesCount = 0;
    public int $duoTimesCount = 0;
    public int $groupTimesCount = 0;
    // Every relax solve of the tab (untimedCountsByPuzzleId()) - before the blocklist and the filters: it gates the
    // statements of the relax rows and keeps a tab with relax solves only clickable
    public int $soloRelaxCount = 0;
    public int $duoRelaxCount = 0;
    public int $groupRelaxCount = 0;

    /**
     * "Solved in relax mode" of the tab, after the leaderboard (RelaxSolvesBoard, docs/features/relax-solves.md): one row
     * per player or pair/team, newest solve first - the solves of a row newest first
     *
     * @var array<string, non-empty-list<RelaxPuzzleSolve>>
     */
    public array $relaxRows = [];

    // The relax solves in $relaxRows - the count on the link above the leaderboard and on the list's heading
    public int $relaxSolvesCount = 0;

    /**
     * The camera on the relax rows, as on the ranked rows (docs/features/result-photos.md "As built: phase 3"): photos
     * the viewer would see on the result detail the row opens (its newest solve) - asked only for rows whose newest
     * solve has a cover
     *
     * @var array<string, int>
     */
    public array $relaxPhotoCounts = [];

    // Relax rows per tab the viewer sees (blocklist, private players, filters) - a tab with any is clickable
    public int $soloRelaxRowsCount = 0;
    public int $duoRelaxRowsCount = 0;
    public int $groupRelaxRowsCount = 0;

    /**
     * The whole filtered leaderboard - the chart, the median/average and "your rank" read all of it
     *
     * @var array<string, array<PuzzleSolver|PuzzleSolversGroup>>
     */
    public array $times = [];

    /**
     * Rank of every row of $times; a row with the same time as the row above shares its rank
     *
     * @var array<string, int>
     */
    public array $ranks = [];

    /**
     * The rows the table renders, in leaderboard order, keys preserved: the first $limit rows of $times plus the
     * viewer's own row with NEIGHBOURS rows above it and $belowOwnRow rows below it
     *
     * @var array<string, array<PuzzleSolver|PuzzleSolversGroup>>
     */
    public array $visibleTimes = [];

    /**
     * How many rows are left out right above a visible row - the table shows a "⋯ N more" row there, which reveals them
     * (revealGap()). Only ever between the top rows and the viewer's own rows.
     *
     * @var array<string, int>
     */
    public array $gapsBefore = [];

    /**
     * The camera on the rows shown (docs/features/result-photos.md "As built: phase 3"): photos the viewer would see on the
     * result detail of a row's best time - asked only for shown rows with a cover, so a puzzle without photos costs nothing
     *
     * @var array<string, int>
     */
    public array $photoCounts = [];

    // Rows after the last row shown - what "Show more" / "Show all" under the table reveal
    public int $rowsBelowCount = 0;

    // The viewer's row lies beyond the top rows and is shown with its neighbours, so "Jump to me" always has a target
    public bool $ownRowBeyondLimit = false;

    /**
     * Unfinished results of the tab - after every ranked row, never ranked (UnfinishedResultsBoard): one row per player
     * or pair/team without a ranked row, most pieces placed first, keyed like $times
     *
     * @var array<string, non-empty-list<UnfinishedPuzzleResult>>
     */
    public array $unfinishedRows = [];

    // Bottom rows per tab, counted with the same filters as the ranked rows of the tab buttons
    public int $soloUnfinishedCount = 0;
    public int $duoUnfinishedCount = 0;
    public int $groupUnfinishedCount = 0;

    /**
     * The viewer's own unfinished results of the tab, newest first - in "My attempts" only, never in $myAttempts (the
     * best / latest / new PB and the chart are about times)
     *
     * @var list<UnfinishedPuzzleResult>
     */
    public array $myUnfinishedAttempts = [];

    /**
     * The viewer's own relax solves (no time) of the tab, newest first - in "My attempts" only, like the unfinished ones:
     * never in $myAttempts (the best / latest / new PB and the chart are about times)
     *
     * @var list<MyRelaxSolve>
     */
    public array $myRelaxAttempts = [];

    /**
     * The viewer's results of this puzzle that are not shown yet ("Don't show this result yet", docs/features/hidden-results.md
     * §17): their own (with the actions) and those a registered co-puzzler tracks with them in it (read-only). Shown on
     * every tab - a waiting pair result must be reachable while the Pair tab has no public row - and never part of
     * $myAttempts, the best, a new PB or the chart: it counts from its moment (D1). Read only when the viewer's profile
     * row says something waits (PlayerProfile::$hasHiddenResults) - nobody else pays a statement.
     *
     * @var list<HiddenResultRow>
     */
    public array $myHiddenAttempts = [];

    /**
     * Where a waiting finished time would stand, by hidden result id: `rank` of `total` on the leaderboard of its kind
     * (solo / pair / team) as everyone sees it - before the viewer's own filters, the viewer's own solo row left out;
     * `behindOwnBest` = a solo time slower than the viewer's best shown now, so their place would not change.
     *
     * @var array<string, array{rank: int, total: int, behindOwnBest: bool}>
     */
    public array $hiddenAttemptStandings = [];

    /**
     * The viewer's own times that wait for verification, newest first (docs/features/puzzle-page.md "My card first"): a line each on
     * every tab, like the hidden ones and for the same reason, and never part of $myAttempts, a place or any number
     *
     * @var list<MyWaitingTime>
     */
    public array $myWaitingTimes = [];

    /**
     * Nobody has a time on the tab that counts, but the viewer has one of its kind that does not count yet: "Nobody else has a
     * time yet." They alone read it, everybody else is invited to be the first - and so are they on a tab where they have none
     */
    public bool $onlyOwnTimeWaits = false;

    /** @var array<PuzzleSolver|PuzzleSolversGroup> */
    public array $myAttempts = [];

    public null|PuzzleSolver|PuzzleSolversGroup $myLastAttempt = null;

    public null|PuzzleSolver|PuzzleSolversGroup $myFastestAttempt = null;

    // Nothing timed in Solo, but one with others: said in the place of the best time, a tap goes to its tab
    public null|PuzzleSolversGroup $myBestWithOthers = null;

    public null|LineUpKind $myBestWithOthersKind = null;

    public null|string $myRowKey = null;

    // Fastest time of the filtered leaderboard - every other row shows its gap to it
    public null|int $leaderTime = null;

    /**
     * Gap of a row to the closest faster time - only where that time is not the fastest one (the leader gap says it)
     *
     * @var array<string, int>
     */
    public array $gapsToFaster = [];

    /** @var array<string, int> */
    public array $availableCountries = [];

    // The actions run before the rows are loaded (populate() is a PreReRender hook), so the rows they reveal are resolved there
    private bool $showMoreRequested = false;
    private bool $revealGapRequested = false;
    private bool $showAllRequested = false;

    // One of the hidden results is a time of the open tab's kind
    private bool $hiddenTimeOnTab = false;

    // The page's own render only: later the tab is the viewer's choice
    private bool $opensWhereTheTimesAre = false;

    private bool $isMember = false;

    private null|LeaderboardWindow $window = null;

    // Back: the line about last time stood there
    private bool $stoodAsLastTime = false;

    public function __construct(
        readonly private GetPuzzleSolvers $getPuzzleSolvers,
        readonly private PuzzlesSorter $puzzlesSorter,
        readonly private UnfinishedResultsBoard $unfinishedResultsBoard,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private GetMyRelaxSolves $getMyRelaxSolves,
        readonly private RelaxSolvesBoard $relaxSolvesBoard,
        readonly private GetResultPhotoCounts $getResultPhotoCounts,
        readonly private GetHiddenResults $getHiddenResults,
        readonly private GetMyWaitingTimes $getMyWaitingTimes,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private TranslatorInterface $translator,
        readonly private RequestedKeptRows $requestedKeptRows,
        readonly private PuzzleTimesList $puzzleTimesList,
        readonly private PuzzleTimesInSteps $puzzleTimesInSteps,
    ) {
    }

    // Back: as far as the table was opened. Another tab or filter (keepTheRevealedRowsOfTheSameList()) starts from its top
    #[PostMount(priority: 30)]
    public function openAsItWasLeft(): void
    {
        $kept = $this->requestedKeptRows->of(self::REMEMBERED_AS);
        $this->fromTheRequest = $this->requestedKeptRows->remembered(self::REMEMBERED_AS);

        if ($kept !== null) {
            $this->stoodAsLastTime = $kept->asLastTime;
            $this->pagedList = $kept->list;
            $this->limit = max(self::DEFAULT_LIMIT, $kept->rows);
            $this->belowOwnRow = max(self::NEIGHBOURS, $kept->below);
            $this->aboveOwnRow = $this->isInSteps() ? max(self::NEIGHBOURS, $kept->above) : self::NEIGHBOURS;
        }
    }

    /**
     * What Back asks for again, null while nothing was opened and no line about last time stands there (assets/kept_rows.js)
     */
    public function getKeptRows(): null|string
    {
        return self::keptRowsOf($this->pagedList, $this->limit, $this->aboveOwnRow, $this->belowOwnRow, $this->isAsLastTime());
    }

    public static function keptRowsOf(string $list, int $limit, int $above, int $below, bool $asLastTime): null|string
    {
        if ($limit === self::DEFAULT_LIMIT && $above === self::NEIGHBOURS && $below === self::NEIGHBOURS && $asLastTime === false) {
            return null;
        }

        return new KeptRows($list, $limit, $above, $below, asLastTime: $asLastTime)->attribute(self::REMEMBERED_AS);
    }

    public function isInSteps(): bool
    {
        return $this->inSteps ??= $this->puzzleTimesInSteps->isOn();
    }

    /**
     * The end of the ids the new rows go to: an answer that comes after the list was changed finds no place
     */
    public function getListMark(): string
    {
        return substr(md5($this->pagedList . '|' . $this->chartsChosen), 0, 8);
    }

    public function getWindow(): LeaderboardWindow
    {
        return $this->window ?? throw new LogicException('The rows are not there yet');
    }

    /**
     * The list and the window on screen, for the forms of "Show more" and of the gap row (PuzzleTimesRowsController)
     *
     * @return array<string, int|string>
     */
    public function getRevealParams(): array
    {
        return self::revealParamsOf($this->getWindow(), $this->filter(), $this->getListMark(), $this->isAsLastTime());
    }

    /**
     * @return array<string, int|string>
     */
    public static function revealParamsOf(LeaderboardWindow $window, PuzzleTimesFilter $filter, string $listMark, bool $asLastTime): array
    {
        return $filter->params() + [
            'limit' => $window->limit(),
            'below' => $window->belowOwnRow(),
            'above' => $window->aboveOwnRow(),
            'total' => $window->totalRows,
            'own' => $window->ownPosition ?? '',
            'list' => $listMark,
            'last_time' => $asLastTime ? 1 : '',
        ];
    }

    private function filter(): PuzzleTimesFilter
    {
        return new PuzzleTimesFilter(
            onlyFirstTries: $this->onlyFirstTries,
            onlyUnboxed: $this->onlyUnboxed,
            onlyFavoritePlayers: $this->onlyFavoritePlayers,
            onlyMyTeams: $this->onlyMyTeams,
            country: CountryCode::fromCode($this->country),
        );
    }

    /** The times start on the card's tab: the kind chosen last, the viewer's habit, a link that asks for a kind */
    #[PostMount(priority: 20)]
    public function startWithTheCard(): void
    {
        $this->opensWhereTheTimesAre = true;

        // Who switched predictions off reads it in Insights, not on every puzzle's card (puzzle/_difficulty_section.html.twig)
        if ($this->estimateCard === null || $this->estimateCard->solo->optedOut) {
            return;
        }

        $this->hasEstimateCard = true;
        $this->cardHasKinds = $this->estimateCard->showsTabs();
        $this->category = $this->estimateCard->tab->timesCategory();
        $this->ownBestOutlook = $this->cardHasKinds ? $this->estimateCard->soloEstimate()?->ownBest() : null;
        $this->nothingToPredict = $this->cardHasKinds && $this->estimateCard->soloEstimate() === null;
    }

    /**
     * The prediction is no better than the viewer's own best: that best time leads (prediction-feel.md, decision 13)
     */
    public function ownBestLeads(): bool
    {
        return $this->category === 'solo' && $this->ownBestOutlook === OwnBestOutlook::BarHigh;
    }

    /**
     * One to four times: the list says it all (MANY_TIMES)
     */
    public function hasFewTimes(): bool
    {
        return $this->everybodyCount > 0 && $this->everybodyCount < self::MANY_TIMES;
    }

    /**
     * The fastest, the median, the average and the chart: about the times shown, so not for the few a filter leaves either
     */
    public function hasNumbers(): bool
    {
        return count($this->times) >= self::MANY_TIMES;
    }

    /**
     * Solo · Pair · Team. Without a membership nothing else hangs on it: with results of Solo only, or none, there is nothing
     * to switch to. Members have a prediction for each kind
     */
    public function hasSwitch(): bool
    {
        return $this->isMember
            || $this->category !== 'solo'
            || $this->duoTimesCount + $this->duoUnfinishedCount + $this->duoRelaxRowsCount > 0
            || $this->groupTimesCount + $this->groupUnfinishedCount + $this->groupRelaxRowsCount > 0;
    }

    /**
     * What narrows the list of this tab, "My pairs only" included
     */
    public function filtersOn(): int
    {
        return $this->getActiveFiltersCount() + ($this->onlyMyTeams && $this->category !== 'solo' ? 1 : 0);
    }

    /**
     * The three tabs of the switch: results of each, and whether there is anything to open
     *
     * @return list<array{kind: LineUpKind, category: string, count: int, heads: int, isOpen: bool}>
     */
    public function kinds(): array
    {
        $kinds = [];

        foreach (
            [
                [LineUpKind::Solo, $this->soloTimesCount + $this->soloUnfinishedCount, $this->soloRelaxRowsCount, 1],
                [LineUpKind::Pair, $this->duoTimesCount + $this->duoUnfinishedCount, $this->duoRelaxRowsCount, 2],
                [LineUpKind::Team, $this->groupTimesCount + $this->groupUnfinishedCount, $this->groupRelaxRowsCount, 4],
            ] as [$kind, $count, $relaxCount, $heads]
        ) {
            $kinds[] = [
                'kind' => $kind,
                'category' => $kind->timesCategory(),
                'count' => $count,
                'heads' => $heads,
                'isOpen' => $this->cardHasKinds || $count + $relaxCount > 0,
            ];
        }

        return $kinds;
    }

    #[PostMount(priority: 10)]
    public function startFromStoredChartView(): void
    {
        $this->chartView = $this->retrieveLoggedUserProfile->getProfile()->leaderboardChartView ?? LeaderboardChartView::Distribution;
    }

    /**
     * The switch in the chart's corner: shows the other chart and remembers the choice for every puzzle page. The rows this
     * component revealed stay; the ones a tap brought by itself ($inSteps) are not its own, the list starts from its top
     */
    #[LiveAction]
    public function changeChartView(#[LiveArg] string $view): void
    {
        $chartView = LeaderboardChartView::tryFrom($view);

        if ($chartView === null) {
            return;
        }

        if ($chartView !== $this->chartView && $this->isInSteps()) {
            $this->chartsChosen++;
            $this->limit = self::DEFAULT_LIMIT;
            $this->belowOwnRow = self::NEIGHBOURS;
            $this->aboveOwnRow = self::NEIGHBOURS;
        }

        $this->chartView = $chartView;
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile !== null && $profile->leaderboardChartView !== $chartView) {
            $this->messageBus->dispatch(new ChangeLeaderboardChartView(
                playerId: $profile->playerId,
                view: $chartView,
            ));
        }
    }

    // Another tab is another list: it starts from its top again ($pagedList)
    #[LiveAction]
    public function changeResultsCategory(#[LiveArg] string $category): void
    {
        if (in_array($category, ['solo', 'duo', 'group'], true)) {
            $this->category = $category;
        }
    }

    /**
     * The button under the table: the next rows after the last one shown. While the viewer's own rows stand apart from the
     * top rows, that is after them - the gap above them stays, it has its own row (revealGap()).
     */
    #[LiveAction]
    public function showMore(): void
    {
        $this->showMoreRequested = true;
    }

    /**
     * The "⋯ N more" row between the top rows and the viewer's own rows: every row it counts, so the ranking runs on
     * without a break down to the viewer
     */
    #[LiveAction]
    public function revealGap(): void
    {
        $this->revealGapRequested = true;
    }

    #[LiveAction]
    public function showAll(): void
    {
        $this->showAllRequested = true;
    }

    // A yes or no pill
    #[LiveAction]
    public function toggleFilter(#[LiveArg] string $filter): void
    {
        match ($filter) {
            'first' => $this->onlyFirstTries = $this->onlyFirstTries === false,
            'unboxed' => $this->onlyUnboxed = $this->onlyUnboxed === false,
            'favorites' => $this->onlyFavoritePlayers = $this->onlyFavoritePlayers === false,
            'mine' => $this->onlyMyTeams = $this->onlyMyTeams === false,
            default => null,
        };
    }

    #[LiveAction]
    public function removeFilter(#[LiveArg] string $filter): void
    {
        if ($filter === 'country') {
            $this->country = null;
        }
    }

    // "Clear all", in the row and where nothing is left
    #[LiveAction]
    public function resetFilters(): void
    {
        $this->onlyFirstTries = false;
        $this->onlyUnboxed = false;
        $this->onlyFavoritePlayers = false;
        $this->onlyMyTeams = false;
        $this->country = null;
    }

    #[PostMount(priority: 10)]
    public function askWhetherAnOwnTimeWaits(): void
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $this->hasWaitingTime = $viewer !== null
            && $this->puzzleId !== null
            && $this->getUserPuzzleStatuses->byPlayerId($viewer->playerId)->hasWaitingTime($this->puzzleId);
    }

    #[PostMount]
    #[PreReRender]
    public function populate(): void
    {
        $loggedProfile = $this->retrieveLoggedUserProfile->getProfile();
        $loggedPlayerId = $loggedProfile?->playerId;

        if (in_array($this->category, ['solo', 'duo', 'group'], true) === false) {
            $this->category = 'solo';
        }

        $this->isMember = $loggedProfile !== null && $loggedProfile->activeMembership;
        $this->dropMembersOnlyFilters($this->isMember);
        $this->onlyMyTeams = $this->onlyMyTeams && $loggedPlayerId !== null;

        assert($this->puzzleId !== null);

        $rawSoloAttempts = $this->getPuzzleSolvers->soloByPuzzleId($this->puzzleId);
        $rawDuoAttempts = $this->getPuzzleSolvers->duoByPuzzleId($this->puzzleId);
        $rawTeamAttempts = $this->getPuzzleSolvers->teamByPuzzleId($this->puzzleId);
        $untimedCounts = $this->getPuzzleSolvers->untimedCountsByPuzzleId($this->puzzleId);

        $this->takeFiltersFromLastTime(match ($this->category) {
            'duo' => $rawDuoAttempts,
            'group' => $rawTeamAttempts,
            default => $rawSoloAttempts,
        });

        $filter = $this->filter();
        $activeCountry = $filter->country;
        $soloPuzzleSolversGrouped = $this->puzzleTimesList->everybody($rawSoloAttempts, $filter, $loggedPlayerId);
        $duoPuzzleSolversGrouped = $this->puzzleTimesList->everybody($rawDuoAttempts, $filter, $loggedPlayerId);
        $teamPuzzleSolversGrouped = $this->puzzleTimesList->everybody($rawTeamAttempts, $filter, $loggedPlayerId);

        // Only pairs or only teams have a time: their list comes up, not an empty Solo one. A member's tab is the card's
        if ($this->opensWhereTheTimesAre && $this->isMember === false && $this->category === 'solo' && $soloPuzzleSolversGrouped === []) {
            $this->category = match (true) {
                $duoPuzzleSolversGrouped !== [] => 'duo',
                $teamPuzzleSolversGrouped !== [] => 'group',
                default => 'solo',
            };
        }

        if ($this->category === 'group') {
            $this->times = $teamPuzzleSolversGrouped;
        } elseif ($this->category === 'duo') {
            $this->times = $duoPuzzleSolversGrouped;
        } else {
            $this->times = $soloPuzzleSolversGrouped;
        }

        $this->availableCountries = [];

        foreach ($this->times as $grouped) {
            if ($grouped[0] instanceof PuzzleSolversGroup) {
                // This prevents to add 4 times for team of 4 US puzzlers
                $countedCountries = [];

                foreach ($grouped[0]->players as $player) {
                    $countryCode = $player->playerCountry;

                    if ($countryCode !== null) {
                        if (($countedCountries[$countryCode->name] ?? null) === null) {
                            $this->availableCountries[$countryCode->name] = ($this->availableCountries[$countryCode->name] ?? 0) + 1;
                            $countedCountries[$countryCode->name] = true;
                        }
                    }
                }
            }

            if ($grouped[0] instanceof PuzzleSolver) {
                $countryCode = $grouped[0]->playerCountry;
                if ($countryCode !== null) {
                    $this->availableCountries[$countryCode->name] = ($this->availableCountries[$countryCode->name] ?? 0) + 1;
                }
            }
        }

        $this->country = $activeCountry?->name;

        $soloPuzzleSolversGrouped = $this->puzzleTimesList->narrowed($soloPuzzleSolversGrouped, $filter, $loggedProfile);
        $duoPuzzleSolversGrouped = $this->puzzleTimesList->narrowed($duoPuzzleSolversGrouped, $filter, $loggedProfile);
        $teamPuzzleSolversGrouped = $this->puzzleTimesList->narrowed($teamPuzzleSolversGrouped, $filter, $loggedProfile);

        $this->times = match ($this->category) {
            'duo' => $this->puzzleTimesList->onlyMine($duoPuzzleSolversGrouped, $filter, $loggedPlayerId),
            'group' => $this->puzzleTimesList->onlyMine($teamPuzzleSolversGrouped, $filter, $loggedPlayerId),
            default => $soloPuzzleSolversGrouped,
        };

        $totalTime = 0;
        $allTimes = [];

        foreach ($this->times as $groupedSolver) {
            $totalTime += $groupedSolver[0]->time;
            $allTimes[] = $groupedSolver[0]->time;
        }

        $count = count($this->times);
        $this->averageTime = (int) ($totalTime / max(1, $count));

        $places = PuzzleTimesList::placesOf($this->times);
        $this->ranks = $places->ranks;
        $this->leaderTime = $places->leaderTime;
        $this->gapsToFaster = $places->gapsToFaster;

        if ($count > 0) {
            sort($allTimes);
            $mid = intdiv($count, 2);
            $this->medianTime = $count % 2 === 0
                ? (int) (($allTimes[$mid - 1] + $allTimes[$mid]) / 2)
                : $allTimes[$mid];
        } else {
            $this->medianTime = null;
        }
        $this->soloTimesCount = count($soloPuzzleSolversGrouped);
        $this->duoTimesCount = count($duoPuzzleSolversGrouped);
        $this->groupTimesCount = count($teamPuzzleSolversGrouped);

        $this->soloRelaxCount = $untimedCounts['relax']['solo'];
        $this->duoRelaxCount = $untimedCounts['relax']['duo'];
        $this->groupRelaxCount = $untimedCounts['relax']['team'];

        $this->populateUnfinished(
            hasAny: array_sum($untimedCounts['unfinished']) > 0,
            rankedRows: [
                'solo' => $this->puzzlesSorter->groupPlayers($rawSoloAttempts),
                'duo' => $this->puzzlesSorter->groupPlayers($rawDuoAttempts),
                'group' => $this->puzzlesSorter->groupPlayers($rawTeamAttempts),
            ],
            loggedPlayerId: $loggedPlayerId,
            activeCountry: $activeCountry,
            favoritePlayers: $this->onlyFavoritePlayers === true && $loggedProfile !== null
                ? [...array_values($loggedProfile->favoritePlayers), ...($loggedPlayerId !== null ? [$loggedPlayerId] : [])]
                : null,
        );

        $this->populateRelaxRows(
            loggedPlayerId: $loggedPlayerId,
            activeCountry: $activeCountry,
            favoritePlayers: $this->onlyFavoritePlayers === true && $loggedProfile !== null
                ? [...array_values($loggedProfile->favoritePlayers), ...($loggedPlayerId !== null ? [$loggedPlayerId] : [])]
                : null,
        );
        $this->populateMyRelaxAttempts($loggedPlayerId);
        $this->populateMyHiddenAttempts(
            loggedPlayerId: $loggedProfile !== null && $loggedProfile->hasHiddenResults ? $loggedPlayerId : null,
            rawByType: ['solo' => $rawSoloAttempts, 'duo' => $rawDuoAttempts, 'group' => $rawTeamAttempts],
        );
        $this->myWaitingTimes = $loggedPlayerId !== null && $this->puzzleId !== null && $this->hasWaitingTime
            ? $this->getMyWaitingTimes->forPuzzle($loggedPlayerId, $this->puzzleId)
            : [];
        $this->onlyOwnTimeWaits = $this->times === []
            && $this->unfinishedRows === []
            && $this->relaxSolvesCount === 0
            && ($this->hiddenTimeOnTab || array_any($this->myWaitingTimes, fn (MyWaitingTime $time): bool => $time->category() === $this->category));

        $this->myAttempts = [];
        $this->myLastAttempt = null;
        $this->myFastestAttempt = null;
        $this->myBestWithOthers = null;
        $this->myBestWithOthersKind = null;

        if ($loggedPlayerId !== null) {
            $rawForCategory = match ($this->category) {
                'duo' => $rawDuoAttempts,
                'group' => $rawTeamAttempts,
                default => $rawSoloAttempts,
            };

            $myAttempts = self::attemptsOf($loggedPlayerId, $rawForCategory);

            usort($myAttempts, static function (PuzzleSolver|PuzzleSolversGroup $a, PuzzleSolver|PuzzleSolversGroup $b): int {
                $aDate = $a->finishedAt ?? $a->trackedAt;
                $bDate = $b->finishedAt ?? $b->trackedAt;

                return $bDate <=> $aDate ?: $b->trackedAt <=> $a->trackedAt;
            });

            $this->myAttempts = $myAttempts;

            if ($myAttempts !== []) {
                $this->myLastAttempt = $myAttempts[0];
                $this->myFastestAttempt = self::fastestOf($myAttempts);
            } elseif ($this->category === 'solo') {
                foreach ([[LineUpKind::Pair, $rawDuoAttempts], [LineUpKind::Team, $rawTeamAttempts]] as [$kind, $rawAttempts]) {
                    $fastest = self::fastestOf(self::attemptsOf($loggedPlayerId, $rawAttempts));

                    if ($fastest !== null && $fastest->time !== null) {
                        $this->myBestWithOthers = $fastest;
                        $this->myBestWithOthersKind = $kind;
                        break;
                    }
                }
            }
        }

        $this->myRowKey = PuzzleTimesList::ownRowKey($this->times, $loggedPlayerId);

        $listThatWasLeft = $this->pagedList;
        $this->keepTheRevealedRowsOfTheSameList($filter->listKey($this->category));

        if ($this->stoodAsLastTime && $this->pagedList === $listThatWasLeft) {
            $this->openedList = $this->listNow();
        }

        $this->stoodAsLastTime = false;
        $this->sayWhetherItIsAsLastTime();
        $this->sliceVisibleRows();
        $this->describeViewerPosition(
            $this->filtersOn() === 0 ? $this->times : $this->everybody(match ($this->category) {
                'duo' => $rawDuoAttempts,
                'group' => $rawTeamAttempts,
                default => $rawSoloAttempts,
            }, $loggedPlayerId),
            $loggedPlayerId,
        );
    }

    /**
     * Fewer than MANY_TIMES are always all there: such a list has no filters to take one away again
     *
     * @param array<PuzzleSolver|PuzzleSolversGroup> $attempts of the tab, before any filter
     */
    private function takeFiltersFromLastTime(array $attempts): void
    {
        $kept = $this->takeWhatWasRemembered();

        if ($kept === null) {
            return;
        }

        if (count($this->everybody($attempts, $this->rememberedFor())) < self::MANY_TIMES) {
            $this->opensAsLastTime = false;

            return;
        }

        $this->onlyFirstTries = $kept->isOn('first_try');
        $this->onlyUnboxed = $kept->isOn('unboxed');
        $this->onlyFavoritePlayers = $kept->isOn('favorites');
        $this->onlyMyTeams = $kept->isOn('mine');
        $this->country = $kept->textOrNull('country');
    }

    private function rememberedAs(): string
    {
        return self::REMEMBERED_AS;
    }

    // The switch stands in the sheet, and only members have one
    private function rememberedFor(): null|string
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        return $profile !== null && $profile->activeMembership ? $profile->playerId : null;
    }

    // Not the tab: another tab still has the filters from last time
    private function listNow(): string
    {
        return md5(serialize($this->filtersToRemember()));
    }

    private function isSearched(): bool
    {
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function filtersToRemember(): array
    {
        return array_filter([
            'first_try' => $this->onlyFirstTries,
            'unboxed' => $this->onlyUnboxed,
            'favorites' => $this->onlyFavoritePlayers,
            'mine' => $this->onlyMyTeams,
            'country' => $this->country,
        ], static fn (null|bool|string $filter): bool => $filter !== false && $filter !== null);
    }

    /**
     * @template T of PuzzleSolver|PuzzleSolversGroup
     * @param array<T> $attempts
     * @return list<T>
     */
    private static function attemptsOf(string $playerId, array $attempts): array
    {
        return array_values(array_filter(
            $attempts,
            static fn (PuzzleSolver|PuzzleSolversGroup $attempt): bool => $attempt instanceof PuzzleSolver
                ? $attempt->playerId === $playerId
                : $attempt->containsPlayer($playerId),
        ));
    }

    /**
     * @template T of PuzzleSolver|PuzzleSolversGroup
     * @param list<T> $attempts
     * @return null|T
     */
    private static function fastestOf(array $attempts): null|PuzzleSolver|PuzzleSolversGroup
    {
        $fastest = $attempts[0] ?? null;

        foreach ($attempts as $attempt) {
            if ($attempt->time !== null && ($fastest === null || $fastest->time === null || $attempt->time < $fastest->time)) {
                $fastest = $attempt;
            }
        }

        return $fastest;
    }

    /**
     * One row per player or pair/team led by its fastest time, the private ones left out as the table leaves them out
     *
     * @param array<PuzzleSolver|PuzzleSolversGroup> $attempts
     * @return array<string, array<PuzzleSolver|PuzzleSolversGroup>>
     */
    private function everybody(array $attempts, null|string $viewerId): array
    {
        return $this->puzzlesSorter->filterOutPrivateProfiles(
            $this->puzzlesSorter->groupPlayers($this->puzzlesSorter->sortByFastest($attempts)),
            $viewerId,
        );
    }

    /**
     * Runs after the action of the request, so a tab switched by changeResultsCategory() counts as another list as well
     */
    private function keepTheRevealedRowsOfTheSameList(string $listKey): void
    {
        if ($this->pagedList !== '' && $this->pagedList !== $listKey) {
            $this->limit = self::DEFAULT_LIMIT;
            $this->belowOwnRow = self::NEIGHBOURS;
            $this->aboveOwnRow = self::NEIGHBOURS;
        }

        $this->pagedList = $listKey;
    }

    public function getShowMoreCount(): int
    {
        return min(self::DEFAULT_LIMIT, $this->rowsBelowCount);
    }

    /**
     * The results the rows on screen link - each ranked row's best time and each relax row's newest solve - for their
     * compact applause + comments control (result_social_for(), docs/features/home-feed/phase-3-reactions-share.md
     * "Everywhere"): one statement each for the whole render, never per row
     *
     * @return list<string>
     */
    public function getSocialTimeIds(): array
    {
        $timeIds = [];

        foreach ($this->visibleTimes as $rows) {
            $best = $rows[0] ?? null;

            if ($best !== null) {
                $timeIds[] = $best->timeId;
            }
        }

        foreach ($this->relaxRows as $rows) {
            $timeIds[] = $rows[0]->timeId;
        }

        return $timeIds;
    }

    /**
     * Slicing happens after every filter and sort, so filters keep working on the whole leaderboard
     */
    private function sliceVisibleRows(): void
    {
        $rowKeys = array_keys($this->times);
        $myPosition = $this->myRowKey !== null ? array_search($this->myRowKey, $rowKeys, true) : false;

        $window = LeaderboardWindow::puzzle(
            totalRows: count($rowKeys),
            ownPosition: is_int($myPosition) ? $myPosition : null,
            limitAsked: $this->limit,
            belowOwnRowAsked: $this->belowOwnRow,
            aboveOwnRowAsked: $this->aboveOwnRow,
            inSteps: $this->isInSteps(),
        );

        if ($this->revealGapRequested === true) {
            // The top rows run on to the viewer's own rows
            $window = $window->revealGap();
        }

        if ($this->showMoreRequested === true) {
            // The viewer's own rows end the table while they lie beyond the top rows - the next rows come after them
            $window = $window->showMore();
        }

        if ($this->showAllRequested === true) {
            $window = $window->showAll();
        }

        $this->limit = $window->limit();
        $this->belowOwnRow = $window->belowOwnRow();
        $this->window = $window;

        $this->visibleTimes = [];
        $this->gapsBefore = [];

        foreach ($window->blocks() as $block) {
            if ($block['hiddenBefore'] > 0) {
                $this->gapsBefore[$rowKeys[$block['first']]] = $block['hiddenBefore'];
            }

            for ($position = $block['first']; $position <= $block['last']; $position++) {
                $rowKey = $rowKeys[$position];
                $this->visibleTimes[$rowKey] = $this->times[$rowKey];
            }
        }

        $this->rowsBelowCount = $window->rowsBelow();
        $this->ownRowBeyondLimit = $window->ownRowBeyondLimit();

        $withCover = [];
        foreach ($this->visibleTimes as $rows) {
            $best = $rows[0] ?? null;
            if ($best !== null && $best->hasCover) {
                $withCover[] = $best->timeId;
            }
        }
        $this->photoCounts = $this->getResultPhotoCounts->visibleTo($withCover);
        $this->myRank = $this->myRowKey !== null ? ($this->ranks[$this->myRowKey] ?? null) : null;
    }

    /**
     * The viewer's place among everybody ("#612 of 1718 · top 35.7 %" beside their best) and the gap to the next milestone
     * ("00:04:12 from the top 500")
     *
     * @param array<string, array<PuzzleSolver|PuzzleSolversGroup>> $everybody
     */
    private function describeViewerPosition(array $everybody, null|string $viewerId): void
    {
        $this->everybodyCount = count($everybody);
        $this->myPlace = null;
        $this->myTargetRank = null;
        $this->myTargetGap = null;

        if ($viewerId === null) {
            return;
        }

        $times = [];
        $ownTime = null;

        foreach ($everybody as $grouped) {
            $best = $grouped[0];
            $times[] = $best->time;

            if ($this->myPlace === null && ($best instanceof PuzzleSolver ? $best->playerId === $viewerId : $best->containsPlayer($viewerId))) {
                $ownTime = $best->time;
                // An equal time above shares the place
                $this->myPlace = (int) array_search($ownTime, $times, true) + 1;
            }
        }

        if ($this->myPlace === null) {
            return;
        }

        $milestoneTimes = [];

        foreach (LeaderboardPosition::RANK_MILESTONES as $milestone) {
            $milestoneTimes[$milestone] = $times[$milestone - 1] ?? null;
        }

        $position = LeaderboardPosition::describe(
            rank: $this->myPlace,
            total: count($times),
            ownValue: $ownTime,
            milestoneValues: $milestoneTimes,
            higherIsBetter: false,
        );

        $this->myTargetRank = $position->targetRank;
        $this->myTargetGap = $position->targetGap;
    }

    /**
     * Unfinished results (docs/features/competitions-management/unfinished-results-plan.md "Puzzle detail page"): loaded
     * only when the puzzle has one ($hasAny, counted by the relax count's statement) - no statement more for every other
     * puzzle. Never part of $times: the ranked pipeline, the numbers and the chart never see them.
     *
     * @param array{solo: array<string, mixed>, duo: array<string, mixed>, group: array<string, mixed>} $rankedRows
     * @param null|list<string> $favoritePlayers
     */
    private function populateUnfinished(
        bool $hasAny,
        array $rankedRows,
        null|string $loggedPlayerId,
        null|CountryCode $activeCountry,
        null|array $favoritePlayers,
    ): void {
        $this->unfinishedRows = [];
        $this->myUnfinishedAttempts = [];
        $this->soloUnfinishedCount = 0;
        $this->duoUnfinishedCount = 0;
        $this->groupUnfinishedCount = 0;

        if ($hasAny === false) {
            return;
        }

        assert($this->puzzleId !== null);
        $byTab = ['solo' => [], 'duo' => [], 'group' => []];

        foreach ($this->getPuzzleSolvers->unfinishedByPuzzleId($this->puzzleId) as $result) {
            $tab = match ($result->puzzlingType) {
                PuzzlingType::Solo => 'solo',
                PuzzlingType::Duo => 'duo',
                PuzzlingType::Team => 'group',
            };
            $byTab[$tab][] = $result;
        }

        foreach ($byTab as $tab => $results) {
            $rows = $this->unfinishedResultsBoard->rows(
                results: $results,
                rankedRows: $rankedRows[$tab],
                viewerId: $loggedPlayerId,
                onlyFirstTries: $this->onlyFirstTries,
                onlyUnboxed: $this->onlyUnboxed,
                country: $activeCountry,
                favoritePlayers: $favoritePlayers,
            );

            match ($tab) {
                'solo' => $this->soloUnfinishedCount = count($rows),
                'duo' => $this->duoUnfinishedCount = count($rows),
                'group' => $this->groupUnfinishedCount = count($rows),
            };

            if ($tab !== $this->category) {
                continue;
            }

            if ($this->onlyMyTeams === true && $loggedPlayerId !== null && $tab !== 'solo') {
                $rows = array_filter($rows, static fn (array $row): bool => $row[0]->containsPlayer($loggedPlayerId));
            }

            $this->unfinishedRows = $rows;

            if ($loggedPlayerId !== null) {
                $mine = array_values(array_filter(
                    $results,
                    static fn (UnfinishedPuzzleResult $result): bool => $result->containsPlayer($loggedPlayerId),
                ));

                usort($mine, static function (UnfinishedPuzzleResult $a, UnfinishedPuzzleResult $b): int {
                    return ($b->finishedAt ?? $b->trackedAt) <=> ($a->finishedAt ?? $a->trackedAt) ?: $b->trackedAt <=> $a->trackedAt;
                });

                $this->myUnfinishedAttempts = $mine;
            }
        }
    }

    /**
     * "Solved in relax mode" of the tab (docs/features/relax-solves.md "Puzzle page, who solved it relaxed"): loaded only
     * when the puzzle counts a relax solve - no statement more for every other puzzle. Every tab's rows are counted with
     * the filters, like the unfinished ones, so a tab whose relax solves are all hidden from the viewer stays disabled.
     * Never part of $times.
     *
     * @param null|list<string> $favoritePlayers
     */
    private function populateRelaxRows(
        null|string $loggedPlayerId,
        null|CountryCode $activeCountry,
        null|array $favoritePlayers,
    ): void {
        $this->relaxRows = [];
        $this->relaxSolvesCount = 0;
        $this->relaxPhotoCounts = [];
        $this->soloRelaxRowsCount = 0;
        $this->duoRelaxRowsCount = 0;
        $this->groupRelaxRowsCount = 0;

        if ($this->soloRelaxCount + $this->duoRelaxCount + $this->groupRelaxCount === 0) {
            return;
        }

        assert($this->puzzleId !== null);
        $byTab = ['solo' => [], 'duo' => [], 'group' => []];

        foreach ($this->getPuzzleSolvers->relaxByPuzzleId($this->puzzleId) as $solve) {
            $tab = match ($solve->puzzlingType) {
                PuzzlingType::Solo => 'solo',
                PuzzlingType::Duo => 'duo',
                PuzzlingType::Team => 'group',
            };
            $byTab[$tab][] = $solve;
        }

        foreach ($byTab as $tab => $solves) {
            $rows = $this->relaxSolvesBoard->rows(
                solves: $solves,
                viewerId: $loggedPlayerId,
                onlyFirstTries: $this->onlyFirstTries,
                onlyUnboxed: $this->onlyUnboxed,
                country: $activeCountry,
                favoritePlayers: $favoritePlayers,
            );

            match ($tab) {
                'solo' => $this->soloRelaxRowsCount = count($rows),
                'duo' => $this->duoRelaxRowsCount = count($rows),
                'group' => $this->groupRelaxRowsCount = count($rows),
            };

            if ($tab !== $this->category) {
                continue;
            }

            if ($this->onlyMyTeams === true && $loggedPlayerId !== null && $tab !== 'solo') {
                $rows = array_filter($rows, static fn (array $row): bool => $row[0]->containsPlayer($loggedPlayerId));
            }

            $this->relaxRows = $rows;
            $withCover = [];

            foreach ($rows as $row) {
                $this->relaxSolvesCount += count($row);

                if ($row[0]->hasPhoto) {
                    $withCover[] = $row[0]->timeId;
                }
            }

            $this->relaxPhotoCounts = $this->getResultPhotoCounts->visibleTo($withCover);
        }
    }

    /**
     * The viewer's relax solves of the tab: loaded only when the tab counts a relax solve (the relax count under the
     * table) - no statement more for a visitor or a puzzle without one
     */
    private function populateMyRelaxAttempts(null|string $loggedPlayerId): void
    {
        $this->myRelaxAttempts = [];

        $tabRelaxCount = match ($this->category) {
            'duo' => $this->duoRelaxCount,
            'group' => $this->groupRelaxCount,
            default => $this->soloRelaxCount,
        };

        if ($loggedPlayerId === null || $tabRelaxCount === 0) {
            return;
        }

        assert($this->puzzleId !== null);
        $tabType = match ($this->category) {
            'duo' => PuzzlingType::Duo,
            'group' => PuzzlingType::Team,
            default => PuzzlingType::Solo,
        };

        $this->myRelaxAttempts = array_values(array_filter(
            $this->getMyRelaxSolves->forPuzzle($loggedPlayerId, $this->puzzleId),
            static fn (MyRelaxSolve $solve): bool => $solve->puzzlingType === $tabType,
        ));
    }

    /**
     * The viewer's waiting results of this puzzle (docs/features/hidden-results.md §17): one statement, only for a viewer
     * whose profile row has one somewhere (null otherwise - no statement), and where each finished time would stand.
     *
     * @param array{solo: array<PuzzleSolver|PuzzleSolversGroup>, duo: array<PuzzleSolversGroup>, group: array<PuzzleSolversGroup>} $rawByType
     */
    private function populateMyHiddenAttempts(null|string $loggedPlayerId, array $rawByType): void
    {
        $this->myHiddenAttempts = [];
        $this->hiddenAttemptStandings = [];
        $this->hiddenTimeOnTab = false;

        if ($loggedPlayerId === null) {
            return;
        }

        assert($this->puzzleId !== null);
        $this->myHiddenAttempts = $this->getHiddenResults->ofPuzzleFor($loggedPlayerId, $this->puzzleId);

        foreach ($this->myHiddenAttempts as $row) {
            $seconds = $row->seconds();

            if ($row->kind !== HiddenResultKind::Finished || $seconds === null) {
                continue;
            }

            $type = match (true) {
                $row->groupSize <= 1 => 'solo',
                $row->groupSize === 2 => 'duo',
                default => 'group',
            };

            $this->hiddenTimeOnTab = $this->hiddenTimeOnTab || $type === $this->category;
            $this->hiddenAttemptStandings[$row->id] = $this->standingOf($seconds, $rawByType[$type], $loggedPlayerId, $type === 'solo');
        }
    }

    /**
     * The rank a time would take among the rows of its leaderboard (each player or pair/team led by its fastest time,
     * private rows left out as the table leaves them out), the viewer's own solo row not counted: it would be replaced
     * by the faster of the two. A pair/team line-up cannot be matched to a row from the stored names, so there every
     * row counts (the total is one too high when the same line-up already has a row).
     *
     * @param array<PuzzleSolver|PuzzleSolversGroup> $raw
     * @return array{rank: int, total: int, behindOwnBest: bool}
     */
    private function standingOf(int $seconds, array $raw, string $viewerId, bool $solo): array
    {
        $rows = $this->everybody($raw, $viewerId);

        $faster = 0;
        $others = 0;
        $ownBest = null;

        foreach ($rows as $grouped) {
            $best = $grouped[0];

            if ($solo && $best instanceof PuzzleSolver && $best->playerId === $viewerId) {
                $ownBest = $best->time;

                continue;
            }

            $others++;

            if ($best->time !== null && $best->time < $seconds) {
                $faster++;
            }
        }

        return [
            'rank' => $faster + 1,
            'total' => $others + 1,
            'behindOwnBest' => $ownBest !== null && $ownBest <= $seconds,
        ];
    }

    /**
     * Every attempt of the viewer in this tab, newest first: times with the change against the previous time and the
     * best one marked, and unfinished results (`kind` = unfinished) and relax solves (`kind` = relax) in between by their
     * date - they never take part in the best, the previous time or a new PB
     *
     * @return list<array{kind: 'timed', attempt: PuzzleSolver|PuzzleSolversGroup, prevTime: null|int, isBest: bool}|array{kind: 'unfinished', attempt: UnfinishedPuzzleResult, prevTime: null, isBest: false}|array{kind: 'relax', attempt: MyRelaxSolve, prevTime: null, isBest: false}>
     */
    public function getMyAttemptsWithContext(): array
    {
        $bestTime = $this->myFastestAttempt?->time;
        $chronological = array_values(array_reverse($this->myAttempts));
        $rows = [];

        foreach ($chronological as $i => $attempt) {
            $rows[] = [
                'kind' => 'timed',
                'attempt' => $attempt,
                'prevTime' => $i > 0 ? $chronological[$i - 1]->time : null,
                'isBest' => $bestTime !== null && $attempt->time === $bestTime,
            ];
        }

        foreach ($this->myUnfinishedAttempts as $attempt) {
            $rows[] = [
                'kind' => 'unfinished',
                'attempt' => $attempt,
                'prevTime' => null,
                'isBest' => false,
            ];
        }

        foreach ($this->myRelaxAttempts as $attempt) {
            $rows[] = [
                'kind' => 'relax',
                'attempt' => $attempt,
                'prevTime' => null,
                'isBest' => false,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $aDate = $a['attempt']->finishedAt ?? $a['attempt']->trackedAt;
            $bDate = $b['attempt']->finishedAt ?? $b['attempt']->trackedAt;

            return $bDate <=> $aDate ?: $b['attempt']->trackedAt <=> $a['attempt']->trackedAt;
        });

        return $rows;
    }

    /**
     * @return list<array{code: string, name: string, count: int}>
     */
    public function getCountries(): array
    {
        return CountryFilterOptions::withCounts($this->availableCountries, $this->translator->getLocale());
    }

    /**
     * The filters this viewer can use on this tab, each once, in the page's order
     *
     * @return list<FilterPill>
     */
    public function getFilterPills(): array
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $isMember = $profile !== null && $profile->activeMembership;
        // A pill never goes away because of a filter that is on
        $canNarrow = count($this->times) > 1 || $this->onlyMyTeams || $this->getActiveFiltersCount() > 0;
        $country = CountryCode::fromCode($this->country);
        $pills = [];

        // Free for every signed-in player (pairs & teams, D7)
        if ($profile !== null && $this->category !== 'solo' && $canNarrow) {
            $pills[] = new FilterPill('mine', $this->category === 'duo' ? 'pair' : 'team', $this->category === 'duo' ? 'only_my_pairs_filter' : 'only_my_teams_filter', $this->onlyMyTeams);
        }

        if ($isMember === false) {
            return $pills;
        }

        // On every tab - a pair's or team's first try is everybody's
        if ($canNarrow) {
            $pills[] = new FilterPill('first', 'first', 'filters.first_tries', $this->onlyFirstTries);
            $pills[] = new FilterPill('unboxed', 'unboxed', 'filters.unboxed', $this->onlyUnboxed);
        }

        if ($this->onlyFavoritePlayers || ($profile->favoritePlayers !== [] && ($canNarrow || count($this->availableCountries) > 1))) {
            $pills[] = new FilterPill('favorites', 'fav', 'only_favorite_players_filter', $this->onlyFavoritePlayers);
        }

        if ($country !== null) {
            $pills[] = FilterPill::chosen('country', 'country', $country->localizedName($this->translator->getLocale()), isName: true, flag: $country->name);
        } elseif (count($this->availableCountries) > 1) {
            $pills[] = FilterPill::opens('country', 'country', 'ladder.country');
        }

        return $pills;
    }

    /**
     * The page shows everybody else the locked button instead, a value sent by hand is dropped before the first query
     */
    private function dropMembersOnlyFilters(bool $isMember): void
    {
        if ($isMember === true) {
            return;
        }

        $this->onlyFirstTries = false;
        $this->onlyUnboxed = false;
        $this->onlyFavoritePlayers = false;
        $this->country = null;
    }

    public function getActiveFiltersCount(): int
    {
        $count = 0;

        if ($this->onlyFirstTries !== false) {
            $count++;
        }

        if ($this->onlyUnboxed !== false) {
            $count++;
        }

        if ($this->onlyFavoritePlayers !== false) {
            $count++;
        }

        if ($this->country !== null) {
            $count++;
        }

        return $count;
    }
}
