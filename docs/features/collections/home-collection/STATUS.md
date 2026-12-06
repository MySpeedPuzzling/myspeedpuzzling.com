# Home collection - status

Living record (newest first). Design: `README.md`, plan: `implementation-plan.md`.

## 2026-12-06

- Jan's answers on the brainstorm: D2 free up to 6 photos, D3 private + ask when listing, D4 Claude decides (copies
  number), D5 keep in history, D6 sharing with chosen people now. D1 explained, default taken (rule stays + "Your
  copy"). Orchestrated build started on branch `home-collection` (worktree `.claude/worktrees/home-collection`).
- Copies are public like the comment ("2 copies" badge when > 1). Sharing with chosen people is free.

## Spike - private storage (2026-12-06, F)

**Result: presigned GET works; S2 can use it.** No streaming-controller fallback needed.

What was run (dev, `APP_ENV=dev`, a one-off PHP container on the compose network; scripts kept in the lab folder
`.claude/worktrees/home-collection-lab/spike-private-storage.php` + `spike-probe-images.sh`):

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

## Launch list (Jan / ops)

- [ ] lily.srv images nginx: deny `private/` **and** allow only `/preset:<name>/plain/` + `/original/` (the spike: a
  base64 source bypasses a path deny) - verify with a throwaway key before the photos are switched on in production
- [ ] lily.srv cron: `myspeedpuzzling:prune-copy-photos` daily
- [ ] The migration runs on deploy (web container boot)
