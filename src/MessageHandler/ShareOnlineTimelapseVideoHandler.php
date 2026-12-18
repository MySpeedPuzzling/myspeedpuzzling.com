<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineTimelapseVideoNotFound;
use SpeedPuzzling\Web\Message\ShareOnlineTimelapseVideo;
use SpeedPuzzling\Web\Repository\OnlineTimelapseVideoRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ShareOnlineTimelapseVideoHandler
{
    public function __construct(
        private OnlineTimelapseVideoRepository $onlineTimelapseVideoRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineTimelapseVideoNotFound not this participant's video, or not ready
     */
    public function __invoke(ShareOnlineTimelapseVideo $message): bool
    {
        $video = $this->onlineTimelapseVideoRepository->get($message->videoId);

        if (
            $video->isReady() === false
            || $video->onlineEntry->entry->participant->id->toString() !== strtolower($message->participantId)
        ) {
            throw new OnlineTimelapseVideoNotFound();
        }

        $video->share($message->shared, $this->clock->now());

        return $video->sharedAt !== null;
    }
}
