<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\Escalations;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\ModerationItemNotEscalatable;
use SpeedPuzzling\Web\Message\EscalateModerationItem;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Security\SuspiciousResultsVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Not sure" (docs/features/moderation-escalation.md): a moderator passes an item of a review queue to the team, with
 * an optional note. One route under each queue's own path, so the access_control rule that opens the queue to
 * moderators opens this too; from then on only an admin decides the item.
 */
final class EscalateModerationItemController extends AbstractController
{
    public const int NOTE_MAX_LENGTH = 1000;

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(path: '/admin/puzzle-change-requests/{subjectId}/not-sure', name: 'admin_escalate_change_request', methods: ['POST'], defaults: ['subject' => 'change_request'])]
    #[Route(path: '/admin/puzzle-merge-requests/{subjectId}/not-sure', name: 'admin_escalate_merge_request', methods: ['POST'], defaults: ['subject' => 'merge_request'])]
    #[Route(path: '/admin/puzzle-approvals/{subjectId}/not-sure', name: 'admin_escalate_puzzle_approval', methods: ['POST'], defaults: ['subject' => 'puzzle_approval'])]
    #[Route(path: '/admin/puzzle-boxes/{subjectId}/not-sure', name: 'admin_escalate_puzzle_box', methods: ['POST'], defaults: ['subject' => 'puzzle_box'])]
    #[Route(path: '/admin/puzzle-boxes/change/{subjectId}/not-sure', name: 'admin_escalate_puzzle_box_change', methods: ['POST'], defaults: ['subject' => 'puzzle_box_change'])]
    #[Route(path: '/admin/time-verification/{subjectId}/not-sure', name: 'admin_escalate_time_case', methods: ['POST'], defaults: ['subject' => 'time_case'])]
    public function __invoke(Request $request, string $subject, string $subjectId): Response
    {
        $escalationSubject = EscalationSubject::from($subject);

        $this->denyAccessUnlessGranted($escalationSubject === EscalationSubject::TimeCase
            ? SuspiciousResultsVoter::REVIEW_SUSPICIOUS_TIMES
            : PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS);

        if (Uuid::isValid($subjectId) === false) {
            throw new NotFoundHttpException();
        }

        if ($this->isCsrfTokenValid('not-sure-' . strtolower($subjectId), $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $moderator = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $back = $this->back($request, $escalationSubject, $subjectId);
        $note = trim($request->request->getString('note'));

        if (mb_strlen($note) > self::NOTE_MAX_LENGTH) {
            $this->addFlash('danger', sprintf('The note can have at most %d characters - nothing was passed on.', self::NOTE_MAX_LENGTH));

            return $this->redirect($back, Response::HTTP_SEE_OTHER);
        }

        try {
            $this->messageBus->dispatch(new EscalateModerationItem(
                escalationId: Uuid::uuid7()->toString(),
                subject: $escalationSubject,
                subjectId: $subjectId,
                moderatorId: $moderator->playerId,
                note: $note !== '' ? $note : null,
            ));
        } catch (ModerationItemNotEscalatable $exception) {
            $this->addFlash('warning', 'Nothing was passed on: ' . lcfirst($exception->getMessage()));

            return $this->redirect($back, Response::HTTP_SEE_OTHER);
        }

        $this->addFlash('success', 'Passed to the team - thank you. An admin takes a closer look; you will find it under "Passed to the team".');

        return $this->redirect($back, Response::HTTP_SEE_OTHER);
    }

    private function back(Request $request, EscalationSubject $subject, string $subjectId): string
    {
        $returnUrl = ReturnUrl::tryFrom($request->request->getString('return'));

        if ($returnUrl !== null) {
            return (string) $returnUrl;
        }

        return match ($subject) {
            EscalationSubject::ChangeRequest => $this->generateUrl('admin_puzzle_change_request_detail', ['id' => $subjectId]),
            EscalationSubject::MergeRequest => $this->generateUrl('admin_puzzle_merge_request_detail', ['id' => $subjectId]),
            EscalationSubject::PuzzleApproval => $this->generateUrl('admin_puzzle_approval_detail', ['puzzleId' => $subjectId]),
            EscalationSubject::PuzzleBox => $this->generateUrl('admin_puzzle_boxes'),
            EscalationSubject::PuzzleBoxChange => $this->generateUrl('admin_puzzle_box_change', ['changeRequestId' => $subjectId]),
            EscalationSubject::TimeCase => $this->generateUrl('admin_time_verification'),
        };
    }
}
