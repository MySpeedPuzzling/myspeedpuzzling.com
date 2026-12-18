<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineTimelapse;

use SpeedPuzzling\Web\Exceptions\OnlineTimelapseVideoNotFound;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseViewer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A time-lapse video (docs/features/online-competitions/venue.md §5 "Watching"): the owner watches, downloads and
 * decides whether others may watch it; anybody else watches it only while GetOnlineTimelapseVideos::watchableByOthers()
 * lets them - else the same 404 as for no video. The watch link inside is presigned for this answer only:
 * `private, no-store`, never indexed, no referrer to the store.
 */
final class OnlineTimelapseWatchController extends AbstractController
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
            'cs' => '/casosberne-video/{videoId}',
            'en' => '/en/time-lapse/{videoId}',
            'es' => '/es/time-lapse/{videoId}',
            'ja' => '/ja/time-lapse/{videoId}',
            'fr' => '/fr/time-lapse/{videoId}',
            'de' => '/de/time-lapse/{videoId}',
        ],
        name: 'online_timelapse_watch',
        requirements: ['videoId' => self::ID],
        methods: ['GET'],
    )]
    public function __invoke(string $videoId): Response
    {
        $viewerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $owned = $this->onlineTimelapseViewer->ownedBy($videoId, $viewerId);
        $video = $owned ?? $this->onlineTimelapseViewer->watchableByOthers($videoId, $viewerId);
        $watchUrl = $video === null ? null : $this->onlineTimelapseViewer->watchUrl($video);

        if ($video === null || ($owned === null && $watchUrl === null)) {
            throw new OnlineTimelapseVideoNotFound();
        }

        $response = $this->render('online_timelapse/watch.html.twig', [
            'video' => $video,
            'is_owner' => $owned !== null,
            'watch_url' => $watchUrl,
            'retention_days' => OnlineTimelapseViewer::retentionDays(),
        ]);

        return self::private($response);
    }

    /**
     * @template T of Response
     * @param T $response
     * @return T
     */
    public static function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }
}
