<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Message\ChangeFeedSetting;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedActionResponder;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\FeedCardKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Stop asking me?" (docs/features/home-feed/phase-5-puzzle-qa.md "The feed card"): switches "Questions for you" off -
 * the very setting Customize feed and Edit profile show; nobody routes questions to the player any more. The row says
 * "Turned off · Customize feed" with Undo
 */
final class HomeFeedStopQuestionsController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private HomeFeedActionResponder $responder,
        readonly private PuzzleQaFeature $puzzleQaFeature,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/question/stop', name: 'hub_feed_stop_questions', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->puzzleQaFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $setting = 'kind:' . FeedCardKind::Questions->value;

        if ($this->isCsrfTokenValid(HomeFeedSettingsChangeController::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            $this->messageBus->dispatch(new ChangeFeedSetting($viewer->playerId, $setting, 'off'));
        }

        return $this->responder->respond($request, [
            'replace' => HomeFeedActionResponder::cardId($request),
            'replace_template' => 'home_feed/_beaten_off.html.twig',
            'undo' => ['setting' => $setting, 'value' => 'on'],
        ]);
    }
}
