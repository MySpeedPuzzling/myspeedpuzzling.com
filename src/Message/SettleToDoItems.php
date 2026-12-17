<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Results were added, changed or deleted: finish the puzzles on To do lists they solve, and open the ones they no longer
 * do (Services\ToDoItems). Queued - never worked out in the request that saves a result.
 */
readonly final class SettleToDoItems
{
    /**
     * @param list<string> $resultIds
     */
    public function __construct(
        public array $resultIds,
    ) {
    }
}
