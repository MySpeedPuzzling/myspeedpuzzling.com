<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A row of a list whose page may have only a part of its rows (Services\ListWindow)
 */
interface PuzzleListRow
{
    /**
     * What the row is called in the page and in what the page asks for: its puzzle, unless the puzzle may have two rows
     */
    public function rowKey(): string;
}
