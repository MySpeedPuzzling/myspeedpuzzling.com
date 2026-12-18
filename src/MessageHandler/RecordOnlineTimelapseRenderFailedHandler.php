<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineTimelapseVideoNotFound;
use SpeedPuzzling\Web\Message\RecordOnlineTimelapseRenderFailed;
use SpeedPuzzling\Web\Repository\OnlineTimelapseVideoRepository;
use SpeedPuzzling\Web\Value\OnlineTimelapseVideoStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RecordOnlineTimelapseRenderFailedHandler
{
    public function __construct(
        private OnlineTimelapseVideoRepository $onlineTimelapseVideoRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordOnlineTimelapseRenderFailed $message): void
    {
        try {
            $video = $this->onlineTimelapseVideoRepository->get($message->videoId);
        } catch (OnlineTimelapseVideoNotFound) {
            return;
        }

        if ($video->status !== OnlineTimelapseVideoStatus::Rendering || $video->isClaimedBy($message->claimToken) === false) {
            return;
        }

        $video->markFailed($message->reason, $this->clock->now());
    }
}
