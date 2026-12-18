<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\StopSpeaking;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Repository\OnlineRaisedHandRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The person's microphone closed and hand lowered in the lounge (venue-parts.md §4) - nothing open = nothing changes.
 * Answers whether anything changed.
 */
#[AsMessageHandler]
readonly final class StopSpeakingHandler
{
    public function __construct(
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
        private OnlineRaisedHandRepository $onlineRaisedHandRepository,
    ) {
    }

    public function __invoke(StopSpeaking $message): bool
    {
        $changed = false;
        $voice = $this->liveVideoVoiceRepository->ofParticipant(strtolower($message->scope), $message->participantId);

        if ($voice !== null && $voice->competition->id->toString() === strtolower($message->competitionId)) {
            $this->liveVideoVoiceRepository->delete($voice);
            $changed = true;
        }

        $hand = $this->onlineRaisedHandRepository->of($message->scope, $message->participantId);

        if ($hand !== null && $hand->competition->id->toString() === strtolower($message->competitionId)) {
            $this->onlineRaisedHandRepository->delete($hand);
            $changed = true;
        }

        return $changed;
    }
}
