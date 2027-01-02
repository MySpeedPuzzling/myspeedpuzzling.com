<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * "Who can see this puzzle?" of the add form as it opens (AddFormWhoSees).
 */
readonly final class AddFormWhoSeesState
{
    public function __construct(
        public bool $onlyMe,
        /** Saved with the time of a stopwatch and refused: the notice says it, and the page opens there */
        public bool $refused,
        /** The save form of a stopwatch: its time needs a puzzle of the database, so only "Puzzle to Collection" asks */
        public bool $forCollectionOnly,
    ) {
    }
}
