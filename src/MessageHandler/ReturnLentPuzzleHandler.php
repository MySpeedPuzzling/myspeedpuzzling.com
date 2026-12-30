<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LentPuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ReturnLentPuzzle;
use SpeedPuzzling\Web\Services\LoansReturning;
use SpeedPuzzling\Web\Value\ClubLoanAsItWas;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ReturnLentPuzzleHandler
{
    public function __construct(
        private LoansReturning $loansReturning,
    ) {
    }

    /**
     * @return null|ClubLoanAsItWas what an organization's loan was, null = a player's own
     * @throws PlayerNotFound
     * @throws LentPuzzleNotFound
     */
    public function __invoke(ReturnLentPuzzle $message): null|ClubLoanAsItWas
    {
        return $this->loansReturning->return([$message->lentPuzzleId], $message->actingPlayerId)[0] ?? null;
    }
}
