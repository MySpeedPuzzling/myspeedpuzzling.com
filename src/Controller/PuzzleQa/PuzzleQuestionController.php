<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleQa;

use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaResponder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * One question, its answers and the answer composer (docs/features/home-feed/phase-5-puzzle-qa.md "The question"): the
 * site modal on a wide screen (opened from the section, the list and the feed card), a page everywhere else - a phone,
 * the apps (pushed), a bell row, a push, a shared link. A guest reads an answered question anonymously, anything else
 * sends a guest to sign in (a shared link should lead somewhere).
 * The entry is found by its id; when the URL names another puzzle (a merged-away one in an old push) it answers a 302 (a merge is reversible) to
 * the question's current URL.
 */
final class PuzzleQuestionController extends AbstractController
{
    public function __construct(
        readonly private PuzzleQaFeature $puzzleQaFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleQa $getPuzzleQa,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzle/{puzzleId}/questions/{questionId}',
        name: 'puzzle_qa_question',
        requirements: ['puzzleId' => Requirement::UID_RFC4122, 'questionId' => Requirement::UID_RFC4122],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $puzzleId, string $questionId): Response
    {
        if ($this->puzzleQaFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null) {
            return $this->guest($request, $puzzleId, $questionId);
        }

        $page = $this->getPuzzleQa->question($questionId, $viewer->playerId);

        if ($page === null) {
            throw $this->createNotFoundException();
        }

        if (strtolower($puzzleId) !== $page->question->puzzleId) {
            // Temporary and never cached: a merge is reversible, a browser-cached 301 would loop after a revert
            return PuzzleQaResponder::private($this->redirectToRoute('puzzle_qa_question', ['puzzleId' => $page->question->puzzleId, 'questionId' => $page->question->id], Response::HTTP_FOUND));
        }

        $inModal = $request->headers->get('Turbo-Frame') === 'modal-frame';
        $response = $this->render($inModal ? 'puzzle_qa/question_modal.html.twig' : 'puzzle_qa/question.html.twig', [
            'page' => $page,
            'puzzle_id' => $page->question->puzzleId,
        ]);
        $response->setVary('Turbo-Frame', false);

        return PuzzleQaResponder::private($response);
    }

    /**
     * A guest reads an answered question anonymously ("As built: the guest view") - the same page for every guest. Any
     * other id (unknown, unanswered, deleted, a private asker, a closed puzzle) is the sign-in redirect it always was: it
     * tells a guest nothing about the question
     */
    private function guest(Request $request, string $puzzleId, string $questionId): Response
    {
        $page = $this->getPuzzleQa->guestQuestion($questionId);

        if ($page === null) {
            return $this->redirectToRoute('login', ['return' => (string) (ReturnUrl::tryFrom($request->getRequestUri()) ?? '')]);
        }

        if (strtolower($puzzleId) !== $page->question->puzzleId) {
            return PuzzleQaResponder::private($this->redirectToRoute('puzzle_qa_question', ['puzzleId' => $page->question->puzzleId, 'questionId' => $page->question->id], Response::HTTP_FOUND));
        }

        $inModal = $request->headers->get('Turbo-Frame') === 'modal-frame';
        $response = $this->render($inModal ? 'puzzle_qa/question_modal.html.twig' : 'puzzle_qa/question.html.twig', [
            'page' => $page,
            'guest' => true,
        ]);
        $response->setVary('Turbo-Frame', false);

        return PuzzleQaResponder::guest($response);
    }
}
