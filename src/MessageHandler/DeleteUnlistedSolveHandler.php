<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNotFound;
use SpeedPuzzling\Web\Message\DeleteUnlistedSolve;
use SpeedPuzzling\Web\Repository\UnlistedPuzzleRepository;
use SpeedPuzzling\Web\Services\DataImport\ImportWriteLock;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolveOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A solve typed by hand goes, its puzzle stays (docs/features/data-import/unlisted-puzzles.md "A solve by hand").
 */
#[AsMessageHandler]
readonly final class DeleteUnlistedSolveHandler
{
    public function __construct(
        private UnlistedPuzzleRepository $unlistedRepository,
        private ImportWriteLock $lock,
    ) {
    }

    /**
     * @throws UnlistedPuzzleNotFound no such puzzle or solve, somebody else's, one a file said, or one that is a real result by now
     */
    public function __invoke(DeleteUnlistedSolve $message): UnlistedSolveOutcome
    {
        $this->lock->lockUntilCommit($message->playerId);
        $unlistedPuzzle = $this->unlistedRepository->getOwnedBy($message->unlistedPuzzleId, $message->playerId);
        $result = $this->unlistedRepository->getTypedByHand($unlistedPuzzle, $message->resultId);

        if ($this->unlistedRepository->workingPairingOf($unlistedPuzzle) !== null) {
            return UnlistedSolveOutcome::AtWork;
        }

        $this->unlistedRepository->deleteResult($result);

        return UnlistedSolveOutcome::Done;
    }
}
