<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use LogicException;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\CouldNotGenerateUniqueCode;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Exceptions\SolvingTimeAlreadySaved;
use SpeedPuzzling\Web\Exceptions\SolvingTimeIdReused;
use SpeedPuzzling\Web\Exceptions\SolvingTimeIdTaken;
use SpeedPuzzling\Web\Exceptions\TooManyPuzzlesToMarkSolved;
use SpeedPuzzling\Web\Message\AddPuzzleTracking;
use SpeedPuzzling\Web\Message\MarkPuzzlesSolved;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Like the multiscan batch handlers: everything is checked first - the player, every puzzle, secret puzzles (refused
 * from anybody before their reveal), the cap - and only then the add form's own relax handler runs per puzzle, inside
 * this message's one transaction (a rolled-back handler would otherwise leak through a later flush). The results are
 * `created_via = bulk`: NotifyWhenPuzzleSolved tells no follower. A date known only to its month or year is set right
 * after each result is created - AddPuzzleTrackingHandler stays as the add form uses it.
 */
#[AsMessageHandler]
readonly final class MarkPuzzlesSolvedHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private AddPuzzleTrackingHandler $addPuzzleTracking,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     * @throws TooManyPuzzlesToMarkSolved
     * @throws CouldNotGenerateUniqueCode
     * @throws CanNotAssembleEmptyGroup
     * @throws SolvingTimeAlreadySaved
     * @throws SolvingTimeIdTaken
     * @throws SolvingTimeIdReused
     */
    public function __invoke(MarkPuzzlesSolved $message): SelectedPuzzlesOutcome
    {
        $puzzleIds = array_values(array_unique($message->puzzleIds));

        if ($puzzleIds === []) {
            return new SelectedPuzzlesOutcome(changed: 0);
        }

        $player = $this->playerRepository->get($message->playerId);

        if ($player->userId === null) {
            throw new PlayerNotFound();
        }

        // Validate everything first, write afterwards
        foreach ($puzzleIds as $puzzleId) {
            // A secret competition puzzle takes nothing personal before its reveal - from anybody (SecretPuzzleAccess)
            $this->secretPuzzleAccess->assertWritableBy($puzzleId, $message->playerId);
            $this->puzzleRepository->get($puzzleId);
        }

        // Solved already (any finished result, solo or in a pair/team): skipped quietly, counted. Read fresh - the
        // request-scoped cache may hold statuses read before this batch
        $this->getUserPuzzleStatuses->reset();
        $statuses = $this->getUserPuzzleStatuses->byPlayerId($message->playerId);
        $toMark = array_values(array_filter($puzzleIds, static fn (string $puzzleId): bool => !$statuses->isSolved($puzzleId)));

        // The cap counts what would be written: "Select all" on a mostly solved collection is no reason to refuse
        if (count($toMark) > MarkPuzzlesSolved::MAX_PUZZLES) {
            throw new TooManyPuzzlesToMarkSolved(count($toMark));
        }

        $precision = $message->when === null ? DatePrecision::Day : $message->when->precision;

        foreach ($toMark as $puzzleId) {
            $trackingId = Uuid::uuid7();

            ($this->addPuzzleTracking)(new AddPuzzleTracking(
                trackingId: $trackingId,
                userId: $player->userId,
                puzzleId: $puzzleId,
                comment: null,
                finishedPuzzlesPhoto: null,
                groupPlayers: [],
                finishedAt: $message->when?->finishedAt,
                createdVia: SolvingTimeSource::Bulk,
            ));

            if ($precision !== DatePrecision::Day) {
                // The result just persisted - the entity manager hands out the same object, flushed or not
                $solvingTime = $this->puzzleSolvingTimeRepository->findById($trackingId)
                    ?? throw new LogicException('The result marked as solved was not found right after it was added.');
                $solvingTime->solveDayKnownOnlyTo($precision);
            }
        }

        $this->getUserPuzzleStatuses->reset();

        return new SelectedPuzzlesOutcome(changed: count($toMark), alreadyThere: count($puzzleIds) - count($toMark));
    }
}
