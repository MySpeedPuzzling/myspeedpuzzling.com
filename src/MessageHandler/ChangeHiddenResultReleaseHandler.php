<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\HiddenResultNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidHiddenUntil;
use SpeedPuzzling\Web\Message\ChangeHiddenResultRelease;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenReleaseMoment;
use SpeedPuzzling\Web\Services\HiddenResults\HiddenResultReleaseQueue;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChangeHiddenResultReleaseHandler
{
    public function __construct(
        private HiddenResultRepository $hiddenResultRepository,
        private HiddenReleaseMoment $releaseMoment,
        private HiddenResultReleaseQueue $releaseQueue,
    ) {
    }

    /**
     * @throws HiddenResultNotFound
     * @throws InvalidHiddenUntil
     */
    public function __invoke(ChangeHiddenResultRelease $message): void
    {
        $hiddenResult = $this->hiddenResultRepository->getTrackedBy($message->hiddenResultId, $message->playerId);

        [$hiddenUntil, $round] = $this->releaseMoment->confirm($message->hiddenUntil, $message->playerId);
        $hiddenResult->changeRelease($hiddenUntil, $round);

        // The new live message - every older one finds another release_at and is dropped
        $this->releaseQueue->queue($hiddenResult->id->toString(), $hiddenResult->releaseAt);
    }
}
