<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Export;

use SpeedPuzzling\Web\Results\OfferedBox;

/**
 * The last columns of what was offered or sold (docs/features/data-export.md): a whole box, whose price the row has. The puzzle
 * columns before them are the first puzzle of the box that may be shown (OfferedPuzzle::sqlDescribedBy()). Empty on everything else.
 */
final class ExportableBox
{
    public const array COLUMNS = ['box_name', 'box_puzzles'];

    /**
     * @return array<string, null|string>
     */
    public static function toColumns(null|OfferedBox $box): array
    {
        return [
            'box_name' => $box?->name,
            'box_puzzles' => $box === null || $box->puzzles === [] ? null : implode('; ', $box->puzzleNames()),
        ];
    }
}
