<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\PuzzleBoxes;

use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxAlreadyKnown;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\SuggestPuzzleBox;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\SubmittedPuzzleBox;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Same box" on another review (a new puzzle, a merge request): the puzzles' card, which leads back to that review.
 */
final class LinkPuzzlesOfOneBoxController extends AbstractController
{
    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/admin/puzzle-boxes/link', name: 'admin_link_puzzles_of_one_box', methods: ['POST'], priority: 1)]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request): Response
    {
        if ($this->isCsrfTokenValid('puzzle-box-link', $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $moderator = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $return = ReturnUrl::tryFrom($request->request->getString('return'));
        $back = (string) ($return ?? $this->generateUrl('admin_puzzle_boxes'));

        try {
            $suggestionId = $this->messageBus->dispatch(new SuggestPuzzleBox($moderator->playerId, SubmittedPuzzleBox::puzzleIds($request), asModerator: true))->last(HandledStamp::class)?->getResult();
        } catch (InvalidPuzzleBox | PuzzleBoxAlreadyKnown $exception) {
            $this->addFlash('warning', $exception->getMessage());

            return $this->redirect($back, Response::HTTP_SEE_OTHER);
        } catch (PuzzleNotFound | PuzzleIsStillSecret) {
            $this->addFlash('warning', 'One of the puzzles is not there any more - look again.');

            return $this->redirect($back, Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('admin_puzzle_box_card', array_filter([
            'suggestionId' => $suggestionId,
            'return' => $return !== null ? (string) $return : null,
            'merge_request' => $request->request->getString('merge_request') ?: null,
        ]), Response::HTTP_SEE_OTHER);
    }
}
