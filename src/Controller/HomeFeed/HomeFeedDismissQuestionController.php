<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Message\DismissQuestionForYou;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedActionResponder;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Not now" on a question routed to the viewer (docs/features/home-feed/phase-5-puzzle-qa.md "The feed card"): the card
 * goes for good and its place asks inline "Stop asking me?" - the beat card's flow (D-beat); the stop is the existing
 * settings change of the kind "questions". The question stays answerable on its page.
 */
final class HomeFeedDismissQuestionController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PuzzleQaFeature $puzzleQaFeature,
        readonly private MessageBusInterface $messageBus,
        readonly private HomeFeedActionResponder $responder,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/question/dismiss', name: 'hub_feed_dismiss_question', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->puzzleQaFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(HomeFeedSettingsChangeController::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            $this->messageBus->dispatch(new DismissQuestionForYou($request->request->getString('question'), $viewer->playerId));
        }

        return $this->responder->respond($request, [
            'replace' => HomeFeedActionResponder::cardId($request),
            'replace_template' => 'home_feed/_question_ask_stop.html.twig',
        ]);
    }
}
