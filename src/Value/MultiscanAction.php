<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The batch actions of the multiscan tray (docs/features/multiscan/README.md §4).
 * The value doubles as the `?action=` URL slug of the contextual entry points.
 */
enum MultiscanAction: string
{
    case AddToLibrary = 'add_to_library';
    case MoveToCollection = 'move_to_collection';
    case RemoveFromCollection = 'remove_from_collection';
    case AddToWishlist = 'add_to_wishlist';
    case Lend = 'lend';
    case Borrow = 'borrow';
    case Return = 'return';
    // A relax result each, one shared optional date (docs/features/collections/bulk-actions.md "Mark as solved")
    case MarkSolved = 'mark_solved';

    public function needsPerson(): bool
    {
        return $this === self::Lend || $this === self::Borrow;
    }

    /** The collection the puzzles go into (picker with "create a new one") */
    public function needsTargetCollection(): bool
    {
        return $this === self::AddToLibrary || $this === self::MoveToCollection;
    }

    /**
     * The one collection the puzzles leave (a "from" picker). Move needs none: each puzzle leaves the collection it is
     * in (MultiscanEligibility).
     */
    public function needsSourceCollection(): bool
    {
        return $this === self::RemoveFromCollection;
    }

    /** The shared "When?" of Mark as solved - optional: empty = no date */
    public function needsSolveDate(): bool
    {
        return $this === self::MarkSolved;
    }

    /** The bar's second row: what the action goes to or comes from, or when it happened */
    public function needsTarget(): bool
    {
        return $this->needsTargetCollection() || $this->needsSourceCollection() || $this->needsPerson() || $this->needsSolveDate();
    }

    /** A name of templates/_icon_named.html.twig */
    public function icon(): string
    {
        return match ($this) {
            self::AddToLibrary => 'bi-collection',
            self::MoveToCollection => 'bi-arrow-left-right',
            self::RemoveFromCollection => 'bi-folder-minus',
            self::AddToWishlist => 'wish',
            self::Lend => 'bi-box-arrow-up-right',
            self::Borrow => 'bi-box-arrow-in-down-left',
            self::Return => 'bi-box-arrow-in-left',
            self::MarkSolved => 'bi-check2-circle',
        };
    }
}
