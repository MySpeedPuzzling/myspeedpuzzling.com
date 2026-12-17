<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * SettleToDoItems for puzzles of one player, handled at once: the To do page the player just marked puzzles as solved on
 * must be right when it loads again.
 */
readonly final class SettleToDoPuzzles
{
    /**
     * @param list<string> $puzzleIds
     */
    public function __construct(
        public string $playerId,
        public array $puzzleIds,
    ) {
    }
}
