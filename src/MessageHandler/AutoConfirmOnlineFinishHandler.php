<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAutoConfirmation;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One participant's settled finish becomes their official result by itself (docs/features/online-competitions/
 * join-link.md §3.2) - every check again under the event's participants lock (OnlineAutoConfirmation). A round that
 * left online timing, another event's round, a round switched to the review: nothing. The organisers' open pages
 * learn about it after the commit (OnlineAutoConfirmationsLiveUpdates reads the returned refs).
 */
#[AsMessageHandler]
readonly final class AutoConfirmOnlineFinishHandler
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineAutoConfirmation $onlineAutoConfirmation,
    ) {
    }

    /**
     * @return list<string> the RoundEntryRef strings of the round entries whose result was written
     */
    public function __invoke(AutoConfirmOnlineFinish $message): array
    {
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        if ($onlineRound === null || $onlineRound->round->competition->id->toString() !== strtolower($message->competitionId)) {
            return [];
        }

        return $this->onlineAutoConfirmation->confirmSettled($onlineRound, $message->participantId);
    }
}
