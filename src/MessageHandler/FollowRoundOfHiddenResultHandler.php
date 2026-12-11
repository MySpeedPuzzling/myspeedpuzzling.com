<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\FollowRoundOfHiddenResult;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenResultReleaseQueue;
use SpeedPuzzling\Web\Value\HiddenResultStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class FollowRoundOfHiddenResultHandler
{
    public function __construct(
        private HiddenResultRepository $hiddenResultRepository,
        private HiddenResultReleaseQueue $releaseQueue,
    ) {
    }

    public function __invoke(FollowRoundOfHiddenResult $message): void
    {
        $hiddenResult = $this->hiddenResultRepository->find($message->hiddenResultId);

        // Changed meanwhile (Change time queued its own message) or gone
        if (
            $hiddenResult === null
            || $hiddenResult->status !== HiddenResultStatus::Waiting
            || $hiddenResult->releaseAt->getTimestamp() !== $message->expectedReleaseAt->getTimestamp()
        ) {
            return;
        }

        $startsAt = ReleaseHiddenResultHandler::effectiveReleaseAt($hiddenResult);
        $hiddenResult->followRoundTo($startsAt);

        $this->releaseQueue->queue($hiddenResult->id->toString(), $hiddenResult->releaseAt);
    }
}
