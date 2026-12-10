<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Services\ResultSocial\ResultCommentAnswer;
use SpeedPuzzling\Web\Message\RemoveResultCommentByModerators;
use SpeedPuzzling\Web\Repository\ResultCommentRepository;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Remove" on a comment (docs/features/home-feed/phase-4-comments.md D-moderators: admins only in v1) - from the thread's
 * ⋯ (answers like a delete: the thread streamed again) or the moderation dashboard (back there). A report it came from
 * stays pending, as for photos.
 */
final class AdminRemoveResultCommentController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly ResultCommentRepository $resultCommentRepository,
        private readonly ResultCommentAnswer $answer,
    ) {
    }

    #[Route(
        path: '/admin/result-comment/{commentId}/remove',
        name: 'admin_remove_result_comment',
        requirements: ['commentId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    public function __invoke(Request $request, string $commentId): Response
    {
        $admin = $this->retrieveLoggedUserProfile->getProfile();

        if ($admin === null || !$this->isCsrfTokenValid('result_comments', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $comment = $this->resultCommentRepository->get($commentId);
        $reportId = $request->request->getString('report');

        $this->messageBus->dispatch(new RemoveResultCommentByModerators($comment->id->toString(), $admin->playerId, $reportId !== '' ? $reportId : null));

        if ($request->request->getString('from') === 'moderation') {
            $this->addFlash('success', 'Comment removed.');

            return $this->redirectToRoute('admin_moderation_dashboard', [
                'tab' => $request->request->getString('tab', 'pending'),
                '_fragment' => 'content-reports',
            ]);
        }

        return $this->answer->respond($request, $comment->solvingTime->id->toString(), 'result_comments.removed');
    }
}
