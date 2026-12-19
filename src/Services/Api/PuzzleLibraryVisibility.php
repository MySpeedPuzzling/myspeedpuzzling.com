<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Api;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Value\CollectionVisibility;

/**
 * Who may see which section of a player's puzzle library through the API -
 * the website's rule (PuzzleLibraryController and the list detail
 * controllers), in order: the owner always sees their own; a private profile
 * hides everything from anybody else (every /players/{id} endpoint zeroes a
 * private profile); otherwise the section's own visibility setting decides
 * (the wishlist, unsolved puzzles, lend/borrow list, solved puzzles and the
 * system collection each have one; the sell/swap list is always public).
 *
 * "Owner" is the player behind the token (ApiTokenOwner): a PAT owner or the
 * player of an authorization-code token - so they get their complete library
 * under /players/{their id} exactly as under /me. A client_credentials token
 * has no player and is never the owner.
 */
final readonly class PuzzleLibraryVisibility
{
    public function __construct(
        private ApiTokenOwner $tokenOwner,
        private CollectionAccess $collectionAccess,
    ) {
    }

    public function isOwnedByTokenOwner(PlayerProfile $owner): bool
    {
        return $this->tokenOwner->profile()?->playerId === $owner->playerId;
    }

    public function isVisibleToTokenOwner(PlayerProfile $owner, CollectionVisibility $sectionVisibility): bool
    {
        if ($this->isOwnedByTokenOwner($owner)) {
            return true;
        }

        if ($owner->isPrivate) {
            return false;
        }

        return $sectionVisibility === CollectionVisibility::Public;
    }

    /**
     * A collection - the main one (`$collectionId` null, visibility = the owner's puzzle-collection setting) or a
     * custom one: the owner always; a private profile hides it from anybody the profile does not reveal; then the
     * website's rule (CollectionAccess) - public, or shared with the token's player. Kept apart from
     * isVisibleToTokenOwner() so the four lists can never pick up "shared" semantics.
     */
    public function isCollectionVisibleToTokenOwner(PlayerProfile $owner, null|string $collectionId, CollectionVisibility $visibility): bool
    {
        if ($this->isOwnedByTokenOwner($owner)) {
            return true;
        }

        if ($owner->isPrivate) {
            return false;
        }

        // An organization's collection never gets here for anybody but its holder: it is listed to nobody else
        // (GetPlayerCollections, docs/features/collections/organization-collections.md O19)
        return $this->collectionAccess->canView($owner->playerId, $collectionId, $visibility, organizationId: null, organizationIsPublic: true);
    }

    /**
     * The visibility the API reports for a collection: the owner sees their own setting, "shared" included; anybody
     * else sees "public" or "private" only - a collection shared with them reads "private" (it is not public, and the
     * value set the field had before sharing existed stays closed for strict clients).
     */
    public function reportedCollectionVisibility(PlayerProfile $owner, CollectionVisibility $visibility): string
    {
        if ($this->isOwnedByTokenOwner($owner)) {
            return $visibility->value;
        }

        if ($owner->isPrivate || $visibility !== CollectionVisibility::Public) {
            return CollectionVisibility::Private->value;
        }

        return $visibility->value;
    }

    /**
     * The visibility the API reports for a section: the owner's setting, except
     * that a private profile is "private" throughout for everybody but the owner
     * - the setting would otherwise promise a public list the token cannot see.
     */
    public function reportedVisibility(PlayerProfile $owner, CollectionVisibility $sectionVisibility): string
    {
        if ($owner->isPrivate && $this->isOwnedByTokenOwner($owner) === false) {
            return CollectionVisibility::Private->value;
        }

        return $sectionVisibility->value;
    }
}
