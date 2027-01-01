<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Unlisted;

use SpeedPuzzling\Web\Controller\DataImport\ImportsHomeController;
use SpeedPuzzling\Web\Message\DeleteUnlistedSolve;
use SpeedPuzzling\Web\Services\Unlisted\UnlistedPuzzlePage;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolveOutcome;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Delete" of a solve the signed-in player typed on their unlisted puzzle; the page asks first. Another player's puzzle, a
 * guest, and a result that a file said are a 404.
 */
final class DeleteUnlistedSolveController extends AbstractController
{
    public function __construct(
        readonly private UnlistedPuzzlePage $page,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/unlisted-puzzles/{unlistedPuzzleId}/solves/{resultId}/delete',
        name: 'unlisted_puzzle_delete_solve',
        requirements: ['_locale' => ImportsHomeController::LOCALES, 'unlistedPuzzleId' => Requirement::UUID, 'resultId' => Requirement::UUID],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $unlistedPuzzleId, string $resultId): Response
    {
        $playerId = $this->page->ownerPlayerId();
        // "Not found" comes before the token: whoever it is not for learns nothing else
        $this->page->solveForm($unlistedPuzzleId, $resultId);

        if ($this->isCsrfTokenValid(UnlistedPuzzlePage::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $outcome = $this->messageBus->dispatch(new DeleteUnlistedSolve($resultId, $unlistedPuzzleId, $playerId))->last(HandledStamp::class)?->getResult();

        $outcome === UnlistedSolveOutcome::AtWork
            ? $this->addFlash('warning', $this->translator->trans('unlisted_puzzles.flash.already_running'))
            : $this->addFlash('success', $this->translator->trans('unlisted_puzzles.flash.solve_deleted'));

        return $this->redirectToRoute('unlisted_puzzle', ['unlistedPuzzleId' => $unlistedPuzzleId], Response::HTTP_SEE_OTHER);
    }
}
