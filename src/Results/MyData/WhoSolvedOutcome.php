<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\MyData;

use SpeedPuzzling\Web\Value\WhoSolvedSkip;

/**
 * What became of the results ticked for "Who solved these?" (ChangeWhoSolvedResults).
 */
readonly final class WhoSolvedOutcome
{
    public function __construct(
        /** @var list<string> ids of the results changed */
        public array $changedTimeIds,
        // Results that say exactly these people already
        public int $alreadySo,
        /** @var list<array{timeId: string, puzzleName: string, reason: WhoSolvedSkip}> */
        public array $skipped,
    ) {
    }

    public function changed(): int
    {
        return count($this->changedTimeIds);
    }
}
