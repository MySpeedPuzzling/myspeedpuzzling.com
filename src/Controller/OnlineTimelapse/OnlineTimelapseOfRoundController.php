<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineTimelapse;

use SpeedPuzzling\Web\Exceptions\OnlineTimelapseVideoNotFound;
use SpeedPuzzling\Web\Query\GetOnlineTimelapseVideos;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where "Your time-lapse is ready" leads (the bell, the push): the signed-in player's newest video of that round
 */
final class OnlineTimelapseOfRoundController extends AbstractController
{
    // Any uuid (fixtures' ids are not of a version)
    private const string ID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(
        private readonly GetOnlineTimelapseVideos $getOnlineTimelapseVideos,
        private readonly OnlineTimelapseSettings $onlineTimelapseSettings,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/casosberne-video/kolo/{roundId}',
            'en' => '/en/time-lapse/round/{roundId}',
            'es' => '/es/time-lapse/round/{roundId}',
            'ja' => '/ja/time-lapse/round/{roundId}',
            'fr' => '/fr/time-lapse/round/{roundId}',
            'de' => '/de/time-lapse/round/{roundId}',
        ],
        name: 'online_timelapse_of_round',
        requirements: ['roundId' => self::ID],
        methods: ['GET'],
    )]
    public function __invoke(string $roundId): RedirectResponse
    {
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        $video = $playerId === null || $this->onlineTimelapseSettings->isOn() === false
            ? null
            : $this->getOnlineTimelapseVideos->ofPlayerInRound($playerId, $roundId);

        if ($video === null) {
            throw new OnlineTimelapseVideoNotFound();
        }

        return OnlineTimelapseWatchController::private($this->redirectToRoute('online_timelapse_watch', ['videoId' => $video->videoId]));
    }
}
