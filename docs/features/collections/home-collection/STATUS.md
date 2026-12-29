# Home collection - status

Living record (newest first). Design: `README.md`, plan: `implementation-plan.md`.

## 2026-12-06

- Jan's answers on the brainstorm: D2 free up to 6 photos, D3 private + ask when listing, D4 Claude decides (copies
  number), D5 keep in history, D6 sharing with chosen people now. D1 explained, default taken (rule stays + "Your
  copy"). Orchestrated build started on branch `home-collection` (worktree `.claude/worktrees/home-collection`).
- Copies are public like the comment ("2 copies" badge when > 1). Sharing with chosen people is free.

## Spike - private storage (2026-12-06, F)

**Result: presigned GET works; S2 can use it.** No streaming-controller fallback needed.

What was run (dev, `APP_ENV=dev`, a one-off PHP container on the compose network; scripts kept in
[`spike/spike-private-storage.php`](spike/spike-private-storage.php) + [`spike/spike-probe-images.sh`](spike/spike-probe-images.sh)):

- Wrote `private/copies/0000spike-<hex>/photo.jpg` (a 324-byte JPEG) through the `object_storage` Flysystem
  (`League\Flysystem\Filesystem` = `FailoverS3Adapter` → `AsyncAwsS3Adapter`, bucket `S3_BUCKET` = `puzzle`). Not
  spooled (`UploadSpool::hasPayload()` false) - it reached Garage. Garage answers `GetObjectAcl` with 501
  (`visibility()` is not available there - the known Garage ACL gotcha); nothing sets an ACL on write (the filesystem
  has no `visibility` option on purpose), so the object is as private as the bucket.
- Presigned with the existing service, the call S2 will make:
  `S3QueryPresigner::presign($stores->publicLocation(OnlineMediaStore::Primary), 'GET', $key, [], $now, 900)`
  (`OnlineReferenceImages::previewUrl()` does the same today). Its bucket = `puzzle` = `S3_BUCKET`, endpoint
  `ONLINE_MEDIA_PUBLIC_ENDPOINT` = `http://localhost:19000` (set only on compose `web`; the one-off got it by `-e`).
- From the host (as a browser would): the presigned URL → **200 `image/jpeg`, same SHA-1 as written**; the same URL
  without the query → 403; a changed signature → 403; another key with the same signature → 403; after the delete →
  404. CORS preflight from `http://localhost:8080` → allowed (an `<img>` needs no CORS anyway).
- Images proxy: a **one-off** `nginx:alpine` on `127.0.0.1:19101` with the worktree's conf (the running
  `speedpuzzlingcz-images-cache-1` on 19100 mounts the main checkout's conf and was not touched). **Before the rule
  every shape served the private object** (200): `/original/private/…`, `/preset:puzzle_small/plain/private/…`,
  `/plain/private/…`, `/raw:1/plain/…`, extra options, `priv%61te`, `//`, `/./`, `x/../`, and **a base64-encoded
  source** (`/preset:puzzle_small/cHJpdmF0ZS9…`, `/raw:1/<base64>`) - imgproxy decodes the base64 itself, so a path
  regex alone can never see the key.
- The rule now in `.docker/nginx-imgproxy.conf` (two regex locations, before the existing prefix ones, which are
  unchanged): `location ~ /private/ { return 404; }` (matched against the decoded, normalised path) and an allow-list
  `location ~ "^/(?!preset:[A-Za-z0-9_]+/plain/|original/)" { return 404; }` - the only shapes the app builds
  (`ImageThumbnailTwigExtension`, `UploaderHelper`, `DisplayImages`, `FinishedPhotoRendition`, `ImageCachePurgeList`,
  the warm-up command). **After it every private shape above is a real 404** (153-byte nginx page, no placeholder),
  base64 included; `priv%2561te` reaches imgproxy as a literal key and is not found; the controls (`/original/` and
  `/preset:…/plain/` of a non-private key) still 200. Spike objects deleted, container gone.

**For lily.srv (launch list):** mirror both locations, the allow-list too - a `/private/` deny alone is bypassed by a
base64 source. The same gap exists today for the `online/` deny planned there (test-cup-1.md). Verify on production
with a throwaway `private/` key **before** `COPY_PHOTOS` is on: one 200 through `img.*` is cached by Cloudflare for a
year. Not verified here: production's Hetzner (real ACLs, `ONLINE_MEDIA_PUBLIC_ENDPOINT` empty = `S3_ENDPOINT`), the
Cloudflare layer, and whether lily's imgproxy has `IMGPROXY_ONLY_PRESETS` (it would narrow the allow-list question).

## F - as built (2026-12-06)

Four commits on `home-collection` (not pushed): schema; copy / move / merge; account deletion + tests; flag + include
points. Then the spike + this record.

**Schema** (`migrations/Version20261206174159`, generated against a scratch database built from the committed
migrations - no drift - then hand-edited; mirrored in `tests/bootstrap.php`, registered in `docs/database-indexes.md`):
- `collection_item.copies INT NOT NULL DEFAULT 1`.
- `copy_photo` (id, player_id, collection_item_id NULL, previously_owned_puzzle_id NULL, path TEXT, thumbnail_path
  TEXT, position SMALLINT, caption VARCHAR(80) NULL, upload_metadata JSONB NULL, created_at); all FKs `ON DELETE
  CASCADE`; `CHECK custom_copy_photo_one_parent (num_nonnulls(collection_item_id, previously_owned_puzzle_id) = 1)`;
  partial `custom_copy_photo_item_position (collection_item_id, position)` and `custom_copy_photo_fk_previously_owned`
  instead of Doctrine's full FK indexes; Doctrine's `player_id` index kept.
- `previously_owned_puzzle` (player CASCADE, puzzle, sold_swapped_item SET NULL, copies, comment TEXT, collection_names
  JSONB, owned_since NULL, left_at, how VARCHAR(20), custom_values JSONB NULL); index `(player_id, left_at)` (Doctrine's
  `player_id` one left out as its prefix), `puzzle_id`, `sold_swapped_item_id`.
- `collection_viewer` (owner CASCADE, collection NULL CASCADE, viewer CASCADE, added_at); unique `(collection_id,
  viewer_id)` + partial unique `custom_collection_viewer_main (owner_id, viewer_id) WHERE collection_id IS NULL`;
  indexes on `viewer_id`, `owner_id` (Doctrine's `collection_id` one left out as the unique's prefix).
- `sell_swap_list_item_photo` (listing_id CASCADE, copy_photo_id NULL SET NULL, path TEXT, position, created_at);
  index `(listing_id, position)` + `copy_photo_id`.
- `doctrine:schema:validate` (full, on the migrated scratch database) green; a second `migrations:diff` = no changes.

**Entities and repositories** (plain `readonly` repositories; `get()` throws the `…NotFound` (extends
`NotFoundHttpException`), `save()` = persist, `delete()` = remove; no flush):
- `CollectionItem`: `const MAX_COPIES = 99`, `public int $copies = 1` (private write), `changeCopies(int $copies): void`
  (throws `InvalidCopies` outside 1..99, 422), `keepTheLargerCopiesOf(self $leaving): void` (same player, `max()`).
- `CopyPhoto(UuidInterface $id, CollectionItem|PreviouslyOwnedPuzzle $belongsTo, string $path, string $thumbnailPath,
  int $position, ?string $caption, ?UploadedImageMetadata $uploadMetadata, DateTimeImmutable $createdAt)` - both paths
  must start with `CopyPhotoLimits::directoryOf(<its player>)` (LogicException); player = the parent's. `copyFor(CollectionItem
  $copy, UuidInterface $id): self`, `moveToItem(CollectionItem, int $position)`, `moveToPreviouslyOwned(PreviouslyOwnedPuzzle,
  int $position)` (never across players, always exactly one parent), `changePosition(int)`, `changeCaption(?string)`
  (trimmed, '' = null, > 80 / control characters / invalid UTF-8 → `InvalidCopyPhotoCaption`, 422),
  `uploadMetadata(): ?UploadedImageMetadata`.
- `CopyPhotoRepository`: `get(string)`, `getOwnedBy(string, Player)`, `ofCollectionItems(list<CollectionItem>): list<CopyPhoto>`
  (one statement, by position, id), `ofPreviouslyOwnedPuzzle(PreviouslyOwnedPuzzle): list<CopyPhoto>`, `save`, `delete`.
- `PreviouslyOwnedPuzzle(id, Player $player, Puzzle $puzzle, ?SoldSwappedItem $soldSwappedItem, int $copies, ?string
  $comment, list<string> $collectionNames, ?DateTimeImmutable $ownedSince, DateTimeImmutable $leftAt, HowPuzzleLeft $how)`
  (copies 1..99; the sale must be the player's own); private `customValues` with `customValues(): CustomValues` /
  `changeCustomValues(CustomValues)` (listed in `CustomValuesCoverageTest` like CollectionItem's),
  `puzzleMergedInto(Puzzle)`. Repository: `get`, `getOwnedBy`, `save`, `delete`.
- `CollectionViewer(id, Player $owner, ?Collection $collection, Player $viewer, DateTimeImmutable $addedAt)` (null
  collection = the main one; the collection must be the owner's, the viewer not the owner). Repository: `get`,
  `findOne(Player $owner, ?Collection, Player $viewer): ?CollectionViewer`, `countOf(Player $owner, ?Collection): int`,
  `save`, `delete`.
- `ListingPhoto(id, SellSwapListItem $listing, ?CopyPhoto $copyPhoto, string $path, int $position, DateTimeImmutable
  $createdAt)` - table `sell_swap_list_item_photo`; refuses a `private/` path and another seller's copy photo;
  `changePosition(int)`. Repository: `get`, `ofListing(SellSwapListItem): list<ListingPhoto>`, `save`, `delete`.
- Values: `CopyPhotoLimits` (`MAX_PER_ITEM = 6`, `CAPTION_MAX = 80`, `STORAGE_PREFIX = 'private/copies/'`,
  `directoryOf(string $playerId)` = `private/copies/<lower-case id>/`), enum `HowPuzzleLeft` (`Sold`, `Swapped`).

**Row lifecycle** - `Services\CollectionItemRows` is the one place: `copy(list<array{CollectionItem source, CollectionItem
copy}>)` (values, copies, new `copy_photo` rows on the same objects, one statement) and `becomeOne(list<array{CollectionItem
staying, CollectionItem leaving}>)` (values' gaps filled, the larger number of copies, every leaving photo re-pointed after
the staying item's last position - no cap; call before the leaving item is deleted). It also counts photos moved
earlier in the same unit of work (a merge of several puzzles meets the survivor's item twice). Callers:
`CopyPuzzlesToCollectionHandler`, `MovePuzzlesToCollectionHandler`, `MovePuzzleToCollectionHandler`,
`ApprovePuzzleMergeRequestHandler` (per pair at once - `SystemMessageSender` may flush mid-merge). The merge moves
`previously_owned_puzzle` rows to the survivor (audit inventory key `previouslyOwnedPuzzles`, ids only), the revert moves
them back; `IsPuzzleInUse` and `GetPuzzleHistory` know the table. The data import (`ImportRowAdder`, `UnlistedPairer`)
never makes two items one - it only adds an item where there is none - so it needs nothing.

**Account deletion**: `DeletePlayerHandler` deletes the player's `copy_photo` and `previously_owned_puzzle` rows
(before their collection items) and `collection_viewer` rows where they are owner or viewer;
`DeletePlayerStoredFilesHandler` lists `players/<id>/` and `private/copies/<id>/`. `GetStoredFileReferences` knows
`copy_photo.path`, `copy_photo.thumbnail_path`, `sell_swap_list_item_photo.path`, so a shared object stays while any row
references it.

**Flag** `COPY_PHOTOS`: `.env` 0, `.env.test` 1, compose `web` + `messenger-consumer` 1; parameter `copyPhotos`, Twig
global `copy_photos`; `docs/features/feature_flags.md`. **Include points** (empty, comments only):
`templates/copy_photos/_section.html.twig` (S2), `templates/my_data/_copy_extras.html.twig` (S1),
`assets/styles/_home-collection.scss` (imported by `app.scss`).

**Tests**: `tests/MessageHandler/CollectionItemCopiesAndPhotosTest.php` (11: copies bounds + default, copy, bulk and
single move becoming one with > 6 photos, two `becomeOne` calls in one unit of work, puzzle merge + revert, account
deletion, path / caption / one-parent guards incl. the CHECK, listing photo guard, viewer guards + the main-collection
unique) and `DeletePlayerStoredFilesHandlerTest::testDeletesThePhotosOfTheirOwnCopies`. Gates green: cs, warmup, PHPStan
max, mapping, and 116 tests over the merge, deletion, selection, custom values and coverage suites. The whole suite was
not run (paratest) - CI will.

**Deviations from the plan and why**
- `CollectionItemRows` instead of code in each handler: one rule for copy / become-one, and the handlers no longer name
  the custom-value methods (`CustomValuesCoverageTest` now lists the service instead of the four handlers).
- `GetStoredFileReferences` extended already in F (not S2): without it the orphan clean-up could delete a copied photo's
  shared object.
- Explicit DQL deletes in `DeletePlayerHandler` though the FKs cascade: the handler's existing pattern; the cascade is
  the backstop.
- `HowPuzzleLeft` has only `Sold` / `Swapped`; how a `Free` / `Both` listing maps is S5's decision (open question).
- A CHECK constraint for "exactly one parent" (`custom_copy_photo_one_parent`) - not in the plan.
- A reverted merge does not restore the dropped duplicate item, so the photos it handed over stay on the survivor's
  item (the same as its custom values today).
- `.docker/nginx-imgproxy.conf` also got the allow-list (see the spike): the plan's path regex alone is bypassed.

## S2 - as built (2026-12-06)

Branch `hc-s2` (not pushed), on top of F. The design as built is README "Photos of your copy" → "As built (S2)"; this
is the record of what a reviewer and S1 need.

**For S1 (the "Your copy" sheet):** `{{ include('copy_photos/_section.html.twig', {item_id: item.id, player_id: …,
is_modal: true}) }}` **outside** the sheet's own `<form>` (the sheet's own `return_url` does not leak in - the
section's optional inputs are `copy_photos_section` / `copy_photos_return`; `CopyPhotosSectionTemplateTest`) (the section's actions are forms of their own; nested forms
break). It renders nothing with the flag off or for anybody but the owner, so no condition is needed around it. It
costs one statement (`GetOwnCopyPhotos`) and marks the answer `private, no-store`. Its forms set explicit actions and
answer streams when the `Turbo-Frame` header is there, so it works inside `modal-frame`.

**Files:**
- Routes `src/Controller/CopyPhotos/` (6 single-action controllers, `/{_locale}/your-copy/{collectionItemId}/photos…`):
  `copy_photos_section` (GET), `copy_photos_attach`, `copy_photos_upload`, `copy_photos_remove`, `copy_photos_move`,
  `copy_photos_caption` (POST). Shared: `Services/CopyPhotos/CopyPhotosAnswer` (stream or 303 + flash),
  `CopyPhotoAttacher` (image rule + `AddCopyPhoto` + refusal keys).
- Messages / handlers: `AddCopyPhoto`, `RemoveCopyPhoto`, `MoveCopyPhoto` (`Value\CopyPhotoMove` left/right),
  `CaptionCopyPhoto`, `DeleteCopyPhotoObjects` (async, after commit), `PruneCopyPhotos` (`HandledOutsideTransaction`) +
  `ConsoleCommands/PruneCopyPhotosCommand`. New exceptions `CopyPhotoLimitReached`, `CopyPhotoUnreadable` (422).
  `CopyPhotoRepository::getOnItemOf()`.
- Read side: `Query/GetOwnCopyPhotos` (one statement, `custom_copy_photo_item_position`), `Services/CopyPhotos/CopyPhotoUrls`
  (+ `Results/CopyPhotos/*`), `Twig/CopyPhotosTwigExtension` (`own_copy_photos()`),
  `EventSubscriber/CopyPhotoUrlsCacheSubscriber`. Storage: `Services/CopyPhotos/CopyPhotoStorage`.
- Templates `templates/copy_photos/` (`_section`, `_photos`, `_stream`, `page`), `assets/controllers/copy_photos_controller.js`,
  SCSS block "S2" in `_home-collection.scss`, `copy_photos.*` in `messages.en.yml` (English only - the other locales
  before the PR).
- Config: CSRF stateless id `copy_photos`; `DeleteCopyPhotoObjects` → `async`; `GenericObjectSerializer` withholds
  `caption` of `CaptionCopyPhoto` and `CopyPhoto`.
- Export: `collection_items.photos` (count subquery in the same statement), `docs/features/data-export.md`.
- Tests: `tests/MessageHandler/CopyPhotos/` (handlers, prune), `tests/Controller/CopyPhotos/`, `tests/Services/CopyPhotos/`,
  `tests/Twig/CopyPhotosSectionTemplateTest` (the include S1 uses),
  `PuzzleLibraryExportBuilderTest` (photos column), `CopyPhotosCoverageTest`, `CopyPhotosPrivacyCanaryTest`,
  `CopyPhotosScriptTest` + `copy-photos-harness.mjs`, `Services/Sentry/CopyPhotoCaptionSentryTest`.

**Decisions made in S2 (Claude):**
- A JPEG upload is stored as the optimiser left it (≤ 2000 px, EXIF stripped); anything else is converted to JPEG
  2000 px / 85 - so every key ends `.jpg` and is served `image/jpeg`. Thumbnail 480 px / 80.
- The 7th photo is refused by count without a row lock; the script sends attaches one at a time, so a race needs two
  tabs adding at the same moment (then 7 is possible, the counter shows "7 photos", nothing breaks).
- A stash token that is gone answers the section with a calm note, 200 (not an error): it is almost always a resent
  attach whose first answer got lost.
- "Could not be stored" (storage / database failing) answers 503 and keeps the stash entry; the script keeps the tile
  "Not saved" + "Try again" (same token) instead of putting that stream in place.
- "N photos" instead of "N of 6" above 6 (two items with photos became one - F keeps the union up to 6, so only a
  race or old data gets there).
- The section has its own page (`copy_photos_section`) for the no-JS path and as the stream source for URL refresh.
- Captions: inline field via the ⋯ menu (with JS); always visible under each photo without JS.

**Not verified in a browser** (jsdom covers the logic; the orchestrator's walk should check): the real
`PhotoUpload` against the dev store with the section's tiles; the progress ring and the pending tiles' look at 390 px;
the ⋯ menu panel position in the first / last column and near the bottom of the modal; the lightbox `<dialog>`
above the Bootstrap modal (top layer, focus, Esc not closing the sheet, swipe-free prev/next on a phone); `object-fit`
crops; the file picker with `multiple` on iOS / Android (camera option); `aria-live` status lines with a screen reader;
the no-JS form path (the file input + Upload button) visually; focus after a move / delete / caption save through
a real Turbo stream (jsdom fakes Turbo); the controller through the real webpack build (the harness imports it as an
ES module with every other import faked).

**Open questions:**
- Locales: `copy_photos.*` is English only (brief); the 5 other locales are needed before the PR.
- Should the lightbox support swipe on phones? Not built (buttons + arrow keys only).
- **Index for the reference check:** `GetStoredFileReferences` looks up `copy_photo.path IN (…)` and
  `thumbnail_path IN (…)` (F's query) on every remove and every prune batch of 500 - no index on either column. Fine
  while the table is small; a schema change (two btree indexes, or one on `path` + the thumbnail derived) is F's /
  Jan's call - not done in S2.
- Objects are written without an ACL (as every object: `oneup_flysystem.php` sets no `visibility`), so they are as
  private as the bucket - the spike's finding. Production's Hetzner bucket must stay private (it is today).

## S3 - as built (2026-12-06)

Sharing a collection with chosen people. Branch `hc-s3` (not pushed): the gates + UI commit, the tests commit, this
record. Design of record: `sharing.md`; README "Sharing with chosen people" updated.

**What shipped**
- `CollectionVisibility::Shared` and `CollectionAccess` (one rule, `ResetInterface`, memoised) in the same commit as
  every gate: both detail pages, the library (cards + main card), `GetPlayerCollections(WithCounts)::byPlayerIdForViewer()`,
  `GetBorrowCandidates`, API v1 library / collections / collection items. The four other lists refuse Shared in
  `Player` and their gates are `!== Public`.
- `ShareCollectionWith` / `StopSharingCollectionWith` (owner check via `getOwnedBy()`, 200 cap =
  `CollectionViewer::MAX_PER_COLLECTION`, self and duplicates skipped, never refused because of a block).
- Sharing page `collection_sharing` + add/remove routes, "Choose people…" under the visibility field (edit pages and
  modals, create redirects there), "Shared with N" pill on the owner's collection page and library card, "Shared with
  you" label (collection page, owner's library cards) and section (viewer's own library), `SharedCollectionCacheSubscriber`.
- English texts under `collection_sharing.*` (+ `validators.en.yml` `collection_sharing.choose_player`); S3 SCSS block in
  `_home-collection.scss`.

**Decisions taken (Claude)**
- A private owner's shared collection opens for a chosen viewer only when they are also on the profile allow list
  (the brief: being chosen never reveals a private profile). The sharing page warns and marks those people.
- Blocks never delete rows; unblocking restores access. The handler stores a row despite a block (an error would give
  an admin block away).
- API v1: `tryFrom()` accepts `shared` on create/update (owner's own choice, the gates know it, the list stays a web
  thing); non-owners always see `private`. The owner's own token now gets all their collections from
  `/players/{id}/collections` (additive).
- Adding people to a custom collection needs an active membership (like the collection); the main collection is
  everybody's; removing never needs one.
- "Shared with you" is not session-cached: a cached list would keep showing revoked or blocked collections; it is one
  index lookup on the own library only.
- No CHECK constraint keeping `shared` out of the four list columns - a schema change; the entity refuses it and the
  gates fail closed.

**Not done / open**
- Other locales (by the brief). `templates/membership/_benefits.html.twig` untouched: sharing is free (D6); the
  orchestrator handles the benefits list.
- Unverified in a browser: the TomSelect player picker on the sharing page (same controller as the allow list), the
  "Choose people…" link inside the edit modals (`data-turbo-frame="_top"`), the redirect to the sharing page after
  saving from a modal, the 44 px targets and chip truncation at 390 px, the library "Shared with you" section layout.

**Gates**
- cs: `vendor/bin/phpcs` - 8 / 8 (100%), no violations
- phpstan: `[OK] No errors`
- schema: `[OK] The mapping files are correct.`
- phpunit (targeted, serially): `OK (568 tests, 7876 assertions)` - SharedCollectionCanaryTest, CollectionAccessTest,
  CollectionSharingHandlersTest, CollectionSharingControllerTest, SharedCollectionQueriesTest, GetBorrowCandidatesTest,
  PrivateProfileCanaryTest, BlocklistCanaryTest, the three coverage tests, the collection / system collection /
  library / default collection controller tests, `tests/Controller/Collections`, `tests/Controller/Api/V1`,
  `tests/Controller/BorrowRequest`.
- The whole suite serially was not finished here: the first run ran out of PHP's 512 MB at test 2714 / 20486 in an
  unrelated test (`ImportAddScreensTest`); the rerun was stopped at 24 % on request - the orchestrator runs the whole
  suite on the integration branch.
- Canary mutation check: `canView()` letting any non-private collection through fails 4 of its tests (guest,
  stranger, blocked, private owner).

## Integration record (orchestrator)

- 2026-12-06: F, S1, S2, S3 merged into `home-collection` one at a time after reading each diff. Conflicts only in the
  shared SCSS / STATUS / export columns (`collection_items` carries `copies` and `photos`).
- Whole Project Test Suite on the integrated branch (paratest, 6 workers): 20,567 tests, 1 failure - a new sharing
  test read the database clock (`DatabaseClockCoverageTest`), fixed. cs, PHPStan max, mapping green. The "Your copy"
  statement budgets now count the photos statement (+1 with `COPY_PHOTOS` on).
- Browser walk (own Selenium Chromium + `php -S` on a clone of the dev data, 390 px phone emulation and 1280 px):
  "Your copy" from the card menu, copies stepper, two photos uploaded (the form path: `DIRECT_PHOTO_UPLOADS=0` in the
  walk - the presigned PUT is the add form's proven path), thumbnails through presigned URLs, lightbox (arrow keys,
  a real Esc closes only the lightbox and gives focus back), caption via the ⋯ menu, delete with its confirm, save →
  only the card's comment + "2 copies" badge replaced, toast, no refresh; a guest's collection page / sheet / section
  carry no `private/copies` key or signature; an unsigned storage GET is 403. Sharing page for the main collection
  (favourite added with one tap).
- Fixed in the walk: **the site's CSS variables are `--cz-*`** (`$prefix: cz-`) - every `var(--bs-…)` of the new SCSS
  resolved to nothing (no dividers, no dashed add tile); `tertiary-bg` / `secondary-color` do not exist here (Sass
  grays). Photos are a sheet section like their neighbours; shorter copies / photos texts; the sharing page shows 8
  favourites and the rest behind "Show N more" so the chosen list stays in sight; clearer sharing texts.
- S4 merged after review. Orchestrator changes: a player's own text field turns one-line with suggestions only once
  its texts are short (a new own field / one used for notes keeps the textarea); shelf labels are web only for now.
  Walk (390 px + 1280 px, 368 real cards): **the Not solved / At home chips filtered nothing** - `'0' ?: 'all'` is
  `'all'` in Twig, so their labels clicked the All radio (fixed, pinned by `CollectionFilterToolsTest`); **a sort took
  about a second to the next paint** (every card moved at once) - now painted by CSS `order` in ~30 ms, the cards
  follow in the DOM in idle chunks (focus order = what is seen; `CollectionFilterScriptTest`); small labels let
  brand · pieces wrap; My data totals had no room between the figures (no `column-gap-*` utilities in this build -
  other pages using them have the same gap, outside this branch) and the pile fold got a chevron. Walked fine: Set a
  field (one field = no picker step, "Set on 3 puzzles", selection cleared, 3 rows written), the labels page both
  sizes, "In your collection · 2 copies · Your copy" in the search opening the sheet in the modal.
- S5 merged (conflicts only in the shared SCSS / TODO / STATUS). Walk: listing form with the photo picker → public
  copy `players/<id>/listing-*.jpg`, strip on the seller's list; sold with 2 copies → "1 stays", copies 2 → 1, one
  Previously owned entry. Fixed: My data's four tabs scroll sideways on a phone (the fourth wrapped alone).
- Translations: every new key in cs, de, es, fr, ja (one translator per locale, then a parity check - 0 missing, no
  placeholder drift); English fixed where they found it unclear. fr: "tu" on My data surfaces, "vous" on collection
  pages. The unused `collections.edit_comment.*` removed in all 6.
- Review agent on F + S1-S4 (read-only, no shell; privacy, authorization, Turbo, statements): no confirmed defect -
  S5 reviewed separately (below). The library export read the
  player's fields twice (both sections) - one read now (`onLibraryOfSignedInViewer()`).
- S5 review (an agent with a shell, scratch requests against the test DB): no S5 defect - photo publishing checks every
  id is the player's own photo of that puzzle, unticking deletes the object after commit, `SoldCopyLeavesHome` never
  goes below 1, Previously owned is 404 for others, embargoed secret puzzles hide listing photos, no per-row statement.
  It found an older one: sell/swap add / edit / mark-sold answered a **full-page** form with a 200 stream (the page
  stayed on the form, only a toast) - now a stream only for `Turbo-Frame: modal-frame`, else the redirect
  (`MarkAsSoldSwappedControllerTest::testFullPageFormAskingForAStreamIsRedirectedToo`).
- Final gates after merging main: cs, PHPStan max, mapping, all migrations from scratch = in sync with the
  mapping, Project Test Suite (paratest) 20,771 tests - 1 failure (a test asserting reworded English), fixed and
  re-run green.
- Added: `custom_copy_photo_path`, `custom_copy_photo_thumbnail_path`, `custom_listing_photo_path` (the reference check
  before deleting an object, the daily prune).

## Launch list (done by the orchestrator, 2026-12-06 - Jan: "do everything end to end")

- [x] lily.srv images nginx (`5ef6806`): any `/private/` path 404 **and** only `/preset:<name>/plain/`, `/original/`,
  `/puzzle/` reach imgproxy - the base64-source bypass is closed for `online/` too. Tested locally against a fake
  upstream (21 shapes), then live in the container and through Cloudflare: thumbnails / originals 200, `private/` in
  every shape, a base64 source and foreign options 404. `images-cache` recreated by hand (journal `76998ee`).
- [x] lily.srv cron: `myspeedpuzzling:prune-copy-photos` daily 04:36
- [x] `COPY_PHOTOS` defaults to ON (Jan: no gate needed) - kept as a kill switch (`COPY_PHOTOS=0`)
- [ ] The migration runs on deploy (web container boot) - checked after the merge
- [ ] A `players/<id>/…` key serves like other public pictures (published listing photos) - checked after the merge

## S1 - as built

"Your copy", copies and the public-comment hint (branch `hc-s1`).

**The sheet** is `MyDataPuzzleRowController` (`my_data_puzzle_row`), one sheet for two places: My data's row (as
before) and the card ⋯ menu "Your copy" of the owner's collection pages (custom and system; it replaced "Edit"),
opened in `modal-frame` with `?context=collection&return=<the page>`. Layout: header (picture, name and other names,
brand · pieces), facts (solved N× · best, lent to …, also in …, the collection for a non-member, added on), Copies,
`copy_photos/_section.html.twig` (S2's include point, given `item_id`, `player_id`, `is_modal`), Comment + hint,
My fields, Collection (members). Title "Your copy"; the modal is `data-modal-scrollable` with Save pinned in
the footer, as high as what is in it (until 2026-12-24 `data-modal-sheet`); the page is a card with the same actions at its bottom.

- **One form, controls outside it:** the form `#your-copy-form` holds the comment, the own fields, the collection and
  the hidden `_token` / `return` / `context`; the copies input and Save sit outside it with `form="your-copy-form"`, so
  **S2's photo forms (between Copies and Comment) are never nested in it** - S2 must keep its forms outside
  `#your-copy-form`.
- **Write order:** everything checked first (own fields by `SubmittedValuesChange::problems()`, comment ≤ 500, copies
  a whole number 1-99, the target collection) - any refusal = 422 with everything typed kept and nothing saved. Then
  `EditCollectionItemComment` and `ChangeCollectionItemCopies` (each only when changed), then the fields by the
  never-throwing step, then the move. A POST without `copies` leaves them as they are.
- **Answers:** over a collection page (`context=collection` + `Turbo-Frame: modal-frame` + stream accept) a Turbo
  Stream (`my_data/_your_copy_saved_stream.html.twig`): modal closed, `collection-item-<id>-comment` and
  `collection-item-<id>-copies` replaced, every notice a toast (no flash left in the session), never a refresh. A
  move to another collection removes the card, updates `collection-count` and shows the empty state at 0. Over My
  data: close + refresh with My data's flashes, as before. Without JavaScript: 303 to `return`, else the item's own
  collection page (collection context) or My data's puzzles.
- **Notices over a collection page:** "Your copy is saved." / "Saved. The puzzle is in X now." - or, never beside a
  "saved", "Everything else is saved. Your own fields could not be saved …" / "… The puzzle could not be moved …";
  a move the handler skipped says My data's `not_moved`.
- **Comment hint:** public collection = "Everybody who can see this collection sees the comment. For your own notes
  use Private notes." (eye icon, body colour); not public = a muted "The comment shows with the collection to
  whoever can see it. …". "Private notes" is plain text when the player has that ready-made field for collection
  items (it is right below), else a link to "My fields". The add-to-collection form shows its own version as the
  comment field's help.
- **Copies stepper** (`my_data/_copy_extras.html.twig`, `copies_stepper_controller.js`): − / number / +, 44 px, 16 px
  font, spinners hidden; "−" disabled at 1 and "+" at 99 (server-rendered too), focus moves to the other button when
  the pressed one disables, a step fires `input` + `change`. Help text says the number shows on the page from two
  when the collection is public.
- **The card:** `collections/_item_copies.html.twig` (a "N copies" badge from 2, for everybody) and
  `_item_comment.html.twig` - both wrappers always rendered so a stream can fill them. No new statement on the
  collection page (template only; `copies` is a column of the existing `GetCollectionItems` row).
- **Copies elsewhere:** `CollectionItemOverview::$copies`, API v1 collection items `copies` (additive), the library
  export's `collection_items.copies` (new last column), My data's Puzzles column "Copies" (shown by default, hideable;
  the phone list says "N copies" from 2).
- **`GetYourCopy::ofOwnItem()`** - one statement (item, puzzle with the secret-image mask, brand, collection and
  visibility = `COALESCE(c.visibility, owner.puzzle_collection_visibility)`, other collections holding the puzzle as a
  JSON list, the lending row and its holder), bound to the owner; on `BlocklistQueryCoverageTest` as bilateral
  history. All by primary key / `(player_id, puzzle_id)` - the existing indexes.
- **Statements** (`YourCopyTest`): the sheet's page 9 for a member without fields (was 10: the lazy puzzle + brand
  became one statement - measured before and after), 10 with a field and a stored value, 8 for a player without
  membership (both derived: the same one statement fewer, not measured on the old code); the owner's collection page
  ≤ 10 (measured now; the change there is template-only plus one column of a row already read) and no statement of the
  sheet's. A save does not run `GetYourCopy` (read only when the sheet is rendered).
- **A move saved from elsewhere** ("Add details" over the puzzle page, `return` ≠ the item's collection page) only
  closes the modal and toasts - the card / count / empty-state streams are keyed by puzzle and page, not by item, so
  they are sent only over the page the item left.
- **Old "Edit comment"** (`EditCollectionItemCommentController`): GET 301 / POST 303 to the sheet with
  `context=collection` and a valid `return`; guest → sign-in as before; non-UUID 404 by the route requirement.
  Removed: its form type, form data and template. The route stays (robots.txt, `NativePathConfiguration`, old links).
- **Add details:** the add-to-collection stream's toast links the new item's sheet (`link_frame: 'modal-frame'` - a
  new optional param of `_toast_stream.html.twig`), return = the puzzle page; the item id is read back after the
  dispatch with `GetCollectionItems::getByPuzzleIdAndPlayerId()` (one statement on that POST only).

**Tests:** `YourCopyTest` (guest, another player GET + POST, page + modal, stream answer + second save emptying,
no-JS redirect, My data's refresh answer, six refused copies values, missing copies, comment too long, move,
quiet hint, Private notes named, the card badge for guest / visitor / owner, statement budget, collection page,
Add details), `ChangeCollectionItemCopiesHandlerTest`, `GetYourCopyTest`, `CopiesStepperScriptTest` (jsdom, real
Stimulus), `CollectionItemMyFieldsTest` ported to the sheet, `EditCollectionItemCommentControllerTest` (redirects),
`CollectionDetailControllerTest` (the link, its frame and return), canary / coverage updated, API + export tests.
Gates (`gates.sh`): cs clean (phpcs 8/8), PHPStan max `[OK] No errors`, schema `[OK] The mapping files are correct.`,
phpunit `OK (2120 tests, 326673 assertions)` over My data, custom fields, collections, API v1, export, Sentry
scrubber, the copies handler + F's copies test, every other page rendering the library card or a toast (wishlist,
sell/swap, lend/borrow, unsolved, solved, components) and every top-level `tests/*Test.php` (all canaries and
coverage guards, robots, Claude instructions, script tests). The SCSS block compiles (sass). **The whole suite was
not completed locally**: a serial run stopped at 13 % on PHP's 512 MB limit in an unrelated data-import test (one
process for 20k tests) - CI's shards will run it.

**Not verified in a browser** (for the walk): the modal sheet on a 390 px phone (pinned Save, scroll, no jump when
the 422 comes back), the stepper by touch and keyboard (focus hand-over at 1 / 99), the toast's "Add details" link
opening the modal from the toast container, the card's comment / badge replaced in place with the client-side
filter and sort kept, `expandable-text` on a replaced comment (its controller reconnects on the new element), the
empty state after the last card is moved away, the hint's link leaving the modal (`_top`).

**Open questions / decisions for Jan**
- The ready-made field "Copies" (`StandardCustomField::Copies`) now overlaps the real column - hide it from
  `offered()` and migrate values? (not done: a schema/data decision).
- A move saved from the collection page removes the card from that page (like the bulk Move) - decided so.
- Copies are public (the card badge, the API, for everybody) as the README says; the help text says so only when
  the collection is public.
- `my_data.column.copies` lives in `my_data.*` (the column chooser reads that namespace), not `your_copy.*`.
- `NativePathConfiguration` still names `edit_collection_item_comment` (harmless: it redirects).
- `collections.edit_comment.*` translation keys are unused - left for the locales pass (docs/TODO.md).

## S4 - as built

Owner tools (branch `hc-s4`) - the design of record is README "Owner tools - as built"; the bar's two new actions are
in `docs/features/collections/bulk-actions.md`.

- **Filters and sorts** (`collections/_filter_tools.html.twig`, `collection_filter_controller.js`): Solved / Not solved
  (the viewer's own; "Solved by me" for a visitor, nothing for a guest), At home / Lent out (owner), 7 sorts + the
  members' Easiest / Hardest, remembered per collection in `localStorage`, "Filter by my fields" → My data. Card data
  attributes on collection pages only (`CollectionItemOverview::$ean` + `firstEan()`, `UserPuzzleStatuses::isSolved()` /
  `isLent()`); no statement. `collection_selection_controller.js` recounts once per batch (was once per moved card),
  and not at all when the batch only moved cards (every reported box still on the page - a sort's chunks; 2026-12-12: it
  had recounted every box once per 60-card chunk, ~30 times per sort of 1,754). jsdom (`CollectionFilterScriptTest`,
  real Stimulus, both controllers): a 300-card collection sorted with **0** recounts, a removed card **1**, the same
  order again **0** DOM moves (the scenario had 1,754 cards - the same behaviour, ~40 s more CI).
- **Set a field…** (`SetFieldOnSelectedPuzzlesController`, `SetCollectionItemsCustomValue` + handler,
  `my_fields/set_on_selected_modal.html.twig`): field → value + "Only where it is empty" / "Overwrite"; 422 for an
  invalid or empty value, nothing written; toast without refresh; no-JS 303 + flash. The submit's SELECTs: 6 for any
  selection (4 of the request and the form, the handler's 2). `GenericObjectSerializer` redacts `value`,
  `CustomFieldsForm::$suggestions` too.
- **Suggestions** (`OwnValueSuggestions`): the ready-made short text fields are one line with a `<datalist>` of the
  owner's earlier texts; a player's own text field only once its earlier texts are short (at least one, none of several
  lines) - else, and when the read fails, it keeps its textarea (orchestrator review); Private notes / What to work on
  always a textarea. One statement, only when rendered. "Your copy" with a text field: 11 statements (was 10). Tests:
  `OwnValueSuggestionsTest` (which fields, another player's texts never offered, a failing read), `YourCopyTest` and
  `SetFieldOnSelectedPuzzlesTest` (the rendered input / datalist / textarea).
- **Totals** (`OwnCollectionTotals`, `GetMyCollectionTotals`, `numberTotalsOfViewer()`): 2 statements, Puzzles tab only
  (My data puzzles budget 11 → 13). Pieces bands keyed `under_500` / `from_500`… (YAML reads `500_999` as a number).
- **Shelf labels** (`collection_labels`, `ShelfLabelQrCode`, `collections/labels.html.twig`): 3 statements of its own
  (collections, items, "Where it is"), 7 in all; 168 labels a page; on `SilentFormSubmissionGuard::NATIVE_FORM_ROUTES`
  (a native POST into a new tab) and carries `turbo-cache-control: no-cache` (NativeSnapshotCacheTest). Web only: the
  header's "Shelf labels" and the bar's "Print labels" are hidden in the native apps (`is_native_app()`,
  `CollectionLabelsTest::testTheNativeAppsOfferNoLabelsPrintingThere`).
- **You own this** (`GetOwnCopiesOfPuzzles`, `SiteSearchResults::$ownCopies`): +1 statement signed in with puzzles
  found (`SiteSearchQueryBudgetTest`: 10 for `?q=puzzle`).
- **Membership:** `membership.benefits.items.collection_tools` (English only).
- Coverage: `CustomValuesCoverageTest` (4 files + 2 no-player-id services), `CustomValuesPrivacyCanaryTest` (labels pages),
  `SuspiciousTime…` / `TrackerlessTime…CoverageTest` (`GetMyCollectionTotals` = own), scrubber test. The rating styles
  of `my_fields/_inputs.html.twig` use `--cz-btn-*` (were `--bs-`, which resolved to nothing).

**Gates** (`gates.sh`, serial): cs `8 / 8 (100%)` clean; PHPStan `[OK] No errors`; schema `[OK] The mapping files are
correct.`; phpunit `OK, but some tests were skipped! Tests: 6222, Assertions: 376988, Skipped: 7` over every top-level
`tests/*Test.php`, Collections, MyData, SiteSearch, CustomFields, Api, Native, SellSwap, the collection / library /
list pages, Membership, Sentry, all MessageHandler and Query tests. SCSS compiles (sass). The whole suite was not run.

**Not verified in a browser:** the chips and sort on a 390 px phone and on 1,754 real cards; the bar's ⋯ menu on a
laptop (menu items only there) and "Print labels" opening a new tab with the selection kept; step 2 of "Set a field…"
(focus on the value), the datalist on iOS / Android; the toast without refresh; the labels on real sticker sheets
(named `@page` margins - Safari may ignore them and use 10 mm), the size toggle (`:has()`), print preview; the totals
strip and the folded pile; Enter on "Your copy" in the search overlay closing it and opening the modal. No EXPLAIN was run for the totals statement.

**Open questions / decisions for Jan**
- "Missing pieces" in the totals = how many puzzles have some (not the pieces summed); "Price paid" = a plain sum.
- Each puzzle counts once in the totals (in two collections: the larger copies / number); pieces are × copies.
- Own text fields turn one line only once all their texts are short (orchestrator review); after that a new line
  break can be typed only into a value that already has one.
- Labels: 168 a page (a first print of 1,754 draws ~10 s of QR codes before the cache); the picture is `puzzle_small`
  also on the large label.
- Labels are web only for now (hidden in the apps until printing from the WebView is verified).
- "Set a field…" clears the selection after it (like Move); keeping it for a second field is an option.
- Visitors' chips say "Solved by me" / "Not solved by me".

## S5 - as built (2026-12-06)

Sold / swapped with copies, "Previously owned", photos on a listing. Branch `hc-s5` (not pushed): the code commit,
the tests commit, the docs commit with this record, a review-fixes commit and its docs commit, the secret-picture fix. Design + as built of record: README "Selling and swapping" →
"As built (S5)", "Photos of your copy" → "On a listing - as built (S5)"; marketplace view
`docs/features/marketplace/13-sold-and-listing-photos.md`; export `docs/features/data-export.md` section 10.

**What shipped**
- `SoldCopyLeavesHome::afterSales()` - the one rule of what a sale does at home, called from
  `MarkPuzzleAsSoldOrSwappedHandler::removeEverywhere()` (sold dialog, "Mark as sold to …", bulk). Answers `SaleAtHome`;
  `MarkPuzzleAsSoldOrSwapped` gained `keepInCollection` + `howForBoth`. `HowPuzzleLeft::GivenAway` + `fromListing()`.
- Sold dialog: copies line / "Also remove it from my collection" switch (hidden 0 + checkbox 1, `role="switch"`) /
  sold-or-swapped radios for a "Sell or swap" listing; the toast words the outcome; on a collection / unsolved page a
  puzzle that stays gets its card replaced, not removed. Bulk confirm text explains the rule.
- My data tab "Previously owned" (`/my-data/previously-owned`, `my_data/_tabs.html.twig` shared by the tables), the
  read-only sheet (modal + page) with own values and presigned photos, "Delete entry" with a `<details>` confirm
  (`DeletePreviouslyOwnedPuzzle`); the sold/swapped history links it.
- Listing photos (D3): picker on the add form, edit modal and edit page; `PublishListingPhotos` (copy to
  `players/<id>/listing-<listingId>-<hex>.jpg`, unticked = row now + object after commit, limit 6, orphans kept until
  unticked); `ListingPhotosGoing` beside every `ListingRequestCloser::listingsGoing()` (sold, bulk sold, remove, bulk
  remove, admin remove, merge); 📷 badge + lightGallery strip on the seller's list card, badge on the marketplace card;
  API v1 sell-swap `photos` (snake_case serializer: the key is `photos`, placed before the four insight objects).
- Export section `previously_owned` (+ own fields, photo count).
- `CopyPhotoUrls::ofOwnPuzzle()` / `ofPreviouslyOwnedPuzzle()` (+ `GetOwnCopyPhotos` counterparts, bound to the
  signed-in player). Readers: `GetPreviouslyOwnedPuzzles`, `GetPreviouslyOwnedPuzzleValues` (viewer-bound),
  `GetExportablePreviouslyOwned`, `GetCollectionItems::ownedCopies()`, `GetSellSwapListItems::listingIdOf()`,
  `ListingPhotoRepository::ofListings()`.
- English texts under `previously_owned.*` + `listing_photos.*`; S5 SCSS block in `_home-collection.scss`.
- Guards: `CopyPhotosCoverageTest`, `CustomValuesCoverageTest` (files, the two new public method lists, the sheet
  template), `BlocklistQueryCoverageTest` (two queries, own history), new `ListingPhotosGoingCoverageTest`, new
  `ListingPhotosCanaryTest`.

**Statements**
- Pages not using the feature: none more. The seller's sell/swap list and its API answer: a `json_agg` subquery in the
  existing statement; the marketplace page: a `COUNT(*)` subquery on the page's rows (both by
  `sell_swap_list_item_photo.listing_id`, the FK index). Sold dialog GET: +1 (`ownedCopies`, index
  `collection_item (player_id)` - a player's own rows). Add / edit listing form: +1 (`ofOwnPuzzle`) and, on edit, +1 (`ofListing`)
  +1 (`idsOnObjectsOf`, index `copy_photo (player_id)`, only when the listing shows photos) - only with the flag on. Previously owned list: 1 (`previously_owned_puzzle (player_id, left_at)`); sheet: entry +
  values + fields (only when a value) + photos (only when counted). Export: +1 section, +1 own-field values.

**Decisions taken (Claude)**
- "Sell or swap" listing: the dialog asks sold / swapped (sold preselected); every other way of marking takes sold.
- The wishlist entry goes only when the puzzle leaves home (removed / not owned), as before; never on one copy less
  or kept.
- One copy less: the entry's `collection_names` / `owned_since` are those of the items that held the most copies.
- Photos re-pointed one per stored object (copied items share objects), sorted main collection → oldest → position.
- The picker ticks a photo when its stored object is on the listing (not its row id): a copied item's own row on the
  same object is offered first and must show ticked, or the next save would take the photo off.
- Deleting a private photo takes its public copies off every listing (Jan 2026-12-06: "deleting a photo must go off
  everywhere") - `ListingPhotosGoing::copyPhotosGoing()` in `RemoveCopyPhotoHandler` and
  `DeletePreviouslyOwnedPuzzleHandler`, `PublishListingPhotosHandlerTest::testDeletingThePrivatePhotoTakesItOffTheListingToo`;
  every other way a private row goes (item removed, collection deleted, Undo) cascades in the database
  (`copy_photo_id ON DELETE CASCADE`, changed in the not-yet-deployed migration) - `…RemovingThePuzzleFromTheCollection…`.
- Panther suite on this branch (own server + Chrome, 2026-12-07): the sell/swap add / mark-sold / remove flows through
  the modal pass; 8 failures (6 TomSelect add-to-collection pickers, the add form's brand question, the co-puzzler
  order) fail identically on `origin/main` - older drift of the suite that CI no longer runs (docs/TODO.md).
- API v1 `photos` are absolute URLs through the images host (`UploaderHelper::getPublicPath()`, like a brand's
  `logo_url`), while the item's `image` stays the stored path as before.
- Publishing runs as its own dispatch after the listing save: a photo problem says "Saved, but …" and never loses the
  listing edit. Without the `listing_photos_shown` marker (a form without the picker) the photos are left alone.
- The list's photos on the public sell/swap list card are a small strip under the comment; the card image stays the
  catalogue picture. There is no separate listing detail page - the seller's list card is the listing's detail.
- The Previously owned page is its own route (not a `MyDataTab` case) to keep out of S4's table code; the sheet shows
  every field of the player (archived ones too) that holds a value.
- "Delete entry" uses the stateless `my_data_edit` token (My data's own edits).
- Listing photos follow the puzzle's picture embargo: while `hide_image_until` is ahead, the seller's list, the API
  and the marketplace count show none (a photo of a secret box gives it away) - `ListingPhotosCanaryTest`. Publishing
  is not refused (the seller's own choice; the object key is not guessable and nothing links it).
- Account deletion: the rows go with the player, the public copies with the rest of `players/<id>/`
  (`DeletePlayerStoredFilesHandler`, pinned in its test) - no `ListingPhotosGoing` call needed there.

**Gates** - see the report; summary lines pasted there. The SCSS compiles (dart-sass 1.77, `app.scss`).
Base: branched from `home-collection` at `207c937c7` (not rebased onto later integration commits).

**Not verified in a browser** (for the walk): the sold dialog switch by touch / keyboard at 390 px and the toast;
the card replaced in place on a collection page after "one copy less" / "kept" (copies badge, listing badge gone,
client-side filters kept); the picker tiles (tick state, focus ring, 3 a row at 390 px, presigned thumbnails
loading, `referrerpolicy`); the lightGallery strip on the seller's list (opens, swipes, `|thumbnail` presets for a
`players/…/listing-…` key through imgproxy); the Previously owned list on a phone (long names, the facts line
wrapping), the sheet modal (scroll, focus on open, the `<details>` delete confirm, the stream closing the modal and
removing the row); the "Saved, but …" warning toast after an edit in the modal.

**Open questions / decisions for Jan**
- The images nginx / imgproxy must serve `players/<id>/listing-*.jpg` like other public pictures (no change expected:
  same directory as finished-puzzle photos) - check on lily before `COPY_PHOTOS` goes on.
- A commit failing after `Filesystem::copy()` leaves an unreferenced public object; the daily prune covers
  `private/copies/` only. Extend `PruneCopyPhotos` to `players/*/listing-*`? **Done 2026-12-07** (follow-ups): the
  prune walks `players/` too and takes only listing-photo keys (~80k objects listed a night, measured on production).
- The unused Live component `MarkAsSoldSwappedForm` (+ its template) still exists and uses the old texts - delete it?
  **Deleted 2026-12-07** with its three texts no other page used.
- Bulk "Mark as sold/swapped" on a "Sell or swap" listing records sold; ask in the bulk dialog too?
- Other locales for `previously_owned.*` / `listing_photos.*` are for the locales pass.
