<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Message\ChangeFeedSetting;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedActionResponder;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\FeedCardKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Stop showing these" (D-beat): switches off "Someone beat my time" - the very switch Customize feed shows; the row
 * says "Turned off · Customize feed" with Undo
 */
final class HomeFeedStopBeatenController extends AbstractController
{
    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private HomeFeedActionResponder $responder,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/beaten/stop', name: 'hub_feed_stop_beaten', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->homeFeedFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $setting = 'kind:' . FeedCardKind::BeatYourTime->value;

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
