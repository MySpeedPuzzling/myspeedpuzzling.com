<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\UnsolvedPuzzles;

use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\CollectionListEntry;
use SpeedPuzzling\Web\Results\CollectionRowFacts;
use SpeedPuzzling\Web\Results\UnsolvedPuzzleItem;
use SpeedPuzzling\Web\Services\CollectionListData;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UnsolvedRows;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One's own whole list "Unsolved puzzles" as data, for its page that holds only some of the rows (docs/design-system/long-lists.md).
 * Anybody else gets an empty 404: their page has every row, it asks for nothing.
 */
final class UnsolvedListDataController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private UnsolvedRows $unsolvedRows,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private ResolvePuzzleListInsights $resolvePuzzleListInsights,
    ) {
    }

    #[Route(path: '/{_locale}/unsolved-puzzles-list/{playerId}/data.json', name: 'unsolved_list_data', methods: ['GET'])]
    public function __invoke(string $playerId): Response
    {
        // The owner's own view of the list: never kept by a browser or anything between, nor by a search engine
        $neverKept = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow'];
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null || $player->playerId !== $playerId) {
            return new Response('', Response::HTTP_NOT_FOUND, $neverKept);
        }

        $entries = array_map(static fn (UnsolvedPuzzleItem $item): CollectionListEntry => new CollectionListEntry(
            puzzleId: $item->puzzleId,
            name: $item->puzzleName,
            searchNames: $item->searchNames ?? '',
            searchCodes: $item->searchCodes ?? '',
            piecesCount: $item->piecesCount,
            brandName: $item->manufacturerName,
            // The page says no barcode of an unsolved puzzle
            ean: null,
            rowKey: $item->lentPuzzleId,
        ), $this->unsolvedRows->all($player->playerId));

        return new JsonResponse(CollectionListData::of(
            $entries,
            CollectionRowFacts::ofOwnList($this->getUserPuzzleStatuses->byPlayerId($player->playerId)),
            $this->resolvePuzzleListInsights->forViewer($player, array_values(array_unique(array_column($entries, 'puzzleId')))),
        ), headers: $neverKept);
    }
}
