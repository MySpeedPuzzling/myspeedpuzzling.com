<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultComments;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\ResultNotCommentable;
use SpeedPuzzling\Web\Message\AddResultComment;
use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ResultCommentAnswer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ResultCommentText;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Post a comment or a reply (docs/features/home-feed/phase-4-comments.md "Who may comment"). A result the viewer may not
 * comment on answers 404 like one they cannot see; an empty or too long text 422 with the message (the text kept); over
 * a rate limit 429 (logged `info`, never Sentry); muted players are told they can't comment right now.
 */
final class AddResultCommentController extends AbstractController
{
    public function __construct(
        readonly private CommentsVisibility $commentsVisibility,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetReactableResult $getReactableResult,
        readonly private PlayerRepository $playerRepository,
        readonly private MessageBusInterface $messageBus,
        readonly private ResultCommentAnswer $answer,
        readonly private ClockInterface $clock,
        readonly private LoggerInterface $logger,
        readonly private RateLimiterFactoryInterface $commentPerPlayerLimiter,
        readonly private RateLimiterFactoryInterface $commentPerPlayerDayLimiter,
        readonly private RateLimiterFactoryInterface $commentPerResultPlayerLimiter,
        readonly private RateLimiterFactoryInterface $commentPerResultOwnerLimiter,
    ) {
    }

    #[Route(
        path: '/{_locale}/result/{timeId}/comments',
        name: 'result_comments_add',
        requirements: ['timeId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $timeId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->commentsVisibility->forViewer() === false) {
            throw $this->createNotFoundException();
        }

        $result = $this->getReactableResult->forViewer([$timeId], $viewer->playerId)[strtolower($timeId)] ?? null;

        if ($result === null || $result->canBeCommentedOnBy($viewer->playerId) === false) {
            throw new ResultNotCommentable();
        }

        $typed = $request->request->getString('text');
        $parentId = $request->request->getString('parent');
        $parentId = $parentId !== '' && Uuid::isValid($parentId) ? $parentId : null;

        if ($this->isCsrfTokenValid('result_comments', $request->request->getString('_token')) === false) {
            return $this->answer->respond($request, $result->timeId, null, 'result_comments.failed', $typed, Response::HTTP_UNPROCESSABLE_ENTITY, $parentId);
        }

        if ($this->playerRepository->get($viewer->playerId)->isMessagingMuted($this->clock->now())) {
            return $this->answer->respond($request, $result->timeId, null, 'result_comments.muted', $typed, Response::HTTP_FORBIDDEN, $parentId);
        }

        $text = ResultCommentText::tryFrom($typed);

        if ($text === null) {
            $error = ResultCommentText::isTooLong($typed) ? 'result_comments.too_long' : 'result_comments.empty';

            return $this->answer->respond($request, $result->timeId, null, $error, $typed, Response::HTTP_UNPROCESSABLE_ENTITY, $parentId);
        }

        $playerKey = strtolower($viewer->playerId);
        $resultLimiter = $result->isOwnedBy($viewer->playerId) ? $this->commentPerResultOwnerLimiter : $this->commentPerResultPlayerLimiter;

        if (
            $this->commentPerPlayerLimiter->create($playerKey)->consume()->isAccepted() === false
            || $this->commentPerPlayerDayLimiter->create($playerKey)->consume()->isAccepted() === false
            || $resultLimiter->create($playerKey . '|' . $result->timeId)->consume()->isAccepted() === false
        ) {
            $this->logger->info('Result comment rate limit reached', ['player_id' => $viewer->playerId, 'time_id' => $result->timeId]);

            return $this->answer->respond($request, $result->timeId, null, 'result_comments.too_many', $typed, Response::HTTP_TOO_MANY_REQUESTS, $parentId);
        }

        try {
            $this->messageBus->dispatch(new AddResultComment(
                commentId: Uuid::uuid7()->toString(),
                playerId: $viewer->playerId,
                solvingTimeId: $result->timeId,
                parentId: $parentId,
                text: $text->value,
            ));
        } catch (HandlerFailedException $failed) {
            if ($failed->getPrevious() instanceof ResultNotCommentable) {
                throw new ResultNotCommentable();
            }

            throw $failed;
        }

        return $this->answer->respond($request, $result->timeId, 'result_comments.posted');
    }
}
