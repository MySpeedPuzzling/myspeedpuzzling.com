# Missed scans ("Unknown barcodes")

Jan's request 2026-12-07, after the EAN coverage research: record every barcode lookup that finds no puzzle, so we know
**why** scans miss (a puzzle we do not have, another edition of one we have, a misread) and which unknown codes matter
most. Until now a miss left no trace.

Production on 2026-12-07 (read-only): 48,877 visible puzzles, 61 % with an EAN; weighted by use far more (9 % of
collection rows and results point to a puzzle without one), so most misses are expected to be boxes the catalogue does
not have. This feature measures that instead of guessing.

## What is recorded

`ean_scan_miss` (entity `EanScanMiss`): one row per missed lookup of a **signed-in player** -

| Column | Meaning |
|---|---|
| `ean` | `Value\Ean::normalized()` (no leading zeros - how the catalogue stores codes) |
| `player_id` | who scanned it (FK, `ON DELETE CASCADE`: an account deletion takes the rows) |
| `surface` | `Value\ScanSurface`: `time_form`, `report_duplicate`, `multiscan`, `global_search`, `puzzle_search`, `site_search`, `unknown` |
| `platform` | `Value\Platform` of the request (`web` / `ios` / `android`, `PlatformDetector`) |
| `input` | `Value\ScanInput` when the screen knows it: `camera` (the browser's scanner) or `native` (the apps' scanner), `typed` (by hand in the add form, typed-barcode.md); null otherwise |
| `scanned_at` | the clock |

Not recorded (`RecordEanScanMissHandler`):
- guests and bots - only signed-in players (every scanner is behind sign-in anyway; the search scanners are members-only);
- a code that is no valid EAN/UPC (`Ean::tryFrom()` null: a typo, a brand code - the camera only reads valid codes);
- a code the scanner lookup finds - the handler asks `FindPuzzlesByScannedEan`, the very lookup of the scanners, so a
  misread it corrects to a catalogue code is no miss, and "miss" means the same on every screen;
- the same code of the same player within an hour (`SAME_MISS_WITHIN`) - the box scanned again is one miss.

A lookup that offers "Is it this one?" suggestions (`docs/features/barcode-scanner/missed-scan-suggestions.md`: puzzles of
the brand whose code sits in the barcode, Open Icecat) **is still a miss** - the code is on no puzzle. When the player
picks a suggestion, `LinkSuggestedPuzzleEanController` dispatches `LinkEanToPuzzle`, and the page derives the miss as
*linked by the player who scanned it* from that change request.

**No resolution columns.** What came of a miss is derived when read (`GetEanScanMisses`), like karma's "derivation, no
ledger": the code is on a puzzle now (`puzzle.ean`, any of its comma-separated codes), and
- an approved change request of one of the players who missed it proposed it → *linked by the player who scanned it*
  (multiscan's link and the scanner's link file one, self-approved when the puzzle had no EAN);
- the earliest puzzle carrying it was added by one of them → *added as a new puzzle by the player*;
- otherwise → *put on a puzzle by somebody else*.

A code on an unapproved or secret puzzle counts as resolved (the lookup finds unapproved puzzles; a secret puzzle's code
can be missed while it is hidden - the page names no puzzle for it beyond its link).

## Where misses come from

| Screen | How |
|---|---|
| Add/edit time form's scanner | `SearchPuzzleByEanController` (`?surface=time_form` in the template's URL, `&input=typed` for a typed number) |
| A number typed straight into the add form's "EAN code" | same controller with `&quiet=1`: **never recorded** - nobody asked for a puzzle, it only decides the line about a box (`docs/features/multi-box/README.md`) |
| "Report duplicate" | same controller (`?surface=report_duplicate`) |
| Multiscan | `MultiscanTray::scan()`, the branch that opens the resolve sheet (camera and typed codes; `input` null) |
| Header search, puzzle search, site search | these search by text, so the scanner itself reports each code it read: `barcode_scanner_controller.js` `_reportScan()` → `navigator.sendBeacon` `POST /scanned-barcode` (`RecordScannedBarcodeController`, form fields `ean`, `surface`, `input`, `_token`), and the handler decides whether it was a miss |

The report attributes come from `_barcode_scanner_report_attributes.html.twig` (signed-in players only - a guest page
renders nothing new). The CSRF token id `scanned_barcode` is stateless (`config/packages/csrf.php`), so rendering it on
every page never starts a session; the endpoint always answers 204 (a bad token, a guest or an invalid code record
nothing - the scanner never waits for it).

**Never slows or breaks a lookup**: every call site goes through `Services\Barcode\EanScanMissRecorder`, which defers
the dispatch to `AfterResponse` (kernel.terminate, after the response went out); a failure there is logged as a warning
by `AfterResponse` and the player never notices. Not routed to `async`: the write is one indexed lookup + an insert,
after the response already.

## "Unknown barcodes" page

`/admin/unknown-barcodes` (`UnknownBarcodesController`, `admin/unknown_barcodes.html.twig`), admins and moderators
(`PUZZLE_MODERATION_ACCESS`, its own `access_control` line above `^/admin`), in the moderation menu (web key menu and the
apps' Moderation sheet - one list, `_admin_menu_items.html.twig`). English, like every moderation page.
- **Still unknown**: codes no puzzle carries, most players first, then the latest; scans, players, brand guessed from
  the prefix (the longest `manufacturer.ean_prefix` entry the code starts with, ≥ 5 digits, approved brands), screens and
  platforms, last/first seen, "Proposal waiting" when a pending change request proposes the code, and "Add puzzle"
  (the moderators' "Add puzzle" page with the code filled in, `admin_add_puzzle?ean=`, back here after the save).
- **Resolved (last 30 days)**: codes missed in the last 30 days that a puzzle carries now, with how and a link.
- Stats line: misses in the last 7 / 30 days, distinct codes of the last 30 days and the share on a puzzle by now.

## Retention and privacy

Player ids are kept on purpose: the hour dedupe needs them, and "linked/added by the player who scanned it" is derived
from them. Rows are never shown to anybody but moderators, and only as counts (no names). No pruning now - a few
thousand rows a month at most. A prune (e.g. rows older than a year, or anonymising old rows) is in `docs/TODO.md`.

## Tests

`RecordEanScanMissHandlerTest` (normalized write, hour dedupe, known/space-listed/invalid codes), `GetEanScanMissesTest`
(grouping, brand by prefix, linked by the scanner, resolved elsewhere, stats), `RecordScannedBarcodeControllerTest`
(signed-in only, cross-site refused, the lookup's `?surface=`), `UnknownBarcodesControllerTest` + `ModeratorAccessTest`
(access, listing).
