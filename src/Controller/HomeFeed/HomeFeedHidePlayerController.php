<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Message\HideFeedPlayer;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedActionResponder;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Hide %name% from my feed" (D8): a mute in the feed only, never a block. The card's feed_event id is posted, never a
 * player id. Undo in the toast or in Customize → Hidden players.
 */
final class HomeFeedHidePlayerController extends AbstractController
{
    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private HomeFeedActionResponder $responder,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/hide', name: 'hub_feed_hide_player', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->homeFeedFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $event = $request->request->getString('event');

        if ($this->isCsrfTokenValid(HomeFeedSettingsChangeController::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            $this->messageBus->dispatch(new HideFeedPlayer($viewer->playerId, $event));
        }

        return $this->responder->respond($request, [
            'remove' => HomeFeedActionResponder::cardId($request),
            'toast' => 'home_feed.toast.hidden',
            'toast_parameters' => ['%name%' => $request->request->getString('name')],
            'undo_show_player' => $event,
        ]);
    }
}
