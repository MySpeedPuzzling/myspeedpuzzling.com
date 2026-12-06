<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who sees a collection. `Shared` ("Only people I choose") is for custom collections and the main collection only
 * (docs/features/collections/home-collection/README.md "Sharing with chosen people", D6) - the wishlist, unsolved,
 * solved and lend/borrow lists keep public / private (`Player::change…Visibility()` refuses it there).
 *
 * Every gate asks "public, or the owner, or a chosen viewer" through `Services\CollectionAccess` - never
 * `=== Private`, which would let a shared collection through to everybody.
 */
enum CollectionVisibility: string
{
    case Public = 'public';
    case Private = 'private';
    case Shared = 'shared';
}
