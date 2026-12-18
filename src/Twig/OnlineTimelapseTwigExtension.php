<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetOnlineTimelapseVideos;
use SpeedPuzzling\Web\Results\OnlineTimelapseVideoView;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `online_timelapse_videos(roundId)` - the time-lapse videos of a round others may watch now (venue.md §5 "Watching",
 * round_results/_timelapse_videos.html.twig): an empty list and no statement while the time-lapse is off.
 */
final class OnlineTimelapseTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private OnlineTimelapseSettings $onlineTimelapseSettings,
        readonly private GetOnlineTimelapseVideos $getOnlineTimelapseVideos,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('online_timelapse_videos', $this->ofRound(...)),
        ];
    }

    /**
     * @return list<OnlineTimelapseVideoView>
     */
    public function ofRound(string $roundId): array
    {
        if ($this->onlineTimelapseSettings->isOn() === false) {
            return [];
        }

        return $this->getOnlineTimelapseVideos->sharedOfRound($roundId, $this->retrieveLoggedUserProfile->getProfile()?->playerId);
    }
}
