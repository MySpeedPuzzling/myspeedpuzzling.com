<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleSelection;

use SpeedPuzzling\Web\Services\MarkSelectedPuzzlesSolved;
use SpeedPuzzling\Web\Services\PuzzleListSelectionResponder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use SpeedPuzzling\Web\Value\PuzzleList;
use SpeedPuzzling\Web\Value\PuzzleSelection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Mark as solved…" for the puzzles selected on the unsolved page (docs/features/collections/bulk-actions.md "Mark as
 * solved"): the collection pages' modal and batch. Marked puzzles leave the unsolved list, so the page is loaded again.
 */
final class MarkSelectedListPuzzlesSolvedController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MarkSelectedPuzzlesSolved $markSelectedPuzzlesSolved,
        readonly private PuzzleListSelectionResponder $responder,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/moje-seznamy/{list}/vybrane/oznacit-slozene',
            'en' => '/en/my-lists/{list}/selected/mark-solved',
            'es' => '/es/mis-listas/{list}/seleccionados/marcar-resueltos',
            'ja' => '/ja/my-lists/{list}/selected/mark-solved',
            'fr' => '/fr/mes-listes/{list}/selection/marquer-resolus',
            'de' => '/de/meine-listen/{list}/auswahl/als-geloest',
        ],
        name: 'puzzle_list_selected_mark_solved',
        requirements: ['list' => 'unsolved'],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, PuzzleList $list): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        assert($player !== null);

        if ($player->activeMembership === false) {
            throw $this->createAccessDeniedException();
        }

        $selection = PuzzleSelection::fromRequest($request);
        $attempt = $this->markSelectedPuzzlesSolved->attempt($request, $player, $selection->puzzleIds);

        if ($attempt->isDone() && $attempt->outcome !== null && $attempt->toast !== null) {
            return $this->responder->respond(
                request: $request,
                list: $list,
                playerId: $player->playerId,
                // The toast already says what was already solved - the responder adds nothing
                outcome: new SelectedPuzzlesOutcome(changed: $attempt->outcome->changed),
                toast: $attempt->toast,
                refreshPage: true,
            );
        }

        $response = $this->render('puzzle_selection/mark_solved_modal.html.twig', [
            'selection' => $selection,
            'attempt' => $attempt,
            'action_url' => $this->generateUrl('puzzle_list_selected_mark_solved', ['list' => $list->value]),
        ]);

        if ($attempt->error !== null) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $response;
    }
}
