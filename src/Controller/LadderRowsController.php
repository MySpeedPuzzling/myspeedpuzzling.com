<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Component\LadderTable;
use SpeedPuzzling\Web\Query\GetFastestGroups;
use SpeedPuzzling\Web\Query\GetFastestPairs;
use SpeedPuzzling\Web\Query\GetFastestPlayers;
use SpeedPuzzling\Web\Results\SolvedPuzzle;
use SpeedPuzzling\Web\Services\ResolveDifficultyTiers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\LeaderboardWindow;
use SpeedPuzzling\Web\Value\RecordsFilter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\UX\Turbo\TurboBundle;

/**
 * The rows a full Times board's "Show more" or gap row adds (docs/performance-optimizations.md "Server time of the lazy
 * parts"): only those rows, as Turbo Stream actions next to the ones on screen, plus the board's controls with the new
 * window - never the whole board again (a Live re-render sent every row shown on every tap: ~2.9 KB per row, a session
 * of ~40 taps grew from 3 s to 16 s per tap on 2026-12-02).
 *
 * The request carries the window the visitor sees (LadderTable::revealParamsOf(): limit, below, above, total, own) and
 * the step: `down` (the gap row from the top rows), `up` (the gap row from the viewer's rows) or `more` ("Show more").
 * The rows come from the board's own statement cut to the revealed positions (GetFastest*::window() with a range), so
 * who may stand on the board, blocks, private players and the shared snapshot's checks are the board's.
 * Rows already on screen are not refreshed: a board that changed since the page loaded may skip or repeat a row at the
 * edge of the new ones (a repeated row id is dropped by times_board_controller.js); the counts are always the fresh ones.
 */
final class LadderRowsController extends AbstractController
{
    public const array STEPS = ['down', 'up', 'more'];

    public function __construct(
        readonly private GetFastestPlayers $getFastestPlayers,
        readonly private GetFastestPairs $getFastestPairs,
        readonly private GetFastestGroups $getFastestGroups,
        readonly private ResolveDifficultyTiers $resolveDifficultyTiers,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/{_locale}/ladder-rows/{type}/{piecesCount}',
        name: 'ladder_rows',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'type' => 'solo|pairs|groups', 'piecesCount' => '\d{1,6}'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $type, int $piecesCount): Response
    {
        // The board's filters, read like its page reads them (RecordsFilter): members' filters only for members. A preset
        // board's country is a path of its own, open to everybody - so is its country here
        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $isMember = $viewer !== null && $viewer->activeMembership;
        $presetCountry = in_array($piecesCount, RecordsFilter::PRESETS[$type] ?? [], true)
            ? CountryCode::fromCode(strtolower($request->query->getString('country')))
            : null;
        $countryCode = $request->query->getString('country');

        if ($countryCode !== '' && CountryCode::fromCode(strtolower($countryCode)) === null) {
            throw $this->createNotFoundException();
        }

        $filter = RecordsFilter::fromRequest($request, $isMember, $type, $piecesCount, $presetCountry);
        $country = $filter->country;

        // Without JavaScript (or opened as a page) the form leads back to the board
        if ($request->getPreferredFormat() !== TurboBundle::STREAM_FORMAT) {
            $link = $filter->link();

            return $this->redirectToRoute($link['route'], $link['params']);
        }

        $step = $request->query->getString('step');

        if (!in_array($step, self::STEPS, true)) {
            throw $this->createNotFoundException();
        }

        // The window on screen - plain numbers from the page, clamped (never trusted beyond the board's own rules)
        $total = min(max(0, $request->query->getInt('total')), 1_000_000);
        $own = $request->query->getString('own');
        $shown = LeaderboardWindow::board(
            $total,
            $own !== '' && ctype_digit($own) ? (int) $own : null,
            min(max(1, $request->query->getInt('limit', LeaderboardWindow::BOARD_TOP_ROWS)), $total + 1),
            min(max(0, $request->query->getInt('below')), $total + 1),
            aboveOwnRowAsked: min(max(0, $request->query->getInt('above')), $total + 1),
        );

        [$reveal, $asked] = match ($step) {
            'down' => [$shown->gapReveal(), $shown->revealGap()],
            'up' => [$shown->gapRevealAbove(), $shown->revealGapAbove()],
            default => [$shown->showMoreReveal(), $shown->showMore()],
        };

        if ($reveal === null || $reveal['to'] - $reveal['from'] >= LeaderboardWindow::BOARD_STEP) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        $query = match ($type) {
            'pairs' => $this->getFastestPairs,
            'groups' => $this->getFastestGroups,
            default => $this->getFastestPlayers,
        };
        $slice = $query->window($piecesCount, $country, $asked->limit(), $asked->aboveOwnRow(), $asked->belowOwnRow(), $viewer?->playerId, range: $reveal, filter: $filter->boardFilter($this->clock->now()));

        // The board as it is now, with the window the visitor asked for
        $window = LeaderboardWindow::board($slice->total, $slice->ownPosition, $asked->limit(), $asked->belowOwnRow(), aboveOwnRowAsked: $asked->aboveOwnRow());

        $leaderTime = null;
        $rows = [];
        $ranks = [];
        $closestBetter = [];
        $rowIds = [];

        foreach ($slice->rows as $index => $row) {
            $position = $slice->positions[$index];

            if ($position === 0) {
                $leaderTime = $row->time;
            }

            // The first row came along for the gap to the leader only
            if ($position < $reveal['from'] - 1 || $position > $reveal['to'] - 1) {
                continue;
            }

            $rows[] = $row;
            $ranks[] = $slice->ranks[$index];
            $closestBetter[] = $slice->closestBetter[$index] ?? null;
            $rowIds[] = $position === $slice->ownPosition ? LadderTable::OWN_ROW_ANCHOR : LadderTable::rowIdOf($row);
        }

        $response = $this->render('leaderboards/_times_board_rows.stream.html.twig', [
            'step' => $step,
            'rows' => $rows,
            'ranks' => $ranks,
            'gaps' => LadderTable::gapsOf($rows, $closestBetter, $leaderTime),
            'row_ids' => $rowIds,
            'difficulty_tiers' => $this->resolveDifficultyTiers->forViewer($viewer, array_map(static fn (SolvedPuzzle $row): string => $row->puzzleId, $rows)),
            'reveal' => $reveal,
            'window' => $window,
            'reveal_url' => $this->generateUrl('ladder_rows', ['type' => $type, 'piecesCount' => $piecesCount]),
            'reveal_params' => LadderTable::revealParamsOf($window, $country, $filter->filterParams(withCountry: false)),
            'kept_rows' => LadderTable::keptRowsOf($type, $piecesCount, $window, $country, $filter->filterParams(withCountry: false)),
            'focus_id' => $rowIds[0] ?? null,
        ]);
        $response->headers->set('Content-Type', TurboBundle::STREAM_MEDIA_TYPE);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->setVary('Accept');

        return $response;
    }
}
