<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\LowerRaisedHand;
use SpeedPuzzling\Web\Repository\OnlineRaisedHandRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host's "Lower" (venue-parts.md §4 "Moderation", block 2) - a hand of another event is left alone. Logged.
 */
#[AsMessageHandler]
readonly final class LowerRaisedHandHandler
{
    public function __construct(
        private OnlineRaisedHandRepository $onlineRaisedHandRepository,
        private LoungeLog $loungeLog,
    ) {
    }

    public function __invoke(LowerRaisedHand $message): void
    {
        $hand = $this->onlineRaisedHandRepository->of($message->scope, $message->participantId);

        if ($hand === null || $hand->competition->id->toString() !== strtolower($message->competitionId)) {
            return;
        }

        $this->onlineRaisedHandRepository->delete($hand);
        $this->loungeLog->record($hand->competition, $hand->scope, OnlineModerationActionType::LowerHand, $message->hostPlayerId, $hand->participant);
    }
}
