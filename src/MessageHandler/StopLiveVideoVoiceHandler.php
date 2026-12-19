<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\StopLiveVideoVoice;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Somebody no longer heard (venue.md §2.2; the lounge's "Mute", venue-parts.md §4) - a host's mute is logged.
 */
#[AsMessageHandler]
readonly final class StopLiveVideoVoiceHandler
{
    public function __construct(
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
        private LoungeLog $loungeLog,
    ) {
    }

    public function __invoke(StopLiveVideoVoice $message): void
    {
        $voice = $this->liveVideoVoiceRepository->of($message->scope, $message->customParticipantId);

        if ($voice === null && $message->participantId !== null) {
            $voice = $this->liveVideoVoiceRepository->ofParticipant($message->scope, $message->participantId);
        }

        if ($voice === null) {
            return;
        }

        $this->liveVideoVoiceRepository->delete($voice);

        if ($message->hostPlayerId !== null) {
            $this->loungeLog->record($voice->competition, $voice->scope, OnlineModerationActionType::Mute, $message->hostPlayerId, $voice->participant);
        }
    }
}
