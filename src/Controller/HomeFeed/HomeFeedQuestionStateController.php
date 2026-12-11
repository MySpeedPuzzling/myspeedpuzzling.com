<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Query\GetQuestionsForYou;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Which question cards on a held Home still need the viewer (docs/features/home-feed/phase-5-puzzle-qa.md "Answered or
 * retired - changed in place"): the apps keep Home's feed block through refreshes, so a card answered on another page is
 * swapped to its done state by feed_question_state_controller.js when Home is shown again. One statement, ≤ 2 ids.
 */
final class HomeFeedQuestionStateController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PuzzleQaFeature $puzzleQaFeature,
        readonly private GetQuestionsForYou $getQuestionsForYou,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/question/state', name: 'hub_feed_question_state', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->puzzleQaFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $ids = array_values(array_filter(explode(',', $request->query->getString('ids'))));

        $response = new JsonResponse(['open' => $this->getQuestionsForYou->stillOpen($viewer->playerId, $ids)]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
