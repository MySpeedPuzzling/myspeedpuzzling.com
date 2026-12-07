# Home collection - implementation plan

The design is `README.md` (decisions D1-D6). This file is how it is built: a foundation, then streams built by
agents in their own worktrees, merged one at a time into the integration branch `home-collection`, reviewed, and
verified. `STATUS.md` records what happened.

## Rules for every stream

- Read `CLAUDE.md`, `.claude/rules/queries.md`, `.claude/rules/features/my-data.md`,
  `.claude/rules/features/marketplace.md`, `.claude/rules/frontend.md` and this folder before coding.
- CQRS as everywhere: controllers dispatch, handlers write through repositories (no flush in repositories), no SQL in
  handlers, single-action controllers, `Uuid::uuid7()`, raw-SQL read queries in `src/Query`.
- **Private by construction:** an item's values and photos are never selected or rendered on a collection page, a
  list, a card, an API answer, a share page or the marketplace (photos only as published public copies). New readers
  are listed in the coverage tests with a reason, new surfaces added to the canaries.
- **UX bar:** clean and modern, Bootstrap 5 + the site's own partials, mobile first (390 px), 44 px targets, every
  state designed (empty, loading, error, 0 / 1 / many, a long name, a lapsed member), no layout jumps, focus kept,
  works without JavaScript where the site does (forms post and redirect), Turbo gotchas of `CLAUDE.md` respected
  (explicit `action:` in modal forms, never a 200 to a full-page POST, gate streams on `Turbo-Frame: modal-frame`).
- **Performance:** no statement more on a page that does not use the feature; the collection page (up to 1,754 items)
  gets data attributes, not queries; a sheet loads what it shows in ≤ 4 statements; every new query that touches
  `collection_item` / `copy_photo` / `collection_viewer` uses an index (check with EXPLAIN on the dev DB copy -
  read-only).
- **Texts:** English in `translations/messages.en.yml` under the stream's own namespace (listed below), never a key
  named `yes`/`no`/`on`/`off`. The other 5 locales are written at the end by translator agents - leave them.
- **Gates** (one container at a time): `run.sh <worktree> <db>_test …` from
  the build's lab folder (`.claude/worktrees/home-collection-lab/`, removed after the merge) - phpstan, `composer run cs-fix`, the tests you touched and wrote, the
  coverage + canary tests. Never `doctrine:migrations:migrate` on the dev DB; never write a migration by hand except a
  `custom_*` index or check (generate with `doctrine:migrations:diff` against a scratch DB built from the committed
  migrations).
- Commit on your stream branch in small commits; do not push; report what you built, what you did not, what you
  could not verify (client-side behaviour you did not run in a browser is a blocker the orchestrator checks).

## F - Foundation (one agent, before everything)

Schema + entities + repositories + the empty include points, so the streams never touch the same schema.

| Table / change | Columns | Notes |
|---|---|---|
| `collection_item.copies` | `int NOT NULL DEFAULT 1` | `CollectionItem::MAX_COPIES = 99`, `changeCopies(int)` (1-99, else `InvalidCopies`), `copies` read as a public property |
| `copy_photo` | `id` uuid, `player_id` FK cascade, `collection_item_id` uuid NULL FK cascade, `previously_owned_puzzle_id` uuid NULL FK cascade, `path` text, `thumbnail_path` text, `position` smallint, `caption` varchar(80) NULL, `upload_metadata` jsonb NULL, `created_at` | entity `CopyPhoto`: exactly one parent (checked in the constructor and in `moveToPreviouslyOwned()`), `custom_copy_photo_item_position` index on (`collection_item_id`, `position`), index on `previously_owned_puzzle_id`; `CopyPhotoLimits::MAX_PER_ITEM = 6`, `CAPTION_MAX = 80` |
| `previously_owned_puzzle` | `id`, `player_id` FK cascade, `puzzle_id` FK, `sold_swapped_item_id` NULL FK set null, `copies` int, `comment` text NULL, `custom_values` jsonb NULL (private - the `CollectionItem` pattern: private property + `customValues()` / `changeCustomValues()`), `collection_names` jsonb (list of strings), `owned_since` timestamp NULL, `left_at` timestamp, `how` varchar (`sold` / `swapped`) | entity `PreviouslyOwnedPuzzle`; index (`player_id`, `left_at`); `PuzzleMergeForeignKeyCoverageTest` line + `ApprovePuzzleMergeRequestHandler` moves the rows to the survivor (and the revert back) |
| `collection_viewer` | `id`, `owner_id` FK cascade, `collection_id` NULL FK cascade (NULL = the main collection), `viewer_id` FK cascade, `added_at` | entity `CollectionViewer`; unique (`collection_id`, `viewer_id`) + `custom_collection_viewer_main` unique (`owner_id`, `viewer_id`) WHERE `collection_id IS NULL`; index on `viewer_id` |
| `sell_swap_list_item_photo` | `id`, `listing_id` FK cascade, `copy_photo_id` NULL FK set null, `path` (public), `position` smallint, `created_at` | entity `ListingPhoto`; index (`listing_id`, `position`) |

Also in F:
- Repositories (plain `readonly` classes: `get()`, `save()` = persist, `delete()`), the domain exceptions with
  `#[WithHttpStatus(404)]` where a lookup fails.
- `CustomValuesCoverageTest`: `PreviouslyOwnedPuzzle` and its methods as storage needles (listed: the entity, its
  repository).
- `DeletePlayerHandler`: the stored-files deletion also lists the `private/copies/<playerId>/` prefix.
- Empty include points the streams fill: `templates/copy_photos/_section.html.twig` (S2), `templates/my_data/_copy_extras.html.twig` (S1 copies stepper),
  `assets/styles/_home-collection.scss` imported in `app.scss` (each stream appends its own commented block).
- The English namespaces reserved: `your_copy.*` (S1), `copy_photos.*` (S2), `collection_sharing.*` (S3),
  `collection_tools.*` (S4), `previously_owned.*` + `listing_photos.*` (S5).
- The migration generated from a scratch DB, `doctrine:schema:validate` green.
- **The row-level lifecycle of copies and photos** (both S1 and S2 would otherwise edit the same handlers):
  `CopyPuzzlesToCollection` copies `copies` and creates new `copy_photo` rows on the same paths; a move keeps the
  item; **two items becoming one** (move into a collection holding the puzzle, `ApprovePuzzleMergeRequestHandler`)
  take `max(copies)` and **re-point the leaving item's photo rows to the staying item before the leaving item is
  deleted** (the FK cascade would drop them) - with **no 6-photo cap** there (a moderator's merge never deletes a
  player's photo; the cap applies to adding only). Tests for each.
- **Spike - private storage** (before S2 starts; result in `STATUS.md`): write a key under `private/` through the
  `object_storage` Flysystem on dev Garage; mint a presigned GET (`S3QueryPresigner` or the online media store's
  `presignGet` pattern) for it - confirm 200 from the browser-facing endpoint and that it is the same bucket the
  Flysystem writes to; add `location ~ ^/(original|[^/]+/plain)/private/ { return 404; }`-style deny to
  `.docker/nginx-imgproxy.conf` (mirror of the planned lily.srv rule) and confirm the key 404s through the images
  proxy. If the presigned GET can not work, S2 serves through an owner-checked streaming controller
  (`PhotoStashPreviewController` pattern, `private, no-store`).
- Feature flag `COPY_PHOTOS`: **off by default** (`.env` = 0, on in the test env and for dev), documented in
  `docs/features/feature_flags.md`; it stays off in production until the lily.srv deny of `private/` is verified
  (one fetch through `img.*` would be cached by Cloudflare for a year).

## Wave 1 - S1, S2, S3 in parallel (branched from F); S4 after S1 is merged

S1 and S4 share the card template, `GetCollectionItems` and My data's puzzles tab, so S4 starts from the integrated
branch after S1. At most three heavy test runs at a time on the shared Postgres.

### S1 - "Your copy" sheet, copies, comment hint (P1, D4 UI, P7)

- `MyDataPuzzleRowController` becomes the item's editor for both places: `?context=collection&return=<collection
  page>` from the card; in the modal a save answers `_modal_close_stream` + `refresh` (collection page) or the
  existing My data stream (My data). Title "Your copy" (`your_copy.title`). **Never a page refresh after a save**
  (the page can hold 1,754 cards and the client-side filter / sort would reset): the stream closes the modal and
  replaces only what changed on that one card (its comment block and the copies badge - give them ids
  `collection-item-<itemId>-comment` / `-copies`), plus a toast.
- The sheet's layout per README "Your copy": header with picture / name / brand / pieces, facts line (solved N× ·
  best, lent to, in which collections), **Copies** stepper (−/+ buttons + number input, 1-99, no JS needed: a number
  input), the photos include point, **Comment** + the public-comment hint (quieter when the collection is private /
  shared), **My fields**, members: Collection. The copies change is dispatched as its own message
  `ChangeCollectionItemCopies` (owner check, 1-99) only when changed.
- The card's ⋯ menu: "Edit" → **"Your copy"** (`data-turbo-frame="modal-frame"`, the card's
  `collectionItemId`), also on the system collection page. **Copies are public like the comment** (not a private
  value): the card shows a "2 copies" badge to everybody when copies > 1 (useful for swaps), nothing at 1.
- `EditCollectionItemCommentController` GET redirects (301) to the sheet; its POST keeps working (old open tabs) -
  or answers 303 to the sheet; its template is removed when nothing renders it. The sheet's write order stays: the
  check first (422, nothing saved), then the comment, then copies, then the fields last by a step that never throws;
  update the `CustomValuesCoverageTest` / canary entries that name the old form.
- Add-to-collection success toast/stream: "Added to <collection>. Add details" (opens the sheet in the modal).
- The comment hint in the add-to-collection modal too.
- `CollectionItem::copies` in: `GetCollectionItems` row (`copies`), the library export `collection_items.copies`,
  `GetMyDataPuzzles` (a `copies` column, hideable), API v1 collection items additive field `copies`.
- Copy / move / two items becoming one: `CopyPuzzlesToCollection` copies `copies`; merge into an existing item takes
  `max()`; puzzle merge (`ApprovePuzzleMergeRequestHandler`) takes `max()`.
- Tests: controller (owner, other player 404, guest), the stream answers, copies 0 / 100 refused, export column,
  API field, canary still green.

### S2 - Photos of your copy (P2, D2)

- Services: `CopyPhotoStorage` (write the optimised photo + a 480 px thumbnail under
  `private/copies/<playerId>/<random32hex>.jpg` / `-thumb.jpg`), `CopyPhotoUrls` (presigned GET, 15 min, for the
  owner - takes **no player id**, resolves the signed-in player and returns URLs only for their own photos).
- Messages + handlers: `AddCopyPhoto` (token from the PhotoStash + browser metadata; refuses a 7th),
  `RemoveCopyPhoto` (row now, objects after commit if unreferenced), `MoveCopyPhoto` (up / down),
  `CaptionCopyPhoto`. Controllers answer Turbo Streams replacing `#copy-photos-<itemId>` (and redirect without JS).
- `templates/copy_photos/_section.html.twig`: the grid (thumbnails 1:1 crop, caption under, a "+" tile while < 6,
  "5 of 6" counter), tap = full size in a lightbox (`<dialog>`), ⋯ per photo (caption, move left / right, remove with
  confirm), the upload uses `PhotoUpload` from `assets/photo_upload.js` (progress on the tile, retry) - a new small
  Stimulus controller `copy_photos_controller.js`; without JS a plain file input form (multipart to the same
  handler via `FormPhotoStash`-like restore).
- **Never touch the add-result form's photo code**: no edit to `submit_prevention_controller.js`, `photo_upload.js`
  (import `PhotoUpload` from it, as multiscan does), `FormPhotoStash::FIELDS` or the add form's controllers - restore
  by token with `PhotoStash::restore()` (the multiscan recipe) and **release the stash entry as soon as the photo is
  attached** (the stash holds 20 per player, shared with the add form's kept photos).
- Lifecycle (rows are done by F): remove item / collection = rows cascade, objects pruned; prune command
  `myspeedpuzzling:prune-copy-photos` (daily: objects under `private/copies/` older than 24 h that no row
  references, `copy_photo` + `sell_swap_list_item_photo` + `previously_owned` rows) + a lily.srv cron line (STATUS
  launch list); account deletion (F's prefix).
- Export: `collection_items.photos` (count) - never a URL.
- Guards: `CopyPhotosCoverageTest` (only the listed files read `copy_photo` paths; no `private/` literal in a shared
  read), `CopyPhotosPrivacyCanaryTest` (owner with photos on a PUBLIC collection: guest / another player open every
  collection surface, the puzzle page, the marketplace, API v1 - no `private/copies`, no presigned query string,
  no thumbnail path). `OwnFieldsSentryScrubber` is not needed (no values), captions are the owner's text: add the
  caption message to `GenericObjectSerializer` redaction.
- Feature flag `COPY_PHOTOS` (on in dev/test, documented in `feature_flags.md`), the section renders nothing when
  off; the start route's kill switch `DIRECT_PHOTO_UPLOADS` respected (then the plain form path).

### S3 - Sharing with chosen people (D6)

**Fail closed:** today both detail controllers show the "private" page only when visibility `=== Private` - a new
`Shared` case would render to everybody. Add the enum case and turn every gate into "visible only if public, the
owner, or chosen" **in the same commit** (grep `src`, `src/Api`, `templates` for `CollectionVisibility::Private`,
`'private'`, `'public'`, `visibility.value`, `isPublic()`); the canary's first assertions are guest + stranger on both
detail pages and API v1.

- `CollectionVisibility::Shared` + label "Only people I choose" in the three `match` lists, the create / edit forms
  of custom collections and the main collection's form (not the four other lists - their forms keep two choices,
  their columns refuse `shared`).
- `collection_viewer` writes: `ShareCollectionWith` / `StopSharingCollectionWith` (owner check, ≤ 200, skip self and
  duplicates, never refuse a block - the allow list's rule), page "Who can see <collection>"
  (`collection_sharing`, members for custom collections like the collection itself, everybody for the main one),
  favourites suggested, the player search picker reused, linked from the visibility field ("Choose people…") and the
  collection page header for the owner (a "Shared with 4" pill).
- One rule `CollectionAccess` (service, `ResetInterface`): `canView(ownerId, collectionId|null, visibility)` for
  controllers, and SQL fragments `sqlVisible(alias…)` for queries - the viewer's shared collection ids ride on one
  memoised statement per request (only when a page asks). Blocks in either direction outrank the choice.
- Every gate from the map (`STATUS.md` "S3 map"): `CollectionDetailController`, `SystemCollectionDetailController`,
  `PuzzleLibraryController` (+ counts query), `GetPlayerCollectionsWithCounts`, `GetPlayerCollections`,
  `GetBorrowCandidates`, API v1 (`PlayerCollectionItemsResponseProvider`, `PlayerCollectionsResponseProvider`,
  `PuzzleLibraryVisibility`, `PuzzleLibrarySummaryFactory`; `tryFrom()` input accepts `shared` with the processors'
  rules), the detail template's badge. Pages showing a shared collection to a chosen viewer send
  `private, no-store` (the `PrivateProfileRevealedCacheSubscriber` pattern).
- Check the possible leak: `CollectionDetailController` hands the owner's `GetUserPuzzleStatuses` (collection names)
  to the template - make sure a viewer never sees the owner's private / shared collection names.
- "Shared with you": on the owner's library, a chosen viewer sees the shared collections as normal cards; on the
  viewer's own library overview a small section "Shared with you" (one statement, only when they have any -
  remembered in the session like `ViewerUnlistedPuzzles`).
- Account deletion: rows cascade. Blocking somebody does not delete the row (unblock restores it) - documented.
- Tests: `SharedCollectionCanaryTest` (guest, stranger, chosen, chosen-but-blocked either way, owner, owner's
  private profile with/without the chosen viewer on the profile allow list) over web + API v1; add the surfaces to
  `BlocklistCanaryTest` / `PrivateProfileCanaryTest`.

### S4 - Owner tools (P4, P5, P6, P8) - after S1

"Set a field…" and labels from the selection bar are new members-only actions: update
`templates/membership/_benefits.html.twig` + `membership.benefits.items.*` (English here, the locales at the end).
A bulk set changes nothing visible on the cards: it closes the modal and toasts, never refreshes the page.

- Collection page filters / sorts (client-side): card data attributes `data-solved` (owner's / viewer's as the page
  says), `data-lent`, `data-added` (ISO), `data-name` (folded), `data-brand`, `data-ean` (first EAN), filter chips
  "Solved / Not solved", "At home / Lent out" (owner's page only for lent), a sort select for everybody (Recently
  added, Name A-Z, Pieces ↑ ↓, Brand, EAN, + members' Easiest / Hardest), remembered per collection in
  `localStorage`; the filter bar from 4 items as today; "Filter by my fields" link for the owner.
- `SetCollectionItemsCustomValue` (bulk, members, selection bar "Set a field…", modal: field select → value input of
  that type (the `_inputs` partial for one field) → "Set for 12 puzzles" / "Fill empty only"; outcome
  "Set on 10, 2 already had a value"); add the message to `GenericObjectSerializer` redaction and the scrubber's
  frame list; `CustomValuesCoverageTest` entry.
- Text fields offer the player's own earlier values (a `<datalist>` from `GetCollectionItemCustomValues::allOfViewer()`,
  only in the owner's forms - sheet and bulk modal).
- Totals: My data Puzzles tab, a summary strip (puzzles, copies, pieces, solved %, missing pieces, price paid sum) +
  "Unsolved pile" breakdown (brand top 5, piece-count bands) folded; ≤ 2 statements, only on that tab.
- Shelf labels: `collection_labels` (owner only, `noindex`, print CSS, A4 grid 3×8 / "Avery-like" 63.5×38.1 mm,
  choose size: small / large), QR via `bacon/bacon-qr-code` SVG (already a dependency), URL to the sheet;
  "Print labels" in the collection header (whole collection) and in the selection bar (ticked).
- "You own this": site search results and the scanner result line show "In your collection · 2 copies" with "Your
  copy" for a signed-in owner - from `puzzle_statuses` already used there, or one statement on the found puzzles only.

## Wave 2 - S5 - Sold / swapped, copies and "Previously owned", listing photos (D3, D4, D5)

After S1 + S2 are merged (needs copies and photos).

- `MarkPuzzleAsSoldOrSwappedHandler::removeEverywhere()` and the bulk handler per README "Selling and swapping";
  the sold dialog shows the copies line / the "Also remove it from my collection" switch; the message carries
  `keepInCollection` (bool, default per README). `ListingRequestCloser::listingsGoing()` before any delete (rule).
- `PreviouslyOwnedPuzzle` written in the same transaction (values joined: main collection's item first, then oldest;
  photos re-pointed; collection names snapshot).
- My data tab "Previously owned" (list + the row sheet read-only with values + photos, delete), the sold/swapped
  history page links to it for the owner, export section `previously_owned` (values via the export's own reader,
  photos as a count); the sale's price shown from `sold_swapped_item` (no "Sold for" field: the price is on `sold_swapped_item` already - the history shows it through the FK).
- Listing photos (D3): the add / edit listing form of a puzzle the seller owns shows the item's photos (thumbnails via
  `CopyPhotoUrls`) as "Show on the listing" tick boxes; `PublishListingPhotos` copies the ticked objects to public keys
  and writes `sell_swap_list_item_photo`; the marketplace card + detail, the seller's sell/swap list and the listing
  request sheet show the first photo / a small gallery (`|thumbnail`); unticking / removing / selling deletes the
  public copies after commit. API v1 listing answers get an additive `photos` list (public URLs).
- Tests: sold with 1 / 2 / 3 copies, keep / remove, bulk, a request open on the listing, history entry content,
  photos re-pointed, export, listing photos published / unpublished / deleted on sale, canary: a private photo never
  public until ticked.

## Integration (orchestrator)

1. Merge F, then each stream one at a time into `home-collection` after reading its whole diff (client side too).
2. Review agent per stream (bugs, privacy, performance, UX), fixes by the stream's agent.
3. Translator agents for cs, de, es, fr, ja (scratch files, merged by a script), parity script (keys, placeholders).
4. Full gates on the integrated branch: cs, phpstan, schema validate, cache warmup, the whole Project Test Suite;
   every failure classified as drift or regression.
5. Browser walk (own Selenium + `php -S` on the compose network, phone + desktop widths): the sheet, photos upload,
   filters, bulk set, labels print preview, sharing as owner / chosen / stranger, selling with copies, listing photos.
6. Docs: README as built, rules file entries (`marketplace.md`, `my-data.md`), `docs/TODO.md`, `feature_flags.md`,
   membership benefits only if something members-only changed.
7. Launch list for Jan: lily.srv images nginx deny `private/`, cron `prune-copy-photos`, the migration.
8. Browser walk of S1 and S2 right after each merges (no PHP test sees the new JS / SCSS - `run.sh` mounts the main
   checkout's `public/build`; build the worktree's own assets for the walk).
9. **End state: the branch pushed and a draft PR** with the as-built summary, the product calls Claude made (sharing
   free, copies public, D1 default - each flippable in one place) listed first. No merge to main and no lily.srv
   change without Jan's OK.
