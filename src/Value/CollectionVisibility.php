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

    /**
     * The order in which a form offers them, everywhere the same: from narrow to wide.
     *
     * @return list<self>
     */
    public static function choices(): array
    {
        return [self::Private, self::Shared, self::Public];
    }

    /**
     * Everybody / Only people I choose / Only me - the one set of words for the owner's collections and lists, where it
     * is chosen, under the page's title and in the library. An organization's collection has its own words.
     */
    public function translationKey(): string
    {
        return 'collections.form.visibility.' . $this->value;
    }
}
