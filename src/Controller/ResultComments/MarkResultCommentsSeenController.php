<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultComments;

use SpeedPuzzling\Web\Message\MarkResultCommentsRead;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The thread's seen beacon (docs/features/home-feed/phase-4-comments.md "Unread mark"): sent by result_comments_controller.js
 * once the thread of a result with "N new" was in view for a second - the player's read mark moves to now and their bell
 * rows of the thread are read. Signed in and comments shown to the viewer, else 404; past that always the same empty
 * 204, whatever the result (unknown, not openable, not a participant: nothing written). Idempotent.
 */
final class MarkResultCommentsSeenController extends AbstractController
{
    public function __construct(
        readonly private CommentsVisibility $commentsVisibility,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: '/{_locale}/result/{timeId}/comments/seen',
        name: 'result_comments_seen',
        requirements: ['timeId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $timeId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->commentsVisibility->forViewer() === false) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid('result_comments', $request->request->getString('_token'))) {
            $this->messageBus->dispatch(new MarkResultCommentsRead($viewer->playerId, strtolower($timeId)));
        }

        $response = new Response('', Response::HTTP_NO_CONTENT);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
