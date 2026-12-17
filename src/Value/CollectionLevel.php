<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a chosen person may do with a collection shared with them (docs/features/collections/types-and-look.md "Adding
 * together"). Everything else about the collection stays with its owner at every level. Which level counts right now is
 * decided in one place: Services\CollectionAccess.
 */
enum CollectionLevel: string
{
    case See = 'see';
    /** Adds puzzles, removes what they added themselves */
    case Add = 'add';
    /** Adds puzzles, removes any */
    case Manage = 'manage';

    public function adds(): bool
    {
        return $this !== self::See;
    }

    public function removes(bool $addedByThem): bool
    {
        return $this === self::Manage || ($this === self::Add && $addedByThem);
    }
}
