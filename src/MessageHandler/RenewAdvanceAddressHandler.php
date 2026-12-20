<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Message\RenewAdvanceAddress;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RenewAdvanceAddressHandler
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
    ) {
    }

    /**
     * @throws OnlineRoundNotFound
     */
    public function __invoke(RenewAdvanceAddress $message): void
    {
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        if ($onlineRound === null || $onlineRound->round->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new OnlineRoundNotFound();
        }

        $onlineRound->renewAdvanceAddress();
    }
}
