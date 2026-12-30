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
        /** Saved with a result and refused: the notice says it, and the page opens there */
        public bool $refused,
    ) {
    }
}
