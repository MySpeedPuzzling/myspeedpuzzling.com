<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The add form's "It comes in one box with …" line as it opens (AddFormSameBox).
 */
readonly final class AddFormSameBoxState
{
    /**
     * @param null|PuzzleOverview $with The puzzle added before this one
     */
    public function __construct(
        public null|PuzzleOverview $with,
        public bool $checked,
    ) {
    }
}
