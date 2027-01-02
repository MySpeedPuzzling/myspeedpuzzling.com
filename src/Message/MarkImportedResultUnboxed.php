<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Repair of one result an import saved without the "solved without the box" its row says (until 2027-01-01,
 * docs/features/data-import/writer.md). Answers with a MarkUnboxedOutcome.
 */
readonly final class MarkImportedResultUnboxed
{
    public function __construct(
        public string $solvingTimeId,
        public bool $dryRun = true,
    ) {
    }
}
