<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\UnsolvedPuzzles;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Services\OpenLibraryList;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UnsolvedRows;
use SpeedPuzzling\Web\Value\LibraryList;
use SpeedPuzzling\Web\Value\PuzzleSelection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A player's unsolved puzzles on paper, the borrowed ones first, as PrintCollectionController does a collection: POST = the rows the page's search and filters
 * leave, in its order; without them and by GET the whole list. For whoever may see the list, never indexed, never cached.
 */
final class PrintUnsolvedPuzzlesController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private OpenLibraryList $openLibraryList,
        readonly private UnsolvedRows $unsolvedRows,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/{_locale}/unsolved-puzzles-print/{playerId}', name: 'unsolved_puzzles_print', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, null|string $playerId = null): Response
    {
        // Without an address of its owner the reader's own
        $playerId ??= $this->retrieveLoggedUserProfile->getProfile()->playerId ?? throw $this->createAccessDeniedException();
        $opened = $this->openLibraryList->forAnswer(LibraryList::Unsolved, $playerId) ?? throw new PlayerNotFound();

        $all = $this->unsolvedRows->all($opened->owner->playerId);
        $items = $all;

        // Also when nothing fits the filters: that is an empty list then, not the whole one
        if ($request->request->getString(PuzzleSelection::FIELD) !== '') {
            $items = $this->unsolvedRows->ofKeys($opened->owner->playerId, PuzzleSelection::fromRequest($request, PHP_INT_MAX)->puzzleIds);
        }

        return $this->render('collections/print.html.twig', [
            'title' => $this->translator->trans('unsolved_puzzles.name'),
            'items' => $items,
            'total' => count($all),
            'back_url' => $this->generateUrl('unsolved_puzzles_detail', ['playerId' => $opened->owner->playerId]),
        ], new Response(headers: ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']));
    }
}
