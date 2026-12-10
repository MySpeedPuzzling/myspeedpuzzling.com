<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Message\ChangeOnlineRoundJoining;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Whether the join link offers a round and until when (docs/features/online-competitions/join-link.md §3.4, D6). Only a
 * round of the authorised competition that uses online timing; never locked - an organiser may open a running round
 * (with `round_end`) or close one at any time. Nobody who joined is affected.
 */
#[AsMessageHandler]
readonly final class ChangeOnlineRoundJoiningHandler
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
    ) {
    }

    /**
     * @throws OnlineRoundNotFound
     */
    public function __invoke(ChangeOnlineRoundJoining $message): void
    {
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        if ($onlineRound === null || $onlineRound->round->competition->id->toString() !== $message->competitionId) {
            throw new OnlineRoundNotFound();
        }

        $onlineRound->changeJoining($message->joinOpen, $message->joinCloses);
    }
}
