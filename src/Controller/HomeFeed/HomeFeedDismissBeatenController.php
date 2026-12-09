<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Message\DismissBeatenTime;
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
 * Dismiss on "Someone was faster than you" (D-beat): the card goes for good and its place asks inline "Stop showing
 * these?" - Stop showing switches the Customize setting off, Keep only closes the row. No confirm(), no native alert.
 */
final class HomeFeedDismissBeatenController extends AbstractController
{
    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private HomeFeedActionResponder $responder,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/beaten/dismiss', name: 'hub_feed_dismiss_beaten', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->homeFeedFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(HomeFeedSettingsChangeController::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            $this->messageBus->dispatch(new DismissBeatenTime($viewer->playerId, $request->request->getString('event')));
        }

        return $this->responder->respond($request, [
            'replace' => HomeFeedActionResponder::cardId($request),
            'replace_template' => 'home_feed/_beaten_ask.html.twig',
        ]);
    }
}
