# Sharing a collection with chosen people ("Only people I choose")

As built in stream S3 of the home collection (decision D6 in `README.md`). A collection - a custom collection or the
main collection - can be visible to its owner and a list of players the owner chose, nobody else.

## The rule (one place: `CollectionAccess`)

A collection is visible when:

1. it is **public**, or
2. the viewer is its **owner**, or
3. it is **shared** right now (`collection.visibility = 'shared'`, for the main collection
   `player.puzzle_collection_visibility = 'shared'`) **and** a `collection_viewer` row names the viewer **and**
   - no `user_block` stands between the two, in either direction, whoever wrote it, **and**
   - the owner's profile is public, or the viewer is on the owner's private profile allow list
     (`private_profile_viewer`).

Being chosen for a collection never reveals a private profile. The owner is told so on the sharing page (with a link
to "Who can see my profile"), and the people who cannot open it yet are marked "not on your profile list".

A row alone never grants anything: rows outlive a switch to public or private, so switching back to "Only people I
choose" brings the same people back. Blocks never delete rows either; unblocking restores the access.

`src/Services/CollectionAccess.php` (`ResetInterface`, memoised per request):
- `canView(ownerId, ?collectionId, visibility)` - for controllers and API providers. Public, guests and the owner
  cost no statement; the first shared collection a signed-in non-owner meets reads the viewer's whole shared-with-me
  set in one statement (index on `collection_viewer.viewer_id`).
- `sqlSharedCustomCollection(alias, viewer)`, `sqlSharedMainCollection(ownerAlias, viewer)`,
  `sqlViewerRowCounts(rowAlias, viewer)` - the same rule as SQL fragments for queries that list collections, with an
  explicit viewer expression (`GetBorrowCandidates` runs in a handler without a security token).
- `hasShownSharedCollection()` / `noteSharedCollectionShown()` - `SharedCollectionCacheSubscriber` (priority -910, the
  private profile subscriber's) answers `Cache-Control: private, no-store` whenever a request showed somebody a
  collection only the chosen may see.

**What a chosen person may do there** - see, add, manage - is decided in the same class (`canAdd()`, `canRemove()`,
`seesWhoAdded()`, `levelNow()` for handlers): `docs/features/collections/types-and-look.md` "Adding together". The main
collection is only ever seen.

## Where the rule is asked

| Surface | How |
|---|---|
| `collection_detail`, `system_collection_detail` | `canView()`; otherwise the "Private collection" page |
| Library overview (`puzzle_library`) | custom rows: `GetPlayerCollectionsWithCounts::byPlayerIdForViewer()` (fragment inside the existing statement); main card: `canView()` |
| `GetPlayerCollections::byPlayerIdForViewer()` | the same fragment |
| Borrow candidates (`GetBorrowCandidates`) | a shared main or custom collection counts for a chosen asker |
| API v1 library / collections / collection items | `PuzzleLibraryVisibility::isCollectionVisibleToTokenOwner()` (a private profile is still zeroed first) and `byPlayerIdForViewer()` |
| "Shared with you" on the viewer's own library | `GetCollectionsSharedWithViewer::forViewer()` - one statement, only on the own library |

The other four lists (wishlist, unsolved, solved, lend/borrow) have no sharing page: `Player::change*Visibility()`
refuses `Shared` (`ListCanNotBeShared`), their forms offer two choices only, and their gates are `!== Public` so a
stray value fails closed. (No CHECK constraint on those columns: that would be a schema change.)

So a chosen viewer sees the owner's solves on a shared collection ("Solved by Rodica", README "Owner tools", "Solved
by the owner") only while her Solved puzzles list is public to everybody - a shared collection never opens that list.

## API v1

- The owner sees `"shared"`; everybody else sees `"private"` for a shared collection they may open (the value never
  tells a viewer they were chosen, nor anybody else that a list exists).
- `CreateCollectionInput` / `UpdateCollectionInput` accept `"shared"` (`tryFrom()`): it is the owner's own choice, the
  gates know it, and the list of people is managed on the website. Anything unknown is still stored as private.
- `GET /players/{id}/collections` for the owner's own token now lists all their collections (it listed only public
  ones before) - additive, the token owner's own data.

## Writes

- `ShareCollectionWith(ownerId, ?collectionId, viewerId)`: the collection must be the owner's
  (`CollectionRepository::getOwnedBy()`, otherwise `CollectionNotFound` = 404); self and duplicates do nothing; at
  most `CollectionViewer::MAX_PER_COLLECTION` (200) per collection (`CollectionViewersLimitReached`). A block is
  deliberately not checked: a refusal would give an admin-imposed block away; the row is ignored while any block
  stands.
- `StopSharingCollectionWith(ownerId, ?collectionId, viewerId)`: removes the row if there is one. At once, with Undo (`PutCollectionViewerBack`, `docs/features/undo.md`).
- Switching away from Shared keeps the list (shown on the sharing page with a note that it counts only while the
  collection is "Only people I choose").

## UI

- **"Who can see <collection>"** - `collection_sharing` (`/{_locale}/who-can-see-collection/{collectionId|main}`, all 6 locales): status line
  (shared / public / private with a "Change who sees it" link), private-profile warning, the player-search picker,
  favourites as one-tap chips (`collection_sharing_add`, CSRF `collection-sharing`), the list with avatars and Remove
  (`collection_sharing_remove`), an empty state, the cap message. A chosen person private to the owner (found by
  their exact code) is a masked row - "Hidden Puzzler" + code, no name, picture, country or profile link
  (`GetCollectionViewers` selects `PrivateProfileAccess::sqlIsPrivate()`, galleries G3 review 2026-12-08,
  `PrivateProfileCanaryTest`). Adding to a custom collection needs an active
  membership (like the collection itself); the main collection is everybody's; removing never needs one.
- Reached from the visibility field ("Choose people…" under the select on the edit pages and modals), the "Shared with
  N" pill on the owner's collection page, and the owner's library card. Saving "Only people I choose" with nobody
  chosen yet (or from the sharing page's "Change who sees it") lands on the sharing page.
- Viewer side: "Shared with you" label on the collection page and the owner's library cards; a compact "Shared with
  you" section on the viewer's own library (owner avatar, collection name, count) - only when there is any. Not
  session-cached: a cached list would keep showing a revoked or blocked collection; the statement is an index lookup
  that finds nothing for nearly everybody.
- No notification when somebody is added (as the private profile allow list).

## Guards

`SharedCollectionCanaryTest` (guest, stranger, chosen, chosen-but-blocked both ways, owner, a private owner with and
without the viewer on the allow list, the row after a switch to private, the owner's other collection names; both
detail pages, the library, "Shared with you", API v1; `no-store`), `CollectionAccessTest` (rule, memo, reset +
resetter registration), `BlocklistCanaryTest` / `PrivateProfileCanaryTest` ("Shared with you"),
`BlocklistQueryCoverageTest` / `PrivateProfileQueryCoverageTest` (the new readers listed with reasons).
