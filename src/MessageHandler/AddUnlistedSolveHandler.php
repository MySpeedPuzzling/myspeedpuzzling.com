<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UnlistedResult;
use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNotFound;
use SpeedPuzzling\Web\Message\AddUnlistedSolve;
use SpeedPuzzling\Web\Repository\UnlistedPuzzleRepository;
use SpeedPuzzling\Web\Services\DataImport\ImportRowAdder;
use SpeedPuzzling\Web\Services\DataImport\ImportWriteLock;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolveOutcome;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Writes one row of `unlisted_result` without a file's row (docs/features/data-import/unlisted-puzzles.md "A solve by hand").
 * Nothing else: no result of the profile, no event, no notification - it counts nowhere until the puzzle is matched.
 *
 * Under the player's import lock, like every writer of these tables: what is read here holds when it is committed.
 */
#[AsMessageHandler]
readonly final class AddUnlistedSolveHandler
{
    public function __construct(
        private UnlistedPuzzleRepository $unlistedRepository,
        private ImportWriteLock $lock,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws UnlistedPuzzleNotFound
     */
    public function __invoke(AddUnlistedSolve $message): UnlistedSolveOutcome
    {
        $this->lock->lockUntilCommit($message->playerId);
        $unlistedPuzzle = $this->unlistedRepository->getOwnedBy($message->unlistedPuzzleId, $message->playerId);

        if ($this->unlistedRepository->workingPairingOf($unlistedPuzzle) !== null) {
            return UnlistedSolveOutcome::AtWork;
        }

        if ($unlistedPuzzle->pairedPuzzleId !== null) {
            return UnlistedSolveOutcome::Matched;
        }

        $solve = $message->solve;
        // Guests, every one of them: no name becomes a registered player by a "#" in front of it
        $people = ImportRowAdder::people($solve->people);
        $type = PuzzlingType::fromPuzzlersCount(count($people) + 1);
        $sentBefore = $this->unlistedRepository->findResult($message->resultId->toString());
        $equal = $this->unlistedRepository->equalResultOf($unlistedPuzzle, $solve->day, $solve->seconds, $type);

        if ($equal !== null) {
            // The form sent again after it went through (a double tap, a lost answer)
            return $equal === $sentBefore ? UnlistedSolveOutcome::Done : UnlistedSolveOutcome::AlreadyThere;
        }

        // Sent again with another solve in it (Back): that one is new, and neither is lost
        $resultId = $sentBefore === null ? $message->resultId : Uuid::uuid7();

        $this->unlistedRepository->saveResult(new UnlistedResult(
            id: $resultId,
            unlistedPuzzle: $unlistedPuzzle,
            player: $unlistedPuzzle->player,
            secondsToSolve: $solve->seconds,
            solvedOn: $solve->day,
            datePrecision: $solve->day === null ? null : DatePrecision::Day->value,
            puzzlingType: $type,
            people: $people,
            firstAttempt: $solve->firstTry,
            comment: $solve->comment,
            importRowId: null,
            sourceKey: UnlistedResult::byHandKey($resultId),
            rowNumber: 0,
            createdAt: $this->clock->now(),
        ));

        return UnlistedSolveOutcome::Done;
    }
}
