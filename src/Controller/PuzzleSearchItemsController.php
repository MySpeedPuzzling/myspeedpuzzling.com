<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetPlayerBestSoloTimes;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetPuzzleDifficulty;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Query\GetTags;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use SpeedPuzzling\Web\Services\PuzzleSearchFallback;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PlainNumber;
use SpeedPuzzling\Web\Value\PopularWindow;
use SpeedPuzzling\Web\Value\PuzzleSearchCriteria;
use SpeedPuzzling\Web\Value\ShowAll;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Appends further result pages for the PuzzleSearch live component: returns
 * only the next page of rendered items (constant cost per click) instead of
 * re-rendering the whole component with a growing limit.
 *
 * `period=week|month` with no term and no filter: the next rows of that popular window from the cached top 100
 * (PopularPuzzles::list(), read-time guard included) - the last page carries the "Browse all puzzles" link (`endHtml`).
 * Anything else is the search's next page, as before - with no term and no filter (All time on the starting view) under
 * the popular view's hard rule (SearchPuzzle `startingView`: no secret, unapproved or picture-hidden puzzle).
 */
final class PuzzleSearchItemsController extends AbstractController
{
    public function __construct(
        readonly private SearchPuzzle $searchPuzzle,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private GetPlayerBestSoloTimes $getPlayerBestSoloTimes,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetTags $getTags,
        readonly private GetSellSwapListItems $getSellSwapListItems,
        readonly private GetPuzzleDifficulty $getPuzzleDifficulty,
        readonly private TranslatorInterface $translator,
        readonly private PopularPuzzles $popularPuzzles,
        readonly private GetPuzzleBoxes $getPuzzleBoxes,
        readonly private PuzzleSearchFallback $puzzleSearchFallback,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle-search-items',
            'en' => '/en/puzzle-search-items',
            'es' => '/es/puzzle-search-items',
            'ja' => '/ja/puzzle-search-items',
            'fr' => '/fr/puzzle-search-items',
            'de' => '/de/puzzle-search-items',
        ],
        name: 'puzzle_search_items',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): JsonResponse
    {
        $playerProfile = $this->retrieveLoggedUserProfile->getProfile();

        $criteria = PuzzleSearchCriteria::fromRequest(
            $request,
            isMember: $playerProfile?->activeMembership === true,
            isLoggedIn: $playerProfile !== null,
        );

        $rawOffset = $request->query->get('offset');
        $offset = is_numeric($rawOffset) ? max(0, (int) $rawOffset) : 0;

        $period = $request->query->all()['period'] ?? null;
        $window = is_string($period) ? PopularWindow::tryFrom($period) : null;

        if ($window !== null && $window->isRanked() && $criteria->isDefault()) {
            return $this->popularPage($request, $window, $offset, $playerProfile);
        }

        $piecesFilter = $criteria->piecesRange();
        // All time's next pages on the starting view follow its hard rule (no secret puzzle); a search or a filter keeps
        // the site-wide search rule
        $startingView = $criteria->isDefault();

        $totalCount = $this->searchPuzzle->countByUserInput(
            $criteria->brandId,
            $criteria->search,
            $piecesFilter,
            $criteria->tagId,
            $criteria->difficultyTiers,
            $criteria->list,
            $playerProfile?->playerId,
            $criteria->artistId,
            startingView: $startingView,
        );

        // A list of the typed words in another order goes on in that order; a repaired text comes here repaired
        $fallback = $totalCount === 0 && $criteria->hasSearchTerm()
            ? $this->puzzleSearchFallback->find((string) $criteria->search, fn (array $texts, bool $inAnyOrder): array => $this->searchPuzzle->countEach(
                $texts,
                $inAnyOrder,
                $criteria->brandId,
                $piecesFilter,
                $criteria->tagId,
                $criteria->difficultyTiers,
                $criteria->list,
                $playerProfile?->playerId,
                $criteria->artistId,
            ))
            : null;
        $search = $fallback->text ?? $criteria->search;
        $totalCount = $fallback->puzzlesCount ?? $totalCount;

        $offset = min($offset, $totalCount);
        $limit = $this->pageSize($request, $totalCount);

        $puzzles = $this->searchPuzzle->byUserInput(
            $criteria->brandId,
            $search,
            $piecesFilter,
            $criteria->tagId,
            $criteria->sortBy,
            offset: $offset,
            limit: $limit,
            difficultyTiers: $criteria->difficultyTiers,
            list: $criteria->list,
            listPlayerId: $playerProfile?->playerId,
            artistId: $criteria->artistId,
            startingView: $startingView,
            inAnyOrder: $fallback->inAnyOrder ?? false,
        );

        $puzzleIds = array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $puzzles);

        // The viewer's best time on these puzzles - not a rank on every puzzle they ever solved
        $myTimes = $playerProfile !== null
            ? $this->getPlayerBestSoloTimes->forPuzzles($playerProfile->playerId, $puzzleIds)
            : [];

        $html = $this->renderView('puzzle/_search_result_items.html.twig', [
            'puzzles' => $puzzles,
            'search' => $search,
            'found_in_box' => PuzzleBoxView::byPuzzle($this->getPuzzleBoxes->named((string) $search, $puzzleIds)),
            'puzzle_statuses' => $this->getUserPuzzleStatuses->byPlayerId($playerProfile?->playerId),
            'my_times' => $myTimes,
            'tags' => $this->getTags->allGroupedPerPuzzle($puzzleIds),
            'offer_counts' => $this->getSellSwapListItems->countByPuzzleIds($puzzleIds),
            'difficulty_data' => $this->getPuzzleDifficulty->forPuzzleList($puzzleIds),
            // All time's next pages on the starting view: its chart rows, numbered on from the page's offset
            'starting_view' => $startingView,
            'rank_offset' => $offset,
        ]);

        $shownCount = $offset + count($puzzles);

        return new JsonResponse(['html' => $html] + $this->listEnd($shownCount, $totalCount, $criteria->toQueryParameters()));
    }

    /**
     * "Show all" (`all=1`) brings the rest at once, but only of a list that fits
     */
    private function pageSize(Request $request, int $totalCount): int
    {
        return $request->query->getBoolean('all') && $totalCount <= ShowAll::UP_TO
            ? ShowAll::UP_TO
            : PuzzleSearchCriteria::PAGE_SIZE;
    }

    /**
     * What stands under the list now (templates/_show_more.html.twig), as ready texts and addresses
     *
     * @param array<string, mixed> $parameters
     *
     * @return array<string, null|bool|string>
     */
    private function listEnd(int $shown, int $total, array $parameters): array
    {
        $left = max(0, $total - $shown);
        $count = $this->translator->trans('show_more_end.count', [
            '%shown%' => PlainNumber::format($shown),
            '%total%' => PlainNumber::format($total),
        ]);

        return [
            'hasMore' => $left > 0,
            'nextUrl' => $left > 0 ? $this->generateUrl('puzzle_search_items', $parameters + ['offset' => $shown]) : null,
            'allUrl' => $left > PuzzleSearchCriteria::PAGE_SIZE && $total <= ShowAll::UP_TO
                ? $this->generateUrl('puzzle_search_items', $parameters + ['offset' => $shown, 'all' => 1])
                : null,
            'buttonLabel' => $this->translator->trans('show_more_end.step', ['%count%' => min(PuzzleSearchCriteria::PAGE_SIZE, $left)]),
            'countLabel' => $count,
            // A tab opened before the deploy still writes this one under its list
            'remainingLabel' => $count,
        ];
    }

    private function popularPage(Request $request, PopularWindow $window, int $offset, null|PlayerProfile $playerProfile): JsonResponse
    {
        $list = $this->popularPuzzles->list($window);
        $offset = min($offset, $list->count());
        $entries = $list->slice($offset, $this->pageSize($request, $list->count()));

        $popular = [];
        $puzzles = [];

        foreach ($entries as $entry) {
            $popular[$entry->puzzle->puzzleId] = $entry;
            $puzzles[] = $entry->puzzle;
        }

        $puzzleIds = array_keys($popular);
        $shownCount = $offset + count($entries);
        $hasMore = $shownCount < $list->count();

        $html = $this->renderView('puzzle/_search_result_items.html.twig', [
            'puzzles' => $puzzles,
            'search' => null,
            'puzzle_statuses' => $this->getUserPuzzleStatuses->byPlayerId($playerProfile?->playerId),
            'my_times' => $playerProfile !== null && $puzzleIds !== []
                ? $this->getPlayerBestSoloTimes->forPuzzles($playerProfile->playerId, $puzzleIds)
                : [],
            'tags' => $list->tags,
            'offer_counts' => $list->offerCounts,
            'difficulty_data' => $list->difficultyData,
            'popular' => $popular,
            'starting_view' => true,
            'rank_offset' => $offset,
        ]);

        return new JsonResponse([
            'html' => $html,
            // After the last page: on to the whole catalogue (All time)
            'endHtml' => $hasMore ? null : $this->renderView('puzzle/_popular_browse_all.html.twig'),
        ] + $this->listEnd($shownCount, $list->count(), ['period' => $window->value]));
    }
}
