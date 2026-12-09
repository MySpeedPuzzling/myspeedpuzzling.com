<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultComments;

use SpeedPuzzling\Web\Exceptions\ResultCommentNotFound;
use SpeedPuzzling\Web\Message\DeleteResultComment;
use SpeedPuzzling\Web\Repository\ResultCommentRepository;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsFeature;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ResultCommentAnswer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Delete a comment (docs/features/home-feed/phase-4-comments.md "Edits and deletes"): the author - also while opted out
 * of comments, from "Your comments" (D-own-earlier: needs only the flag) - or a registered owner of the result (comments
 * shown to them). Anybody else: 404.
 */
final class DeleteResultCommentController extends AbstractController
{
    public function __construct(
        readonly private CommentsFeature $commentsFeature,
        readonly private CommentsVisibility $commentsVisibility,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ResultCommentRepository $resultCommentRepository,
        readonly private MessageBusInterface $messageBus,
        readonly private ResultCommentAnswer $answer,
    ) {
    }

    #[Route(
        path: '/{_locale}/result-comment/{commentId}/delete',
        name: 'result_comments_delete',
        requirements: ['commentId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $commentId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->commentsFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $comment = $this->resultCommentRepository->get($commentId);
        $isAuthor = $comment->isWrittenBy($viewer->playerId);

        // Owners act on what they see: only while comments are shown to them
        if ($isAuthor === false && $this->commentsVisibility->forViewer() === false) {
            throw new ResultCommentNotFound();
        }

        $timeId = $comment->solvingTime->id->toString();

        if ($this->isCsrfTokenValid('result_comments', $request->request->getString('_token')) === false) {
            return $this->answer->respond($request, $timeId, null, 'result_comments.failed');
        }

        $this->messageBus->dispatch(new DeleteResultComment($comment->id->toString(), $viewer->playerId));

        // From "Your comments": back there
        if ($request->request->getString('from') === 'mine') {
            $back = ReturnUrl::tryFrom($request->request->getString('return'));

            return $this->redirect($back !== null ? (string) $back : $this->generateUrl('result_comments_mine'), Response::HTTP_SEE_OTHER);
        }

        return $this->answer->respond($request, $timeId, 'result_comments.deleted');
    }
}
