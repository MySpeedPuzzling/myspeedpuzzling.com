<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What "Set a field…" on selected collection puzzles did (SetCollectionItemsCustomValue) - the controller turns it
 * into the toast.
 */
readonly final class SetFieldOnSelectedOutcome
{
    public function __construct(
        // The items that hold the value now (overwriting: also those that held it already)
        public int $set,
        // "Only where empty": items that held a value for the field and were left as they are
        public int $alreadyHadValue = 0,
        // No longer in the collection (another tab moved them meanwhile)
        public int $skipped = 0,
    ) {
    }
}
