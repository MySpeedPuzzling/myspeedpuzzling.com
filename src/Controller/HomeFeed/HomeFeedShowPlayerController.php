<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Message\ShowFeedPlayer;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Show again" (Customize feed → Hidden players, by the list's position) and the Undo of "Hide %name%" (by the card's
 * feed_event id). No player id is ever posted.
 */
final class HomeFeedShowPlayerController extends AbstractController
{
    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/show', name: 'hub_feed_show_player', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->homeFeedFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(HomeFeedSettingsChangeController::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            $position = $request->request->get('position');
            $this->messageBus->dispatch(new ShowFeedPlayer(
                $viewer->playerId,
                is_string($position) && ctype_digit($position) ? (int) $position : null,
                $request->request->getString('event') !== '' ? $request->request->getString('event') : null,
            ));
        }

        if ($request->request->getBoolean('script')) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        return $this->redirectToRoute($request->request->getString('back') === 'settings' ? 'hub_feed_settings' : 'hub', status: Response::HTTP_SEE_OTHER);
    }
}
