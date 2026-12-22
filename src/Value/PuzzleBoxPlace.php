<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a moderator says about one puzzle of a box, in the order of the box (docs/features/multi-box/README.md).
 */
readonly final class PuzzleBoxPlace
{
    public null|string $label;

    public function __construct(
        public string $puzzleId,
        null|string $label = null,
        public bool $wholeAsOne = false,
    ) {
        $label = trim($label ?? '');
        $this->label = $label === '' ? null : $label;
    }
}
