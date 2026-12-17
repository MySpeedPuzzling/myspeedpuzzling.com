<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a custom collection is for (docs/features/collections/types-and-look.md "Three rules for types"). The one place
 * that defines what each type does, as named methods - never `if ($type === …)` in a handler, a query or a template.
 *
 * The type always comes from the player, it is never guessed from the name; a collection nobody gave a type is `owned`.
 * The main collection has no row and no type: it always holds the player's own puzzles (OwnedCollectionItem).
 */
enum CollectionType: string
{
    // "My puzzles" - every collection from before the types
    case Owned = 'owned';
    // Not offered anywhere yet (decision 7 of the doc)
    case Wishlist = 'wishlist';
    case Ordered = 'ordered';
    case ToDo = 'to_do';
    case Practice = 'practice';
    case Sold = 'sold';
    case List = 'list';

    /**
     * Do the puzzles in it count as puzzles the player has at home? Asked through OwnedCollectionItem, which knows the
     * main collection too.
     */
    public function countsAsOwned(): bool
    {
        return match ($this) {
            self::Owned => true,
            self::Wishlist, self::Ordered, self::ToDo, self::Practice, self::Sold, self::List => false,
        };
    }
}
