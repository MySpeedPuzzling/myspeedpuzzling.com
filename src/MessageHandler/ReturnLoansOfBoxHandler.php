<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LentPuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ReturnLoansOfBox;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Services\LoansReturning;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ReturnLoansOfBoxHandler
{
    public function __construct(
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private LoansReturning $loansReturning,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws LentPuzzleNotFound one of them was returned or passed on meanwhile, or never was the player's: nothing changed
     */
    public function __invoke(ReturnLoansOfBox $message): void
    {
        // The request-scoped cache may hold statuses read before
        $this->getUserPuzzleStatuses->reset();
        $together = $this->getUserPuzzleStatuses->byPlayerId($message->actingPlayerId)->loansTogether[strtolower($message->lentPuzzleId)] ?? null;

        // Fewer or more than the button said: somebody returned one, passed it on or lent another
        if ($together === null || $together->count() !== $message->count) {
            throw new LentPuzzleNotFound();
        }

        $this->loansReturning->return($together->loanIds, $message->actingPlayerId);
    }
}
