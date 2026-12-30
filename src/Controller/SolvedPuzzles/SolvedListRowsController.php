<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SolvedPuzzles;

use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Results\SolvedPuzzleOverview;
use SpeedPuzzling\Web\Services\OpenLibraryList;
use SpeedPuzzling\Web\Services\ResolveSolvedRows;
use SpeedPuzzling\Web\Value\AskedRows;
use SpeedPuzzling\Web\Value\LibraryList;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Some rows of the list "Solved puzzles", as they stand on its page (docs/design-system/long-lists.md): `ids` = puzzles, comma
 * separated. They come in the order asked; what is not on the list (any more) is left out. Somebody who may not see the page gets an empty 404.
 */
final class SolvedListRowsController extends AbstractController
{
    public function __construct(
        readonly private OpenLibraryList $openLibraryList,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private ResolveSolvedRows $resolveSolvedRows,
    ) {
    }

    #[Route(path: '/{_locale}/solved-puzzles-list/{playerId}/rows', name: 'solved_list_rows', methods: ['GET'])]
    public function __invoke(Request $request, string $playerId): Response
    {
        // The viewer's own view of the list: never kept by a browser or anything between, nor by a search engine
        $neverKept = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow'];
        $opened = $this->openLibraryList->forAnswer(LibraryList::Solved, $playerId);

        if ($opened === null) {
            return new Response('', Response::HTTP_NOT_FOUND, $neverKept);
        }

        $ids = AskedRows::idsOf($request, 'ids');

        if ($ids === null || $ids === [] || count($ids) > AskedRows::MOST_AT_ONCE) {
            return new Response('', Response::HTTP_BAD_REQUEST, $neverKept);
        }

        $byPuzzle = array_column($this->getPlayerSolvedPuzzles->allByPlayerId($opened->owner->playerId, $ids), null, 'puzzleId');
        $items = array_values(array_filter(array_map(static fn (string $id): null|SolvedPuzzleOverview => $byPuzzle[$id] ?? null, $ids)));

        return $this->render(
            'solved_puzzles/_rows_answer.html.twig',
            $this->resolveSolvedRows->templateParameters($opened->owner, $opened->viewer, $items),
            new Response(headers: $neverKept),
        );
    }
}
