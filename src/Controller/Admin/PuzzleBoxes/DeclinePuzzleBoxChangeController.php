<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\PuzzleBoxes;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestAlreadyDecided;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\DeclinePuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\DecidedMeanwhile;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Decline" of a suggested change of a box - the reason is what the player reads.
 */
final class DeclinePuzzleBoxChangeController extends AbstractController
{
    public const int REASON_MAX_LENGTH = 1000;

    public function __construct(
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly DecidedMeanwhile $decidedMeanwhile,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/admin/puzzle-boxes/change/{changeRequestId}/decline', name: 'admin_puzzle_box_change_decline', methods: ['POST'])]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $changeRequestId): Response
    {
        if (Uuid::isValid($changeRequestId) === false) {
            throw new PuzzleBoxChangeRequestNotFound();
        }

        if ($this->isCsrfTokenValid('puzzle-box-change', $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $moderatorId = ($this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException())->playerId;
        $return = ReturnUrl::tryFrom($request->request->getString('return'));
        $review = $this->redirectToRoute('admin_puzzle_box_change', ['changeRequestId' => $changeRequestId] + ($return !== null ? ['return' => (string) $return] : []), Response::HTTP_SEE_OTHER);
        $reason = trim($request->request->getString('reason'));

        if ($reason === '' || mb_strlen($reason) > self::REASON_MAX_LENGTH) {
            $this->addFlash('danger', $reason === ''
                ? 'Nothing was declined: say why, the player reads it.'
                : sprintf('Nothing was declined: the reason can have at most %d characters.', self::REASON_MAX_LENGTH));

            return $review;
        }

        try {
            $this->messageBus->dispatch(new DeclinePuzzleBoxChangeRequest($changeRequestId, $moderatorId, $reason));
        } catch (PuzzleBoxChangeRequestAlreadyDecided | PuzzleBoxNotFound) {
            $this->addFlash('warning', $this->decidedMeanwhile->sentenceFor(EscalationSubject::PuzzleBoxChange, $changeRequestId, $moderatorId, false) . ' Your answer was not saved.');

            return $review;
        } catch (ModerationItemWithTheTeam $exception) {
            $this->addFlash('warning', $exception->getMessage());

            return $review;
        } catch (PuzzleIsStillSecret) {
            $this->addFlash('warning', 'A competition keeps one of the puzzles secret - it waits for the reveal.');

            return $this->redirectToRoute('admin_puzzle_boxes', status: Response::HTTP_SEE_OTHER);
        }

        $this->addFlash('success', 'The suggestion is declined.');

        return $this->redirect((string) ($return ?? $this->generateUrl('admin_puzzle_boxes')), Response::HTTP_SEE_OTHER);
    }
}
