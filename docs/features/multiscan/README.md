# Multiscan — scan a pile of puzzles, apply one action

**Status:** designed and shipped 2026-09-22 (both stages of [`implementation-plan.md`](implementation-plan.md) in one go, straight to `main`, no feature flag).
**Members only.** All six locales. Web first; native apps work through the existing single-shot bridge (see §9).

## 1. Why

Scanning an EAN today is one puzzle at a time: open the scanner, scan, land on the puzzle, pick an
action, go back. With a pile of 20 boxes ("I lent these to Anna", "these came back", "I bought these")
that is 20 round trips. Multiscan turns it into: scan, scan, scan… one tap.

## 2. What we build on (measured on production 2026-09-22)

| | Count | Share |
|---|---|---|
| Puzzles in the catalogue | 41,043 | |
| … with an EAN | 23,762 | 58 % |
| Distinct puzzles in players' libraries | 18,558 | |
| … with an EAN | 12,655 | 68 % |
| EANs shared by more than one puzzle | 816 | |
| Puzzles carrying several comma-separated EANs | 266 | |
| Change requests that proposed an EAN | 1,228 (723 approved) | |

Consequences:

- **"Not found" is a main path, not an edge case** — roughly one box in three from a real pile. The
  resolution flow (§6) is part of version 1, not a follow-up.
- One EAN can resolve to several puzzles (duplicates pending merge, a brand reusing a code across
  piece counts). Every scan needs a disambiguation step, ideally silent.
- Members already fix EANs through change requests. Multiscan makes that instant and in context.

Existing pieces reused as-is: `barcode_scanner_controller.js` (the browser's detector where it reads EAN-13, zbar
elsewhere - see "Decoder" at the end, checksum + 10-frame confirmation), `SearchPuzzle::allByEan()` (substring match, zeros
tolerated, hidden puzzles excluded), `GetUserPuzzleStatuses` (one query → solved / in library /
wishlist / lent / borrowed / listed, with `lentPuzzleIds`), the single-puzzle handlers
(`AddPuzzleToCollection`, `AddPuzzleToWishList`, `LendPuzzleToPlayer`, `BorrowPuzzleFromPlayer`,
`ReturnLentPuzzle`, `AddPuzzle`), the `#code`-or-name person input, the `PuzzleChangeRequest`
moderation queue.

## 3. UX shape (decided)

**Scan into a tray, then choose one action** — the pattern inventory tools converge on. Rejected:
"choose the action first, every scan applies instantly": a mis-scan (boxes carry a second barcode)
would commit immediately, and lending sends a notification that cannot be unsent.

- One page (`/en/multiscan`, titled *Scanning*), camera running **continuously**; a typed /
  hardware-scanner EAN input is one tap away behind the keyboard button.
- Each scan = one server round trip that resolves the EAN *and* the player's status for it, and
  renders a tray row: cover, name, pieces, brand, status chip (*in library*, *lent to Anna*,
  *borrowed from Petr*, *not in your library*, *2 matches*, *unknown puzzle*).
- Feedback per scan: green flash on the viewfinder, short vibration, short beep, count badge.
  Duplicate = double buzz + low beep + "Already scanned" mini-toast; unknown = long buzz + two-tone.
- **Duplicates never enter the tray** and never cost a request: the browser knows the codes in the
  tray and answers a repeat with a pulse on the existing row and a short note; the server also
  refuses a different EAN resolving to a puzzle already there. The scanner ignores a code for
  ~2.5 s after accepting it, and as long as it stays in the picture (`ContinuousReads`, 2026-12-23).
- **A box with several puzzles comes in whole** (2026-12-23): one entry, everything ticked, a tap leaves out what is missing.
  Design and rules: [`../multi-box/README.md`](../multi-box/README.md) "As built: part 3".
- **Ambiguous EAN**: the row shows a chooser (image + pieces, whole boxes first, "In your library" beside what the player
  has) and is excluded from actions until chosen. Until 2026-12-23 the one already in the library was picked silently; the
  others may be in the same box, so it asks now.
- **A code several puzzles share (a multipack) can be scanned once per puzzle** (2026-10-04). A repeat scan of it
  is no duplicate while one of its puzzles is not in the tray: one left = added straight away, several = a new
  chooser offering only those. It is a duplicate once all of them are in, or while a row of the code still asks.
  The browser lets such codes through its own duplicate check (`data-multiscan-open-eans`).
  "Change" on a row offers only the puzzles no other row holds.
- **Action bar** (2026-12-03, Jan's review of a member's screenshot: the old bar of seven wrapping buttons took a
  quarter of a phone screen and cut off the longer labels) - two rows pinned to the bottom, about 92 px on a
  360-393 px phone, sticky under the content on desktop:
  - row 1: the action as a button (icon, label, "Suggested" while it is a suggestion, ⌄) and Apply with its count
    ("Add 3"; Remove is the white button with a red word, `btn-delete`). No action yet = "Choose action" and Apply off.
  - row 2: what the action needs, no separate label line - the collection picker ("to …") for Add and Move, the person
    picker for Lend / Borrowed (the note folded behind a note button), Remove's "from" select (only collections
    holding scanned puzzles, with counts). Wishlist and Return have no second row.
  - the action button opens the **action sheet**: all seven actions with full labels, grouped "Fits all N" /
    "Fits some" (x of N) / "Fits none" (greyed, with the first puzzle's reason). The sheet holds the radios
    (`#multiscan-action-<slug>`, `data-model="action"`); picking one closes it. Its open state is a LiveProp
    (`actionSheetOpen`), so a scan arriving meanwhile does not close it.
  - Pickers stay Tom Select typeaheads inside `data-live-ignore` (visibility on an outer element), dropdowns open
    upwards. The person picker suggests the people you lend to / borrow from first, then favourites, searches any
    player, and takes a plain name; the collection picker lists yours and creates a typed one (no × - cleared would
    mean the system collection anyway). A re-render that moves a field in the page builds its Tom Select anew:
    `multiscan_picker_controller.js` puts what was picked or typed back into the select first.
    The person picker is in the page only once a person is asked for (and stays while somebody is picked): its people
    are read then, and `data-live-ignore` would keep an earlier, empty one. An id that changes only around a picker does
    not build it anew - the select, whose own id stays, is moved with its first options; both ids must change (the
    brand of a new puzzle). A person has words of their own in front (`multiscan.bar.to_person` / `from_person`):
    "nach" and "do" are for a collection.
- **Suggested action** (`MultiscanTray::suggestedAction()`, recomputed after every scan until the player picks one -
  `action` = '' means not picked): `hint=return` → Return; `hint=wishlist` → Add to wishlist; every scanned puzzle
  lent out or borrowed → Return; a puzzle not in the page's collection (`context`), or without one not in the library
  (borrowed ones aside) → Add to (the page's collection, else the default one); otherwise no guess - "Choose action".
  A suggestion only preselects; nothing is applied without Apply. Apply turns the action applied into the picked one.
- **Skips** (`MultiscanEligibility::ALREADY_DONE_REASONS`): a puzzle already where the action would put it (already
  in that collection, on the wishlist / in the library for Wishlist, only in the Move target) is skipped quietly and
  the recap says "N were already there". Any other reason (lent to someone, not lent, not in a collection, a Move
  row still asking for its source) **blocks**: Apply opens a sheet naming each blocked puzzle and why, with
  "Skip N and continue" (`applySkippingBlocked`) and "Cancel". Nothing eligible = Apply off and the bar says why.
  What goes ahead is still **all-or-nothing** in one transaction.
- **After apply**: every row stays in the pile with its chip refreshed ("In your library", "Lent to
  Anna") - the everyday sequence is *add to library, then lend them* - a recap card says "6 puzzles
  lent to Anna" with the list, camera keeps running. No navigation, no reload.
- **Done rows make room** (2026-12-09, a player's inventory feedback: the 50-row limit made her clear the tray by hand):
  the rows an Apply took - applied or already there - are *done* (LiveProp `doneKeys`, kept in the browser's copy too).
  They stay for the next action, but a scan into a full tray drops the oldest done row instead of saying "full"
  (never an unresolved row or one not applied yet, never the row the sheet works on), and "Clear done N" in the
  tray's header removes them. A row whose puzzle changes is no longer done. **"Clear all"** is a small trash icon
  that asks first ("Clear all N scans from the list? Nothing in your library changes." Cancel / Clear all) - one tap
  never empties a pile.
- **Shared parts** (2026-12-24): the head of the pile is `_part_head`, an error and the recap are `_notice` with `close`, the empty
  pile is `_nothing_here`, the sheets have the corners, shadow, dim and × of a window (they stay `.multiscan-sheet`, not a
  Bootstrap modal). A skipped row says why in words, it has no yellow ground.
- **The foot of "Puzzle not found"** (2026-12-25): with the form of a new puzzle open, "Add puzzle" stands in the foot and stays in
  view while the form scrolls (`form/_end`), before Skip / Cancel and Remove. In the apps with the keyboard up it stays alone.
- **One "Scan" entry point** (2026-12-03, Jan): every page has the same "Scan" (a button under its title, on
  a collection, sell/swap and lend/borrow in the ⋯ beside the buttons) and passes the page only as
  context - the collection page `?context=<collection id or system marker>`, the wishlist `?hint=wishlist`, the
  lend/borrow page `?hint=return`; library, solved, unsolved and sell/swap pass nothing. The collection page lost its
  second button ("Scan to move or remove"). Older links keep working: `?action=` counts as an action already picked,
  `?collection=` presets Add's collection, `?from=` is the context and Remove's "from".

## 4. Actions

Version 1 — only the puzzle varies, the shared input is natural:

| Action | Shared input | Eligible row | Skipped with reason |
|---|---|---|---|
| Add to my library | collection (system or named) | any resolved | already in that collection |
| Move to … (2026-11-04, no "from" since 2026-12-03) | to collection (or a typed new one) | in a collection other than the target | not in any collection (blocks), only in the target (already there), in several and none picked (blocks, the row asks) |
| Remove from … (2026-11-04) | from collection | in that collection | not in that collection |
| Add to wishlist | — | any resolved | already on wishlist, already in library |
| Lend to … | person (`#code` or name), note | resolved, not lent by me | already lent to X |
| Borrowed from … | person, note | resolved, not held by me | already borrowed from X |
| Mark returned / Give back | — | I am owner or holder of an open lend | not lent / not borrowed |
| Mark as solved (2026-12-09) | "when" (optional): a year, then optionally its month and day | resolved, not solved by me (any finished result, solo or pair/team) | already solved (already there - quiet, "N were already solved") |

"Mark returned" (I am the owner) and "Give back" (I am the holder) are one action on the server
(`ReturnLentPuzzles`) and one button whose label follows the rows. Rows can belong to different
borrowers; the recap groups them ("3 from Anna, 1 from Petr").

**A typed owner's name belongs to whoever wrote it** (single and several, 2026-12-29): two players' "Mum" are two people.
Borrowing from a typed name continues a loan only when the borrower holds that very one now
(`LentPuzzleRepository::findByOwnerNameHeldBy()`); otherwise it is a loan of its own, the other player's stays with them
and they hear nothing. Merging duplicate puzzles follows the same rule.

Move takes each puzzle out of the collection it is in (`MultiscanEligibility`, report `sources`): the only one holding
it besides the target; of several, the one the player picked on its row (`pickSource`, LiveProp `moveSources`), else
the page's collection when it is one of them, else the row asks with buttons of only its own collections (reason
`pick_source`). The row shows "A → B". `MoveScannedPuzzlesToCollection` groups the puzzles by source and runs
`MovePuzzlesToCollectionHandler` per group inside its one handler - one transaction.

Move never inherits a target (2026-12-03, from a browser check): from a collection's page Move almost always means
moving out of it, and a guessed target invites a wrong move. When the action becomes Move (picked, `?action=` preset
or restored) and the target is the page's collection or was never chosen by the player (LiveProp `collectionPicked`:
set by the picker's `onUpdated`, a `?collection=` preset other than the page's collection, or a restored tray that
had it), the target becomes `MultiscanTray::NO_TARGET` ('' - distinct from `Collection::SYSTEM_ID`): the picker shows
"Choose a collection", Apply is off and the bar says "Choose where to move them"; rows read "A → …". Back on Add an
emptied target gets Add's default again (the page's collection, else the member's default). The picker sits in
`data-live-ignore`, so `multiscan_controller.js` puts a target the server changed into Tom Select after each render
(`data-multiscan-collection-id`, silently). The action menu counts Move against "any other collection" while its
target would not survive the switch (`moveTargetForReport()`).

Remove reuses
`RemovePuzzlesFromCollection`; its "from" not picked = the page's collection while it holds scanned puzzles, else
the collection holding most of them, pinned when the action is chosen (`MultiscanTray::onActionUpdated()` - a select
showing another value than its prop is re-sent by Live) and kept after Apply.

**Mark as solved** (2026-12-09, a player's inventory of puzzles solved before she joined): one relax result (no time)
per puzzle not solved yet, `MarkPuzzlesSolved` - the same message as the selection bars' "Mark as solved…"
(docs/features/collections/bulk-actions.md "Mark as solved": the date's precision, quiet for followers, the cap).
The bar's second row is "when" with three plain selects - year ("No date" = none), month, day; the month and day
selects are off until the part before them is picked, and what they still hold then is not taken. The date never
disables Apply: a day that does not exist or lies in the future is the error line, nothing written. Not kept in the
browser's copy of the tray (the person and the note are not either). Eligibility reason `already_solved` is one of
`ALREADY_DONE_REASONS`; the recap says "N puzzles marked as solved. N were already solved."

Later (per-puzzle inputs or wide side effects): list for swap/free (sell needs a price per box), remove from library,
mark sold to X (wipes collections + wishlist — never batched blindly).

Batch **lend** re-uses the single handler, so today the borrower gets one notification per puzzle.
Aggregating into one ("Anna lent you 6 puzzles") needs a new notification type — follow-up.

## 5. Reliability rules

- **One normaliser** (`Value\Ean`): digits only, EAN-8 / UPC-A / EAN-13, GS1 checksum, leading
  zeros stripped exactly like `AddPuzzleHandler` stores them. Lookup, link and create all use it, so
  what is stored is what is later found.
- **Errors are not misses.** "Not found" is rendered only after a successful lookup with zero
  matches. A failed request keeps the EAN, shows "Couldn't check, retrying" and retries with backoff.
- **Every row shows the cover image** — a wrong match is caught by eye. Tapping a row reopens the
  chooser.
- **Membership is checked twice**: on the page (controller) and in every write LiveAction (each is
  its own HTTP request).
- **Validate, then mutate.** Batch handlers check every row first and throw before touching
  anything (rolled-back handlers leak through later flushes otherwise).
- **Hidden puzzles** (`hide_until` in the future) are invisible to the lookup on purpose and are
  checked on the write side too: nobody can link an EAN to them or create a duplicate of them.
- **A row's puzzle can change after the scan** (2026-10-08). Merged away: the row becomes the puzzle it
  was merged into (`GetCurrentPuzzleIds`, in a `PreReRender` hook and again before Apply - nothing
  queried while every puzzle exists), or goes when that puzzle is already in the tray. Deleted without
  a merge: the row becomes an unknown code. Turned secret and hidden from the player: Apply takes it
  out with "no longer available … nothing was changed" (`multiscan.error.unavailable`) - never why,
  and never a "try again" that would fail the same way. Its organisers get "still secret until …".
- Link and create are idempotent on the normalised code: a double tap or a retry never makes two
  puzzles or two change requests.

## 6. When the EAN is not found

Five different causes; the UI never lumps them:

1. **Puzzle exists, EAN missing** (most common) → link the code to the right puzzle.
2. **Puzzle not in the catalogue** → quick add.
3. **Wrong barcode** (price label, bundle, promo sticker). A brand-prefix hit ("looks like a
   Ravensburger code", `GetManufacturers::allByEanPrefix`) says it is the right barcode and the puzzle
   is just unregistered; no brand + odd length hints "try the other barcode".
4. **Hidden puzzle** → shown as case 2, but the write side refuses silently (generic message).
5. **Lookup failed** → retry, never "not found".

The person is holding the box at that moment — the only place name and pieces can be read — so the
**resolve sheet opens immediately** and the camera pauses. "Skip for now" is always there.

Paths, in order:

- **Find it in the puzzle database** — search prefiltered by the detected brand, results with cover
  images. Picking one **links the EAN** to that puzzle (permanent: the next person scans clean).
- **Add new puzzle** — brand and EAN prefilled, name + pieces typed, and a **photo of the box, required**
  like on the add form (changed 2026-09-28: the optional photo let 16 image-less puzzles in within four
  days). One quiet line under the name says that everybody will see the puzzle (2026-12-31): here is no "Only me" to choose, that is
  the add form's alone. `AddPuzzle::$puzzlePhoto` is non-nullable and `PuzzleBoxPhoto::constraint()` is the one rule for
  both places; quick-add answers "take a photo of the box first" / "not a usable photo" inline and keeps
  everything typed. The sheet scrolls inside, so a refusal brings its line into sight and a missing photo its field
  (`showInSheet()` in `multiscan_controller.js`, `MultiscanRefusalScriptTest`). The explanation what to do with an
  unknown barcode stands above the search only: with the form open it took the room of a field. The sheet opens at its top,
  the form after "Add as a new puzzle" too (`startSheet()`): `autofocus` on the search had scrolled the explanation away with
  very large letters. The search takes the cursor only where there is a mouse. See "Quick-add photo and never losing the tray" below. Lands unapproved but usable immediately, like the
  add form today. A "Open the full form" link leads to `puzzle_add?ean=…` in a new tab for the rare
  case someone wants everything (identification number, alternative name). The brand is **one searchable
  picker** (2026-11-04, a player's feedback: a native select of 2,000+ brands is a long scroll on a phone):
  `multiscan_picker_controller.js` mode `brand` fetches every brand, approved or not, once from
  `multiscan_brand_options` (`/multiscan-brands.json`, most puzzles first, with logos - not rendered into the
  tray's re-renders), searches name + EAN prefix, and a typed name that is no brand becomes `newBrand` as text:
  `AddPuzzle` gets it and `ManufacturerResolver` makes it the existing brand of that name (case and spacing
  ignored) before it would create a new one (`docs/features/brand-duplicates.md`). Only the selected brand
  (the one the EAN prefix detected) is rendered, `MultiscanTray::selectedBrand()`. A typed name that is left without choosing
  "Add as a new brand" is added too (`createOnBlur`), as in the add form (decided 2026-12-30): without it a whole new name would be gone
  without a word, and a half-typed one is rare - the field shows "+ name", a moderator sees it.
  Its rows are the ones of the add form (2026-12-30, `assets/pick_row.js`, `docs/design-system/forms.md` "The list under a field"): the
  number of puzzles comes as a number and gets its words here, so the answer is the same in every language.
- **On a phone** (2026-12-30) the brand field comes to the top of the sheet's own part and its list ends above the keyboard, as on the
  add form (`LISTS_TO_KEYBOARD`, `bringUpInSheet()` in `assets/search_to_top.js`). Safari moved the page behind the sheet for its fields and
  left it there: once they are left it stands where it was (`onSheetField()` in `multiscan_controller.js`, for everybody, not in the apps).
- **A code typed on a phone** (2026-12-31): when it brings a sheet, or the question which of several puzzles it is, the cursor leaves
  the code's field, so the keyboard does not stand over the answer and nothing is typed into the field behind (`leaveTypedCode()` in
  `multiscan_controller.js`, `MultiscanRefusalScriptTest`). Closing the sheet does not give the cursor back: the keyboard would jump up
  by itself, one tap on the field brings it. A code that is found keeps the cursor for the next one, also when it is
  sent with the button beside the field (`keepTyping()`, an iPhone's number keyboard has no Enter), and its row comes into sight above the
  keyboard: the page moves only when the row is hidden and never so far that the field goes (`showAboveKeyboard()`, `goOn()` in `assets/search_to_top.js` gives a page that ends too early the room). With a mouse nothing
  changed.
- **The search carries into the new puzzle** (2026-12-09): "Add as a new puzzle" after a search starts with the
  name searched for (only while the name is empty) - nobody types it twice.
- **Skip for now** — the row moves to a separate **Unresolved** section under the actionable list,
  with its own count, tappable later. The main list therefore always equals "what the batch will
  touch", and the box is not lost. Unresolved rows survive an apply.

### "Not this one?" - the code is known, the box is another puzzle (2026-12-09)

A player's inventory feedback: when the code is in the catalogue on one puzzle, the tray took it for that puzzle, and
when the box was a different puzzle (brands reuse codes, one code is wrong in the catalogue) she had to delete the
scan, search the site and add the puzzle by hand. Now:

- Every resolved row has a small **"Not this one?"** link (it replaced the icon-only "Pick a different match", which
  did nothing for a code of one puzzle). A code several puzzles share and that offers more goes back to its chooser as
  before; otherwise the **resolve sheet opens for that row** ("Find the right puzzle", naming the puzzle(s) the
  catalogue gives the code), with the ruled-out puzzles never offered (LiveProps `resolvingRow` + `rejectedIds`; the
  brand guess and the brand filter of the search are off - the code says nothing about the box in hand). **Cancel
  keeps the row as it was** - nothing changes until a puzzle is picked or added.
- A chooser of a shared code has **"None of these - find the right puzzle"**: the same sheet with every puzzle of the
  code ruled out.
- **Link**: the row uses the picked puzzle at once; `LinkEanToPuzzle(alsoOnOtherPuzzles: true)` saves a **pending**
  change request proposing the code (union with the puzzle's own codes) - never written at once, since a wrong pick
  would send everybody's scans of that box to a chooser. Without the flag (every other caller) another puzzle carrying
  the code still refuses the link; only secret puzzles carrying it still get the generic failure.
- **Add as a new puzzle**: created carrying the same code (it lands unapproved, so moderators see it); the next scan
  of the code asks which of the two it is. A hidden puzzle carrying the code still refuses, generically.
- Such a row keeps no candidates (the code's puzzles are not this box). The browser's copy remembers the pick, and
  `restore` takes back a pick that is none of its code's puzzles **only when the player may see that puzzle**
  (`SecretPuzzleAccess`) - the id comes from the browser. An open "Not this one?" sheet comes back too (`rejected`
  limited to the code's puzzles, the row found by its puzzle).

**Linking policy** (a wrong link poisons future scans for everyone):

| Puzzle's current EAN | What happens | Audit |
|---|---|---|
| empty | applied immediately | `PuzzleChangeRequest` saved already **approved** (reporter = reviewer = the member) so moderators see it in their list |
| different | the batch uses the chosen puzzle right away; the code is **not** written | `PuzzleChangeRequest` **pending** with `proposedEan = "<existing>, <new>"` (comma list, the merge convention) |
| already contains it | no-op | — |
| belongs to a hidden puzzle | refused, generic message | — |
| belongs to another visible puzzle | refused ("already assigned") - unless the player said the box is a different puzzle ("Not this one?"): the row uses the pick, the code is **not** written | `PuzzleChangeRequest` **pending** with the union |

## 7. Component design

`MultiscanTray` (Live Component) owns the tray; the scanner lives **outside** it so re-renders never
touch the `<video>`. A tiny `multiscan` Stimulus bridge listens for `barcode-scanner:scanned`, calls
`component.action('scan', {ean})`, reads `data-multiscan-*` attributes after `render:finished` to
fire feedback, pause/resume the camera and re-open the native scanner.

State is a `LiveProp` list of rows `{key, ean, puzzleId|null, state, candidateIds}`, addressed by `key` (one code can
have several rows). `candidateIds` holds every puzzle of a shared code, also on resolved rows, and stays empty for a code of
one puzzle or none. A tray rendered before keys existed gets the code as its key (`#[PostHydrate]`). Each render hydrates
rows with **one** `GetPuzzleOverview::byIds()` and the request-cached `GetUserPuzzleStatuses`, so a
scan costs the lookup + 2 queries. Chips, eligibility and skip reasons are computed in PHP by one
`MultiscanEligibility` service that the batch handlers use too — the counts the user sees are the
counts the handler enforces.

Writes are LiveActions that dispatch **one batch message** (`LendPuzzlesToPlayer`,
`BorrowPuzzlesFromPlayer`, `ReturnLentPuzzles`, `AddPuzzlesToCollection`, `AddPuzzlesToWishList`,
`LinkEanToPuzzle`, existing `AddPuzzle`) — never Turbo streams (Hotwire guide rule). Known
exceptions are caught and rendered as an inline error; the tray is never lost on an error.

## 8. Privacy / safety

The page shows only the viewer's own data (their rows, their lend counterparties) and catalogue
puzzles; the person input is free text / `#code` like the lend form. Register it in
`BlocklistCanaryTest` / `PrivateProfileCanaryTest` allowlists with that reason.

## 9. Native apps

The native scanner bridge (`window.onNativeScanResult`) is single-shot and closes after each code.
In continuous mode the bridge re-opens it after the tray acknowledges a scan. Works, feels choppier
than the web camera; a native "multi mode" is an app-side change (follow-up).

## 10. Open follow-ups

Tracked in [`implementation-plan.md`](implementation-plan.md) §"Follow-ups".

## Quick-add photo and never losing the tray

Requiring a camera step inside a scanning session must never cost the scanned pile (2026-09-28):

- **The photo lives in the `multiscan` controller**, not in the file input: picked → shrunk in the browser
  (`assets/image_compression.js`, shared with the add form: ≤ 2000 px JPEG, a 3 MB phone photo uploads as
  ~0.65 MB) → kept per barcode, with a thumbnail + "Retake". The Live Component empties the input it uploaded
  from after *every* answer, failed ones too, so each attempt uploads from a throw-away input
  (`component.files('photo', …)`). Skipping a code and reopening it keeps its photo.
- **"Add puzzle" without a photo opens the camera** instead of sending anything.
- **Failures never show the framework's error modal** (`response:error` → `displayError = false`) - a toast
  says the scans and the photo are kept, and the button works again (managed by the controller:
  `data-loading` never re-enables after a failed request).
- **A retry never creates a second puzzle**: `quickAddId` (LiveProp) is fixed when the resolve sheet opens and
  becomes the new puzzle's id; `createPuzzle` finds an existing puzzle with that id and just uses it.
- **Tray persistence**: after every render the controller mirrors the rows (code, pick, done), action, collection and
  a half-filled quick-add or "Not this one?" sheet (not the photo) to **`localStorage`** (`multiscan-tray:<playerId>`,
  24 h); on page load an empty tray calls the `restore` LiveAction. `sessionStorage` until 2026-12-09: a player lost
  her pile going to the search page and back - a tab, another app screen or a page the phone dropped started without
  it. A tray kept there by an older page is read once and moved. `restore` trusts only the codes - every code is looked up again like a fresh
  scan, a remembered pick is kept only when it is still one of that code's candidates. On phones, opening the
  camera can make the browser drop the page; this brings everything back ("N scanned puzzles are back").


## Decoder: zbar on every platform (2026-10-04, reverted on Android 2026-10-06)

**2026-10-06:** the browser's own `BarcodeDetector` is back wherever it reads EAN-13 (Android Chrome, Samsung Internet,
Chrome on macOS); zbar decodes everywhere else.
- Why: zbar on Android cost about half of the Android scans. Add-form lookups from Android fell from 169 to 92 a day,
  while iOS stayed flat.
- Cause: Chrome opens 640×480, often from the wrong back lens, and zbar cannot read that at a distance the camera focuses
  on.
- The misread described below is still real. It is contained by `Value\EanList` for now.
- Research and the staged plan out of both problems: [`docs/features/barcode-scanner/README.md`](../barcode-scanner/README.md).

What follows is the 2026-10-04 reasoning, kept for the record.

`barcode_scanner_controller.js` (multiscan, the add-time form, the global search) decodes with our own zbar
(`@undecaf/zbar-wasm` + `@undecaf/barcode-detector-polyfill`) on every platform. The browser's own
`BarcodeDetector` is used only when zbar cannot be loaded.

Why: Android's built-in detector (Google's barcode engine behind Chrome and Samsung Internet) sometimes reads the
left half of an EAN-13 with the wrong parity. Every G-coded digit comes back as the L-coded digit one bar module
away, so the first digit becomes 0 and the result is a *different code that still passes the check digit*.
Ravensburger `4005555011897` came back as `0045555011897` (stored without leading zeros as `45555011897`), a Blitz
Puzzle `3770039925052` as `0778649925052`. Our 10-identical-reads rule does not help, because the misread is
stable on a given box and phone. In multiscan the wrong code matched nothing, the player picked the puzzle by name
and `LinkEanToPuzzle` proposed it as an extra code.

Evidence:
- Eight of the nine players who entered such codes scan with Android Chrome or Samsung Internet. Jan's iPhone
  (zbar) never reproduced it, and one player reproduced it at will on her box.
- Across every stored and proposed code (25k), only these two misread forms occur (16 cases, 15 of them
  Ravensburger `4005555`).
- A simulation with 301 catalogue codes × 30 random print and camera distortions:
  - zbar: 4,792 correct reads, 2 wrong, never this parity misread.
  - zxing-cpp (`zxing-wasm` 3.1.4): 5,475 correct, 37 wrong, 11 of them exactly this misread.
  - So zxing is not the alternative: it reads more, but also misreads more.
- Speed: zbar needs ~11 ms for a 640×480 frame and ~31 ms for a 720p frame on an M-series Mac. Android Chrome's
  default camera stream is 640×480.

Reading rules (`barcode_scanner_controller.js`):
- A code is accepted after 10 identical reads, and zbar's `quality > 8` (more than 8 scan lines agree within the frame).
  The native detector reports no quality, so on Android (native again since 2026-10-06) only the 10 reads apply.
- A frame that reads two different codes counts for nothing (two boxes in view, or a misread).
- One decode per camera frame (`requestVideoFrameCallback`, falling back to `requestAnimationFrame`, plus a 250 ms
  safety tick), so the 10 reads are 10 different frames.
- A scan-loop generation guard keeps a quick stop + start from running two loops.
- Vertical scanning stays on (Jan, 2026-10-04): zbar's `X_DENSITY = 0` would be ~2× faster but cannot read a box
  held sideways.
- Checked with Chrome's fake camera: a single code is accepted after exactly 10 frames (~0.47 s), two codes in view are
  never accepted, continuous mode decodes 29-30 times a second from a 30 fps camera, and still does after a stop +
  start.

Second line of defence: the add form and "Suggest a change" refuse `45555…` / `045555…` codes with the full code
as a suggestion (`Value\EanList`).
