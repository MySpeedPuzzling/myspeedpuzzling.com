# Puzzles needing improvement

A work list for players who like to help with the puzzle database (asked for by a player on 2026-10-20: "which
brands should I update first?"). Route `puzzles_needing_improvement` (`/en/puzzles-needing-improvement`, all 6
locales), linked from the footer only ("Help improve puzzles", MySpeedPuzzling column), `noindex, follow`.

## What is listed

Approved, visible puzzles (`hide_until` / `hide_image_until` passed) that miss something - one row per puzzle with
every badge that applies:

| Badge | When | Who sees it |
|---|---|---|
| EAN missing | `puzzle.ean` empty and the box not confirmed to have no barcode (`ean_absent_confirmed_at IS NULL`, docs/features/puzzle-approvals.md "No barcode on the box") | everybody |
| Image needs improvement - "Low resolution: 600 × 441 px" / "Small in the photo: 482 × 340 px" | the puzzle's current `crop_trust` analysis has `resolution` set (`low_resolution_artwork` / `small_original`) and no moderator found this picture big enough (`puzzle.picture_resolution_confirmed_fingerprint`) | everybody |
| Check the picture: may not show the puzzle | the current `crop_trust` analysis has `notThePicture = true` and no moderator confirmed this picture (`puzzle.picture_confirmed_fingerprint`) | admins + community moderators only (`PUZZLE_MODERATION_ACCESS`) - other viewers never get these rows nor the badge |

- `crop_trust` = the image pipeline's quality marks per picture (`puzzle_image_analysis`, analyzer `crop_trust`,
  payload in `docs/features/insights/image-taxonomy.md`, numbers in `image-pipeline.md` §7). An analysis counts only
  while it describes the picture the puzzle has now: `image_fingerprint = PuzzleImageFingerprint::sql('puzzle.image')`
  (a new picture makes it stale until the pipeline looks again). `pictureKind` and `cropNeedsLook` are ignored on
  purpose. Production, 2026-11-23: 5,443 puzzles with a `resolution` mark (2,538 of the strong ones also lack an EAN),
  171 with `notThePicture`.
- A puzzle whose box a moderator confirmed has no barcode at all (World Series puzzles, small makers, older prints) is
  never "EAN missing" - not in the list, no badge, no hint. An EAN stored later clears the confirmation.
- A pending change request proposing an EAN - or "the box has no barcode" - turns "EAN missing" into "EAN suggested,
  waiting for review"; one proposing
  a photo does the same for the image badges ("Image suggested, waiting for review"). Signed-in players only (Jan, 2026-12-04, like the puzzle
  page's "Pending proposal"): guests keep seeing "EAN missing" / "Image needs improvement" - moderation in progress is
  never in a guest's (shared-cacheable) page.
- **Order (Jan, 2026-12-06): work nobody has started comes first.** A puzzle whose every need the filter lists already
  has a suggestion waiting for review (all: the EAN and the image ones; `ean`: the EAN one; `image` / `wrong-picture`:
  the image one) goes after all others - 1,728 puzzles had a pending request that day and filled the first pages.
  Within both groups the most solved first (people scan and search those most), then the id. The same order for
  guests (Jan: the list must not change on sign-in), although guests never see the "suggested" badges. A page
  shifts under a helper as their suggestions push rows to the end - page 2 may skip a few rows that slid up. 48 a page
  (`CataloguePagination`, `?page=`).
- **Why the image needs improving** (Jan, 2026-12-06: "the image seems correct" - a thumbnail of a small picture looks
  fine): the badge names the size of the puzzle's picture from the current `artwork` analysis (`quality.artworkPixels`,
  the artwork found in the photo, fingerprint-checked like `crop_trust`): "Low resolution: W × H px", or "Small in the
  photo: W × H px" when the artwork's longer side is under 80 % of the photo's (a box or table photo - 1,253 of the
  5,448 marked on 2026-12-06). The title says what is wanted (`GetPuzzlesNeedingImprovement::WANTED_IMAGE_PIXELS` =
  700 px on the longer side, the pipeline's `LOW_RES_ARTWORK`). No `artwork` row → the old "Image needs improvement".

## Filters (GET parameters, kept by the pagination)

Pills and one sheet, `docs/design-system/filters.md` (`PuzzlesNeedingImprovementController::filterPills()`); a choice under one pill
counts at once. "Brand" is there with two brands or more, "In my collection" for signed-in players.

- `missing` (`ImprovementNeed`): all (default) / `ean` / `image` (for moderators the wrong pictures too) /
  `wrong-picture` (offered to moderators only; anybody else asking for it gets "all").
- `brand`: brands with at least `GetPuzzlesNeedingImprovement::BRAND_FILTER_MIN_PUZZLES` listed puzzles (plus the
  selected one), counted under the active `missing` and `collection` filters - every brand would be 1 600+ options.
  Within the player's collections every brand counts (a collection holds few puzzles of each).
- `collection=1` "In my collection" (signed-in players only, ignored for guests): puzzles in any of the player's
  collections - the system one (`collection_item.collection_id` NULL) and their own.

The count line names what is listed ("N puzzles needing improvement", "… without an EAN", "… needing a better
image", "… with a wrong picture").

## Check the picture (moderators)

`notThePicture` = the image pipeline's VLM called the picture kind `other`. Measured on production 2026-12-06 (171
marks): nearly all of the 40 most-solved are correct artworks - photographs of real things (macarons, sushi, pins,
gingerbread hearts) read as "not a puzzle" - while a random 30 held ~12 real ones: packaging photos (tubes, tins,
pouches, closed cube boxes) that do not show the artwork. Jan chose (2026-12-06) to keep it worded as a question - "Check
the picture: may not show the puzzle" (filter "Picture to check") - with a way out for false alarms:

- **"Picture is fine"** ("Picture is fine" below) clears it.

## Picture is fine (moderators)

Under "Check the picture" and - since 2026-12-17 - under "Low resolution" / "Small in the photo" when the whole file is at
least 700 px (`PuzzleNeedingImprovement::$resolutionToCheck`; a smaller file is too small whatever was found in it). The
size is that of the artwork the pipeline found in the photo, and it can take a shape inside the artwork for it: an open
book, a chalkboard, an arcade screen (a player's report, 2026-12). `crop_trust` 1.1 catches most of those by itself
(`docs/features/insights/image-pipeline.md`), the button is for the rest.

- The button (moderators only) posts `admin_confirm_puzzle_picture`
  (`/admin/puzzles/{id}/picture-is-fine`, `PUZZLE_MODERATION_ACCESS`, CSRF) → `ConfirmPuzzlePicture` (locked per puzzle)
  with the field `check` (`PuzzlePictureCheck`): two claims, remembered apart - a picture that shows the puzzle may still
  be too small. `shows-puzzle` → `Puzzle::confirmPictureShowsPuzzle()` stores the picture's `PuzzleImageFingerprint` in
  `puzzle.picture_confirmed_fingerprint`, `good-resolution` → `confirmPictureResolution()` in
  `puzzle.picture_resolution_confirmed_fingerprint` (the badge goes for everybody); the mark stops counting while the picture stays the same (a new picture has
  a new fingerprint and is judged again). A `picture_confirmed` / `picture_resolution_confirmed` moderation decision
  (`details.image`) names who did it - the puzzle's history shows "Picture checked: it shows the puzzle" / "… it is big
  enough". No karma (one click; not in `KarmaDerivation`).
  Confirming the same picture again changes and logs nothing; a hidden picture answers 404.
- Turbo gets a stream (`puzzle-report/_picture_confirmed_stream.html.twig`): the badge turns into "Picture checked",
  the button goes, a toast thanks - the list keeps its scroll position. Without Turbo: back to the `return` URL
  (`ReturnUrl`) or the list.

## Row layout (phone first, Vroni's feedback 2026-11)

The shared row of a puzzle (`.puzzle-rows` / `.puzzle-row`, `puzzle-search-filters.md` "A puzzle in a list"): edge to edge on a
phone, two columns of plain rows from 744 px, two columns of white cards from 992 px, "9×" of the shared facts, then all badges in one wrapping row
(`#improvement-badges-<puzzleId>`). What is different here:

- The picture opens big in the lightbox (`zoom` of `puzzle/_row_picture`; the list is one `.gallery` for `gallery_controller.js`, as on
  the puzzle page; the arrows walk the page's pictures) - `puzzle_large`, which never enlarges, so a small picture shows small.
  A puzzle without a picture has no link there; the name is the way to the puzzle page.
- In place of the ⋯ the row's two buttons stand above each other in its side column (`.puzzle-row-side`): "Scan barcode" and
  "Suggest a change" (`#improvement-action-<puzzleId>`) - circles of 44 px, 48 in the Android app; from 1200 px with their words.
  "Suggest a change" is always there, also with a suggestion waiting: the proposal form shows the pending proposals itself.
- How it works stands below the list, so that a phone shows the first puzzles at once.

## Action

"Suggest a change" = the usual `puzzle_suggest_change` form in `modal-frame` for signed-in players (guests go to the
form page through sign-in). A submitted proposal answers with `mark_improvement_row` in `puzzle-report/_stream.html.twig`
plus `proposed_ean` / `proposed_image`: the stream replaces the badges by id - `improvement-ean-<id>` (EAN),
`improvement-image-<id>` and `improvement-wrong-picture-<id>` (photo) - with their "suggested" form; a proposal with
neither fills the hidden placeholder `improvement-proposed-<id>` with "Suggested, waiting for review". A replace whose
target is not on the page does nothing, so other pages are unaffected. One partial renders every badge:
`puzzle-report/_improvement_badge.html.twig`.

## Scan the barcodes of your puzzles (2026-12-07)

Jan (2026-12-07), after the EAN coverage research: players love scanning boxes, yet about 1 in 3 scans finds nothing,
so ask owners to scan the boxes they have at home, and encourage a barcode on new puzzles - **without bothering
anybody: no extra click, nothing that blocks**.

- **"Scan barcode" on a row** (signed-in players, every filter): rows with "EAN missing" and no EAN suggestion waiting
  get a button `#improvement-scan-<puzzleId>` above "Suggest a change". One
  scanner modal for the page (`_barcode_scanner_window.html.twig`, shared with the add form:
  `barcode_scanner_controller.js`, full screen and the shell's own scanner
  in the apps - `data-native-scanner-sheet`), driven by `improvement_scan_controller.js`: the row's button opens it for
  that puzzle (its name under the title), the first code read closes it and is posted (stateless CSRF
  `LinkScannedBarcodeController::CSRF_TOKEN_ID`) to `link_scanned_barcode` (`POST /{locale}/puzzle/{id}/scanned-barcode`,
  `IS_AUTHENTICATED_REMEMBERED`). The controller dispatches multiscan's **`LinkEanToPuzzle`** - the same policy: the
  puzzle has no code → written at once with a self-approved audit change request (1 karma, docs/features/karma.md); it
  got a code meanwhile → a pending proposal of the union; another puzzle carries the code → refused; a secret puzzle →
  refused like any failure. **Free for every signed-in player**: the box in hand is the proof, and multiscan's paid part
  is the batch, not the link. The answer is a Turbo stream (`puzzle-report/_barcode_scanned_stream.html.twig`): the
  badge becomes "Barcode added" (`need: 'ean_added'`) or "EAN suggested, waiting for review", the scan button goes, a
  toast names the code (+ "+1 karma" while karma is visible); a refusal is only a red toast with 422 - the row stays.
- **The banner** `<twig:Collections:BarcodesHint />` on the owner's own puzzle library (the hub where the shelf is
  managed; never another player's page, never guests - not on the collection pages: their statement budget is spent,
  `YourCopyTest`): a tip "12 puzzles in your collection have no barcode yet" / "Scan the boxes so
  everyone finds them faster. You earn karma for each one." / **Scan them** → this list with `missing=ean&collection=1`.
  The number is `GetPuzzlesNeedingImprovement::countBarcodesToScanInCollections()`: the EAN filter's puzzles in any
  of the player's collections **minus those with an EAN (or "no barcode") suggestion waiting** - the player may have
  suggested it already. Shown only while > 0 and no e-mail notice of the account stands above; × dismisses
  it **for good** (`HintType::CollectionBarcodes`, the usual `dismiss-hint`): a nudge that comes back would be the bother Jan ruled out. **One statement**: the dismissal is a
  `NOT EXISTS` inside the count (`countBarcodesToScanInCollections($playerId, HintType::CollectionBarcodes)`), on the
  owner's library only.
- **The add form's new puzzle** (`_solving_time_form.html.twig`, add page and collection mode alike): a muted line
  under the empty EAN field - "Scan the barcode, and the next person with this box finds the puzzle in one scan. You
  earn karma for it." (the karma sentence while karma is visible; an approved puzzle with an EAN earns its adder 1).
  **CSS only** (`_optional-rows.scss`): the input carries a blank placeholder and `.ean-nudge-field:has(input:placeholder-shown)`
  shows the line; any code in the field (typed or scanned) hides it; a browser without `:has()` never shows it. No JS,
  no validation, no handler touched (the add form must never break).

## Puzzle page hint

Signed-in players see one quiet line under the chips of the puzzle page and what they open (Jan, 2026-12-26;
`puzzle/_improvement_hint.html.twig`): "The barcode is missing. Got the box? Scan it". **One thing at a time**: the barcode (never
for a box confirmed to have none), then for moderators the picture that may be the wrong one ("Is this the right picture? Check
it"), then the small picture ("The picture is small. Send a better one").

- **"Scan it"** (below 992 px) opens the scanner's window right there, `improvement_scan_controller.js` as on the list above: the
  code goes on the puzzle at once, the usual message thanks. **"Type the number instead"** in that window and **"Add it"** on a
  computer open "Suggest a change" at the barcode field: a typed number is always a suggestion (`barcode-scanner/typed-barcode.md`).
- The form opens at the field asked for: `?field=ean|photo` on `puzzle_suggest_change` → `opens_here_controller.js` scrolls there
  once the window stands. A refused form comes back without it.
- **Quiet while any suggestion for the puzzle waits**, moderators included: `has_pending_proposals` is known to the page before the
  one statement (`GetPuzzlesNeedingImprovement::hintForPuzzle()`, primary-key lookups) and saves it (`PuzzleDetailQueryBudgetTest`). After a
  scan or a suggestion the streams take `#improvement-hint-<puzzleId>` away without a reload; the window beside it stays, it is
  still closing then. A refused code leaves the line, except one another puzzle has (below).
- Guests and crawlers get nothing.
- **The window closes with the answer**, 1.5 s after the read at the latest: what the answer takes away moves the page while the
  window still covers it. Until the answer is there no second scan starts (`tests/improvement-scan-harness.mjs`).

### "Is it the same puzzle?"

The scanned barcode is on another puzzle: most often the database has the puzzle twice, or somebody took the wrong box. The
message alone left people there, so the line turns into a card (`puzzle-report/_same_puzzle_card.html.twig`; `?card=1` on
`link_scanned_barcode`, the list above keeps its red message): that puzzle in the compact row, the question and two answers.

- **"Yes, the same"** opens a short window, "The same puzzle twice" (`SamePuzzleWindowController`, `_same_puzzle_window`): the two
  puzzles beside each other (`puzzle/_two_puzzles`), "A moderator compares them first. Nothing changes until then." and "Send"
  (`ReportSamePuzzleController`: a report of a duplicate that keeps the barcode, `puzzle_merge_request.scanned_ean`). Nothing to choose
  or fill in: both are known. It stands in the card as a `<template>` and opens with the tap. Closing it leaves the card; the sent report
  takes it away. On a page of its own, and when the barcode is not on that puzzle any more, it is "Report duplicate".
- **Of the player who has just added the puzzle, "Yes, the same" joins the two at once** - next section.
- Not "Yes, report it": it sounds like an accusation, and the words are true for both.
- **"No, a different one"** stores nothing: the card goes, the sentence stays with "Scan again" (a phone or a tablet; a
  computer has no scanner here, and "Add it" would read as this barcode).
- Every answer goes through `same_puzzle_controller.js`. Once the scanner's window has really gone (`modal-open` off the body:
  while it fades out it has no `.show` any more), the card comes into sight whole, above the apps' tab bar, and takes the focus.
- An answer that comes while that window still slides in closes it once it stands: Bootstrap ignores `hide()` before
  (`improvement_scan_controller.js` `close()`, for every way it closes; `tests/same-puzzle-harness.mjs`).
- **Several puzzles** have the barcode: each row (six at most) is an answer and opens the window with it, "No, none of these" under
  them.
- **Only what everybody may see** (`OtherPuzzlesWithBarcode`): a puzzle that is hidden, or whose picture is, gets no card and is not
  picked in the window - the answer stays the short message (`SecretPuzzleRoutesTest`).

### Joined at once: a puzzle added a moment ago

Somebody does not find their puzzle by name, adds it, scans the box afterwards, and the puzzle was here all the time. Jan,
2026-12-30: *"Merged right away only when the same person has just added the new one and nobody else has used it, so nobody can lose
anything. In every other case a moderator decides."*

**All of it must be true** (`JustAddedPuzzle`, read for the card's answer and once more by the merge, when everything is locked):

- They added it themselves at most **48 hours** ago (`JUST_ADDED`). It has no barcode of its own.
- The barcode is on **exactly one** other puzzle, hidden ones counted. That one is older, approved, and in no box with several puzzles.
- Same brand, same pieces, and the new one has no picture, brand code or artist that the older one lacks. Nothing of the two is hidden.
- Everything on the new one is **their own**: results alone or with people without an account, results not shown yet, collections only they add to,
  wishlist, previously owned, stopwatch.
- They have no result on the older one, nor both in one collection or on the wishlist: a merge would drop one of two, or leave two first
  tries.

**It is a list of what is allowed.** Every column of the database that names a puzzle is in `JustAddedPuzzle::ATTACHED` with the rows that
call for a moderator; `JustAddedPuzzleCoverageTest` fails for a new one. When in doubt: `ANYTHING`.

**What happens** (`SamePuzzleAnswer::join()`): a report is stored first, then the merge every moderator uses
(`ApprovePuzzleMergeRequest::ofJustAddedPuzzle()`, source `just_added`). A refused merge leaves the report for a moderator.

- **The older puzzle stays exactly as it is**, its name too. Another name on the new one is suggested to the moderators as one of its other names.
- The page comes again with the older puzzle: a result's page itself (`return`), else the puzzle's. It takes the place of the old one, so Back
  never leads to a puzzle that is gone; its old addresses lead to the older one. "It is one puzzle now, with your result."
- Two taps, two windows, a moderator who was faster: one merge, the same good answer.
- **Somebody has used it between the scan and the tap:** nothing is stored, the card comes back and opens the short window.
- No bell, no line in the feed, no e-mail. No karma and nothing for the Librarian badge: a mistake taken back is no work for others.
- The puzzle's history says who joined them. An admin can take it back like every merge of two (`puzzle-approvals.md` "Reverting a
  merge"); after that "Yes, the same" is a moderator's to answer.
- `scanned_ean` is for the moderators and our numbers only: no API and no page of a player shows it.

### After a saved result

Many puzzles are added together with a result, without a barcode, while the box lies on the table. So the page after a saved
result (`result-page.md`), and the one after a relax, asks with the same line, words and window, right under "What next".
Nothing on the add form asks or waits.

- **Only while the box is at hand** (`RecapBarcodeHint`): for whoever saved the result (not the partners, not an event's import),
  its day known and at most 2 days before the save, the save at most 2 days ago. Not while the page asks for the next puzzle of
  a box: one question at a time.
- **A puzzle nobody approved yet asks too**, unlike on its own page: a puzzle added a minute ago is just that
  (`GetPuzzlesNeedingImprovement::missesBarcode()`). Never a puzzle or a picture a competition keeps secret, nor while a barcode,
  "no barcode" or the report of a duplicate waits for review.
- One statement, asked only for such a result (`ResultBarcodeLineTest`).

## Performance

**2026-12-06, production, the page statement, median of 5 warm runs (before → after the smart order):** all 47 → 59 ms,
`ean` 25 → 29 ms, `image` 48 → 50 ms, all for a moderator ~65 ms. The pending requests (~1,800) are aggregated once and
hash-joined before the cut. The order is **one integer key** (`priority` = solved count, minus `SETTLED_PENALTY` when
settled): a boolean as its own leading sort key made the sort of every listed puzzle much slower (image 85 ms); a hashed
`IN (…)` subplan instead of the join was no faster. The `artwork` analysis is joined for the page's rows only.

Three statements (count, page, brands) in `GetPuzzlesNeedingImprovement`:

- The page is cut first (puzzle + statistics, sorted by solved count + id) and only its rows get the brand, the badges
  and the pending-proposal checks. Sorting by the name as well tripled the page query (2026-10-21) - don't add it back.
- The filter joins only the `crop_trust` analyses that mark something, **by the puzzle id alone**, and compares the
  fingerprint inside a CASE for those rows only. The first version joined every analysis on `(puzzle_id, fingerprint)`:
  the planner hashed `md5()` of all ~41 000 pictures (~25 ms) and read every payload - ~70 ms a statement.
- The EAN filter joins no analysis (as before: count ~2 ms, page ~9 ms, brands ~4 ms).

Measured 2026-11-23 on a copy of the dev database (41 282 puzzles, 17 068 without an EAN) with seeded analyses of the
production shape (41 266 `crop_trust` rows, ~485 bytes each, 5 % stale fingerprints, 5 129 `resolution` marks, 260
`notThePicture`; plus 12 other analyzers = 536 000 rows, 918 MB) - the real query class, best of 7 warm runs, no
parallel workers:

| Filter | count | page | brands |
|---|---|---|---|
| all (default) | 22 ms | 30 ms | 26 ms |
| ean | 2 ms | 9 ms | 4 ms |
| image | 23 ms | 28 ms | 24 ms |
| all, moderator | 23 ms | 31 ms | 25 ms |
| all, the biggest brand (6 075 puzzles) | 10 ms | 13 ms | 24 ms |
| all, the biggest collection (1 722 items) | 5 ms | 5 ms | 5 ms |
| puzzle page hint | 0.15 ms | | |

What is left is reading the `crop_trust` payloads of every puzzle. A partial index halves the image filters (all:
9 / 16 / 13 ms, image: 10 / 16 / 12 ms) - **not added** (a hand-written migration needs Jan's OK); when wanted, a
`custom_*` index per `.claude/rules/database.md`, its predicate word for word the subquery's WHERE in
`markingAnalyses()`:

```sql
CREATE INDEX custom_puzzle_image_analysis_crop_trust_marks ON puzzle_image_analysis (puzzle_id)
WHERE analyzer = 'crop_trust' AND (
    (jsonb_typeof(puzzle_image_analysis.result -> 'resolution') = 'array' AND puzzle_image_analysis.result -> 'resolution' <> '[]'::jsonb)
    OR (puzzle_image_analysis.result -> 'notThePicture' = 'true'::jsonb)
);
```

(200 kB on the seeded copy.)

## Tests

`tests/Query/GetPuzzlesNeedingImprovementTest.php` (every filter, moderator vs player, stale fingerprint, collection,
proposals, the hint) and `tests/Controller/PuzzlesNeedingImprovementControllerTest.php` (page per viewer, the stream,
the puzzle page hint); seeded analyses in `tests/SeedsCropTrustAnalyses.php`.
