<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\DataImport\Reading;

use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Value\DataImport\ImportText;

/**
 * Reads one cell of a Copies column (docs/features/data-import/value-readers.md "Copies"): how many of the puzzle the
 * player keeps - a whole number from 1 to CollectionItem::MAX_COPIES, as "Your copy" takes it. `2`, `2.0` (a number
 * cell), `2x`, `x2`, `×2` are 2. Anything else - 0, a negative, a fraction, more than the maximum, a word - is null:
 * never a guess, the row says it could not be read (`copies_unreadable`). Pure, never throws.
 */
final readonly class CopiesReader
{
    public static function read(string $text): null|int
    {
        $plain = mb_strtolower(trim(ImportText::clean($text)));

        if (preg_match('/^(?:[x×]\s*)?(\d{1,3})(?:[.,]0+)?(?:\s*[x×])?$/u', $plain, $match) !== 1) {
            return null;
        }

        $copies = (int) $match[1];

        return $copies >= 1 && $copies <= CollectionItem::MAX_COPIES ? $copies : null;
    }
}
