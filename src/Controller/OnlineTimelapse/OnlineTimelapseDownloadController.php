<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineTimelapse;

use SpeedPuzzling\Web\Exceptions\OnlineTimelapseVideoNotFound;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseViewer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The owner's download of their time-lapse (venue.md §5): a fresh presigned link answered as an attachment - nobody else
 * downloads, also while others may watch it
 */
final class OnlineTimelapseDownloadController extends AbstractController
{
    // Any uuid (fixtures' ids are not of a version)
    private const string ID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        private readonly OnlineTimelapseViewer $onlineTimelapseViewer,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/casosberne-video/{videoId}/stahnout',
            'en' => '/en/time-lapse/{videoId}/download',
            'es' => '/es/time-lapse/{videoId}/download',
            'ja' => '/ja/time-lapse/{videoId}/download',
            'fr' => '/fr/time-lapse/{videoId}/download',
            'de' => '/de/time-lapse/{videoId}/download',
        ],
        name: 'online_timelapse_download',
        requirements: ['videoId' => self::ID],
        methods: ['GET'],
    )]
    public function __invoke(string $videoId): Response
    {
        $video = $this->onlineTimelapseViewer->ownedBy($videoId, $this->retrieveLoggedUserProfile->getProfile()?->playerId);
        $url = $video === null ? null : $this->onlineTimelapseViewer->downloadUrl($video);

        if ($url === null) {
            throw new OnlineTimelapseVideoNotFound();
        }

        return OnlineTimelapseWatchController::private(new RedirectResponse($url));
    }
}
