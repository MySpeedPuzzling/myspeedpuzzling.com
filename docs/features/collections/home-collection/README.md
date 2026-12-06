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

#### As built (S2, 2026-12-06)

- **The section** `templates/copy_photos/_section.html.twig` (`item_id`, optional `copy_photos_section`,
  `copy_photos_return` - prefixed, as an include sees the sheet's own `return_url`; `player_id`
  / `is_modal` are accepted and not read): renders nothing with the flag off or for anybody but the signed-in owner;
  include it **outside** any `<form>` (its actions are small forms of their own). The part every change replaces is
  `#copy-photos-<itemId>` (`_photos.html.twig`); the wrapper with the script and the lightbox `<dialog>` stays. Also on
  a page of its own, `copy_photos_section` (`GET /{_locale}/your-copy/{itemId}/photos`, `noindex`), where the forms
  land without JavaScript.
- **Grid:** square thumbnails (`object-fit: cover`, 480 px, lazy, width/height set), 3 a row at 390 px / 4 from `sm`,
  caption under each, "+ Add photo" tile while fewer than 6, counter "4 of 6" ("8 photos" after two items with photos
  became one - then no add tile). Empty: "Photos of your copy: the box, the condition, a missing piece. Only you see
  them."; otherwise "Only you see these photos."
- **⋯ per photo** (`<details>`, works without JS; one open at a time, Esc / a tap outside closes it): Add / Edit caption
  (JS: the caption becomes an inline field, Enter saves, Esc puts it back; without JS the field is always under the
  photo), Move left / right (only where possible), Delete with a confirm step inside the menu (no `confirm()`).
- **Lightbox:** a thumbnail is a link to the full photo (new tab without JS); with JS it opens a full-screen
  `<dialog>`: the photo, its caption, "2 of 4", previous / next (buttons + arrow keys), Esc / ✕ closes and focus goes
  back to the thumbnail. Esc in the lightbox, the menu or the caption never reaches the "Your copy" modal under it.
- **Adding:** several photos at once (`multiple`, `accept="image/*"`), up to the places left - the rest is said above
  the grid. Each is probed (a photo the phone can not read is said on its tile and reported, `photo_readability.js`),
  shrunk like every photo (what its EXIF said read first), uploaded in the background (`PhotoUpload`, field
  `copy_photo`) with a progress ring on its own tile, then its token is POSTed to `copy_photos_attach`; attaches go one
  after the other. A failure on the connection shows "Upload failed" + "Try again" (resumes the same upload); a start
  that is refused / a store the browser can not reach / the kill switch `DIRECT_PHOTO_UPLOADS` off = the file goes to
  `copy_photos_upload` (multipart, same handler) with its own progress; an attach without an answer shows "Not saved"
  + "Try again" (same token). Uploads are kept per item outside the element: a section swapped by a stream, or a sheet
  closed and opened again, gets the running tiles back, and an upload that finishes after the sheet closed is still
  attached.
- **Server:** `AttachCopyPhotoController` restores the token with `PhotoStash::restore($token, $playerId)` (the multiscan
  recipe; another player's token = nothing), takes the browser's summary (`photo_metadata`, else the reservation's),
  dispatches `AddCopyPhoto` through `CopyPhotoAttacher` (the finish photo's image rule) and **lets the stash entry go at
  once** (`PhotoStash::discard()`) - also on a refusal; only "could not be stored" (503) keeps it, and the tile
  stays "Not saved" with "Try again" (same token). A token that
  is not there any more answers the section with a calm note (the attach was resent after its answer got lost).
  `AddCopyPhotoHandler` refuses a 7th (`CopyPhotoLimitReached`, 422, before anything is written), `CopyPhotoStorage`
  writes the photo (`ImageOptimizer::optimize()` - EXIF stripped, summary via `UploadedImageMetadata::preferring()`;
  kept as is when it is a JPEG, else converted) and a 480 px JPEG thumbnail, both `image/jpeg`, inside the request's
  transaction (the add-result precedent; a failed commit leaves objects the daily prune takes).
  `RemoveCopyPhoto` deletes the row and queues `DeleteCopyPhotoObjects` after the commit (async; objects go only when no
  row names them - `DeleteUnreferencedStoredFiles`); `MoveCopyPhoto` swaps with the neighbour and renumbers;
  `CaptionCopyPhoto` (422 with the typed text back in its field). Every route: flag off = 404, signed-in only, somebody
  else's item / photo = 404, stateless CSRF id `copy_photos`; asked for a stream (Turbo, the section's script, the
  modal frame) = a stream replacing `#copy-photos-<itemId>` (refusals said inside it, 422), else 303 to `return`
  (`ReturnUrl`) or the section's page with a flash.
- **URLs:** `CopyPhotoUrls::ofCollectionItem($itemId)` (Twig `own_copy_photos()`) - no player id, one statement
  (`GetOwnCopyPhotos`), presigned GET (900 s) for the photo and the thumbnail; any answer that minted them is
  `Cache-Control: private, no-store` (`CopyPhotoUrlsCacheSubscriber`). The script reads the section again (GET, stream)
  before opening the lightbox when its URLs have less than 3 minutes left, and once when a thumbnail fails to load.
- **Prune:** `myspeedpuzzling:prune-copy-photos` (daily, cron line in STATUS.md's launch list) dispatches
  `PruneCopyPhotos` (outside a transaction): objects under `private/copies/` older than 24 h, in batches of 500, deleted
  when no row names them.
- **Export:** `collection_items.photos` = the number of photos (never a URL or key). Captions are withheld from Sentry
  (`GenericObjectSerializer`).
- **Guards:** `CopyPhotosCoverageTest` (who may read the rows / objects / URLs, the URL service's signature),
  `CopyPhotosPrivacyCanaryTest` (public collection, guest + another player + the owner on every collection surface and
  the API), `CopyPhotosScriptTest` (jsdom).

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

### Sharing with chosen people (D6) - as built (S3), details in `sharing.md`

- `CollectionVisibility::Shared` ("Only people I choose") for custom collections and the main collection; the other
  four lists refuse it (`ListCanNotBeShared`) and their gates fail closed (`!== Public`).
- One rule, `CollectionAccess`: public, the owner, or a chosen viewer while the collection is shared - no block either
  way, and a private profile only for a viewer also on its allow list (being chosen never reveals a private profile;
  the sharing page tells the owner). A `collection_viewer` row alone grants nothing; switching away keeps the list.
- "Who can see <collection>" (`collection_sharing`): player-search picker, favourites as chips, list with Remove, ≤ 200
  per collection. Adding to a custom collection needs a membership like the collection itself; the main collection is
  everybody's; removing is always possible. No notification on add.
- Viewer side: "Shared with you" on the collection page, the owner's library cards and a compact section on the
  viewer's own library. Pages that show a shared collection answer `private, no-store`.
- Borrow candidates count shared collections for a chosen asker. API v1: visible to a chosen token owner, reported as
  `private` to everybody but the owner; create/update accept `shared`.

## Privacy guards (all must stay green, new surfaces added)

`CustomValuesCoverageTest` + `CustomValuesPrivacyCanaryTest` (values never on a shared page; the new readers listed),
a new `CopyPhotosPrivacyCanaryTest` + coverage test (no `private/` path or presigned URL on any page anybody but the
owner opens, nor in API v1), a new `SharedCollectionCanaryTest` (guest, stranger, chosen player, blocked chosen
player, owner), `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `OwnFieldsSentryScrubber` /
`GenericObjectSerializer` for every new message carrying values, `PuzzleMergeForeignKeyCoverageTest` for every new FK
to `puzzle`.
