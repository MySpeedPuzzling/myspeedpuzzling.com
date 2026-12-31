<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Component\PuzzleTimes;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetPuzzleSolvers;
use SpeedPuzzling\Web\Query\GetResultPhotoCounts;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\PuzzleSolver;
use SpeedPuzzling\Web\Results\PuzzleSolversGroup;
use SpeedPuzzling\Web\Results\UnfinishedPuzzleResult;
use SpeedPuzzling\Web\Services\PuzzlesSorter;
use SpeedPuzzling\Web\Services\PuzzleTimesList;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\UnfinishedResultsBoard;
use SpeedPuzzling\Web\Value\LeaderboardWindow;
use SpeedPuzzling\Web\Value\PuzzleTimesFilter;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\ShowAll;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\UX\Turbo\TurboBundle;

/**
 * The rows "Show more", "Show all" and the gap row add to one puzzle's times: only those rows, as Turbo Stream actions next to
 * the ones on screen, plus the controls with the new window (docs/features/puzzle-leaderboard-chart.md "Rows in steps") - as
 * LadderRowsController does for the Times boards. The list itself is Services\PuzzleTimesList, the page's own.
 *
 * The request carries the list and the window on screen (PuzzleTimes::revealParamsOf()) and the step: `down` / `up` (the gap row
 * from the top rows / from the viewer's rows), `more` or `all`. Rows on screen are not refreshed: a list that changed since may
 * skip or repeat a row at the edge of the new ones (times_board_controller.js drops a repeated one); the counts are always the
 * fresh ones. It answers whatever PUZZLE_TIMES_IN_STEPS says, so a page opened before the switch was closed still works.
 */
final class PuzzleTimesRowsController extends AbstractController
{
    private const array STEPS = ['down', 'up', 'more', 'all'];

    private const int MOST = 1_000_000;

    public function __construct(
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private PuzzleTimesList $puzzleTimesList,
        readonly private GetPuzzleSolvers $getPuzzleSolvers,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetResultPhotoCounts $getResultPhotoCounts,
        readonly private PuzzlesSorter $puzzlesSorter,
        readonly private UnfinishedResultsBoard $unfinishedResultsBoard,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * @param 'solo'|'duo'|'group' $category
     */
    #[Route(
        path: '/{_locale}/puzzle/{puzzleId}/times-rows/{category}',
        name: 'puzzle_times_rows',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'category' => 'solo|duo|group'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $puzzleId, string $category): Response
    {
        $this->secretPuzzleAccess->assertVisible($puzzleId);

        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $filter = PuzzleTimesFilter::fromRequest($request, $viewer);

        // Opened as a page the address leads to the puzzle
        if ($request->getPreferredFormat() !== TurboBundle::STREAM_FORMAT) {
            return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId] + $filter->params());
        }

        $step = $request->query->getString('step');
        $listMark = $request->query->getString('list');

        if (!in_array($step, self::STEPS, true) || preg_match('/^[a-f0-9]{8}$/', $listMark) !== 1) {
            throw $this->createNotFoundException();
        }

        // The window on screen: plain numbers from the page, never trusted beyond the list's own rules
        $total = min(max(0, $request->query->getInt('total')), self::MOST);
        $own = $request->query->getString('own');
        $shown = self::window(
            $total,
            $own !== '' && ctype_digit($own) ? (int) $own : null,
            min(max(1, $request->query->getInt('limit', PuzzleTimes::DEFAULT_LIMIT)), $total + 1),
            min(max(0, $request->query->getInt('below')), $total + 1),
            min(max(0, $request->query->getInt('above')), $total + 1),
        );
        $asked = match ($step) {
            'down' => $shown->revealGap(),
            'up' => $shown->revealGapAbove(),
            'more' => $shown->showMore(),
            'all' => $shown->showAll(),
        };

        $attempts = $this->puzzleTimesList->attemptsOf($puzzleId, $category);
        $rows = $this->puzzleTimesList->rowsOf($attempts, $category, $filter, $viewer);

        if ($step === 'all' && max($total, count($rows)) > ShowAll::UP_TO) {
            throw $this->createNotFoundException();
        }

        // Of the list as it is now the places that were not on screen
        $new = array_values(array_filter(
            array_diff($asked->visiblePositions(), $shown->visiblePositions()),
            static fn (int $position): bool => $position < count($rows),
        ));

        if ($new === []) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        $rowKeys = array_keys($rows);
        $ownRowKey = PuzzleTimesList::ownRowKey($rows, $viewer?->playerId);
        $ownPosition = $ownRowKey === null ? false : array_search($ownRowKey, $rowKeys, true);
        $window = self::window(count($rows), $ownPosition === false ? null : $ownPosition, $asked->limit(), $asked->belowOwnRow(), $asked->aboveOwnRow());
        $inTheGap = [];
        $atTheEnd = [];

        foreach ($new as $position) {
            $rowKey = $rowKeys[$position];

            if ($position < $shown->lastShownPosition()) {
                $inTheGap[$rowKey] = $rows[$rowKey];
            } else {
                $atTheEnd[$rowKey] = $rows[$rowKey];
            }
        }

        // They end the list: they come with its last rows
        $unfinishedRows = $window->rowsBelow() === 0 && $atTheEnd !== [] ? $this->unfinishedRows($puzzleId, $category, $attempts, $filter, $viewer) : [];
        $asLastTime = $request->query->getBoolean('last_time');

        $response = $this->render('times/_puzzle_rows.stream.html.twig', [
            'puzzle_id' => $puzzleId,
            'category' => $category,
            'step' => $step,
            'in_the_gap' => $inTheGap,
            'at_the_end' => $atTheEnd,
            'places' => PuzzleTimesList::placesOf($rows),
            'photo_counts' => $this->photoCountsOf([...$inTheGap, ...$atTheEnd]),
            'unfinished_rows' => $unfinishedRows,
            'pieces_count' => $unfinishedRows !== [] ? $this->getPuzzleOverview->byId($puzzleId)->piecesCount : null,
            'window' => $window,
            'list_mark' => $listMark,
            'reveal' => ['from' => $new[0] + 1, 'to' => $new[array_key_last($new)] + 1],
            'reveal_params' => PuzzleTimes::revealParamsOf($window, $filter, $listMark, $asLastTime),
            'kept_rows' => PuzzleTimes::keptRowsOf($filter->listKey($category), $window->limit(), $window->aboveOwnRow(), $window->belowOwnRow(), $asLastTime),
        ]);
        $response->headers->set('Content-Type', TurboBundle::STREAM_MEDIA_TYPE);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->setVary('Accept');

        return $response;
    }

    private static function window(int $total, null|int $ownPosition, int $limit, int $below, int $above): LeaderboardWindow
    {
        return LeaderboardWindow::puzzle($total, $ownPosition, $limit, $below, $above, inSteps: true);
    }

    /**
     * @param array<string, array<PuzzleSolver|PuzzleSolversGroup>> $rows
     * @return array<string, int>
     */
    private function photoCountsOf(array $rows): array
    {
        $withCover = [];

        foreach ($rows as $grouped) {
            if ($grouped[0]->hasCover) {
                $withCover[] = $grouped[0]->timeId;
            }
        }

        return $this->getResultPhotoCounts->visibleTo($withCover);
    }

    /**
     * @param 'solo'|'duo'|'group' $category
     * @param array<PuzzleSolver|PuzzleSolversGroup> $attempts
     * @return array<string, non-empty-list<UnfinishedPuzzleResult>>
     */
    private function unfinishedRows(string $puzzleId, string $category, array $attempts, PuzzleTimesFilter $filter, null|PlayerProfile $viewer): array
    {
        $type = match ($category) {
            'solo' => PuzzlingType::Solo,
            'duo' => PuzzlingType::Duo,
            'group' => PuzzlingType::Team,
        };
        $results = array_values(array_filter(
            $this->getPuzzleSolvers->unfinishedByPuzzleId($puzzleId),
            static fn (UnfinishedPuzzleResult $result): bool => $result->puzzlingType === $type,
        ));

        return $this->unfinishedResultsBoard->rows(
            results: $results,
            rankedRows: $this->puzzlesSorter->groupPlayers($attempts),
            viewerId: $viewer?->playerId,
            onlyFirstTries: $filter->onlyFirstTries,
            onlyUnboxed: $filter->onlyUnboxed,
            country: $filter->country,
            favoritePlayers: $filter->onlyFavoritePlayers && $viewer !== null ? [...array_values($viewer->favoritePlayers), $viewer->playerId] : null,
            onlyMyTeams: $filter->onlyMyTeams && $category !== 'solo',
        );
    }
}
