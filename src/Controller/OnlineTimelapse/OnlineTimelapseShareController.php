<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineTimelapse;

use SpeedPuzzling\Web\Exceptions\OnlineTimelapseVideoNotFound;
use SpeedPuzzling\Web\Message\ShareOnlineTimelapseVideo;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseViewer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The owner's "Others can watch it" on the video's page (venue.md §5, §7) - a form with CSRF, back to the page
 */
final class OnlineTimelapseShareController extends AbstractController
{
    // Any uuid (fixtures' ids are not of a version)
    private const string ID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public const string CSRF_TOKEN_ID = 'online_timelapse_share';

    public function __construct(
        private readonly OnlineTimelapseViewer $onlineTimelapseViewer,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/casosberne-video/{videoId}/sdileni',
            'en' => '/en/time-lapse/{videoId}/share',
            'es' => '/es/time-lapse/{videoId}/share',
            'ja' => '/ja/time-lapse/{videoId}/share',
            'fr' => '/fr/time-lapse/{videoId}/share',
            'de' => '/de/time-lapse/{videoId}/share',
        ],
        name: 'online_timelapse_share',
        requirements: ['videoId' => self::ID],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $videoId): RedirectResponse
    {
        $video = $this->onlineTimelapseViewer->ownedBy($videoId, $this->retrieveLoggedUserProfile->getProfile()?->playerId);

        if ($video === null) {
            throw new OnlineTimelapseVideoNotFound();
        }

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            $this->messageBus->dispatch(new ShareOnlineTimelapseVideo(
                videoId: $video->videoId,
                participantId: $video->participantId,
                shared: $request->request->getBoolean('shared'),
            ));
        }

        return $this->redirectToRoute('online_timelapse_watch', ['videoId' => $video->videoId], RedirectResponse::HTTP_SEE_OTHER);
    }
}
