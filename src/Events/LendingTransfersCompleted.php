<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Events;

use SpeedPuzzling\Web\Value\LendingTransfer;

/**
 * Puzzles changed hands - one, or all of one save together: every listener looks up once and the save is written once.
 */
readonly final class LendingTransfersCompleted
{
    public function __construct(
        /** @var non-empty-list<LendingTransfer> */
        public array $transfers,
    ) {
    }
}
