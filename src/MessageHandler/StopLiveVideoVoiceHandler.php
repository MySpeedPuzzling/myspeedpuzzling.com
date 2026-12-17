<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\StopLiveVideoVoice;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class StopLiveVideoVoiceHandler
{
    public function __construct(
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
    ) {
    }

    public function __invoke(StopLiveVideoVoice $message): void
    {
        $voice = $this->liveVideoVoiceRepository->of($message->scope, $message->customParticipantId);

        if ($voice !== null) {
            $this->liveVideoVoiceRepository->delete($voice);
        }
    }
}
