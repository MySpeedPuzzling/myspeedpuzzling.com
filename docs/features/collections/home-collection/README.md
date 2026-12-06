# Home collection: your copy, its photos, copies, history and sharing

Design of record for turning the collection into a full home-collection tool (Jan, 2026-12-06). The brainstorm with
the production numbers and the research of other collection apps is the artifact "Home collection gaps"
(https://claude.ai/artifact/V8xX7CK2hUsPLtRwAdwoQc). `implementation-plan.md` = the streams and their contracts,
`STATUS.md` = the living record.

## Why

- Since 2026-11-15 a collection puzzle can hold the owner's private fields (`docs/features/custom-fields.md`), but
  they are reachable only from a card menu item called "Edit comment" and from My data. On 2026-12-06, 21 players had
  made a field only for collection puzzles and **6 items** held any value (160 results got values by hand).
- A collection puzzle can not hold a photo of the owner's own copy; neither can a sell/swap listing.
- The only visible note, the comment, is public - about 430 of 4,343 comments name a price, a shop or a gift.
- A player who owns two copies has a number field at most; selling one removes the puzzle from every collection and
  drops its fields.
- A collection is public or private - nothing in between (feature requests "Share collections only with certain
  people", "Notification for friends puzzle library", "Shared collection").

## Decisions

| # | Decision | By |
|---|---|---|
| D1 | **The rule stays: an item's private values and photos are never rendered on a collection page, not even for the owner.** The owner gets **"Your copy"**, a sheet one tap from every card of their own collection pages, and "Filter by my fields" through My data. | Jan was unsure; default taken by Claude 2026-12-06 (revisit: an owner-only layer loaded after the page) |
| D2 | **Photos of your copy are free, up to 6 per collection item.** They are resized like every photo (2000 px, JPEG 0.85) plus a small thumbnail. | Jan |
| D3 | **Photos are private.** When the puzzle is put on the sell/swap list, the owner is asked whether to show some of them on the listing; only then is a public copy of the chosen photos made. | Jan |
| D4 | **Copies are a number on the item** (`collection_item.copies`, 1-99, default 1), not a row per copy. Selling or swapping one of several copies lowers the number and keeps the puzzle; selling the last copy moves it to "Previously owned". | Claude (Jan: "you decide") |
| D5 | **Sold / swapped puzzles keep their details in "Previously owned"**: the comment, the private values, the photos, the copies sold, the collection it was in. | Jan |
| D6 | **A third visibility: "Only people I choose"** for custom collections and the main collection, with a list of chosen players per collection. Free for everybody (Claude: sharing a list is social, not a premium tool; the collection itself stays as membership-gated as today). | Jan (free: Claude) |

## The model

### One player, one puzzle, one collection - the copies

`collection_item` stays one row per collection, player and puzzle. A puzzle in two collections is two items (the
collections are lists, as today). `copies` says how many of that puzzle the player keeps **in that collection** -
"Copy to…" copies the number with the values, "Move" keeps it, two items becoming one take the larger number (never
the sum: the same physical box may have been listed twice).

**How many copies the player owns** = `max(copies)` over their items of the puzzle. That is what selling decides on.

### Selling and swapping (D4, D5)

The "Mark as sold / swapped" dialog of a listing whose puzzle the seller owns:

- owns more than one copy: "You have 3 copies. 2 stay in your collection." - the items keep the puzzle, `copies`
  goes down by one on every item that had the maximum (and on none below it); a "Previously owned" entry records the
  copy that left, with a copy of the values of the item it came from and **no photos** (they stay with the copies at
  home);
- owns one copy: today's behaviour, now with a choice "Also remove it from my collection" (on by default - the
  feature request "Don't automatically remove a puzzle from collection when sold"). On = the items go, and **one**
  "Previously owned" entry keeps the comment, the values (the items' values joined: the main collection's item wins,
  then the oldest), every photo (re-pointed, never copied) and the names of the collections it was in. Off = the
  items stay untouched, the sale is recorded as today.
- the bulk "Mark as sold / swapped" does the same per puzzle with the defaults (one copy less, or removed).

"Previously owned" (`previously_owned_puzzle`) is the player's own: a tab of My data ("Previously owned"), the existing
sold/swapped history page links to it for the owner, the library export gets a section `previously_owned` (new section
= new columns only, `FORMAT_VERSION` unchanged). An entry can be deleted by its owner (its photos go with it).
The sale's price is shown from `sold_swapped_item` (the entry links to it) - no "Sold for" field is needed.

### Photos of your copy (D2, D3)

- Up to 6 per collection item, ordered, each with an optional caption (≤ 80 characters; "box back", "missing piece
  on the left").
- **Uploaded in the background like every photo** (`docs/features/photo-uploads/README.md`): picked → shrunk to
  2000 px in the browser → presigned PUT into the PhotoStash → the "Your copy" sheet posts the token → the handler
  restores it, runs `ImageOptimizer` (EXIF stripped, the allow-listed summary kept) and writes **two private
  objects**: the photo and a 480 px thumbnail.
- **Private storage:** `private/copies/<playerId>/<random 32 hex>.jpg` (+ `-thumb.jpg`). Behind the flag `COPY_PHOTOS`, off in production until the images nginx on lily.srv denies `private/`. Nothing under `private/` is
  ever served through `img.*` / imgproxy (launch gate: the lily.srv images nginx denies `private/`, like `online/`).
  The owner's pages show them through **short-lived presigned GET URLs** (15 min, minted per render for the owner
  only) - no PHP worker per image, nothing cached by Cloudflare. A guest with a copied URL has it for minutes, the
  key is unguessable, and the page that minted it is `private, no-store`.
- **On a listing (D3):** adding to / editing a sell/swap listing of a puzzle the seller owns shows the item's photos
  as tick boxes "Show on the listing" (none ticked by default). A ticked photo is **copied** to a public key
  (`players/<playerId>/listing-<listingId>-<random>.jpg`) and shown on the listing (marketplace card + detail, the
  seller's sell/swap list) through the normal `|thumbnail` path; unticking, removing the listing or selling deletes
  only the public copy. The private photo is never touched by publishing.
- Lifecycle: copy to another collection = new photo rows on the same objects (an object is deleted only when no row
  references it - `DeleteUnreferencedStoredFiles`); move keeps them; two items becoming one keep the union up to 6;
  removing the item deletes them (after commit); sold → "Previously owned"; account deletion deletes the
  `private/copies/<playerId>/` prefix.

### "Your copy" (P1)

The owner's sheet of one collection item, opened from the card's ⋯ menu (replacing "Edit") and from My data's row:

- the puzzle (picture, name, brand, pieces), "Solved 3× · best 1:02:11", in which collections, lent to whom;
- **Copies** (a stepper 1-99);
- **Photos** (grid of thumbnails, add, caption, reorder, remove, open full size);
- **Comment** with the line "Everybody who can see this collection sees the comment. For your own notes use Private
  notes." (quieter on a private collection);
- **My fields** (`my_fields/_inputs.html.twig`), "Manage my fields";
- for members the collection (move), as My data's sheet has it.

One sheet, one implementation: `MyDataPuzzleRowController` becomes the item's editor for both places (the collection
page passes `?return=` and gets a close-and-refresh stream); `EditCollectionItemCommentController` redirects to it.
Photos are their own small forms inside the sheet (a form can not hold a form): adding / removing / reordering /
captioning answer Turbo Streams that replace the photo grid only.

After "Add to collection" the toast offers "Add details" (opens the sheet).

### Owner tools (P4, P5, P6, P8) - as built

- **Filters and sorts on the collection page** (client-side, `collection_filter_controller.js`, no new statement;
  `collections/_filter_tools.html.twig` in place of `_difficulty_sort.html.twig`, from 4 puzzles as before). The cards
  carry, on collection pages only, `data-solved` (the viewer's own solve: the owner's `puzzle_statuses`, a signed-in
  visitor's `viewer_puzzle_statuses`, none for a guest), `data-lent` (owner only), `data-added`, `data-name` /
  `data-brand` (folded), `data-ean` (the first one), `data-copies`. Chips "All / Solved / Not solved" ("Solved by me"
  for a visitor) and, for the owner, "All / At home / Lent out"; a card without the attribute (re-rendered by a stream)
  is never hidden by them. Sort: Recently added (default), Oldest first, Name A–Z, Pieces ↑ / ↓, Brand A–Z, EAN, plus
  the members' Easiest / Hardest; missing values last, equal pieces / brand / EAN by name. The sort is remembered per
  collection in `localStorage` (`collection-sort:<id>` / `collection-sort:main:<player>`; an option the page no longer
  offers is ignored; a throwing storage changes nothing) and Reset forgets it. One pass over the cards, display
  written only where it changes, a sort moves the cards once (a `DocumentFragment`) and not at all when the order is
  the same; `collection_selection_controller.js` recounts once per batch of disconnected checkboxes (a sort of 1,754
  cards was 1,754 recounts). The owner gets "Filter by my fields" → My data `?tab=puzzles&collection=<id|main>`.
- **"Set a field…"** (selection bar, members; behind ⋯ on every screen): `SetFieldOnSelectedPuzzlesController`
  (`collection_selected_set_field`) - step 1 the owner's fields for collection puzzles (skipped with one), step 2 that
  field's input (`my_fields/_inputs.html.twig`), "Only where it is empty" (default) / "Overwrite", "Set for N puzzles".
  Checked before anything is written: an invalid value = 422 in the modal, an empty one too (this never takes values
  away). `SetCollectionItemsCustomValue` → `SetCollectionItemsCustomValueHandler`: 2 reads for any selection (the field
  by id, owner compared by id; the owner's items of that collection by player id), the writes at flush. Done: modal
  closed + toast "Set on 10 puzzles · 2 already had a value · 1 was no longer here", **no refresh** (the values are on
  no card); without JavaScript 303 to the collection with a flash. No fields: the modal explains and links "Make a
  field". The value is `[REDACTED]` in `GenericObjectSerializer`, travels as `my_fields[…]` (scrubbed).
- **Suggestions** (`OwnValueSuggestions`, no player id): a one-line input with a `<datalist>` of the owner's own
  earlier texts in that field (most used first, ≤ 30, one-line texts only) - in "Set a field…" and in "Your copy".
  Which text fields: the ready-made short ones ("Where it is", "Bought from") always; **a player's own text field only
  once its earlier texts show short values** - at least one, none of several lines; a new own field, or one used for
  notes, keeps the textarea it always had, and so does every own field when reading the suggestions fails (the
  ready-made ones then stay one line without suggestions). "Private notes" / "What to work on" are always a textarea,
  and so is a field whose stored or typed text has a line break (`CustomFieldsForm::isOneLine()`) - no line is ever
  lost. One viewer-bound statement (`GetCollectionItemCustomValues::textsOfViewer()`), only when such a field is
  rendered (the result forms pass none). Tests: `OwnValueSuggestionsTest`, `YourCopyTest`,
  `SetFieldOnSelectedPuzzlesTest`.
- **Totals** in My data's Puzzles tab (`my_data/_totals.html.twig`, `OwnCollectionTotals`, no player id): of the
  collection the filter shows or of all ("All your puzzles" / "In <collection>") - puzzles, copies (from a difference),
  pieces in total (× copies), solved % (the player's own solves alone or in a pair / team, `CountsAsSolve`); "N with
  missing pieces" (the ready-made "Missing pieces" above 0) and the sum of "Price paid" (a plain number, no currency),
  each only when the player has that field. Each puzzle once: in two collections it counts once, with the larger copies / number. Folded "What's on
  the unsolved pile": the top 5 brands and pieces bands. Two statements (`GetMyCollectionTotals::ofPlayer()`, one with
  UNION ALL; `GetCollectionItemCustomValues::numberTotalsOfViewer()`), on the Puzzles tab only.
- **Shelf labels** (`CollectionLabelsController`, `collection_labels`, `/{locale}/collection/{id|__system_collection__}/labels`):
  owner only (another player's collection 404, a guest signs in), `noindex`, `private, no-store`. GET = the whole
  collection (header button "Shelf labels", every owner); POST = the ticked puzzles (bar "Print labels", members,
  `formtarget="_blank"` + `data-turbo="false"` - the page keeps its selection). A standalone print page
  (`collections/labels.html.twig`): picture (eager), name (2 lines), brand · pieces, the first EAN, the owner's "Where
  it is", a QR of the absolute URL of "Your copy" (`ShelfLabelQrCode`: bacon's encoder drawn as one path of runs,
  ~6 ms, cached per URL in `name_tag_qr_cache`). Small 63.5 × 38.1 mm (3 × 7) / Large 99.1 × 67.7 mm (2 × 4) switched by
  CSS alone (`:has()`, named `@page` with each sheet's margins), `break-inside: avoid`, a "Print" button
  (`window.print()` in a click handler) and a how-to line. 168 labels a page (links, or re-posting buttons for a
  selection). Statements: the player's collections, the items, "Where it is" (one each). **Web only:** the native apps
  show neither "Shelf labels" nor "Print labels" (`is_native_app()` - printing from the WebView is unverified); the
  page still opens from a direct link.
- **"You own this"** in the site search (dropdown, search page, the apps' search; typed or scanned): under a puzzle the
  signed-in player has, "In your collection · N copies · Your copy" - a separate option linking `my_data_puzzle_row`
  `?context=collection&return=<the puzzle's page>` in the modal (a page in the apps), closing the overlay. The return is
  the puzzle's page on purpose: a move saved there must not take a card off a collection page behind the modal (the
  sheet's streams are keyed by puzzle and page). `GetOwnCopiesOfPuzzles` - one
  statement on the puzzles found, signed in only; the item is the main collection's, else the oldest; copies the
  larger number.
- **Membership:** "Set a field…" and "Print labels" are the selection bar's (members) - benefit
  `membership.benefits.items.collection_tools`. Shelf labels of the whole collection, the filters, totals and "You own
  this" are for everybody.

### Sharing with chosen people (D6)

- `CollectionVisibility::Shared` ("Only people I choose") for custom collections and the main collection (the other
  four lists - wishlist, unsolved, solved, lend/borrow - stay public / private).
- `collection_viewer` (owner, collection or NULL for the main collection, viewer, added_at), ≤ 200 per collection,
  picked with the existing player search (`player-search-autocomplete`), favourites suggested - the private profile
  allow list's pattern (`docs/features/private-profile-allow-list.md`). No notification on add (as the allow list);
  the viewer finds it on the owner's library.
- A shared collection is visible to the owner and the chosen players; a block in either direction outranks the
  choice; a private profile stays private (the profile's own allow list decides whether the owner is visible at all).
  Everybody else sees it as private. Pages showing it are `private, no-store`.
- Every gate learns the third value: the two detail controllers, the library page and its counts, borrow candidates,
  API v1 (`tryFrom()` must not accept `shared` before the gates know it), the forms (three `match` lists).

## Privacy guards (all must stay green, new surfaces added)

`CustomValuesCoverageTest` + `CustomValuesPrivacyCanaryTest` (values never on a shared page; the new readers listed),
a new `CopyPhotosPrivacyCanaryTest` + coverage test (no `private/` path or presigned URL on any page anybody but the
owner opens, nor in API v1), a new `SharedCollectionCanaryTest` (guest, stranger, chosen player, blocked chosen
player, owner), `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `OwnFieldsSentryScrubber` /
`GenericObjectSerializer` for every new message carrying values, `PuzzleMergeForeignKeyCoverageTest` for every new FK
to `puzzle`.
