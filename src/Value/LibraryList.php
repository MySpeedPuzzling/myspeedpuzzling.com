<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\PlayerProfile;

/**
 * A list of a player's library that is no collection and has a visibility of its own (Services\OpenLibraryList)
 */
enum LibraryList
{
    case Solved;
    case Unsolved;
    case Wishlist;

    public function visibilityOf(PlayerProfile $owner): CollectionVisibility
    {
        return match ($this) {
            self::Solved => $owner->solvedPuzzlesVisibility,
            self::Unsolved => $owner->unsolvedPuzzlesVisibility,
            self::Wishlist => $owner->wishListVisibility,
        };
    }
}
