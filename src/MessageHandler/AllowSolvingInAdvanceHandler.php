<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Message\AllowSolvingInAdvance;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AllowSolvingInAdvanceHandler
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
    ) {
    }

    /**
     * @throws OnlineRoundNotFound
     */
    public function __invoke(AllowSolvingInAdvance $message): void
    {
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        if ($onlineRound === null || $onlineRound->round->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new OnlineRoundNotFound();
        }

        $onlineRound->changeAdvanceSolving(
            $message->access,
            $message->from === null ? null : new DateTimeImmutable($message->from),
            $message->limit,
            $message->afterDays,
        );
    }
}
