<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\LentPuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\MultiscanBatchRejected;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ReturnLentPuzzles;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\LoansReturning;
use SpeedPuzzling\Web\Value\MultiscanAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ReturnLentPuzzlesHandler
{
    public function __construct(
        private MultiscanBatchGuard $guard,
        private PlayerRepository $playerRepository,
        private LoansReturning $loansReturning,
    ) {
    }

    /**
     * @throws MultiscanBatchRejected
     * @throws PlayerNotFound
     * @throws LentPuzzleNotFound
     */
    public function __invoke(ReturnLentPuzzles $message): void
    {
        $this->playerRepository->get($message->actingPlayerId);

        $report = $this->guard->check(MultiscanAction::Return, $message->actingPlayerId, $message->puzzleIds);

        $this->loansReturning->return(
            array_map(static fn (string $puzzleId): string => $report->lentPuzzleIds[$puzzleId], $report->eligible),
            $message->actingPlayerId,
        );
    }
}
