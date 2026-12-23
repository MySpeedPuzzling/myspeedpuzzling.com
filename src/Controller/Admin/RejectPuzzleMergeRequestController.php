<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Message\RejectPuzzleMergeRequest;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Exceptions\PuzzleMergeRequestAlreadyReviewed;
use SpeedPuzzling\Web\Services\DecidedMeanwhile;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\ModerationReturn;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

final class RejectPuzzleMergeRequestController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly TranslatorInterface $translator,
        private readonly DecidedMeanwhile $decidedMeanwhile,
    ) {
    }

    #[Route(
        path: '/admin/puzzle-merge-requests/{id}/reject',
        name: 'admin_reject_puzzle_merge_request',
        methods: ['POST'],
    )]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(
        Request $request,
        string $id,
    ): Response {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            throw $this->createAccessDeniedException();
        }

        $rejectionReason = $request->request->getString('rejection_reason');

        if ($rejectionReason === '') {
            $this->addFlash('danger', $this->translator->trans('admin.puzzle_merge_request.rejection_reason_required'));
            return $this->redirectToRoute('admin_puzzle_merge_request_detail', ['id' => $id] + ModerationReturn::fromRequest($request)->toQuery());
        }

        try {
            $this->messageBus->dispatch(
                new RejectPuzzleMergeRequest(
                    mergeRequestId: $id,
                    reviewerId: $player->playerId,
                    rejectionReason: $rejectionReason,
                ),
            );
        } catch (PuzzleMergeRequestAlreadyReviewed) {
            // Somebody decided it while this page was open - who, what and when
            $sentence = $this->decidedMeanwhile->sentenceFor(EscalationSubject::MergeRequest, $id, $player->playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS));
            $this->addFlash('warning', $sentence . ' Your rejection was not saved.');

            return $this->redirectToRoute('admin_puzzle_merge_request_detail', ['id' => $id] + ModerationReturn::fromRequest($request)->toQuery(), Response::HTTP_SEE_OTHER);
        } catch (ModerationItemWithTheTeam $exception) {
            // A moderator passed it to the team ("Not sure") - only an admin decides it now
            $this->addFlash('warning', $exception->getMessage());

            return $this->redirectToRoute('admin_puzzle_merge_request_detail', ['id' => $id] + ModerationReturn::fromRequest($request)->toQuery(), Response::HTTP_SEE_OTHER);
        }

        $this->addFlash('success', $this->translator->trans('admin.puzzle_merge_request.rejected'));

        return $this->redirect(ModerationReturn::fromRequest($request)->url ?? $this->generateUrl('admin_puzzle_merge_requests'));
    }
}
