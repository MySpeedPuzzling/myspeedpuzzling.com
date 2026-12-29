<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\LeaveModerationItem;
use SpeedPuzzling\Web\Message\RecordModerationPresence;
use SpeedPuzzling\Web\Query\GetModerationItemDecision;
use SpeedPuzzling\Web\Query\GetModerationPresence;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\DecidedMeanwhile;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EscalationSubject;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The heartbeat of an open review page (docs/features/moderation-presence.md, moderation_presence_controller.js): records
 * that the reviewer has the item open and answers with what the page shows above the review - who else has it open, or,
 * once somebody decided it, who did (then the page stops beating). `leave=1` = the page was left (sendBeacon).
 *
 * One route under each queue's own path, so the access_control rule that opens the queue to moderators opens this too.
 */
final class ModerationPresenceController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'moderation-presence';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetModerationItemDecision $getModerationItemDecision,
        private readonly GetModerationPresence $getModerationPresence,
        private readonly DecidedMeanwhile $decidedMeanwhile,
    ) {
    }

    #[Route(path: '/admin/puzzle-change-requests/{subjectId}/presence', name: 'admin_presence_change_request', methods: ['POST'], defaults: ['subject' => 'change_request'])]
    #[Route(path: '/admin/puzzle-merge-requests/{subjectId}/presence', name: 'admin_presence_merge_request', methods: ['POST'], defaults: ['subject' => 'merge_request'])]
    #[Route(path: '/admin/puzzle-approvals/{subjectId}/presence', name: 'admin_presence_puzzle_approval', methods: ['POST'], defaults: ['subject' => 'puzzle_approval'])]
    #[Route(path: '/admin/puzzle-boxes/{subjectId}/presence', name: 'admin_presence_puzzle_box', methods: ['POST'], defaults: ['subject' => 'puzzle_box'])]
    #[Route(path: '/admin/puzzle-boxes/change/{subjectId}/presence', name: 'admin_presence_puzzle_box_change', methods: ['POST'], defaults: ['subject' => 'puzzle_box_change'])]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $subject, string $subjectId): Response
    {
        if (Uuid::isValid($subjectId) === false) {
            throw new NotFoundHttpException();
        }

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $reviewer = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $moderationSubject = EscalationSubject::from($subject);
        $subjectId = strtolower($subjectId);

        if ($request->request->getBoolean('leave')) {
            $this->messageBus->dispatch(new LeaveModerationItem($moderationSubject, $subjectId, $reviewer->playerId));

            return new Response(null, Response::HTTP_NO_CONTENT);
        }

        // An item the reviewer cannot open (unknown, or kept secret by a competition) tells nothing about who has it open
        $decision = $this->getModerationItemDecision->of($moderationSubject, $subjectId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS))
            ?? throw new NotFoundHttpException();

        if ($decision->waiting === false) {
            $this->messageBus->dispatch(new LeaveModerationItem($moderationSubject, $subjectId, $reviewer->playerId));

            return $this->render('admin/_moderation_presence.html.twig', [
                'fragment' => true,
                'decided' => $this->decidedMeanwhile->sentence($decision, $reviewer->playerId),
            ]);
        }

        $this->messageBus->dispatch(new RecordModerationPresence($moderationSubject, $subjectId, $reviewer->playerId));

        return $this->render('admin/_moderation_presence.html.twig', [
            'fragment' => true,
            'others' => $this->getModerationPresence->othersOn($moderationSubject, $subjectId, $reviewer->playerId),
        ]);
    }
}
