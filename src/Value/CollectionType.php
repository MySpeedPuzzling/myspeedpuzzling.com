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
    // Not offered anywhere yet (the doc's "Status", step 1c)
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

    /**
     * A result of the owner, or of a pair or team they are in, finishes a puzzle in it ("Done (To do, Ordered, Wishlist)" in the
     * doc, Services\ToDoItems).
     */
    public function finishesWhenSolved(): bool
    {
        return match ($this) {
            self::ToDo => true,
            self::Owned, self::Wishlist, self::Ordered, self::Practice, self::Sold, self::List => false,
        };
    }

    /**
     * Its puzzles are ones the player waits for: getting one - it comes into a collection of their own puzzles, whichever
     * way - finishes it here (Services\AwaitedPuzzles).
     */
    public function finishesWhenGotten(): bool
    {
        return match ($this) {
            self::Ordered, self::Wishlist => true,
            self::Owned, self::ToDo, self::Practice, self::Sold, self::List => false,
        };
    }

    /**
     * Its puzzles are on their way: the card offers "It arrived", which puts the puzzle into a collection of the player's
     * own puzzles (ReceiveOrderedPuzzle).
     */
    public function canArrive(): bool
    {
        return match ($this) {
            self::Ordered => true,
            self::Owned, self::Wishlist, self::ToDo, self::Practice, self::Sold, self::List => false,
        };
    }

    /**
     * A finished puzzle leaves the list but stays in its owner-only "Done" section (OpenCollectionItem). A type that
     * does not keep one shows every item, also one finished while the collection was of another type.
     */
    public function keepsDone(): bool
    {
        return $this->finishesWhenSolved() || $this->finishesWhenGotten();
    }

    /**
     * The words of its "Done" section, `collections.done.*.<this>`: Done, Arrived, Got it.
     */
    public function doneTexts(): string
    {
        return match ($this) {
            self::Ordered => 'arrived',
            self::Wishlist => 'gotten',
            self::ToDo, self::Owned, self::Practice, self::Sold, self::List => 'solved',
        };
    }

    /**
     * @param callable(self): bool $does one of the methods above, e.g. `CollectionType::which(fn ($type) => $type->canArrive())`
     * @return list<self>
     */
    public static function which(callable $does): array
    {
        return array_values(array_filter(self::cases(), $does));
    }

    /**
     * Its cards tell the owner their best time and attempts.
     */
    public function showsPractice(): bool
    {
        return match ($this) {
            self::Practice => true,
            self::Owned, self::Wishlist, self::Ordered, self::ToDo, self::Sold, self::List => false,
        };
    }

    /**
     * Offered as the place for a puzzle the player just sold, swapped or gave away.
     */
    public function takesSoldPuzzles(): bool
    {
        return match ($this) {
            self::Sold => true,
            self::Owned, self::Wishlist, self::Ordered, self::ToDo, self::Practice, self::List => false,
        };
    }
}
