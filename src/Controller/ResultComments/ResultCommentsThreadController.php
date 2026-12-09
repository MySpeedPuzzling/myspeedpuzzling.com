<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultComments;

use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ResultCommentsPage;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The thread of one result (docs/features/home-feed/phase-4-comments.md "Read model and endpoints"): "Show earlier
 * comments" (`?before=`, a Turbo Frame above the list), or a full page with the composer (a link without JS). Signed in
 * only - guests see the count on the result detail; 404 while comments are not shown to the viewer.
 */
final class ResultCommentsThreadController extends AbstractController
{
    public const string EARLIER_FRAME_PREFIX = 'rc-earlier-';

    public function __construct(
        readonly private CommentsVisibility $commentsVisibility,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ResultCommentsPage $resultCommentsPage,
        readonly private GetResultComments $getResultComments,
    ) {
    }

    #[Route(
        path: '/{_locale}/result/{timeId}/comments',
        name: 'result_comments_thread',
        requirements: ['timeId' => Requirement::UID_RFC4122],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $timeId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->commentsVisibility->forViewer() === false) {
            throw $this->createNotFoundException();
        }

        $page = $this->resultCommentsPage->forResult($timeId);

        if ($page === null) {
            throw $this->createNotFoundException();
        }

        $frame = (string) $request->headers->get('Turbo-Frame');
        $before = $request->query->getString('before');

        if (str_starts_with($frame, self::EARLIER_FRAME_PREFIX) && $before !== '') {
            $response = $this->render('result_comments/_earlier.html.twig', [
                'thread' => $this->getResultComments->thread($page['result']->timeId, $viewer->playerId, $before),
                'page' => $page,
            ]);
        } else {
            $response = $this->render('result_comments/thread.html.twig', [
                'page' => $page,
            ]);
        }

        $response->setVary('Turbo-Frame', false);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
