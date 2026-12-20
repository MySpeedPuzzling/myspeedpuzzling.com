<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * An import that was read before we knew its export is read again for its player
 * (docs/features/data-import/layouts.md "Read before we knew it"). It only prepares: nothing is added to the
 * player's profile - they look at it and tap "Add" themselves. Answers with a RereadImportOutcome.
 */
readonly final class RereadImport
{
    public function __construct(
        public string $importId,
    ) {
    }
}
