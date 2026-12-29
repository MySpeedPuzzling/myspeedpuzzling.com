<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetCollectionItems;
use SpeedPuzzling\Web\Results\CollectionItemOverview;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Services\OpenCollection;
use SpeedPuzzling\Web\Services\ResolveCollectionRows;
use SpeedPuzzling\Web\Value\CollectionDisplayMode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Some rows of a collection, as they stand on its page (docs/design-system/long-lists.md): `ids` = puzzles, `boxes` = complete
 * boxes, each comma separated. Rows come in the order asked; what is not on the list (any more) is left out. Whoever may not
 * open the page gets an empty 404, whatever the reason.
 */
final class CollectionListRowsController extends AbstractController
{
    // More than a screen and what comes after it, and still a short address
    public const int MOST_AT_ONCE = 100;

    public function __construct(
        readonly private OpenCollection $openCollection,
        readonly private GetCollectionItems $getCollectionItems,
        readonly private ResolveCollectionRows $resolveCollectionRows,
    ) {
    }

    #[Route(path: '/{_locale}/collection-list/{collectionId}/rows', name: 'collection_list_rows', methods: ['GET'])]
    #[Route(path: '/{_locale}/main-collection-list/{playerId}/rows', name: 'main_collection_list_rows', methods: ['GET'])]
    public function __invoke(Request $request, null|string $collectionId = null, null|string $playerId = null): Response
    {
        // The viewer's own view of the list: never kept by a browser or anything between. Its address stands in the page, and no
        // search engine keeps it either
        $neverKept = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow'];
        $opened = $this->openCollection->forAnswer($collectionId, $playerId);

        if ($opened === null) {
            return new Response('', Response::HTTP_NOT_FOUND, $neverKept);
        }

        $ids = self::idsOf($request, 'ids');
        $boxIds = self::idsOf($request, 'boxes');

        if ($ids === null || $boxIds === null || $ids === [] && $boxIds === [] || count($ids) + count($boxIds) > self::MOST_AT_ONCE) {
            return new Response('', Response::HTTP_BAD_REQUEST, $neverKept);
        }

        // What "Display" said when the page was drawn: rows that come later fit those that are there, also when it was changed
        // since in another window. The rows as they are now for a word nobody knows
        $display = CollectionDisplayMode::tryFrom($request->query->getString('display'))?->effective();

        $listId = $opened->collection->collectionId;
        $ownerId = $opened->owner->playerId;
        $byPuzzle = array_column($this->getCollectionItems->byCollectionAndPlayer($listId, $ownerId, $ids), null, 'puzzleId');
        $items = array_values(array_filter(array_map(static fn (string $id): null|CollectionItemOverview => $byPuzzle[$id] ?? null, $ids)));
        $facts = $this->resolveCollectionRows->facts($opened, $this->getCollectionItems->puzzleIdsOf($listId, $ownerId));

        return $this->render('collections/_rows_answer.html.twig', [
            ...$this->resolveCollectionRows->templateParameters($opened, $facts, $items, ResolveCollectionRows::eventCollectionOf($request), $display),
            'asked_boxes' => array_values(array_filter($facts->fullBoxes, static fn (PuzzleBoxView $box): bool => in_array($box->boxId, $boxIds, true))),
        ], new Response(headers: $neverKept));
    }

    /**
     * @return null|list<string> null = not a list of ids
     */
    private static function idsOf(Request $request, string $name): null|array
    {
        $asked = $request->query->all()[$name] ?? '';

        if (is_string($asked) === false) {
            return null;
        }

        // Before anything is taken apart: nobody needs a longer one
        if (strlen($asked) > self::MOST_AT_ONCE * 40) {
            return null;
        }

        $ids = $asked === '' ? [] : array_values(array_unique(array_map(strtolower(...), explode(',', $asked))));

        return array_all($ids, static fn (string $id): bool => Uuid::isValid($id)) ? $ids : null;
    }
}
