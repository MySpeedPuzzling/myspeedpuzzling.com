<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Unlisted;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\DataImport\ImportsHomeController;
use SpeedPuzzling\Web\FormData\UnlistedSolveFormData;
use SpeedPuzzling\Web\FormType\UnlistedSolveFormType;
use SpeedPuzzling\Web\Message\AddUnlistedSolve;
use SpeedPuzzling\Web\Message\EditUnlistedSolve;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Unlisted\UnlistedPuzzlePage;
use SpeedPuzzling\Web\Value\SolveDate;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolveOutcome;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Add a solve" on the signed-in player's unlisted puzzle, and "Edit" of one they typed
 * (docs/features/data-import/unlisted-puzzles.md "A solve by hand"): one small form for both. Another player's puzzle, a
 * guest, and a result that a file said are a 404 for GET and POST.
 */
final class UnlistedSolveController extends AbstractController
{
    public function __construct(
        readonly private UnlistedPuzzlePage $page,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/{_locale}/unlisted-puzzles/{unlistedPuzzleId}/solves/new',
        name: 'unlisted_puzzle_add_solve',
        requirements: ['_locale' => ImportsHomeController::LOCALES, 'unlistedPuzzleId' => Requirement::UUID],
        methods: ['GET', 'POST'],
    )]
    #[Route(
        path: '/{_locale}/unlisted-puzzles/{unlistedPuzzleId}/solves/{resultId}/edit',
        name: 'unlisted_puzzle_edit_solve',
        requirements: ['_locale' => ImportsHomeController::LOCALES, 'unlistedPuzzleId' => Requirement::UUID, 'resultId' => Requirement::UUID],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $unlistedPuzzleId, null|string $resultId = null): Response
    {
        $playerId = $this->page->ownerPlayerId();
        $about = $this->page->solveForm($unlistedPuzzleId, $resultId);

        if ($about['refused'] !== null) {
            return $this->backWith($about['refused'], $unlistedPuzzleId);
        }

        $data = $about['solve'] === null ? new UnlistedSolveFormData() : UnlistedSolveFormData::of($about['solve']);

        if ($resultId === null) {
            // The player's today, not the server's; the browser has the last word (data-starts-today)
            $data->finishedAt = SolveDate::dayOf($this->clock->now(), $this->retrieveLoggedUserProfile->getProfile()?->timezone);
        }

        $form = $this->createForm(UnlistedSolveFormType::class, $data);
        $form->handleRequest($request);
        $submittedId = $request->request->getString('solve_id');
        $newId = Uuid::isValid($submittedId) ? Uuid::fromString($submittedId) : Uuid::uuid7();

        if ($form->isSubmitted() && $form->isValid()) {
            $outcome = $this->messageBus->dispatch(
                $resultId === null
                    ? new AddUnlistedSolve($newId, $unlistedPuzzleId, $playerId, $data->solve())
                    : new EditUnlistedSolve($resultId, $unlistedPuzzleId, $playerId, $data->solve()),
            )->last(HandledStamp::class)?->getResult();
            assert($outcome instanceof UnlistedSolveOutcome);

            if ($outcome !== UnlistedSolveOutcome::AlreadyThere) {
                return $this->backWith($outcome, $unlistedPuzzleId);
            }

            $form->addError(new FormError($this->translator->trans('unlisted_puzzles.solve.already_there')));
        }

        $response = $this->render('unlisted_puzzles/solve.html.twig', [
            'puzzle' => $about['puzzle'],
            'result_id' => $resultId,
            'new_id' => $newId->toString(),
            'form' => $form,
        ], new Response(status: $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    private function backWith(UnlistedSolveOutcome $outcome, string $unlistedPuzzleId): Response
    {
        [$kind, $words] = match ($outcome) {
            UnlistedSolveOutcome::Matched => ['warning', 'unlisted_puzzles.flash.solve_matched'],
            UnlistedSolveOutcome::AtWork => ['warning', 'unlisted_puzzles.flash.already_running'],
            default => ['success', 'unlisted_puzzles.flash.solve_saved'],
        };
        $this->addFlash($kind, $this->translator->trans($words));

        return $this->redirectToRoute('unlisted_puzzle', ['unlistedPuzzleId' => $unlistedPuzzleId], Response::HTTP_SEE_OTHER);
    }
}
