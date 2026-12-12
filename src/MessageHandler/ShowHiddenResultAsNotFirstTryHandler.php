<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\HiddenResultNotFound;
use SpeedPuzzling\Web\Message\ShowHiddenResultAsNotFirstTry;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenResultReleaseQueue;
use SpeedPuzzling\Web\Value\HiddenResultFailure;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Only for a release refused because a first try was saved meanwhile: the row waits again without the tag, and its
 * delayed release is queued again (the caller tries to show it at once right after).
 */
#[AsMessageHandler]
readonly final class ShowHiddenResultAsNotFirstTryHandler
{
    public function __construct(
        private HiddenResultRepository $hiddenResultRepository,
        private HiddenResultReleaseQueue $releaseQueue,
    ) {
    }

    /**
     * @throws HiddenResultNotFound
     */
    public function __invoke(ShowHiddenResultAsNotFirstTry $message): void
    {
        $hiddenResult = $this->hiddenResultRepository->getTrackedBy($message->hiddenResultId, $message->playerId);

        if ($hiddenResult->failure !== HiddenResultFailure::FirstTryTaken) {
            return;
        }

        $hiddenResult->dropFirstTry();
        $this->releaseQueue->queue($hiddenResult->id->toString(), $hiddenResult->releaseAt);
    }
}
