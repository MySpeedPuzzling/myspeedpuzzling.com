<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use SpeedPuzzling\Web\Query\GetFastestGroups;
use SpeedPuzzling\Web\Query\GetFastestPairs;
use SpeedPuzzling\Web\Query\GetFastestPlayers;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\LeaderboardSlice;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Services\ResolveDifficultyTiers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\KeptRows;
use SpeedPuzzling\Web\Value\LeaderboardPosition;
use SpeedPuzzling\Web\Value\LeaderboardWindow;
use SpeedPuzzling\Web\Value\RecordsFilter;
use SpeedPuzzling\Web\Value\TimesBoardFilter;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * A Times board (fastest solo / pair / team times of a piece count), "where am I" on every one
 * (docs/features/xp-levels/ux-polish/design-spec.md §4), loaded by one window statement:
 *  - the full board (`fullBoard`, Records: /ladder/{type}/{pieces} and /records): the top 25, a "⋯ N more" row
 *    revealing exactly the rows it counts, the viewer's row with 2 above and 2 below, "Show more" after the last row
 *    shown, the position line. The gap row and "Show more" are GET forms answered by LadderRowsController with the new
 *    rows only (Turbo Stream) - the board itself is rendered once. Records' filters ride along (`filterParams`);
 *  - without `fullBoard`: the top 10 with the viewer's own row after a "⋯" (the old /ladder overview's tables - no page
 *    uses them since Records, docs/features/leaderboards.md).
 * On the pair and team boards the viewer's best pair/team is their row, like on the puzzle page.
 */
#[AsLiveComponent]
final class LadderTable
{
    use DefaultActionTrait;

    // Where the full board's own row sits - the overview's "Full board, around you" link jumps to it
    public const string OWN_ROW_ANCHOR = 'leaderboard-me';

    // The full board's parts the rows of "Show more" and the gap row go into (LadderRowsController's Turbo Streams)
    public const string ROWS_ID = 'times-board-rows';
    public const string GAP_ROW_ID = 'times-board-gap';
    public const string SHOW_MORE_ID = 'times-board-more';
    public const string ANNOUNCER_ID = 'times-board-announcer';

    #[LiveProp]
    public string $type = 'solo';

    #[LiveProp]
    public int $piecesCount = 500;

    // The top rows shown when the board renders - the rows "Show more" and the gap row add come from LadderRowsController
    #[LiveProp]
    public int $limit = 10;

    #[LiveProp]
    public null|string $countryCode = null;

    #[LiveProp]
    public bool $fullBoard = false;

    /**
     * Records' filters (RecordsFilter::filterParams(withCountry: false), already cleared of members' filters for anybody
     * else by RecordsController): the period, first tries only, unboxed only. Read back by RecordsFilter for the
     * statement, carried by the reveal forms to LadderRowsController.
     *
     * @var array<string, string>
     */
    #[LiveProp]
    public array $filterParams = [];

    /** How many filters are on above the board, the country too: what an empty board says and offers */
    #[LiveProp]
    public int $filtersOn = 0;

    #[LiveProp]
    public string $clearFiltersUrl = '';

    #[LiveProp]
    public int $belowOwnRow = LeaderboardWindow::NEIGHBOURS;

    // The rows above the viewer's own row on the full board (the page opens with the neighbours)
    #[LiveProp]
    public int $aboveOwnRow = LeaderboardWindow::NEIGHBOURS;

    /** @var null|LeaderboardSlice<SolvedPuzzle> */
    private null|LeaderboardSlice $slice = null;

    private null|LeaderboardWindow $window = null;

    /** @var null|array<string, DifficultyTier> */
    private null|array $difficultyTiers = null;

    private bool $difficultyTiersResolved = false;

    public function __construct(
        readonly private GetFastestPlayers $getFastestPlayers,
        readonly private GetFastestPairs $getFastestPairs,
        readonly private GetFastestGroups $getFastestGroups,
        readonly private ResolveDifficultyTiers $resolveDifficultyTiers,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ClockInterface $clock,
        readonly private RequestedKeptRows $requestedKeptRows,
    ) {
    }

    /**
     * The full board loads before rendering: its window is stored in LiveProps, which are written into the component's
     * attributes before the template runs. The overview's tables have no state to keep and load lazily from the template
     * (two of them are deferred - mounting must not run their statement for the placeholder).
     */
    #[PostMount]
    public function loadFullBoard(): void
    {
        if ($this->fullBoard) {
            $this->getSlice();
        }
    }

    // Back: as far as the board was opened (assets/kept_rows.js), before loadFullBoard()
    #[PostMount(priority: 10)]
    public function openAsItWasLeft(): void
    {
        $kept = $this->fullBoard ? $this->requestedKeptRows->of('times-board') : null;

        if ($kept !== null && $kept->list === self::listKey($this->type, $this->piecesCount, $this->getCountry(), $this->filterParams)) {
            $this->limit = max(LeaderboardWindow::BOARD_TOP_ROWS, $kept->rows);
            $this->aboveOwnRow = max(LeaderboardWindow::NEIGHBOURS, $kept->above);
            $this->belowOwnRow = max(LeaderboardWindow::NEIGHBOURS, $kept->below);
        }
    }

    /**
     * What Back asks for again, null while nothing was opened: in the box of "Show more", which every tap's answer brings anew
     *
     * @param array<string, string> $filterParams
     */
    public static function keptRowsOf(string $type, int $piecesCount, LeaderboardWindow $window, null|CountryCode $country, array $filterParams): null|string
    {
        return KeptRows::ofBoard(self::listKey($type, $piecesCount, $country, $filterParams), $window)?->attribute('times-board');
    }

    public function getKeptRows(): null|string
    {
        return self::keptRowsOf($this->type, $this->piecesCount, $this->getWindow(), $this->getCountry(), $this->filterParams);
    }

    /**
     * @param array<string, string> $filterParams
     */
    private static function listKey(string $type, int $piecesCount, null|CountryCode $country, array $filterParams): string
    {
        ksort($filterParams);

        return implode('|', [$type, $piecesCount, $country->name ?? '', http_build_query($filterParams)]);
    }

    // A Live request (a deferred table): the rows are loaded for the re-render
    #[PreReRender]
    public function reload(): void
    {
        $this->slice = null;
        $this->window = null;
        $this->difficultyTiers = null;
        $this->difficultyTiersResolved = false;
        $this->loadFullBoard();
    }

    /**
     * @return list<SolvedPuzzle>
     */
    public function getItems(): array
    {
        return $this->getSlice()->rows;
    }

    /**
     * Shared rank of every row: equal times share the place
     *
     * @return list<int>
     */
    public function getRanks(): array
    {
        return $this->getSlice()->ranks;
    }

    /**
     * Rows left out right above a row (index => count): the full board's "⋯ N more" button, the overview's "⋯"
     *
     * @return array<int, int>
     */
    public function getGapsBefore(): array
    {
        $gapsByPosition = $this->getWindow()->gapsBefore();
        $gaps = [];

        foreach ($this->getSlice()->positions as $index => $position) {
            if (isset($gapsByPosition[$position])) {
                $gaps[$index] = $gapsByPosition[$position];
            }
        }

        return $gaps;
    }

    // Index of the viewer's own row (their best pair/team) among the items - null when they are not on the board
    public function getOwnRowIndex(): null|int
    {
        $ownPosition = $this->getSlice()->ownPosition;

        if ($ownPosition === null) {
            return null;
        }

        $index = array_search($ownPosition, $this->getSlice()->positions, true);

        return is_int($index) ? $index : null;
    }

    public function isOwnRowBelowFirstScreen(): bool
    {
        return $this->getWindow()->ownRowBelowFirstScreen();
    }

    public function getViewerPosition(): null|LeaderboardPosition
    {
        return $this->getSlice()->viewerPosition;
    }

    /**
     * Why the viewer has no row on the full board, for the one line saying what to do (design-spec §8.4): 'guest',
     * 'private' (solo boards are closed to private profiles), 'no_time' (not said by an empty board) - or null when they are on it, or when the
     * country on screen is not theirs (nothing to explain)
     */
    public function getNotOnBoardReason(): null|string
    {
        if ($this->fullBoard === false || $this->getSlice()->ownPosition !== null) {
            return null;
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return 'guest';
        }

        if ($profile->isPrivateProfile && $this->type === 'solo') {
            return 'private';
        }

        $country = $this->getCountry();

        if ($country !== null && $profile->country !== $country->name) {
            return null;
        }

        return 'no_time';
    }

    /**
     * The gap row's next reveal ("Show ranks 26–75 of 1,289"), 1-based positions
     *
     * @return null|array{from: int, to: int}
     */
    public function getGapReveal(): null|array
    {
        return $this->getWindow()->gapReveal();
    }

    /**
     * The gap row's "up from you" reveal, 1-based positions - null when the gap is one tap long, and on the overview
     *
     * @return null|array{from: int, to: int}
     */
    public function getGapRevealAbove(): null|array
    {
        return $this->fullBoard ? $this->getWindow()->gapRevealAbove() : null;
    }

    // The id of a row's <tr>: the viewer's own row is the anchor of "Jump to me" and the overview's link
    public function rowId(int $index): string
    {
        if ($index === $this->getOwnRowIndex()) {
            return self::OWN_ROW_ANCHOR;
        }

        $row = $this->getSlice()->rows[$index] ?? null;

        return $row !== null ? self::rowIdOf($row) : 'ladder-row-' . $index;
    }

    public static function rowIdOf(SolvedPuzzle $row): string
    {
        return 'ladder-row-' . $row->timeId;
    }

    public function getTotalCount(): int
    {
        return $this->getSlice()->total;
    }

    public function getRowsBelowCount(): int
    {
        return $this->fullBoard ? $this->getWindow()->rowsBelow() : 0;
    }

    public function getShowMoreCount(): int
    {
        return $this->getWindow()->showMoreCount();
    }

    /**
     * The window on screen for the gap row's and "Show more"'s forms (LadderRowsController reads them back)
     *
     * @return array<string, int|string>
     */
    public function getRevealParams(): array
    {
        return self::revealParamsOf($this->getWindow(), $this->getCountry(), $this->filterParams);
    }

    /**
     * The board's country goes with them, not into the form's action: a GET form replaces the action's query
     *
     * @param array<string, string> $filterParams Records' filters (RecordsFilter::filterParams())
     * @return array<string, int|string>
     */
    public static function revealParamsOf(LeaderboardWindow $window, null|CountryCode $country, array $filterParams = []): array
    {
        return $filterParams + [
            'country' => $country->name ?? '',
            'limit' => $window->limit(),
            'below' => $window->belowOwnRow(),
            'above' => $window->aboveOwnRow(),
            'total' => $window->totalRows,
            'own' => $window->ownPosition ?? '',
        ];
    }

    public function getBoardFilter(): TimesBoardFilter
    {
        return RecordsFilter::boardFilterOfParams($this->filterParams, $this->clock->now());
    }

    public function getCountry(): null|CountryCode
    {
        return CountryCode::fromCode($this->countryCode);
    }

    /**
     * Difficulty tier of the rows' puzzles for the thumbnails' corner - members only, null for everyone else.
     *
     * @return null|array<string, DifficultyTier>
     */
    public function getDifficultyTiers(): null|array
    {
        if ($this->difficultyTiersResolved === false) {
            $this->difficultyTiers = $this->resolveDifficultyTiers->forViewer(
                $this->retrieveLoggedUserProfile->getProfile(),
                array_map(static fn (SolvedPuzzle $item): string => $item->puzzleId, $this->getItems()),
            );
            $this->difficultyTiersResolved = true;
        }

        return $this->difficultyTiers;
    }

    /**
     * Gaps of every row like on the puzzle leaderboard: to the fastest time of this board and to the closest faster
     * time - the latter only when that is not the fastest one (the first gap says it). The closest faster time comes
     * from the whole board, so a row right after a gap row measures against the hidden row above it.
     *
     * @return list<array{leader: null|int, faster: null|int}>
     */
    public function getGaps(): array
    {
        $items = $this->getItems();

        // Position 0 is always loaded (the top rows come first), so the first row is the fastest time of the board
        return self::gapsOf($items, $this->getSlice()->closestBetter, $items[0]->time ?? null);
    }

    /**
     * @param list<SolvedPuzzle> $items
     * @param list<null|int> $closestBetter the closest faster time of the whole board for each item
     * @return list<array{leader: null|int, faster: null|int}>
     */
    public static function gapsOf(array $items, array $closestBetter, null|int $leaderTime): array
    {
        $gaps = [];

        foreach ($items as $index => $item) {
            $time = $item->time;
            $closestFaster = $closestBetter[$index] ?? null;

            $gaps[] = [
                'leader' => $time !== null && $leaderTime !== null && $time > $leaderTime ? $time - $leaderTime : null,
                'faster' => $time !== null && $closestFaster !== null && $closestFaster !== $leaderTime ? $time - $closestFaster : null,
            ];
        }

        return $gaps;
    }

    /**
     * @return LeaderboardSlice<SolvedPuzzle>
     */
    private function getSlice(): LeaderboardSlice
    {
        if ($this->slice !== null) {
            return $this->slice;
        }

        $asked = $this->windowOf(0, null);
        $this->limit = $asked->limit();
        $this->belowOwnRow = $asked->belowOwnRow();
        $this->aboveOwnRow = $asked->aboveOwnRow();

        $country = $this->getCountry();
        $viewerPlayerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $query = match ($this->type) {
            'pairs' => $this->getFastestPairs,
            'groups' => $this->getFastestGroups,
            default => $this->getFastestPlayers,
        };

        $this->slice = $query->window($this->piecesCount, $country, $this->limit, $asked->aboveOwnRow(), $this->belowOwnRow, $viewerPlayerId, filter: $this->getBoardFilter());
        $this->window = $this->windowOf($this->slice->total, $this->slice->ownPosition);

        return $this->slice;
    }

    /**
     * Board windows (design-spec §8.4): the full board's top 25 with the viewer's rows (the gap row and "Show more" reveal
     * at most 50 rows per tap - LadderRowsController); the overview's top 10 and the viewer's own row alone
     */
    private function windowOf(int $totalRows, null|int $ownPosition): LeaderboardWindow
    {
        if ($this->fullBoard) {
            return LeaderboardWindow::board($totalRows, $ownPosition, $this->limit, $this->belowOwnRow, aboveOwnRowAsked: $this->aboveOwnRow);
        }

        return LeaderboardWindow::board($totalRows, $ownPosition, $this->limit, 0, topRows: LeaderboardWindow::OVERVIEW_TOP_ROWS, neighbours: 0);
    }

    private function getWindow(): LeaderboardWindow
    {
        $this->getSlice();

        assert($this->window !== null);

        return $this->window;
    }
}
