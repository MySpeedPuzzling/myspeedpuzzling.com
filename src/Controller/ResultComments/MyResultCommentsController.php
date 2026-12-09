<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultComments;

use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Your comments" (docs/features/home-feed/phase-4-comments.md D-own-earlier): the player's own comments, newest first,
 * 30 a page, with Delete - whatever the opt-out says (it is one's own data, like the data download), so an author always
 * reaches their words. Needs only the FEED_COMMENTS flag.
 */
final class MyResultCommentsController extends AbstractController
{
    public function __construct(
        readonly private CommentsFeature $commentsFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetResultComments $getResultComments,
    ) {
    }

    #[Route(path: '/{_locale}/my-comments', name: 'result_comments_mine', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->commentsFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $offset = max(0, $request->query->getInt('offset'));
        $comments = $this->getResultComments->mine($viewer->playerId, $offset);

        $response = $this->render('result_comments/mine.html.twig', [
            'comments' => array_slice($comments, 0, GetResultComments::MINE_PAGE),
            'has_more' => count($comments) > GetResultComments::MINE_PAGE,
            'next_offset' => $offset + GetResultComments::MINE_PAGE,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
