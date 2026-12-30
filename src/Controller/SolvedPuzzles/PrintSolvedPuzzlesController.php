<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SolvedPuzzles;

use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Results\SolvedPuzzleOverview;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzleSelection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One's own solved puzzles on paper, as PrintCollectionController does a collection: POST = the puzzles the page's search and filters
 * leave, in its order; without them and by GET the whole list. Always the reader's own, never indexed, never cached.
 */
final class PrintSolvedPuzzlesController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/{_locale}/solved-puzzles-print', name: 'solved_puzzles_print', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        $all = $this->getPlayerSolvedPuzzles->allByPlayerId($player->playerId);
        $items = $all;

        // Also when nothing fits the filters: that is an empty list then, not the whole one
        if ($request->request->getString(PuzzleSelection::FIELD) !== '') {
            $byPuzzle = array_column($all, null, 'puzzleId');
            $items = array_filter(array_map(
                static fn (string $id): null|SolvedPuzzleOverview => $byPuzzle[$id] ?? null,
                PuzzleSelection::fromRequest($request, PHP_INT_MAX)->puzzleIds,
            ));
        }

        return $this->render('collections/print.html.twig', [
            'title' => $this->translator->trans('solved_puzzles.name'),
            'items' => $items,
            'total' => count($all),
            'back_url' => $this->generateUrl('solved_puzzles_detail', ['playerId' => $player->playerId]),
        ], new Response(headers: ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']));
    }
}
