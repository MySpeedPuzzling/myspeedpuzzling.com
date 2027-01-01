<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNotFound;
use SpeedPuzzling\Web\Message\EditUnlistedSolve;
use SpeedPuzzling\Web\Repository\UnlistedPuzzleRepository;
use SpeedPuzzling\Web\Services\DataImport\ImportRowAdder;
use SpeedPuzzling\Web\Services\DataImport\ImportWriteLock;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolveOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A solve typed by hand is changed (docs/features/data-import/unlisted-puzzles.md "A solve by hand"), also on a matched
 * puzzle where it stayed unlisted: with a date added, "Try to add the rest again" takes it.
 */
#[AsMessageHandler]
readonly final class EditUnlistedSolveHandler
{
    public function __construct(
        private UnlistedPuzzleRepository $unlistedRepository,
        private ImportWriteLock $lock,
    ) {
    }

    /**
     * @throws UnlistedPuzzleNotFound no such puzzle or solve, somebody else's, one a file said, or one that is a real result by now
     */
    public function __invoke(EditUnlistedSolve $message): UnlistedSolveOutcome
    {
        $this->lock->lockUntilCommit($message->playerId);
        $unlistedPuzzle = $this->unlistedRepository->getOwnedBy($message->unlistedPuzzleId, $message->playerId);
        $result = $this->unlistedRepository->getTypedByHand($unlistedPuzzle, $message->resultId);

        if ($this->unlistedRepository->workingPairingOf($unlistedPuzzle) !== null) {
            return UnlistedSolveOutcome::AtWork;
        }

        $solve = $message->solve;
        $people = ImportRowAdder::people($solve->people);
        $type = PuzzlingType::fromPuzzlersCount(count($people) + 1);

        if ($this->unlistedRepository->equalResultOf($unlistedPuzzle, $solve->day, $solve->seconds, $type, except: $result) !== null) {
            return UnlistedSolveOutcome::AlreadyThere;
        }

        $result->typedAnew($solve->seconds, $solve->day, $type, $people, $solve->firstTry, $solve->comment);

        return UnlistedSolveOutcome::Done;
    }
}
