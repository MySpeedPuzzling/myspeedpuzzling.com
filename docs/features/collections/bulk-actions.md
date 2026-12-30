# Select several puzzles: collections and the other lists

Asked by a puzzler (MSP #107, follow-up F50, 2026-10): move many puzzles between collections without scanning the
boxes again. Before this, a puzzle moved one at a time (card ⋯ → Move, `MovePuzzleToCollectionController`), and
multiscan's "Scan into collection" (today one "Scan" button, docs/features/multiscan/README.md) only added and refused a
batch with a puzzle already in the target.

## Decisions (Jan, 2026-10-08)

- Actions: **Move to…**, **Copy to…** (keep it here too - a puzzle may sit in several collections), **Lend to…**
  (added after Jan's first try, 2026-10-08) and **Remove from this collection** (asks to confirm and says how many hold something: "3 of 12 have
  your comments or photos", `../undo.md`).
- **Members only**, on their own collection pages (custom and system). Free players keep the one-by-one actions.
- Checkboxes on the cards, the floating bar appears with the first tick - no separate "Select" mode button.
- **One request, one message, one transaction** for any selection, set-based inside (not a handler per puzzle).
  Stale ids (already moved from another tab) are skipped and counted, never an error.
- **One toast** after success, with an "Open" link to the target collection. No undo (moves are reversible by hand;
  remove asks first).
- **The selection lives on the page only** - not kept across a reload, a session or a device.
- Moving is not re-adding: a moved item **keeps its id, added date and comment** - the single move too (it used to
  delete the item and create a new one dated now).
- Fixed on the way: the move handlers never checked that the source/target collection belongs to the player (the form
  field is free text, so a posted foreign collection id was accepted). `CollectionRepository::getOwnedBy()` now does.

## Sizes (production, 2026-10-08)

2,429 collections with items: median 7 puzzles, p90 99, p99 432, largest 1,347. The page renders every card, so
"Select all" on the largest one posts ~1,350 ids (~50 KB body).

**All ids travel in one field** (`puzzles`, comma separated, `templates/puzzle_selection/_ids.html.twig`). A field per puzzle
(`puzzleIds[]`, until 2026-12-29) was cut by PHP itself: it reads 1,000 fields of a form (`max_input_vars`) and drops the
rest without a word, so of a longer selection only 999 puzzles were moved. One request changes at most
`PuzzleSelection::MAX_PUZZLES` = 5,000, Lend, Return and the sell/swap list `MAX_LOANS_OR_LISTINGS` = 2,000 ("How long it
takes"); more is refused before anything is read or written
(`TooManyPuzzlesSelected`, `TooManyPuzzlesSelectedSubscriber`: the window says that nothing was changed), never cut.
A page opened before the change still sends the old fields: up to 900 of them are read, more are refused the same way.
Guard: `WholeSelectionArrivesTest`, whose bodies go through PHP's own reading - the test browser alone would not notice.

**How long it takes** (test database, a busy computer, 2026-12-29):

| Action | Puzzles | Time |
|---|---|---|
| Move, Remove, Set a field, take off the wishlist or the unsolved list | 5,000 | 1-4 s |
| Shelf labels | 5,000 | 4 s |
| Copy, Add to collection | 5,000 | 2 s |
| Lend | 500 / 2,000 / 5,000 | 1 s / 2.6 s / 3-7 s |
| Return | 500 / 2,000 / 5,000 | 1 s / 1.8 s / 3-5 s |
| Sold | 500 / 2,000 / 5,000 | 1 s / 2 s / 4-7 s |
| Reserve, Unreserve, take off the sell/swap list | 500 / 2,000 / 5,000 | 1 s / 1 s / 2.4 s |

Until 2026-12-29 the last four changed one puzzle after the other, and each sent events of its own: a message on the bus ends with
a flush, and every flush looks at all rows loaded so far, so twice the puzzles took four times as long (lending 500 to a player:
46 s, 2,501 flushes). `PuzzleListSelectionAction::maxPuzzles()` says which action has which limit: what stays under about three
seconds. For the sell/swap list the calls to the live hub come on top, two per chat about one of the listings.

**The chats hear of it after the save** (`ShowSystemMessagesLive`, sent with `DispatchAfterCurrentBusStamp`): the lines are written
with the sale, then, in the same request and with no transaction open, each goes out live on its own, and each reader's badge and
list of chats once at the end. Before, the hub was called while the save still held its rows, and a hub that did not answer was asked
again for every chat. Now the first call that fails ends it, with one warning; the lines are in the chats at the next load. There is no
time limit for all calls together: each has its own (`config/packages/mercure.php`, 2 s without an answer, 3 s in all), the first
refusal ends it, and only listings somebody wrote about have a chat. Through the
queue was turned down: somebody looking at the chat would see the line only when the worker gets to it.
Guard: `ShowSystemMessagesLiveTest`.

**One save, one event** (Copy, Add to collection, Move from a list into an own collection, 2026-12-29): `PuzzlesAddedToCollection` is a `MergedDomainEvent` - each
item still records its own, and `DomainEventsSubscriber` sends what one flush recorded for the same player as one event with all
the puzzles (one puzzle added = one in it, never a second kind of event). Its two listeners read everything with one statement
and write it with one flush: three flushes for any number of puzzles, where 500 made 1,001. `PuzzlesIntoCollection` is the one
place that puts a player's puzzles into a collection, for one and for many. The ids go into a statement as one array
(`AMONG_UUIDS` in DQL, `= ANY(CAST(… AS uuid[]))`), not as a parameter each. Switching off the flush of nested handlers for
the whole site was turned down: every other handler relies on it.
Guard: `ManyPuzzlesIntoACollectionTest` (many at once = the same one by one, into every type of collection; the number of saves).

**The same for loans and listings** (2026-12-29): `PuzzlesLending` ("Lend to …" and "Borrow from …") and `LoansReturning` are the one
place each, for one and for many; `LendingTransfersCompleted` and `PuzzlesBorrowed` always carry a list. For listings
`SystemMessageSender::sendAboutListings()`, `ListingRequestCloser`, `ListingReservation` and `SoldCopyLeavesHome::afterSales()` take
all of them, each looking things up with one statement. Who is told what did not change: a notification per puzzle for whoever
borrowed or held it, one line in every chat, one "no longer available" per request. Only the unread badge and the chat list are
told once per reader at the end instead of once per listing. Many notifications of one kind for one player in one save are one
push job (`NotificationCreated`, a `MergedDomainEvent`; `docs/features/mobile-apps/push-notifications.md` "Bursts").
Guard: `ManyLoansAndListingsTest` against `tests/fixtures/many-loans-and-listings.json`, written down from the code that went puzzle
by puzzle; it also counts the saves and compares the pushes.

## How it works

- **Page** (`collections/detail.html.twig`, `can_select` = owner with an active membership): every card gets a
  checkbox over its image's top left corner (`_puzzle_library_item.html.twig`, `selectable`; `.collection-select-check`:
  the forms' 24 px tick box, 44 px to touch, whole on the picture, 6 px in from its corner), the list gets
  `collections/_selection_bar.html.twig`. The comparison launcher pill is hidden while anything is selected (it sat
  under the bar).
  `collection_selection_controller.js`:
  - first tick shows the bar ("N selected", plural from `browser_translation()`); while anything is selected a tap on
    a card toggles it instead of following its links, and the card menus are hidden (one action at a time);
  - what is ticked is kept as ids, so one tap touches one card and not every card of a long list;
  - shift-click selects a range; Esc clears (not while a modal is open);
  - "Select all" picks every card that matches the filters, also those that wait behind "Show 50 more"
    (`assets/rows_in_steps.js`: 50 rows show at first) - the bar and the question name the number; selected cards hidden by a later filter stay selected;
  - the bar is a form: Move / Copy / Remove post the ids (+ stateless CSRF `collection_selection`) into
    `modal-frame`; after a successful modal submit (`data-collection-selection-form`) the selection is cleared.
  - Phones: the bar spans the screen; Select all, Copy, Lend and Remove sit behind ⋯.
  - **The bar is a form outside the modal frame** that targets it. Turbo fires that submission's fetch events on the
    form, never on the frame, so `dynamic_modal_controller.js` listens on the document for a request carrying
    `Turbo-Frame: modal-frame` from a form outside the frame - without that the modal never opened (the first release
    shipped so, 2026-10-08).
- **Modal**: `MoveSelectedPuzzlesController` (`collection_selected_move`, mode `move|copy`) renders the target picker
  (`CollectionPuzzleActionFormType` without the comment; typing a name creates a collection) carrying the ids as hidden
  inputs; `RemoveSelectedPuzzlesController` (`collection_selected_remove`) asks to confirm. Both refuse non-members
  (403) and another player's collection (404).
- **Lend**: `LendSelectedPuzzlesController` (`collection_selected_lend`): one person for the whole selection (the
  single lend's `LendPuzzleFormType` + favorites select), puzzles already lent out are left out up front
  (`MultiscanEligibility`) and named in the modal; dispatches the multiscan's `LendPuzzlesToPlayer`. The lent badge
  changes every card, so the answer closes the modal and refreshes the page in its place (`_refresh_in_place_stream.html.twig`) with
  the message as a flash.
- **Write**: `MovePuzzlesToCollection` / `CopyPuzzlesToCollection` / `RemovePuzzlesFromCollection` - the items are
  read with two statements (`CollectionItemRepository::findByCollectionPlayerAndPuzzles()`: the selection's source items
  with their puzzles, then which of them the target holds), changed in memory, one flush. The writing grows with the
  selection: one statement per puzzle (`PuzzlesAddedToCollection` goes out once for all copies, "One save, one event"). Each answers a `SelectedPuzzlesOutcome`
  (changed / already there / skipped) read from the `HandledStamp`.
  - Move: `CollectionItem::moveTo()`; an item whose puzzle the target holds only leaves the source.
  - Copy: a new item with the source item's added date and comment; skips puzzles the target holds and secret
    puzzles (`SecretPuzzleAccess`). The
    copies are in the order of the source, also those added in the same second. Sends `PuzzlesAddedToCollection` like any add.
  - Remove: this collection only.
- **Answer**: `CollectionSelectionResponder` - Turbo Streams (close the modal, remove the cards for move/remove,
  count, empty state, one toast with "Open"); without the `Turbo-Frame` header a redirect to the collection with a
  flash.

Tests: `tests/MessageHandler/SelectedCollectionPuzzlesHandlersTest.php`,
`tests/Controller/SelectedCollectionPuzzlesControllerTest.php`.

## Set a field… and Print labels (home collection, Owner tools - 2026-12-06)

Two more actions of the collection pages' bar, **behind ⋯ on every screen** (`menu: true` - a new key of
`_puzzle_selection_bar.html.twig`, so the bar stays one line on a laptop):

- **Set a field…** - `SetFieldOnSelectedPuzzlesController` (`collection_selected_set_field`): pick one of the owner's
  fields, type one value, "Only where it is empty" (default) or "Overwrite"; `SetCollectionItemsCustomValue`, two reads
  for any selection, stale ids skipped and counted. Answer: modal closed + one toast, no refresh (the values are on no
  card); the selection is cleared like after Move. 403 for non-members, 404 for another player's collection, 422 for an
  invalid or empty value (nothing written).
- **Print labels** - posts the ticked ids to `collection_labels` **without Turbo into a new tab** (`new_tab: true` -
  `formtarget="_blank"` + `data-turbo="false"` on the button): a print page, not a modal; this page and its selection
  stay. Members only for a posted selection (403); the whole collection by GET is every owner's. Web only: the native
  apps' bar has no "Print labels" (`is_native_app()`).

Details: `docs/features/collections/home-collection/README.md` "Owner tools". Tests:
`tests/Controller/Collections/SetFieldOnSelectedPuzzlesTest.php`, `tests/Controller/Collections/CollectionLabelsTest.php`.

## "Add to event…" (2026-12-17)

`AddSelectedPuzzlesToEventController` (`selected_puzzles_add_to_event`, docs/features/collections/event-collections.md): the
ticked puzzles are named at an event the player can add to; the collection does not change. The one action that is **free**:
on their own collection pages a player without a membership gets the checkboxes and this single action, and only while an
event takes their puzzles (`offers_events`). Not on the wishlist, unsolved or sell/swap pages. On the
owner's Wishlist collection "Ask to borrow" is free as well (`can_ask`, `types-and-look.md`).

## Other lists: wishlist, sell/swap, unsolved, lend/borrow (shipped 2026-10-08)

Jan's calls: all four lists, the fuller set of actions, members only (owner of the list with an active membership).

| List | Actions | Answer |
|---|---|---|
| Wishlist | **Add to collection…** (picker; into a collection of own puzzles it leaves the wishlist like the single add, `removeOnCollectionAdd`; into any other list it stays. A new collection is asked its type, starting at Wishlist), **Remove from wishlist** (confirm) | add = page refresh (own puzzles) or toast only (other lists), remove = streams |
| Sell/swap | **Mark as sold/swapped** (no buyer; also leaves collections + wishlist like the single one), **Reserve**, **Remove reservation**, **Remove from list** (confirm) | sold/remove = streams, reserve/unreserve = act at once + refresh |
| Unsolved | **Add to collection…**, **Lend to…**, **Remove from all my collections** (confirm; borrowed puzzles skipped) | add = toast only, lend = refresh, remove = streams |
| Lend/borrow (both tabs) | **Return** (confirm; owner and holder alike, `ReturnLentPuzzles`) | refresh |

Every action keeps the collection rules: one request, one message, stale ids skipped and counted, one toast.
Sell/swap messages share the single handlers' steps, so buyers in a conversation get the same system messages.

How it works:
- `Value\PuzzleSelection` reads the ids (`FIELD`, the two limits, CSRF id `collection_selection`, shared with
  collections - `CollectionSelection` uses it). `Value\PuzzleList` = the four lists (URL segment, page route, card id
  prefix + count/container ids + empty state for the streams); `Value\PuzzleListSelectionAction` = remove / sold /
  reserve / unreserve / return (which list has which, which asks first, which takes cards off).
- Pages: `can_select` = owner with an active membership; `_puzzle_library_item.html.twig` takes `selectable` from the
  page (a card a stream puts there again: from `ResolveReplacedRow`), the sell/swap card (`sell-swap/_item.html.twig` works it out itself, so
  the reserve streams keep the checkbox) has the checkbox on the card's corner, outside the puzzle link, and the
  "Reserved" badge moves aside. The bar is `_puzzle_selection_bar.html.twig` with a list of actions - the collection
  bar is one use of it. Lend/borrow: one selection over both tabs; "Select all" and shift-ranges take only shown
  cards (`getClientRects()`: filtered out or on the other tab = not shown; a row that waits behind "Show 50 more" counts).
- Routes (POST, members, 403 otherwise; an action the list does not have = 404): `puzzle_list_selected_action`
  (`/en/my-lists/{list}/selected/{action}`, `ApplyToSelectedListPuzzlesController`: confirm modal
  `puzzle_selection/confirm_modal.html.twig`, reserve/unreserve act at once), `puzzle_list_selected_add_to_collection`
  (wishlist + unsolved, the collection picker; `SelectedPuzzlesCollectionTarget` is the picker's "picked or typed"
  logic, shared with Move/Copy), `puzzle_list_selected_lend` (unsolved, the collection lend modal with `action_url`).
- Messages, each answering `SelectedPuzzlesOutcome`, touching the signed-in player's own rows only:
  `RemovePuzzlesFromWishList`, `MarkPuzzlesAsSoldOrSwapped`, `ReservePuzzleListings`,
  `RemovePuzzleListingReservations`, `RemovePuzzlesFromSellSwapList`, `RemovePuzzlesFromAllCollections`. The existing
  batch messages `AddPuzzlesToCollection`, `LendPuzzlesToPlayer`, `ReturnLentPuzzles` reject a whole batch on one
  ineligible puzzle, so the controllers filter first (`MultiscanEligibility`, `SecretPuzzleAccess::pendingRevealAmong()`
  for secret puzzles, borrowed puzzles left out of Lend).
- **Gotcha: `SystemMessageSender::sendAboutListings()` flushes.** A batch that deletes listings must tell every
  conversation first and delete afterwards - a flush meeting a conversation whose listing was deleted earlier in the
  batch fails ("A new entity was found through the relationship Conversation#sellSwapListItem").
  `MarkPuzzleAsSoldOrSwappedHandler` is split into `recordSales()` + `removeEverywhere()` for that.
- Answer: `PuzzleListSelectionResponder` - streams for wishlist remove and sell/swap sold/remove (cards, count, empty
  state, toast), the page loaded again in its place (`_refresh_in_place_stream.html.twig` + flash) for the rest, a redirect to the
  list page without the modal frame.

Tests: `tests/MessageHandler/SelectedListPuzzlesHandlersTest.php`, `tests/Controller/SelectedListPuzzlesControllerTest.php`.

## Mark as solved (2026-12-09)

Asked by a puzzler doing an inventory: "I'm trying to update my backlog of puzzles I completed before joining the
platform. Having to go through them one by one to mark them as solved/relax is super tedious." Her backlog is already
in her library, often scanned in with multiscan.

Jan's calls:
- **Where:** "Mark as solved…" on the selection bar of the player's own collection pages (behind ⋯ on every screen,
  like Set a field…) and of the unsolved page (second, after Add to collection…), plus the multiscan action "Mark as
  solved" (docs/features/multiscan/README.md §4). Members only, like the bars and multiscan.
- **One optional "When?"** for the whole batch: a day, a month or only a year, stored the way the data import stores a
  date it knows only so exactly (docs/features/data-import/date-precision.md): `finished_at` = the first day of the
  period at midnight + `PuzzleSolvingTime::solveDayKnownOnlyTo()`. So a backlog with a month or year never makes a
  streak, a calendar day, a weekday, "this week" or today's community numbers. Left empty = no date (`finished_at`
  null) - like a relax result typed without one today, which the readers that need a day take as the day it was
  logged (`COALESCE(finished_at, tracked_at)`): an undated backlog does count as solved today for streaks, the
  calendar and the statistics. Not in the future (the player's today, in their time zone;
  [none stored](../player-timezone.md): the latest day of their country).
- **Quiet:** the results are `created_via = bulk` (`SolvingTimeSource::Bulk`, a string column - no migration) and
  `NotifyWhenPuzzleSolved` returns early for them: no bell row, no push. They count everywhere else: statistics, XP,
  achievements, "solved" on cards and filters, the wishlist lets them go (`RemoveFromWishListWhenPuzzleSolved`). Like a
  spreadsheet import they are no solve moment, so the readers of the hour (Night Owl, the hour-of-day chart) leave
  them out, and like an import they are history, not today's puzzling: the community's last 24 hours
  (`GetCommunityPulse` - the Community page's "today" and the native widget) leaves them out, dated or not. They do
  show in the recent-activity feeds (the Hub, a player's favourites) like any relax result.
- The collection route marks whatever puzzle ids are posted, not only that collection's items - harmless (a player
  may add a result of any puzzle), and the bar only ever posts the page's cards.

How it works:
- `MarkPuzzlesSolved` (player, puzzle ids, `null|SolveDate`) → `MarkPuzzlesSolvedHandler`, answering a
  `SelectedPuzzlesOutcome` (changed = marked, alreadyThere = already solved). Like the multiscan batch handlers it
  validates everything before the first write - the player, every puzzle, secret puzzles (`assertWritableBy()`:
  refused from anybody before their reveal), the cap - then calls `AddPuzzleTrackingHandler::__invoke()` (the add
  form's own relax handler, untouched) per puzzle inside its one transaction, all-or-nothing. A month or year is set
  right after each result is created: `PuzzleSolvingTimeRepository::findById()` is `EntityManager::find()`, which
  hands out the persisted entity, flushed or not.
- **Already solved** = any finished result, solo or in a pair/team (`UserPuzzleStatuses::isSolved()`, read fresh in the
  handler): skipped quietly, counted ("N were already solved") - never a second result.
- **Cap:** `MarkPuzzlesSolved::MAX_PUZZLES` = 100 results per submission, counted after the solved ones are left out
  ("Select all" on a mostly solved collection is fine); more → `TooManyPuzzlesToMarkSolved`, and the modal says so up
  front ("you can mark at most 100 at once") without a submit. Measured: 100 results with a month date in 1.8 s in the
  handler test (`MarkPuzzlesSolvedHandlerTest::testAFullBatchOfAHundred`, worktree runner, 4 CPUs, 2026-12-09) - each
  goes through the single handler (an advisory lock, a player lookup, an insert, 2 async dispatches for badges/XP).
- **"When?"** = `Value\SolveDate::fromParts(year, month, day, today)`: year empty = no date; a month without a year or
  a day without a month is `invalid`, so is a day that does not exist and a year before 1950; after the player's
  today is `future` (`InvalidSolveDate`). Three plain selects (`puzzle_selection/_solve_date_fields.html.twig`: year
  from this year down to 1950, month names from ICU, day 1-31) - the platform's own picker on phones, never
  `<input type="month">` (no picker in desktop Safari / Firefox).
- **Selection bars:** `MarkSelectedPuzzlesSolvedController` (`collection_selected_mark_solved`) and
  `MarkSelectedListPuzzlesSolvedController` (`puzzle_list_selected_mark_solved`, unsolved only) share
  `Services\MarkSelectedPuzzlesSolved` (secret puzzles left out up front and counted, `MarkSolvedSelection`) and the
  modal `puzzle_selection/mark_solved_modal.html.twig` (explicit `action`). The bar's post opens it; its own submit
  (`confirm`) marks. 403 for non-members, 404 for another player's collection, **422 for a refused date** (the modal
  again with the date as typed and why - nothing written). Done: the modal closes and the page loads again
  (`_refresh_in_place_stream.html.twig` + flash - the cards' solved state and the unsolved list change); without the
  modal frame a redirect with the flash.
- **Multiscan:** `MultiscanAction::MarkSolved`, reason `already_solved` (an "already done" reason), LiveProps
  `solvedYear` / `solvedMonth` / `solvedDay` in the bar's second row (README §4).

Tests: `tests/MessageHandler/MarkPuzzlesSolvedHandlerTest.php`, `tests/Controller/MarkSelectedPuzzlesSolvedControllerTest.php`,
`tests/Value/SolveDateTest.php`, `tests/Component/MultiscanTrayTest.php` (Mark as solved), `SecretPuzzleWritesTest`
(`mark_solved`); `MarkPuzzlesSolvedHandlerTest::testABacklogIsNoNightOwlNoHourOfTheDayAndNotTodaysCommunityPuzzling`
pins the three exclusions.
