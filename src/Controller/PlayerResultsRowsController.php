<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Component\PlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Services\EndOfList;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Show more" on a player's results: only the next rows, so a tap costs the browser the same on the tenth page as on the first. The
 * component itself says which (PlayerSolvedPuzzles::openNextRows()); puzzle_load_more_controller.js puts them under the ones that
 * are shown. 409: the page shows another list than this viewer has now, so it draws its list again.
 */
final class PlayerResultsRowsController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private EndOfList $endOfList,
    ) {
    }

    // The list comes with the request: a component is not shared, a controller lives as long as the worker
    #[Route(
        path: [
            'cs' => '/player-result-rows/{playerId}',
            'en' => '/en/player-result-rows/{playerId}',
            'es' => '/es/player-result-rows/{playerId}',
            'ja' => '/ja/player-result-rows/{playerId}',
            'fr' => '/fr/player-result-rows/{playerId}',
            'de' => '/de/player-result-rows/{playerId}',
        ],
        name: 'player_results_rows',
        methods: ['GET'],
    )]
    public function __invoke(Request $request, PlayerSolvedPuzzles $results, string $playerId): JsonResponse
    {
        // Not there for a player the viewer blocked, as the page; where the page says "private", there are no rows either
        $player = $this->getPlayerProfile->byId($playerId);
        $results->playerId = $player->playerId;
        $results->predictionsOptedOut = $player->timePredictionsOptedOut;

        if ($player->isPrivate && $results->isOwner() === false) {
            throw $this->createNotFoundException();
        }

        $isSameList = $results->openNextRows($request->query->all());
        $grown = ['limit' => $results->limit];

        $answer = $isSameList === false ? new JsonResponse(['grown' => $grown], Response::HTTP_CONFLICT) : new JsonResponse([
            'html' => $this->renderView('result/_solved_rows.html.twig', ['list' => $results]),
            ...$this->endOfList->after($results->getShownCount(), $results->getRowsCount(), PlayerSolvedPuzzles::PAGE_SIZE, $results->getNextRowsUrl(...)),
            'keptRows' => $results->rowsToKeep(),
            'grown' => $grown,
        ]);
        $answer->headers->set('Cache-Control', 'private, no-store');

        return $answer;
    }
}
