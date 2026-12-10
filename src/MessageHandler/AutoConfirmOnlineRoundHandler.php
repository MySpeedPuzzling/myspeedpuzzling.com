<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\AutoConfirmOnlineRound;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAutoConfirmation;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The automatic confirmation's safety net (docs/features/online-competitions/join-link.md §3.2): every settled finish
 * of the round without a result yet becomes the official result (OnlineAutoConfirmation) - queued by
 * OnlineRoundEndSafetyNet. The organisers' open pages learn about it after the commit
 * (OnlineAutoConfirmationsLiveUpdates reads the returned refs).
 */
#[AsMessageHandler]
readonly final class AutoConfirmOnlineRoundHandler
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineAutoConfirmation $onlineAutoConfirmation,
    ) {
    }

    /**
     * @return list<string> the RoundEntryRef strings of the round entries whose result was written
     */
    public function __invoke(AutoConfirmOnlineRound $message): array
    {
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        if ($onlineRound === null || $onlineRound->round->competition->id->toString() !== strtolower($message->competitionId)) {
            return [];
        }

        return $this->onlineAutoConfirmation->confirmSettled($onlineRound);
    }
}
