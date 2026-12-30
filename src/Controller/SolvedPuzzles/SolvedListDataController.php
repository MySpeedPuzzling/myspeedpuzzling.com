<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SolvedPuzzles;

use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\CollectionRowFacts;
use SpeedPuzzling\Web\Services\CollectionListData;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One's own whole list "Solved puzzles" as data, for its page that holds only some of the rows (docs/design-system/long-lists.md).
 * Anybody else gets an empty 404: their page has every row, it asks for nothing.
 */
final class SolvedListDataController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private ResolvePuzzleListInsights $resolvePuzzleListInsights,
    ) {
    }

    #[Route(path: '/{_locale}/solved-puzzles-list/{playerId}/data.json', name: 'solved_list_data', methods: ['GET'])]
    public function __invoke(string $playerId): Response
    {
        // The owner's own view of the list: never kept by a browser or anything between, nor by a search engine
        $neverKept = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow'];
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null || $player->playerId !== $playerId) {
            return new Response('', Response::HTTP_NOT_FOUND, $neverKept);
        }

        $entries = $this->getPlayerSolvedPuzzles->entriesOf($player->playerId);

        return new JsonResponse(CollectionListData::of(
            $entries,
            CollectionRowFacts::ofOwnList($this->getUserPuzzleStatuses->byPlayerId($player->playerId)),
            $this->resolvePuzzleListInsights->forViewer($player, array_column($entries, 'puzzleId')),
        ), headers: $neverKept);
    }
}
