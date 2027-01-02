# Collection types, icon and colour, library page, adding together

Design of record. Decisions by Jan 2026-12-17. Event collections have their own doc: `event-collections.md`.
Delivery record: "Status" at the end - update it with every pull request.

## Why

Every custom collection counted as "puzzles I have at home" (Unsolved, Insights, Puzzle Picker, borrowing, badges). Members
also keep lists of puzzles they do **not** have. Production 2026-12-17 (read-only, sorted roughly by name): 495 custom
collections of 188 players, at least 22 hold sold or given-away puzzles (700) and 10 wanted or ordered ones (141).
10,907 puzzles of 152 players are *only* in a custom collection, so "I have them" must stay the default.

## Decisions

1. Seven types: My puzzles (default), Wishlist, Ordered, To do, Practice, Sold or given away, Just a list.
2. Icon and colour come from a fixed set (24 icons, 10 colours). No emoji, no free colours, no pictures.
3. Members may restyle their custom collections **and the main collection**; the other built-in lists keep their look.
4. The library page is compact: five working lists as tiles on top, then "My collections" = the main collection + the
   custom ones as one-line rows. Those rows can be reordered; the tiles can not.
5. "Who can see it?" of a new collection starts at "Only me". Picking "Only people I choose" shows the player search
   (multi-select, by name or #code) right in the form.
6. Each chosen person gets one of three levels: can see, can add, can manage ("Adding together").
7. Build order: types + look, the Wishlist type, library page, event collections, adding together. The Wishlist type first
   waited for a player's answer; Jan decided to build it (2026-12-17): it is for **a part of the wishlist shown to chosen
   people**.

## Three rules for types

1. **One place defines each type** - the enum `Value\CollectionType` with named methods (`countsAsOwned()`,
   `finishesWhenSolved()`, `canArrive()`, `showsPractice()`, `takesSoldPuzzles()`, default icon and colour). No
   `if ($type === …)` spread over handlers and templates: a later feature extends the type.
2. **The type always comes from the player.** It is never guessed from the name. Existing collections stay "My puzzles".
3. **Finished puzzles are kept, not deleted.** A solved puzzle leaves the To do list and an arrived one the Ordered list,
   but the item stays with its date under "Done", so "12 of 20 done" can be shown.

| Type (`value`) | Owned | What it does | When the puzzle is sold |
|---|---|---|---|
| My puzzles (`owned`) | yes | as every custom collection before | leaves (as before) |
| Wishlist (`wishlist`) | no | a wish like on the built-in wishlist: offers, "Ask to borrow"; done once you get it | stays |
| Ordered (`ordered`) | no | badge "Ordered" on the puzzle; "It arrived" puts it into a collection of own puzzles | stays |
| To do (`to_do`) | says nothing | done once you add a result | stays |
| Practice (`practice`) | says nothing | cards show your best time and attempts; stays after solving | stays |
| Sold or given away (`sold`) | no | offered as the place for a puzzle you sell | arrives, if wanted |
| Just a list (`list`) | no | nothing by itself | stays |

## "Owned" - one rule

An item counts as owned when its collection is the main one (`collection_id IS NULL`) or a collection of type `owned`. One
SQL fragment (and its PHP twin) is the only place that says so. **Every reader and writer of `collection_item` either
uses it or is listed with a reason** in a coverage test.

Not owned means:
- not in Unsolved, Insights (shelf, solo results, "hardest in your collection"), the Puzzle Picker's "my puzzles" (a
  chosen list can still be picked as its source), My data's own-puzzle totals, the AI export's owned rows;
- never a borrow candidate for others, whatever the visibility; never blocks the owner from asking to borrow;
- adding to it takes nothing off the built-in wishlist, and "Add to wishlist" stays available;
- selling or "I don't have it any more" / "Remove from all collections" leaves it alone;
- no copies stepper, copy photos, lend, sell, shelf labels on its page; what an item already holds is **kept** and comes
  back when the type is switched back;
- can not be the default collection; turning the default into another type falls back to the main collection;
- badges and search never say "in your collection" for it; the puzzle shows the list by its name.

The Insights fingerprint contains the type, so a changed type refreshes the cache. Moving an item from a list to an owned
collection = getting the puzzle (same effects as adding it, e.g. it leaves the wishlist).

**Switching a whole list to "My puzzles" takes nothing off the wishlist by itself** and finishes nothing on an Ordered
list: a switch can be a mistake, and switching back could not put the wishes back.

## Done (To do, Ordered, Wishlist)

- `collection_item.done_at` (null = open) and the id of the result that finished it (no FK).
- **To do:** finished by a result or a relax solve of the owner or of a team they are in, when the result's day is on or
  after the day the puzzle was added (so an import of old results, or a puzzle listed for a rematch, finishes nothing).
  Unfinished results do not count. It hangs on the domain events (`PuzzleSolved`, `PuzzleSolvingTimeModified`,
  `PuzzleSolvingTimeDeleted` - a relax solve records `PuzzleSolved` too); **the add-result handlers and the add form stay
  untouched.** A hidden result ("Don't show this result yet") is released through the normal add, so nothing happens
  before its release. Deleting the result or moving it to another puzzle opens the item
  again. The owner can also mark an item done or open by hand.
- **Ordered:** "It arrived" asks for the collection (the default preselected), adds the puzzle there like any add, and
  finishes the item. Adding the puzzle to an owned collection any other way finishes it too.
- **The Done section, its counts and the Practice facts are for the owner only** - the owner's solves may be private or
  hidden, and a shared list must not open them. Others see the open items.
- Adding a done puzzle again opens it.

As built (1b part A):

- **The results decide, not the event.** The event only queues `SettleToDoItems` (async), so nothing about a list can slow
  or break saving a result. `Services\ToDoItems` then looks at the solves there are now (`Query\GetSolvesOfPuzzles`) and
  decides every item of these puzzles anew: added, edited, moved, deleted, merged, reverted, twice or late - the same
  answer. An import queues one message for its batch (`ImportedResultsFollowUp`); "Mark as solved" on the list's own page
  settles at once (`SettleToDoPuzzles`), a failure there is logged and the results stay.
- **Which solve counts** is `Value\ToDoRule`: a day after the one the puzzle came onto the list; on that very day only a
  result written down after it did ("solved this morning, listed for a rematch" finishes nothing). No date = when it was
  written down. A month or a year known only = the same month or year. Days are the player's own (`player.timezone`); for an
  unknown zone a day of tolerance. A time waiting for verification is a solved puzzle all the same.
- `collection_item.open_since`: the moment the owner opened a finished item, or added it once more. Results count from
  there on, else the old result would finish it again at once. `added_at` stays what it was.
- `done_at` is when the item was finished on the list, not the day of the result. Finished by hand
  (`done_by_result_id` null) it stays so whatever the results say.
- **Open is one rule too**, `Value\OpenCollectionItem`: every listing and every count of a collection asks it, or the count
  would give the finished ones away. Only a list that keeps Done hides them - switched to another type, everything is
  simply in the list again.
- A list of awaited puzzles (`CollectionType::finishesWhenGotten()`: Ordered, Wishlist) finishes an item with
  `PuzzlesAddedToCollection` of any own collection (`FinishAwaitedWhenAddedToCollection`), an imported "owned" row too -
  undone with the import (`Services\AwaitedPuzzles`). "It arrived" for a puzzle that is at home already (a second copy)
  finishes the item and adds nothing. Without a membership it arrives in the main collection.
- Merged puzzles: finished on either = finished.
- Moved or copied into another To do list it starts open there.
- **A list switched to To do** (decided 2026-12-17) checks the results there are already, by the same rule: a result counts
  when it is dated on or after the day the puzzle came onto the list (`added_at`, or `open_since` where it was opened
  again). `EditCollectionHandler` queues `SettleToDoList` (async, after the commit) and the worker settles the whole list
  (`ToDoItems::settleList()`); nothing of it runs in the request. So a list switched to To do shows the October duo result
  as done at once. A puzzle *put onto* a To do list needs nothing: it comes onto the list now, so only later results can
  count, and those queue `SettleToDoItems` anyway. Switching away keeps `done_at`; switching back settles again.
  An item finished without a result - by hand, or "It arrived" on an Ordered list - stays done in the new type too, so
  an arrived puzzle of a list switched from Ordered to To do sits under "Done" until its owner opens it.
- `Component\Collections\DoneSection` checks the signed-in owner itself and is refreshed by every stream that changes the
  list. "Mark as done" is in a To do card's menu; Ordered has "It arrived" as a button; a Wishlist has no button of its
  own, its section is called "Got it" (`CollectionType::doneTexts()`).

### What it costs

Pinned by `CollectionOfATypeTest::testATypeCostsOneStatementWhateverTheSize` and the budgets of `NotifyWhenPuzzleSolvedTest`
and `CreateSolvingTimePredictionEndpointTest`:

- A page without a typed list runs no statement more than before. The page of a To do, Ordered, Wishlist or Practice list
  runs one more for its owner, however many puzzles are on it.
- Saving a result looks nothing up, it queues one async message. The worker then asks by index whether the players have
  the puzzle on a To do list.
- Only `done_by_result_id` got an index (the worker finds what a changed or deleted result had finished). The others are
  not needed: every list is read through `collection_item.player_id`.

Choices made where the design was silent (1b part A, accepted 2026-12-17): `done_at` is when the item was finished on the
list, not the result's day; on the day a puzzle was listed only a result written down after it counts; a month or year
known only compares the month or year; an unknown time zone gets a day of tolerance; "It arrived" for a puzzle at home
already finishes the item without a second copy; without a membership it arrives in the main collection; Practice costs a
statement only when "My times" is off (that display shows the times already); the sold dialog offers the Sold list
unticked; a list's puzzle can still be lent or sold from the puzzle's own page.

## What a list does not offer (as built, 1b part A)

- Copies, photos of a copy, lend, sell and shelf labels are not shown on the page of a list that does not count as owned -
  in the card's menu and in the selection bar - and refused: copies and photos in their handlers, lending and selling when
  asked from that page (`Services\OwnedListGuard`, 422), labels 404. From elsewhere (the puzzle's page) the owner can still
  lend or sell a puzzle that is on a list as before: the list says nothing about it.
- "Add to event…" (`event-collections.md`) is not offered on a list of puzzles the player does not have -
  `CollectionType::mayBeAtHand()` false: Wishlist, Ordered, Sold or given away - and refused (403) when asked from such a
  page (`AddSelectedPuzzlesToEventController`, the page's id travels as `from`). To do, Practice and Just a list keep it
  (decided 2026-12-17).
- "Your copy" is called "Details" there. What an item holds is kept, "Your copy" says nothing about it.
- The sold / swapped dialog offers the member's "Sold or given away" list, never ticked by itself; a list that is gone by
  then changes nothing about the sale.
- Practice: the owner's best time and number of attempts on each card, one statement for the whole list.

## The Wishlist type

The built-in wishlist stays everybody's one wishlist. A collection of this type is a part of it (or a separate one) that a
member names and shares, usually with "Only people I choose".

- **One rule "the player wishes for this puzzle"** = on the built-in wishlist, or an open item of a `wishlist` collection.
  Everything that asks it uses that rule: marketplace "On your wishlist" label and filter, offers and favorites who could
  lend, "Ask to borrow", the badge on a puzzle. A puzzle on both counts once. A coverage test as for "owned".
- A puzzle may be on both. Adding to or removing from one never changes the other. From the wishlist, "Add to collection…"
  puts ticked wishes into such a collection and they stay on the wishlist.
- Getting the puzzle (it lands in an owned collection) finishes the item like "It arrived" does for Ordered: kept under
  "Done" ("Got it"), for the owner only. The built-in wishlist keeps its own remove switch.
- Others who may see the collection see the open wishes, never the owner's offers, borrow asks or Done.

As built (1c):

- The rule is `Value\WishedPuzzle::condition($player, $puzzle)`, one `EXISTS` over a `UNION ALL` of the two places, its PHP
  twin `UserPuzzleStatuses::isWished()`. Two `EXISTS` joined by OR are the same answer but no semi join (marketplace filter
  94 ms instead of 3 ms on the large data set) - keep the form. `CollectionType::countsAsWished()` says which types.
- It asks about **the person looking**: the marketplace's label and filter, Home's feed (label and what a listing is shown
  for), `GetBorrowCandidates`, the ask sheet (`GetWishedPuzzles`), the badge. **What others are shown as a player's
  wishlist stays the built-in list** (its page, its visibility, API, counts, hearts and menus, export): a wish that is only
  on a private collection must not come out there. `WishlistReadersAreClassifiedTest` lists every file over
  `wish_list_item` with its reason.
- The owner's page shows what the wishlist page shows (`ResolveWishlistAvailability`, the partials of
  `templates/wishlist/`): offers, "Ships to you", favorites who have it, open asks, the filter chips, "Ask the fewest
  people". "Ask to borrow" stands first in the selection bar and is free - a lapsed member keeps their list and may ask
  from it. Three statements more, on this page and for its owner only. The banner's marketplace link shows all wishes, not
  only this list's.
- "Add to collection…" from the wishlist: a new collection is asked what is in it, starting at "Wishlist". The wishes stay,
  also those with "remove when added"; only a collection of own puzzles takes those off. The page is reloaded only then,
  else the toast keeps its "Open" link.
- The badge on a puzzle is the wishlist's own ("On wishlist"), not the list's name; on the list's own page it is not
  repeated on every card.
- Borrowing or solving a wished puzzle finishes nothing: the item is done when the puzzle gets into an own
  collection (there is no "mark as done" here, as in 1b part A).
- Tests: `WishlistCollectionTest` (owner, chosen person, marketplace, Home, neither list changes the other, cost),
  `WishedPuzzleTest` (SQL = PHP for every type), `SelectedListPuzzlesControllerTest` (from the wishlist into a new one).

## Look

- `collection.icon`, `collection.color`: enums, null = the type's default, so changing the type changes the look until the
  member picks their own. The main collection has no row: `player` carries its icon and colour next to its visibility.
- White icon on every colour ≥ 4.5:1 (a test computes it); the type is always written out as well.
- Shown on library rows, the collection page's header, every collection picker, the puzzle's badges, "Shared with you".
- A lapsed membership keeps the look; changing it needs a membership.

As built (1b part B):

- `Value\CollectionIcon` (24, value = the Bootstrap Icons name) and `Value\CollectionColor` (10, `hex()`); the type's
  default is `CollectionType::defaultIcon()` / `defaultColor()`; `Value\CollectionLook::of()` is what a collection wears.
  Coral of the mock-up (`#e0484b`, 4.04:1) failed white text: it is `#d23a3e` (4.6:1). `CollectionLookTest` computes the
  contrast of every colour.
- **What equals the type's default is stored as null** (`CollectionLook::stored()`, in `Collection::changeLook()` and
  `Player::changeMainCollectionLook()`), in one place for the web and the API: a radio can not be unchecked, so a radio
  left at (or put back to) the default keeps following the type. The form's script moves the icon and colour with the
  type until the member picks their own.
- The form (`collections/_form_fields.html.twig`, `collection_form_controller.js`): type cards in two columns (seven fit;
  `CollectionType::offered()`, Wishlist second), icon and colour as real radios with labels for
  screen readers, "Who can see it?" as three big marks one under the other (forms.md "Choices") starting at "Only me", the default switch only for "My puzzles", a
  preview card of the library. Create opens in the modal (`_create_modal.html.twig`, explicit `action`), the full pages
  stay for errors (422) and without JavaScript; the apps show it as a modal already (path configuration).
- **People in the same submit**: the player search of the sharing page (TomSelect + `player-search-autocomplete`) sits in
  a `<template>` and is drawn when "Only people I choose" is picked, so `ux-autocomplete` (lazy) loads only then; on a
  shared collection it is drawn at once with the chosen people (`Services\CollectionPeople::chosen()`, a private person as
  the sharing page's masked row - `PrivateProfileCanaryTest`). Saving adds and removes through `ShareCollectionWith` /
  `StopSharingCollectionWith`; **a form without the field changes nobody** (no JavaScript, a cached modal). The limit is
  a flash. No detour to the sharing page any more; it stays for the main collection and for lapsed members.
- Members only: type, icon, colour and people; a lapsed member's form keeps what is stored (extra fields are refused). The
  main collection's form (`edit_system_collection`) gets icon and colour.
- Where it shows: library cards (border colour + a small tile; built-in lists unchanged), the collection page's header
  (the type in words for others and for lists - to them the owner's "My puzzles" is "Owned puzzles"; no tile beside a page's title, `DESIGN.md`), every collection picker (`CollectionLook::pickerLooks()` from what
  the page read, drawn by `assets/tom_select_default_option.js`), "Shared with you", the puzzle's badges: **"Ordered"** for
  an open item of an Ordered list, every other list that is not owned **by its name** with its icon - never "In
  Collection" (`UserPuzzleStatuses::isOrdered()` / `listsOf()`, from the statuses statement already there).
- The owner of a custom collection of own puzzles sees "Counts as your puzzles · Change" under its header (members, no
  e-mail, no pop-up).
- API v1: `type`, `icon`, `color`, `color_hex` in every collection answer (the main collection: `owned` and its look);
  accepted on POST / PUT `/v1/me/collections` (PUT: left out = unchanged; the type's own icon or colour = follow the type
  again); anything unknown = 422 naming the allowed values (`Api\V1\CollectionLookValues`). The viewer
  rules of `sharing.md` are untouched.
- Export: collections get `type`, `icon`, `color`, items `done_at` - new columns, `FORMAT_VERSION` stays 1.
- The collection page's header is `_page_head.html.twig`: Add puzzle, Share (public), Edit, the rest behind ⋯; the "Display" menu
  stands above the list. An icon's width is fixed before the icon font arrives, so no button grows after the first paint
  (CLS 0.155 of 1b part A).

## Library page

- Tiles (two columns on phones, one where large letters leave no room for a whole "Wunschliste"): Lend & borrow, Sell & swap, Wishlist, Solved, Unsolved - name, icon, count; visibility
  and settings stay reachable from the list's own page and the tile's menu.
- Rows: icon, name, "type · who can see it · Default", count, ⋯ menu. Descriptions move to the collection's page.
- Order: `collection.position` / a position for the main collection on `player`. Never ordered = main first, then newest
  first. A new collection goes right under the main one until it is moved. The same order in visitors' view and in every
  collection picker.
- Reordering: handle on hover with a mouse; on touch and in the apps a "Reorder" button shows the handles (no drag by long
  press: it would fight scrolling, pull-to-refresh and the context menu). "Move up" / "Move down" in the ⋯ menu for
  keyboards and screen readers. Saves at once, in order; a failed save puts the rows back and says so
  (`photo_gallery_order_controller.js` is the precedent). Reordering is free: free players have one row, lapsed members
  keep theirs.
- Visitors and "Shared with you" get the same compact rows.
- One exception to "the same order in every picker" (Jan 2026-11-24, kept 2026-12-17): the pickers that **add** a puzzle
  list the member's default collection first, with its badge (`default-collection.md`); all others follow in the player's
  own order. Pickers that don't do that (Move, It arrived, filters) are in the plain library order.

As built (2026-12-17):

- **The rule is `Value\CollectionOrder`, nowhere else** (`CollectionOrderIsSaidOnceTest`): `sql()` is the ORDER BY of the
  three queries that list collections (library, pickers, export), `withMain()` puts the main collection - which has no
  row - at its place. `collection.position` and `player.main_collection_position`, both null until the first save. A
  collection without a position stands right under the main one, the newest first, so creating one writes nothing.
- **Saving**: `ReorderCollections` (the whole list, `main` for the main collection) from `ReorderCollectionsController`
  (`POST /{locale}/collections-order`, JSON). One set-based UPDATE for all collections, so 2 and 60 cost the same; only
  the player's own rows can match. An id deleted in another tab or of somebody else means nothing, a collection the page
  did not know goes where new ones go. Two tabs at once wait for each other (`IdLock`).
- **The page** (`puzzle_library.html.twig`, `templates/puzzle_library/`): tiles in two columns on phones (the first one
  takes the whole row when their number is odd), three in a row from 992 px (five beside each
  other broke the names on a tablet; of five the first one takes two places, four stand two and two), five from 1280 px; rows in one white card on phones, in two
  (992 px) and three (1280 px) columns of small cards that read **from the top down**, so "Move up" is up. From 576 to 991 px
  the card ends at 480 px, with "Reorder" and "Create collection" above it: the number of puzzles stands next to its name
  (`name-and-number-list`). The columns have no such end: they are narrow, so the number is near its name already, and one list
  would make the page two or three times as long for somebody with many collections. The name is one
  line, cut with "…"; the default collection shows "Default" instead of its type (it always holds own puzzles), a visitor
  sees the type only when it is not "My puzzles". On phones the web has the apps' toolbar (Add puzzle, Scan, ⋯). Create
  collection stands at "My collections" (and in ⋯ on phones).
- **`library_order_controller.js`**: SortableJS is loaded by the first mouse over the rows or the first "Reorder", never
  with the page. Only the handle starts a drag and only it has `touch-action: none` (and
  `data-native-prevent-pull-to-refresh` in the apps), so a finger anywhere else scrolls and pulls to refresh. One save at
  a time, always the newest order; a failed one puts the rows back - never under a finger that holds one - and says so in
  the site's toast, which moves nothing.
- **Near the edges** a held row scrolls the page: under the player's bar and above the iOS app's tab bar, measured, since
  SortableJS knows only the window's own edges (a finger would have to leave the list). While reordering, the strip
  beside the card belongs to its row, so a thumb that drifts off the card still moves it.
- Walked with real touches on 2026-12-17 in the iOS app (simulator, iOS 27.2) and the Android app (emulator, API 36):
  scrolling, pull-to-refresh beside the handles, swipe back with the handles shown and the autoscroll both ways. Not every
  drag landed - the two open observations are in `docs/TODO.md`.
- The API's collection lists and the library export are in the same order. `/me/collections` still leaves out an empty
  main collection.

## Adding together

- Three levels per chosen person (decided 2026-12-17), one enum on `collection_viewer`, default "Can see", picked next to
  each person on "Who can see":

  | Level | See | Add | Remove |
  |---|---|---|---|
  | Can see | yes | no | no |
  | Can add | yes | yes | what they added themselves |
  | Can manage | yes | yes | any puzzle |

- The name, description, type, look, visibility, the chosen people and deleting the collection stay with the **owner** at
  every level. So does the Done section ("Done" above).
- Custom collections only, the owner needs an active membership; the chosen person does not.
- The puzzle belongs to the **owner's** collection. `collection_item.added_by_id` (null = the owner) is shown as "Added by …"
  through the usual masking (blocked, private players).
- Access ends at once with a block, a removal or another visibility; what they added stays.
- One rule in `CollectionAccess` (`canAdd()`, `canRemove()`), never a second check.
- Outside the scope, a later step of its own: two people owning one puzzle together (it would count in both people's
  Unsolved, Insights, lending and selling). The feature request "Shared Collection (Owned with another person)" asks for
  it and stays open after this step.

As built, with the choices of step 4 (2026-12-17):

- **The rule.** `Value\CollectionLevel` (`see`, `add`, `manage`) on `collection_viewer.level`. The level that counts is
  worked out in one SQL fragment, `CollectionAccess::sqlLevel()`: the row counts (shared now, no block, the private
  profile's list), a custom collection, the owner's membership active (`Value\ActiveMembership`) - else it is "Can see".
  Pages and the API ask `canAdd()` / `canRemove()` (the viewer's set, read once per request); handlers ask `levelNow()`
  for the player the message names, so a right taken away while the page was open is refused.
- **Messages of their own**: `AddPuzzleToSharedCollection`, `RemovePuzzleFromSharedCollection`,
  `ChangeCollectionViewerLevel`. The owner's own messages and the add-result handlers know nothing of other people.
- **What an add does** belongs to the owner: the item is theirs (`collection_item.player_id`), it may take the puzzle off
  their wishlist and finish an Ordered or Wishlist item, as their own add would. On a "My puzzles" collection the puzzle
  is the owner's like any other (Unsolved, Insights, Puzzle Picker, borrowing). `PuzzlesAddedToCollection` has only those two
  listeners; no XP, badge, karma or feed card hangs on it, and nothing lands in the library of the person who added. The
  owner's "Getting started" tick counts only what they added themselves.
- **Already there:** nothing changes, a second person never overwrites anything. Two people at once: the second waits for the
  first (`IdLock` on the collection; the owner's own add, move and copy into a custom collection take it too).
- **Finished ("Done") there:** it opens again and looks like any new puzzle - "Added by" that person, today's date. A
  refusal would tell that the owner solved or got it. What the owner had is kept aside (`earlier_done_at`,
  `earlier_done_by_result_id`): taken off again, the item goes back to the owner's Done with its date and result, whoever
  takes it off. A result saved in between finishes it as usual; when the earlier result is deleted, or the owner opens
  the puzzle again themselves, it is the owner's own open item. Known and accepted: the item's id and an old comment can
  tell an attentive person that the puzzle was there before.
  `earlier_done_by_result_id` has an index: the settling after every saved or deleted result looks for it next to
  `done_by_result_id`; without it that lookup read the whole table (135,000 items: 1,841 buffers, 29 ms - with it 4, 1.4 ms).
- **Nobody but the owner writes the comment**, at every level: no field on the pages, 422 in API v1.
- **Everything else stays the owner's:** move, copy, "It arrived", "Mark as done", lend, sell, labels, comment, copies,
  selecting several (so a person who manages removes one puzzle at a time). A moved or copied item becomes the owner's own,
  so nobody keeps a right to it in another collection. Two items becoming one (a puzzle merge) keep the person only when both
  were added by them. Reverting a merge moves the same item back, with who added it.
- **Secret puzzles:** `SecretPuzzleAccess::assertPuzzleWritableBy()` refuses them for everybody until the reveal, the
  organiser who knows the puzzle included; the search of the adding page never lists them, and every refusal reads the same.
- **"Added by …"** is shown to the owner, and to the chosen people while the collection is shared - never on a public
  page (`CollectionAccess::seesWhoAdded()`): the person agreed to a list for chosen people. Blocked and private people are
  "Hidden Puzzler", without an id. One statement, and none while the owner added everything (`Services\WhoAddedPuzzles`).
- **A deleted account:** `added_by_id` becomes null; `collection_item.added_by_someone_else` stays true, so the puzzle is
  "Added by a former player", never the owner's own add.
- **Where a person adds from:** "Add puzzles" on the collection's page opens a page of its own (search or scan, one tap
  adds - the event collections' page), and the "Add to collection" window of a puzzle lists such collections in a group
  "Shared with you" below and outside the form: one tap each, never preselected, also for people without a membership (one
  statement more on that window). The add form and Multiscan offer own collections only.
- **Levels on "Who can see":** a select next to each person saves at once. Giving "Can add" or "Can manage" needs the
  owner's membership, going back to "Can see" never does; without one the page says that everybody can only see for now.
- **API v1:** `POST` / `DELETE` of collection items follow the same rule; items say who added them (`added_by`), masked the
  same way.
- **Export:** a new last column `added_by` (the name as the owner sees it), `FORMAT_VERSION` unchanged. Data import and
  its undo touch only items the import made itself.

Decided by Jan on 2026-12-17:

- **A puzzle that holds private data of the owner** (photos of the copy, own fields - a price among them) **is removed by
  the owner only**: refused at "Can manage" and at "Can add", also for a puzzle they added themselves. The refusal says
  only "Only Petra can remove this puzzle", never what is stored: they cannot see what would be destroyed.
  `RemovePuzzleFromSharedCollectionHandler::onlyOwnerRemoves()`. A comment or several copies are visible, so those are only
  named in the question before the puzzle goes.
- **No notification** to the owner when somebody adds or removes a puzzle, for now.

## An organization's collection

A My puzzles collection can belong to an organization (a club's shelf): its whole team manages it, its puzzles are not
the holder's own (`OwnedCollectionItem` excludes it), outsiders ask the club to borrow. Design and as built:
`organization-collections.md`.

## Every step is done only when

All 6 locales; membership benefits updated; export (`FORMAT_VERSION` rules) and API v1 fields; privacy canaries and
coverage tests; checked in a browser at 375 px and wide, light and app shells (`docs/features/mobile-apps/`); this doc, the
rule file and `docs/TODO.md` updated.

## Ideas for later (not planned)

Practice: progress per puzzle, our prediction for the next try, a plan before an event. To do: a target date, the Puzzle
Picker choosing from it, a list filled from an event's puzzles. Ordered: expected delivery date, a reminder. Wishlist: a
notice when a wished puzzle is offered. Sold: what was sold and for how much. Adding together: collections shared with the
player in the add form and in Multiscan; removing several puzzles at once for a person who manages.

## Status

| Step | State |
|---|---|
| 1a type column, one "owned" rule, no visible change | built 2026-12-17 (#993): `collection.type`, `Value\OwnedCollectionItem`, every reader and writer of `collection_item` classified. Left for 1b: no page offers a type yet, and a list's own page still shows the tools of owned puzzles (copies, copy photos, lend, sell) |
| 1b part A: what each type does | built 2026-12-17 (#993): Done, "It arrived", Practice, the Sold list, no tools of own puzzles on other lists - no form offers a type yet |
| 1b part B: form, icon, colour, player search | built 2026-12-17 (#993): the type, icon and colour in the form and API, the people in the same submit, the look on cards, header, pickers, badges, "Shared with you"; a list switched to To do checks old results; "Add to event…" off on Wishlist / Ordered / Sold lists |
| 2 library page, order | built 2026-12-17 (#993): five tiles, one-line rows, the player's own order by drag, "Reorder" and "Move up" / "Move down", the same order for visitors, in every picker, the API and the export |
| 3 event collections (`event-collections.md`) | built 2026-12-17 |
| 4 adding together | built 2026-12-17, live 2026-12-18 (#1030): three levels per chosen person, the adding page, the group in "Add to collection", "Added by …", API v1 and the export. |
| 1c Wishlist type | built 2026-12-17 (#993): the rule "the player wishes for this puzzle", offers, lenders and "Ask to borrow" on the owner's page, marketplace and Home, the type in the form, the API and "Add to collection…" from the wishlist |
