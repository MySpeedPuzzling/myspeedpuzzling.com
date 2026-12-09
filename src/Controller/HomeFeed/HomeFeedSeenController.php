<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Message\MarkFeedSeen;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\FeedCursor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The seen beacon (D20): sent when the player leaves Home after it was visible for 2 s, carrying the newest card they
 * saw (its cursor). Only ever forward; 204 for everybody (a guest's beacon is ignored).
 */
final class HomeFeedSeenController extends AbstractController
{
    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/seen', name: 'hub_feed_seen', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        if ($this->homeFeedFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $cursor = FeedCursor::tryFromString($request->request->getString('top'));

        if (
            $viewer !== null && $cursor !== null
            && $this->isCsrfTokenValid(HomeFeedSettingsChangeController::CSRF_TOKEN_ID, $request->request->getString('_token'))
        ) {
            $this->messageBus->dispatch(new MarkFeedSeen($viewer->playerId, $cursor->occurredAt));
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
