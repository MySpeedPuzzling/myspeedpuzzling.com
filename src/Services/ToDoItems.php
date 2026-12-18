<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Query\GetSolvesOfPuzzles;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Results\SolveOfPuzzle;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\ToDoRule;

/**
 * Brings the To do lists to what the results say (docs/features/collections/types-and-look.md "Done (To do, Ordered, Wishlist)").
 *
 * It never reacts to what happened to a result - it looks at the solves there are now and decides every item anew: one
 * that a solve finishes (ToDoRule) is done, one that was finished by a solve which is gone or does not count any more is
 * open again. So a result added, edited to another day, moved to another puzzle, deleted, merged with its puzzle, claimed
 * or saved twice all take the same way, in any order and any number of times.
 *
 * What the player marked done by hand stays done, whatever the results say.
 */
readonly final class ToDoItems
{
    public function __construct(
        private CollectionItemRepository $collectionItemRepository,
        private PuzzleSolvingTimeRepository $solvingTimeRepository,
        private GetSolvesOfPuzzles $getSolvesOfPuzzles,
        private ClockInterface $clock,
    ) {
    }

    /**
     * After results were added, changed or deleted: the items they finished, and the items of their puzzles on the To do
     * lists of everybody who has a part in them.
     *
     * @param list<string> $resultIds a deleted one too
     */
    public function settleResults(array $resultIds): void
    {
        $resultIds = array_values(array_unique(array_filter($resultIds, Uuid::isValid(...))));
        $items = $this->collectionItemRepository->findFinishedByResults($resultIds);
        /** @var array<string, array<string, true>> $puzzlesOf */
        $puzzlesOf = [];

        foreach ($this->solvingTimeRepository->findByIds($resultIds) as $result) {
            foreach ($result->memberPlayerIds() as $playerId) {
                $puzzlesOf[$playerId][$result->puzzle->id->toString()] = true;
            }
        }

        foreach ($puzzlesOf as $playerId => $puzzleIds) {
            array_push($items, ...$this->onToDoListsOf($playerId, array_keys($puzzleIds)));
        }

        $this->settle($items);
    }

    /**
     * The same for puzzles of one player.
     *
     * @param list<string> $puzzleIds
     */
    public function settlePuzzles(string $playerId, array $puzzleIds): void
    {
        $puzzleIds = array_values(array_unique(array_filter($puzzleIds, Uuid::isValid(...))));

        $this->settle($this->onToDoListsOf($playerId, $puzzleIds));
    }

    /**
     * Every item of one list - switched to To do (SettleToDoList)
     */
    public function settleList(Collection $list): void
    {
        $this->settle(array_values($this->collectionItemRepository->findByCollectionAndPlayer($list, $list->player)));
    }

    /**
     * @param list<string> $puzzleIds
     * @return list<CollectionItem>
     */
    private function onToDoListsOf(string $playerId, array $puzzleIds): array
    {
        return $this->collectionItemRepository->findOnListsOfType(
            [$playerId],
            $puzzleIds,
            CollectionType::which(static fn (CollectionType $type): bool => $type->finishesWhenSolved()),
        );
    }

    /**
     * @param list<CollectionItem> $items
     */
    private function settle(array $items): void
    {
        /** @var array<string, array<string, CollectionItem>> $byPlayer */
        $byPlayer = [];

        foreach ($items as $item) {
            $byPlayer[$item->player->id->toString()][$item->id->toString()] = $item;
        }

        $now = $this->clock->now();

        foreach ($byPlayer as $playerId => $playersItems) {
            $puzzleIds = array_values(array_unique(array_map(static fn (CollectionItem $item): string => $item->puzzle->id->toString(), $playersItems)));
            $solves = $this->getSolvesOfPuzzles->ofPlayer($playerId, $puzzleIds);

            foreach ($playersItems as $item) {
                $solvesOfPuzzle = $solves[$item->puzzle->id->toString()] ?? [];

                // The result behind the owner's earlier Done is gone: as if it had never been, the puzzle was open on
                // their list all along - theirs, whoever added it once more
                if ($item->earlierDoneByResultId !== null && self::has($solvesOfPuzzle, $item->earlierDoneByResultId->toString()) === false) {
                    $item->becomeTheOwners();
                }

                // Marked done by hand
                if ($item->doneAt !== null && $item->doneByResultId === null) {
                    continue;
                }

                $solve = $this->finishing($item, $solvesOfPuzzle);

                if ($solve === null) {
                    if ($item->doneByResultId !== null) {
                        $item->resultNoLongerFinishes();
                    }

                    continue;
                }

                // Finished by this very solve already: nothing to write
                if ($item->doneByResultId?->toString() === $solve->resultId) {
                    continue;
                }

                if ($item->doneAt !== null || $item->collection?->type->finishesWhenSolved() === true) {
                    $item->finish($now, Uuid::fromString($solve->resultId));
                }
            }
        }
    }

    /**
     * @param list<SolveOfPuzzle> $solves
     */
    private static function has(array $solves, string $resultId): bool
    {
        return array_any($solves, static fn (SolveOfPuzzle $solve): bool => $solve->resultId === $resultId);
    }

    /**
     * The solve that finishes the item: the one that did already while it counts, else the first that does.
     *
     * @param list<SolveOfPuzzle> $solves
     */
    private function finishing(CollectionItem $item, array $solves): null|SolveOfPuzzle
    {
        $first = null;

        foreach ($solves as $solve) {
            if (ToDoRule::isFinishedBy($solve, $item->waitingSince(), $item->player->timezone) === false) {
                continue;
            }

            if ($solve->resultId === $item->doneByResultId?->toString()) {
                return $solve;
            }

            $first ??= $solve;
        }

        return $first;
    }
}
