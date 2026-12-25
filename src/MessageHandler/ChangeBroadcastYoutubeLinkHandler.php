<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\ChangeBroadcastYoutubeLink;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\StageRefusal;
use SpeedPuzzling\Web\Value\YoutubeVideoId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The YouTube stream of the Broadcast set or taken away (venue-parts.md §3 "As built: B"): one plain watch link is kept,
 * built from the video's id (YoutubeVideoId::watchUrl()) - whatever else the pasted link carried is dropped. Refused while
 * the Broadcast is off; an id that is no video id changes nothing (the caller says why). YouTube's verdict of the video
 * (`embeddable`, asked by the caller) is stored with it - OnlineStageSettings::youtubeStream() keeps a known one when the
 * same link comes again without one.
 */
#[AsMessageHandler]
readonly final class ChangeBroadcastYoutubeLinkHandler
{
    public function __construct(
        private OnlineStageSettingsRepository $settingsRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineStageRefused
     */
    public function __invoke(ChangeBroadcastYoutubeLink $message): void
    {
        $settings = $this->settingsRepository->ofCompetition($message->competitionId);

        if ($settings === null || $settings->broadcastEnabled === false) {
            throw new OnlineStageRefused(StageRefusal::BroadcastOff);
        }

        $video = $message->videoId === null ? null : YoutubeVideoId::fromLink('https://youtu.be/' . $message->videoId);

        if ($message->videoId !== null && $video === null) {
            return;
        }

        $settings->youtubeStream($video?->watchUrl(), $video === null ? null : $message->embeddable, $this->playerRepository->get($message->playerId), $this->clock->now());
    }
}
