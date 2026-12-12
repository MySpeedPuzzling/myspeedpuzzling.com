<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleQa;

use SpeedPuzzling\Web\Exceptions\PuzzleQaNotWritable;
use SpeedPuzzling\Web\Message\DeletePuzzleQaEntry;
use SpeedPuzzling\Web\Repository\PuzzleQaEntryRepository;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaResponder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The author deletes their own question, answer or tip (D-delete) - a soft delete. A deleted question's own page is
 * left for the puzzle page (its answers stay under "Question deleted" for whoever opens it by link).
 */
final class DeletePuzzleQaEntryController extends AbstractController
{
    public function __construct(
        readonly private PuzzleQaFeature $puzzleQaFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PuzzleQaEntryRepository $puzzleQaEntryRepository,
        readonly private PuzzleQaResponder $responder,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzle-qa/{entryId}/delete',
        name: 'puzzle_qa_delete',
        requirements: ['entryId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $entryId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->puzzleQaFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $entry = $this->puzzleQaEntryRepository->get($entryId);

        if ($entry->isWrittenBy($viewer->playerId) === false) {
            throw new PuzzleQaNotWritable();
        }

        $puzzleId = $entry->puzzle->id->toString();
        $questionId = $entry->kind === PuzzleQaKind::Answer ? $entry->question?->id->toString() : null;

        if ($this->isCsrfTokenValid('puzzle_qa', $request->request->getString('_token'))) {
            $this->messageBus->dispatch(new DeletePuzzleQaEntry($entry->id->toString(), $viewer->playerId));
        }

        // From "Your questions and tips": back there, whatever the kind - the page has none of the stream's targets (Turbo
        // asks for a stream on every form submit), and a question's way back to the puzzle page would leave the list
        if ($request->request->getString('from') === 'mine') {
            $back = ReturnUrl::tryFrom($request->request->getString('return'));

            return PuzzleQaResponder::private(new RedirectResponse($back !== null ? (string) $back : $this->generateUrl('puzzle_qa_mine'), Response::HTTP_SEE_OTHER));
        }

        // A deleted question: back to the puzzle's section from wherever it was deleted (its own page, the modal, the
        // section) - Turbo follows the 303, never a page of a deleted question
        if ($entry->kind === PuzzleQaKind::Question) {
            return PuzzleQaResponder::private(new RedirectResponse($this->generateUrl('puzzle_detail', ['puzzleId' => $puzzleId]) . '#puzzle-qa', Response::HTTP_SEE_OTHER));
        }

        return $this->responder->changed($request, $puzzleId, $questionId, 'puzzle_qa.toast.deleted');
    }
}
