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
     * Its open puzzles are wishes like those on the built-in wishlist: offers, who could lend them, "Ask to borrow", the
     * badge. Asked through WishedPuzzle, which knows the built-in wishlist too.
     */
    public function countsAsWished(): bool
    {
        return match ($this) {
            self::Wishlist => true,
            self::Owned, self::Ordered, self::ToDo, self::Practice, self::Sold, self::List => false,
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
     * What it wears until the member picks their own (CollectionLook)
     */
    public function defaultIcon(): CollectionIcon
    {
        return match ($this) {
            self::Owned => CollectionIcon::Collection,
            self::Wishlist => CollectionIcon::Heart,
            self::Ordered => CollectionIcon::Truck,
            self::ToDo => CollectionIcon::Flag,
            self::Practice => CollectionIcon::Stopwatch,
            self::Sold => CollectionIcon::Archive,
            self::List => CollectionIcon::CardList,
        };
    }

    public function defaultColor(): CollectionColor
    {
        return match ($this) {
            self::Owned => CollectionColor::Coral,
            self::Wishlist => CollectionColor::Pink,
            self::Ordered => CollectionColor::Teal,
            self::ToDo => CollectionColor::Indigo,
            self::Practice => CollectionColor::Gold,
            self::Sold => CollectionColor::Grey,
            self::List => CollectionColor::Blue,
        };
    }

    /**
     * May the player have its puzzles at hand? A list of puzzles they wish for, wait for or gave away does not offer
     * "Add to event…" (docs/features/collections/event-collections.md); To do, Practice and a plain list say nothing
     * about owning and keep it.
     */
    public function mayBeAtHand(): bool
    {
        return match ($this) {
            self::Owned, self::ToDo, self::Practice, self::List => true,
            self::Wishlist, self::Ordered, self::Sold => false,
        };
    }

    /**
     * Offered in the collection form and through API v1.
     *
     * @return list<self> in the form's order
     */
    public static function offered(): array
    {
        return [self::Owned, self::Wishlist, self::Ordered, self::ToDo, self::Practice, self::Sold, self::List];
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
