<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What goes with the ticked puzzles when they leave (GetSelectedItemContents): how many of them hold something of the
 * player's, and which kinds of it there are at all.
 */
readonly final class SelectedItemContents
{
    public function __construct(
        public int $holding,
        public bool $comments,
        public bool $copies,
        public bool $photos,
        public bool $ownFields,
    ) {
    }
}
