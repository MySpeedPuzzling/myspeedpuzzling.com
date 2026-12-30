<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SolvedPuzzles;

use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\CollectionRowFacts;
use SpeedPuzzling\Web\Services\CollectionListData;
use SpeedPuzzling\Web\Services\OpenLibraryList;
use SpeedPuzzling\Web\Services\ResolvePuzzleListInsights;
use SpeedPuzzling\Web\Value\LibraryList;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The whole list "Solved puzzles" as data, for its page that holds only some of the rows (docs/design-system/long-lists.md).
 * It says what the rows say to the same viewer; somebody who may not see the page gets an empty 404.
 */
final class SolvedListDataController
{
    public function __construct(
        readonly private OpenLibraryList $openLibraryList,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private ResolvePuzzleListInsights $resolvePuzzleListInsights,
    ) {
    }

    #[Route(path: '/{_locale}/solved-puzzles-list/{playerId}/data.json', name: 'solved_list_data', methods: ['GET'])]
    public function __invoke(string $playerId): Response
    {
        // The viewer's own view of the list: never kept by a browser or anything between, nor by a search engine
        $neverKept = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow'];
        $opened = $this->openLibraryList->forAnswer(LibraryList::Solved, $playerId);

        if ($opened === null) {
            return new Response('', Response::HTTP_NOT_FOUND, $neverKept);
        }

        $entries = $this->getPlayerSolvedPuzzles->entriesOf($opened->owner->playerId);

        return new JsonResponse(CollectionListData::of(
            $entries,
            CollectionRowFacts::ofLibraryList($opened, $this->getUserPuzzleStatuses->ofOwnerFor($opened->owner, $opened->viewer?->playerId)),
            $this->resolvePuzzleListInsights->forViewer($opened->viewer, array_column($entries, 'puzzleId')),
        ), headers: $neverKept);
    }
}
