<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultComments;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\ResultCommentNotEditable;
use SpeedPuzzling\Web\Message\EditResultComment;
use SpeedPuzzling\Web\Repository\ResultCommentRepository;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ResultCommentAnswer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ResultCommentText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Edit one's comment within 15 minutes (docs/features/home-feed/phase-4-comments.md "Edits and deletes"): GET = the
 * comment's body turned into the composer (its Turbo Frame), POST = saved and the thread streamed again. Anybody but the
 * author, or after the window: 404.
 */
final class EditResultCommentController extends AbstractController
{
    public const string FRAME_PREFIX = 'rc-body-';

    public function __construct(
        readonly private CommentsVisibility $commentsVisibility,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ResultCommentRepository $resultCommentRepository,
        readonly private MessageBusInterface $messageBus,
        readonly private ResultCommentAnswer $answer,
        readonly private ClockInterface $clock,
        readonly private RateLimiterFactoryInterface $commentEditPerPlayerLimiter,
    ) {
    }

    #[Route(
        path: '/{_locale}/result-comment/{commentId}/edit',
        name: 'result_comments_edit',
        requirements: ['commentId' => Requirement::UID_RFC4122],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $commentId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->commentsVisibility->forViewer() === false) {
            throw $this->createNotFoundException();
        }

        $comment = $this->resultCommentRepository->get($commentId);

        if ($comment->isWrittenBy($viewer->playerId) === false || $comment->isDeleted()) {
            throw new ResultCommentNotEditable();
        }

        // Cancel: the comment's text back in its frame - also once the window has passed while the form was open
        if ($request->isMethod('GET') && $request->query->getBoolean('cancel')) {
            return $this->fragment('result_comments/_body.html.twig', [
                'comment_id' => $comment->id->toString(),
                'content' => $comment->content,
            ]);
        }

        if ($comment->isEditableAt($this->clock->now()) === false) {
            throw new ResultCommentNotEditable();
        }

        $timeId = $comment->solvingTime->id->toString();

        if ($request->isMethod('GET')) {
            return $this->fragment('result_comments/_edit_form.html.twig', [
                'comment_id' => $comment->id->toString(),
                'content' => $comment->content,
                'time_id' => $timeId,
            ]);
        }

        $typed = $request->request->getString('text');

        if ($this->isCsrfTokenValid('result_comments', $request->request->getString('_token')) === false) {
            return $this->answer->respond($request, $timeId, null, 'result_comments.failed');
        }

        if (ResultCommentText::tryFrom($typed) === null) {
            return $this->refused($request, $comment->id->toString(), $timeId, $typed, ResultCommentText::isTooLong($typed) ? 'result_comments.too_long' : 'result_comments.empty', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->commentEditPerPlayerLimiter->create(strtolower($viewer->playerId))->consume()->isAccepted() === false) {
            return $this->refused($request, $comment->id->toString(), $timeId, $typed, 'result_comments.too_many', Response::HTTP_TOO_MANY_REQUESTS);
        }

        $this->messageBus->dispatch(new EditResultComment($comment->id->toString(), $viewer->playerId, $typed));

        return $this->answer->respond($request, $timeId, 'result_comments.saved');
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function fragment(string $template, array $parameters): Response
    {
        $response = $this->render($template, $parameters);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /**
     * A refused edit stays in its edit form, with the typed text and the message right under the field - never the
     * whole thread re-rendered (that would put the stored text back and the message under the new-comment composer)
     */
    private function refused(Request $request, string $commentId, string $timeId, string $typed, string $error, int $status): Response
    {
        if (str_contains((string) $request->headers->get('Accept'), 'text/vnd.turbo-stream.html') === false) {
            return $this->answer->respond($request, $timeId, null, $error, '', $status);
        }

        $response = $this->render('result_comments/_edit_refused.stream.html.twig', [
            'comment_id' => $commentId,
            'time_id' => $timeId,
            'content' => $typed,
            'error' => $error,
        ], new Response(status: $status));
        $response->headers->set('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
