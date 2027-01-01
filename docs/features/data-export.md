# Data export: results + puzzle library

Status: **built** (2026-10-07; plan reviewed against the code once, decisions below, "As built" at the end). Today only the results export exists.

## What exists today (results export)

| Piece | File |
|---|---|
| Page (owner only, 403 otherwise) | `ExportPuzzlerDataPageController` → `templates/export-puzzler-data.html.twig` (route `export_puzzler_data`) |
| Download | `ExportPuzzlerDataDownloadController` (route `export_puzzler_data_download`, `{format}` = `json\|xlsx\|csv\|xml`) |
| Read model | `Query\GetExportableSolvingTimes::byPlayerId()`: **one SQL statement**, `fetchAllAssociative()`, mapped to `Results\ExportableSolvingTime` |
| Rendering | `Services\PuzzlerDataExporter` (PhpSpreadsheet for XLSX/CSV, `SimpleXMLElement` for XML, `json_encode` for JSON) |
| Formats | `Value\ExportFormat` (content type + extension) |
| Entry points | user menu (`base.html.twig`), profile ⋯ menu (`player/_header_actions_menu.html.twig`), Settings → Delete account |
| Tests | `tests/Controller/ExportPuzzlerData{Page,Download}ControllerTest.php`; `GetExportableSolvingTimes` is `OWN_DATA` in `BlocklistQueryCoverageTest` |

The pattern we keep: **one statement per dataset, no N+1, built in memory, returned as one `Response`, no async job.**
Size check on the dev copy of the data: the biggest library is 1,722 collection items (wishlist 655, results 2,328,
lend/borrow history 5,196 rows site-wide), so an in-memory XLSX of all library sheets stays small - no streaming,
no queue needed (step 8 measures it on prod-size data to confirm).

## Goal

A player downloads their **whole puzzle library**: every collection (system + custom) with its items, the wishlist,
puzzles lent out, puzzles borrowed, the lend/borrow history, the sell/swap list (incl. the events they bring items to)
and the sold/swapped history - with every piece of information we hold on those rows, the library settings, the
puzzle facts (names, brand, pieces, EANs, brand code, image) and the player's own solving facts per puzzle, so a
spreadsheet answers "what do I own and have I solved it".

The results export keeps its shape **byte-for-byte** (people have spreadsheets and scripts built on its columns);
it only gets the two safety fixes from Q4. New columns go at the **end** (scripts read the CSV by position):
`ppm` (2026-10-09, user request) = pieces per minute per person, `SolvingTime::calculatePpm()` like the website, empty
when the time is not known; then the result's event (2026-10-09, [high-frequency series](events-page/high-frequency-series.md)
P22): `event_id`, `event_name` = the one-time event or edition the result is linked to (picked by the player, or found
by MySpeedPuzzling for a series pick), `event_series_id`, `event_series_name` = that edition's series - or, for a series
pick no edition holds (series-level, a normal and permanent result of the series), the series alone with the two event
columns empty; all four empty without an event. Its `player_rank` / `puzzle_total_solved` are the puzzle page's
leaderboard (fixed 2026-10-07 after a user report - the rank counted every faster attempt and came out above the
total): one entry per player (solo) or exact pair/team with its best non-suspicious time, hidden players left out,
private ones only when the player may see them. A time ranks where it would stand among everybody else's best
times, so the best time carries the leaderboard's rank; a suspicious time has no rank.

Then the MSP rating (2026-11-11, user request: "which of my results count toward the rating, and if not why"):
`msp_rating` = `first_attempt` / `best_time` / `first_attempt_and_best_time` / `not_counted`, `msp_rating_reason` (empty when it
counts) = `not_500_pieces`, `not_solo`, `no_time`, `needs_verification`, `private_profile`,
`puzzle_has_fewer_than_20_first_try_solvers`, `puzzle_difficulty_not_settled_yet`, `older_than_24_months`,
`not_your_best_time_on_this_puzzle`, `outside_your_best_100`, `not_computed_yet` (saved after the batch's last run, every
15 minutes), and `msp_rating_puzzle_first_try_solvers` = the puzzle's public first-try solvers (solo 500-piece results only;
a puzzle counts from 20). `ResultRatingStatus` decides, from what the rating batch stored (`player_rating_entry`,
`puzzle_rating_times`) - the export says what the rating did, it never computes it again. "Counts" = an entry among the
player's best 100 of a portfolio; a player not rated yet has those entries too, and every `first_attempt` one is one of the
20 the qualification asks for. The rating takes one result per puzzle and portfolio (the fastest first attempt, the
fastest result - ties: the earliest), so another result of the same puzzle is `not_your_best_time_on_this_puzzle`.
Still the one statement. The progress towards a first rating (profile card, ladder, add-time recap) counts first attempts
on those counting puzzles only since the same day (`MspRatingCalculator::qualificationProgress()`), with the others shown
apart as "+N first attempts on puzzles that don't count yet".

**`pieces_placed`, `finished_later_seconds`** (the last two columns, since 2026-11-16): an unfinished competition
result - the round's time ran out - has the pieces placed and an empty `seconds_to_solve` (it is no relax solve), plus
its total time when the puzzlers finished it afterwards (`docs/features/competitions-management/unfinished-results-plan.md`).
Empty on every other result. **`time_limit_seconds`** (since 2026-12): its round's time limit the pieces
were placed in (their pace: `pieces_placed` ÷ minutes) - empty on every other result.

**`more_photo_urls`** (the last column, since 2026-12-06): the result's photos 2-5 (`docs/features/result-photos.md`),
space-separated URLs in their order; `finished_puzzle_photo_url` stays the cover. Empty when there are none.

**`kept_going_seconds`** (the last column, since 2026-12-25): an unfinished result that kept going into its online
round's extra time - the seconds its pieces were placed in (their pace: `pieces_placed` ÷ minutes of this, not of
`time_limit_seconds`; `docs/features/online-competitions/extra-time.md`). Empty on every other result.

**`date_precision`** (since 2026-11): how exactly `finished_at` is known - `day`, or `month` / `year` for a
result imported from a spreadsheet that knew no more; `finished_at` is then the first day of that month or year and
keeps its value (`docs/features/data-import/date-precision.md`). Empty for a result without a `finished_at`.

## Own fields (custom fields, 2026-11-14)

A player's own fields (`custom-fields.md`, "My fields") are in both downloads: on every result in the results file,
on every row of `collection_items` and of `previously_owned` (what the copy kept when it left home) in the library file. Only the downloading player's own - `OwnCustomValuesInExport`
takes no player id and resolves the signed-in player itself; a pair partner's values on a shared result are never in
anybody else's file.

**Which fields become columns:** the fields in use for the place (results / collection puzzles) in the player's order
- also while empty, so the shape of the file does not depend on what is filled in -, then every other field that
still holds a value there (archived, or no longer for that place). A player without fields gets the files exactly as
they were.

**One label names a field in every format.** The export's column names are English and fixed whatever the page
language is, so:

- a ready-made field: `custom:<key>` - its fixed key (`custom:price_paid`, `custom:how_i_liked_it`), the same for
  every player and in every language;
- a player's own field: `custom:own:<name>` - the name they gave it (`custom:own:Shelf`). A key has no colon, so
  an own field named like a key is still its own column: `custom:own:price_paid` beside `custom:price_paid`.

| Format | Shape | Values |
|---|---|---|
| XLSX, CSV | one column per field **after every existing column** | number = number, yes/no = `true` / `false`, date = `Y-m-d`, rating = number 1-5, tags joined with `", "`, one of a list = the stored choice (a ready-made list's key: `like_new`, `cardboard`) |
| JSON | an object `custom` as the last key of the row: `{"custom:price_paid": 12.5, "custom:own:Shelf": "top"}` | typed: number, boolean, list of tags, rating as a number, date as a `Y-m-d` string; `null` = empty. Every row has every label |
| XML | `<custom name="custom:price_paid">12.5</custom>` children after the row's other elements (a field's name is no valid element name) | text; tags as `<tag>` children: `<custom name="custom:my_tags"><tag>cats</tag><tag>sky</tag></custom>`; an empty element for an empty field. A character XML 1.0 can not hold (a control character, U+FFFE, U+FFFF) is left out - new values never have one, a value stored before that rule might |

- **Nothing that was there changed:** no existing column was renamed, moved or removed, in either file;
  `PuzzleLibraryExportBuilder::FORMAT_VERSION` stays 1 (columns were added). The other library sections have no own
  fields. `OwnFieldsInExportsTest` compares every format with and without the fields.
- **Every spreadsheet cell goes through `SpreadsheetSafeValue`**, a header is written as text: a value or tag starting
  with `=`, `+`, `-`, `@` is text in XLSX and gets the leading `'` in CSV; markup in a field's name is an attribute
  value in XML and a string in JSON.
- **Cost: the player's fields + one statement of values per section** - two for the results (`GetCustomValues::allOfViewer()`),
  three for the library (`GetCollectionItemCustomValues::allOfViewer()` + `GetPreviouslyOwnedPuzzleValues::allOfViewer()`,
  the fields read once - `OwnCustomValuesInExport::onLibraryOfSignedInViewer()`), **one** for a player without any field; constant in the number of
  results, items, fields and values (`MyFieldsExportTest`; the library's own guard "a larger library costs no more"
  is unchanged and green). The exports' own queries select nothing of the values.
- The CSV ZIP's README gets two lines about the `custom:` columns when a section has any.

## Puzzle chess (2027-01-01)

Kept games (`puzzle-chess.md` "The saved game") are in the results file, each from the player's own side: `puzzle_chess_games` is the last element of the
JSON, a list after the records in the XML and a second sheet in the XLSX. Not in the CSV, which has room for one list. Without a kept game, and with
`PUZZLE_CHESS` off, every file is byte for byte what it was, and the page does not mention them. Somebody the player may not see is "another puzzler".

## The structure: one export = a set of flat sections

The library export is a list of **sections**. A section = a name (snake_case, English, like the existing headers),
a fixed ordered list of columns and its rows. Every format renders the same sections, so "JSON key = XLSX sheet =
CSV file name = XML element" and one test of the section model covers all four formats.

| Format | Shape |
|---|---|
| XLSX | one workbook: sheet `about` first, then one sheet per section (sheet name = section name, ≤ 31 chars), header row bold + frozen, empty sections still get their header row |
| JSON | `{"export": {meta}, "collections": [...], "collection_items": [...], ...}` - every section a list of objects |
| CSV | **ZIP** with one CSV per section (`collection_items.csv`, ...) + `about.csv` + `README.txt` (what each file is) - a single CSV cannot hold 9 tables. `application/zip`, `.zip` |
| XML | `<puzzle_library format_version="1" generated_at=".."><about>..</about><collection_items><record>..</record></collection_items>...</puzzle_library>` |

Sections stay **flat** in every format (no items nested inside collections in JSON/XML): one model, and the JSON
round-trips to the same tables a spreadsheet user sees. Rows reference each other by ids (`collection_id`,
`puzzle_id`, `lent_puzzle_id`, `sell_swap_item_id`).

Language: column names, enum values and README are English; the only translated values are the names of the built-in
lists (system collection) in the request locale. README.txt says so.

### `about` (JSON `export` object, XML `<about>`, XLSX/CSV a two-column key/value sheet)

- `format_version` (1), `generated_at` (UTC, ISO 8601, from `ClockInterface`), `player_id`, `player_code`,
  `player_name`, `timezone` (IANA, null while not known - `player-timezone.md`), `birth_year` (null while not given -
  `player-birth-year.md`), `sections` (name → row count). Bump `format_version` only on a breaking change (removed/renamed
  column); adding columns is not breaking.
- **Library settings** (own data, nothing else holds them): `puzzle_collection_visibility`,
  `wish_list_visibility`, `unsolved_puzzles_visibility`, `solved_puzzles_visibility`, `lend_borrow_list_visibility`,
  `collection_display_mode`, `default_collection_id` (the collection the pickers preselect - a `collection_id` of the
  `collections` section, the system collection's id while none was chosen), and the sell/swap list settings (`description`, `currency` resolved as below,
  `shipping_info`, `shipping_countries`, `shipping_cost`, `contact_info`) from `SellSwapListSettings`.

### Shared puzzle columns (appended to every item section)

So each sheet is readable on its own (the results export is denormalised the same way):

| Column | Source |
|---|---|
| `puzzle_id` | `puzzle.id` |
| `puzzle_name`, `puzzle_name_language` | `puzzle.name` (main title), `puzzle.name_language` |
| `puzzle_other_names` | `PuzzleNames::fromJson(puzzle.alternative_names)`, joined `"Name (de), Name (fr)"`; a name without a language has no bracket |
| `brand_name` | `manufacturer.name` |
| `pieces_count` | `puzzle.pieces_count` |
| `ean` | `EanList::fromStored(puzzle.ean)->display()`, `", "`-joined (same as the puzzle page's `puzzle_eans()`) |
| `brand_code` | `BrandCodeList::fromStored(puzzle.identification_number)->display()`, `", "`-joined |
| `puzzle_url` | absolute URL of `puzzle_detail` in the request locale |
| `puzzle_image_url` | `puzzle.image` through the uploaded-assets base URL, **empty while `hide_image_until` is in the future** (same `CASE` as every list query, `:now` from `ClockInterface`) |
| `my_solved_count` | how many results the player has on this puzzle (solo + every pair/team they are a registered member of) |
| `my_first_solved_at`, `my_last_solved_at` | `COALESCE(finished_at, tracked_at)` min/max |
| `my_best_solo_seconds`, `my_best_solo_time` | best solo time (never a suspicious one), raw + `HH:MM:SS` |
| `community_solved_count` | `puzzle_statistics.solved_times_count` (what the list pages show as "Completed N×") |
| `difficulty_tier` | **members only**, `DifficultyTier::toApiValue()` (stable token, same as the API); empty for others - the header stays the same so files compare across a membership change; same rule as `ResolvePuzzleListInsights` |

Hidden puzzles (`hide_until`) keep their name and codes (the player put the placeholder on their own list, and only the
player gets this file); only the image follows `hide_image_until`. The list pages keep the name for the owner too, but show
no codes of a hidden puzzle to anybody (`PuzzleSecrecy::sqlCodes()`).

"Unsolved" is **not a section**: it is derived (collection + borrowed minus solved) and `my_solved_count = 0` filters
it in one click; a separate sheet would only duplicate rows.

### Sections

1. **`collections`** - one row per collection incl. the system one:
   `collection_id` (system = `Collection::SYSTEM_ID`, `__system_collection__`, so it joins to `collection_items`),
   `is_system_collection`, `name` (system = translated `collections.system_name`), `description`, `visibility`
   (`public|private`; system = `player.puzzle_collection_visibility`), `created_at` (system = empty), `item_count`,
   `type`, `icon`, `color` (what the collection is for and the look it shows - docs/features/collections/types-and-look.md;
   system = `owned` and its own look; added 2026-12 as new columns, `FORMAT_VERSION` unchanged).
2. **`collection_items`** - one row per `collection_item`: `collection_item_id`, `collection_id` (system =
   `__system_collection__`), `collection_name`, `added_at`, `comment`, `copies` (how many of the puzzle the player keeps
   in that collection, 1-99), `photos` (how many photos of the copy the player keeps on it - a count, never a URL:
   home-collection README "Photos of your copy") - both added 2026-12 as new columns, `FORMAT_VERSION` unchanged -,
   `done_at` (when a To do, Ordered or Wishlist item was done, else empty; added 2026-12 too) +
   shared puzzle columns + `added_by`, the last column (who put it on a shared collection when it was not the player: the
   name as they may see it, "Hidden Puzzler" or "Former player", else empty; added 2026-12, `FORMAT_VERSION` unchanged). A puzzle in three
   collections = three rows (that is the truth of the data).
3. **`wishlist`** - `wish_list_item_id`, `added_at`, `remove_on_collection_add` + shared puzzle columns.
4. **`lent_out`** - `lent_puzzle` where `owner_player_id = me`: `lent_puzzle_id`, `lent_at`, `notes`,
   `current_holder_name` (registered player's name, else `#CODE`, else the free-text name), `current_holder_code`
   (registered only), `current_holder_is_registered` + shared puzzle columns.
5. **`borrowed`** - `lent_puzzle` where `current_holder_player_id = me` and I am not the owner (same condition as
   `GetBorrowedPuzzles::byHolderId`): `lent_puzzle_id`, `lent_at`, `notes`, `owner_name`, `owner_code`,
   `owner_is_registered` + shared puzzle columns.
6. **`lend_borrow_history`** - every `lent_puzzle_transfer` where I am from / to / owner (same condition as
   `GetLendBorrowHistory::byPlayerId`): `transfer_id`, `lent_puzzle_id` (empty once the loan ended),
   `transferred_at`, `transfer_type` (`initial_lend|pass|return`), `from_name`, `to_name`, `owner_name`,
   `my_role` (`owner|from|to`, comma-joined when several), `is_active` (`lent_puzzle_id IS NOT NULL`) + shared puzzle
   columns (the puzzle may be gone: `LEFT JOIN`, columns empty).
7. **`sell_swap`** - `sell_swap_list_item`: `sell_swap_item_id`, `added_at`, `listing_type`, `price`, `currency`,
   `condition`, `comment`, `published_on_marketplace`, `reserved`, `reserved_at`, `reserved_for_name` (the
   player's name, or the one the seller wrote by hand) + shared puzzle columns. `currency` = the list's currency **at export
   time** (prices are stored without one): `custom_currency` when `currency = 'custom'`, else `currency` - the same resolution
   as `GetMarketplaceListings`. Last columns (2026-12-30, `FORMAT_VERSION` unchanged): `box_name`, `box_puzzles` (names,
   `; `-joined) - the offer and its price are for a whole box, the puzzle columns show the first one that may be shown
   (`ExportableBox`, `OfferedPuzzle::sqlDescribedBy()`; the same on `sold_swapped` and `previously_owned`).
8. **`sell_swap_events`** - every `sell_swap_list_item_event` of my items, **including rows the site no longer shows**
   (kept after the event ends or I stop going): `sell_swap_item_id`, `puzzle_id`, `puzzle_name`, `event_id`,
   `event_name`, `event_date_from`, `event_date_to`, `added_at`, `currently_shown`, `box_name` (`currently_shown` = the marketplace label rule:
   `GetMarketplaceEvents::SQL_QUALIFIES` + `sqlPlayerGoing()`, with `:marketplace_today` from
   `GetMarketplaceEvents::todayParameter()`; the statement joins `competition c` + `competition_series cs` because the
   fragment uses both aliases). Only the short puzzle columns here - the full ones are on the `sell_swap` row.
9. **`sold_swapped`** - `sold_swapped_item` where `seller_id = me`: `sold_swapped_item_id`, `sold_at`,
   `listing_type`, `price`, `buyer_name` (registered name / `#CODE` / free text), `buyer_code`, `buyer_is_registered`, `currency` +
   shared puzzle columns. `currency` (added 2026-12-26, `FORMAT_VERSION` unchanged) is the one the sale remembers; sales
   from before got the one their seller used that day, empty = none was set (docs/features/marketplace/13-sold-and-listing-photos.md).
10. **`previously_owned`** (added 2026-12 with the home collection, S5 - a new section, `FORMAT_VERSION` unchanged) -
    `previously_owned_puzzle` where `player_id = me`: what a puzzle that left home kept
    (docs/features/collections/home-collection/README.md "Selling and swapping"): `previously_owned_id`, `left_at`,
    `how` (`sold|swapped|given_away`), `copies`, `comment`, `collections` (the names it was in, `; `-joined, the main
    collection worded as `collections.system_name`), `owned_since`, `sold_swapped_item_id` (empty once that row is
    gone), `price`, `buyer_name`, `buyer_code`, `buyer_is_registered` (from the linked sale, worded as `sold_swapped`),
    `photos` (a count - never a key or URL), `currency` (the sale's, added 2026-12-26) + shared puzzle columns + the player's own fields
    (`OwnCustomValuesInExport::onPreviouslyOwnedOfSignedInViewer()` - the fields for collection puzzles, then any other
    field an entry holds; read by `GetPreviouslyOwnedPuzzleValues::allOfViewer()`, one statement). Index:
    `previously_owned_puzzle (player_id, left_at)`.
11. **`event_photos`** (added 2026-12 with Galleries E2 - a new section, `FORMAT_VERSION` unchanged;
    docs/features/galleries.md §4.7) - `event_photo` where `community_uploader_id = me`: the photos the player uploaded to
    events' Community tabs, every one of them (a draft's or a hidden one too - their own files), not those they removed:
    `event_photo_id`, `event_id`, `event_name`, `event_series_name`, `uploaded_at`, `hidden_by_event` (the event's team
    hid it), `photo_url` (the `/original/` file - their own upload). Official photos are the event's, never here.
    Empty until Community uploads exist (E3). One statement (`GetExportableEventPhotos`).
12. **`event_puzzles`** (added 2026-12 with events' collections - a new section, `FORMAT_VERSION` unchanged;
    docs/features/collections/event-collections.md) - `event_collection_entry` where `player_id = me`: the puzzles the player
    added to an event or a whole series, also where the list is turned off or they are not going any more:
    `event_puzzle_id`, `event_id`, `event_name` (both empty for a series' list), `event_series_id`, `event_series_name`,
    `added_at` and the puzzle's columns. Never who else brings the puzzle; a puzzle that is secret at the moment is left out.
    One statement (`GetExportableEventPuzzles`).

Deliberately **not** in this export (candidates for a later "everything" export): ratings given/received
(`transaction_rating`), conversations, notifications, profile settings, puzzles bought by me
(`sold_swapped_item.buyer_player_id = me`), results (already their own export - see Q2).

#### `comments` (2026-12-09)

The player's own comments on results (`GetExportableComments`, docs/features/home-feed/phase-4-comments.md): their
text, the result's id and puzzle (name, pieces), whether it is a reply, written / edited / deleted dates - only rows the
player wrote (deleted ones until the prune removes them),
never another player's comment or id, nor who commented on the player's results.

#### `puzzle_qa` and `puzzle_qa_helpful` (2026-12-11)

The privacy policy's "Your questions, answers and tips are part of your data download" (`GetExportablePuzzleQa`,
docs/features/home-feed/phase-5-puzzle-qa.md). `puzzle_qa`: every question, answer and tip the player wrote - `entry_id`,
`kind`, `question_id` (an answer's question), `puzzle_id`, `puzzle_name`, `pieces_count`, `language`, `text` (null once
erased: 30 days after a delete), `written_at`, `edited_at`, `deleted_at`, `deleted_by` (author / moderator / account /
merge); deleted ones too. `puzzle_qa_helpful`: the player's Helpful marks - `entry_id`, `entry_kind`, the puzzle,
`marked_at`. Never another player's words or id, nor who answered the player's questions or marked their entries.
One statement each.

#### `reactions` (2026-12-09)

The player's own applause (`GetExportableReactions`, applause rows only - "Want it" was removed 2026-12-09): puzzle, kind, date - never another player's
id, nor who reacted to the player's results (docs/features/home-feed/phase-3-reactions-share.md).

### Privacy and safety rules

- **Own data, everything included**: private collections, unpublished listings, notes, contact info - it is the
  player's own data (GDPR access/portability), so custom collections export **regardless of membership** (Q1).
- Counterparties (holder, owner, buyer, reserved-for) are **bilateral history**: shown exactly as the lend/borrow and
  sold pages show them, not filtered by the blocklist (`player-blocklist.md`: "bilateral history … deliberately
  unfiltered"). New queries get `OWN_DATA` / `BILATERAL` entries in `BlocklistQueryCoverageTest`. No `is_private` is
  selected, so `PrivateProfileQueryCoverageTest` stays green. Counterparty **ids are not exported** (only public
  codes), same as the results export's `team_members`.
- Hidden puzzle images stay hidden (`hide_image_until`).
- **Spreadsheet formula injection**: free-text values other people typed (holder/owner/buyer names, player names)
  and the player's own comments end up in cells. XLSX text cells are written with
  `setCellValueExplicit(…, DataType::TYPE_STRING)` (never `setCellValue()`, which turns `=…` into a formula); CSV
  values starting with `=`, `+`, `-`, `@`, tab or CR get a leading `'`. Numbers and booleans stay typed. JSON/XML
  are untouched (not interpreted).
- Response header `Cache-Control: private, no-store` (personal data must never land in a shared cache).

## Performance budget

**10 section statements + 1 solving-facts statement + 1 insights statement, constant in library size** (+ the own
fields' statements when the player has fields) (an empty
library skips the two puzzle-level ones). The page itself costs nothing new.

- Each section = one statement shaped like the existing list query it mirrors, but with the export columns
  (`ean`, `identification_number`, `alternative_names`, `name_language`, …). Every `WHERE` hits an existing index
  (`collection_item.player_id`, `wish_list_item.player_id`, `lent_puzzle.owner_player_id` / `current_holder_player_id`,
  `lent_puzzle_transfer.{from,to,owner}_player_id`, `sell_swap_list_item.player_id`, `sold_swapped_item.seller_id`) -
  **no new index, no migration**.
- Solving facts: `GetExportablePuzzleSolveSummary::forPuzzles(playerId, puzzleIds)` - one aggregate,
  `GROUP BY puzzle_id`, `WHERE puzzle_id = ANY(:ids)`, over the player's results in the index-friendly UNION form
  `GetFirstTryTimes` already uses (`puzzling_team_id IS NULL AND player_id = :p` ∪ the `puzzling_team_member`
  join on `player_id = :p`). The tracker is always a member of the team, so this neither double-counts nor misses
  anything vs. the jsonb containment of `GetExportableSolvingTimes`. `EXPLAIN ANALYZE` on the largest player; numbers
  go here.
- Community count + difficulty: **reuse `ResolvePuzzleListInsights::forViewer()`** with the logged-in
  `PlayerProfile` (one query, tiers only for members).
- Puzzle ids from all sections are collected in PHP (`array_unique`) and fed to the two puzzle-level queries; their
  results are merged into the rows in PHP, so section SQL stays simple and no section re-aggregates results.
- **Guard test** (pattern: `PlayersPageQueryBudgetTest` + `QueryCountAssertions`, which counts *every* statement of
  the request incl. profile and session): the download's statement count for a 1-item library **equals** the count
  for a library with many items in every section, plus a ceiling. Never assert an exact "11".
- CSV files are written with `fputcsv` to `php://temp` (no PhpSpreadsheet for CSV - faster, less memory). The ZIP
  goes through `ZipArchive` on a `tempnam()` file removed in `finally` (ZipArchive cannot write to a stream).
  `ext-zip` is guaranteed already: `phpoffice/phpspreadsheet` requires it. XLSX keeps PhpSpreadsheet.

## Code layout

```
src/Value/ExportFormat.php                 (unchanged - both exports use it; the writer picks .zip for csv)
src/Results/Export/ExportSection.php       name, columns (list<string>), rows (list<array<string, scalar|null>>)
src/Results/Export/ExportFile.php          content, contentType, filename
src/Results/Export/ExportablePuzzle.php    the shared puzzle columns (const SQL fragment + fromDatabaseRow + toColumns)
src/Results/Export/Exportable*.php         one per section row (like ExportableSolvingTime: fromDatabaseRow + toArray)
src/Query/GetExportable{Collections,CollectionItems,WishList,LentOut,Borrowed,LendBorrowHistory,SellSwap,SellSwapEvents,SoldSwapped}.php
src/Query/GetExportablePuzzleSolveSummary.php
src/Services/Export/PuzzleLibraryExportBuilder.php   runs the queries, merges puzzle facts, returns about + list<ExportSection>
src/Services/Export/SectionedExportWriter.php        sections + about + ExportFormat → ExportFile (xlsx/json/zip-of-csv/xml)
src/Controller/ExportPuzzleLibraryDownloadController.php   single action, owner-only like the results download
```

- Queries stay **flat in `src/Query/`** (prefix `GetExportable…`, like `GetExportableSolvingTimes`):
  `BlocklistQueryCoverageTest` globs only `src/Query/*.php`, so a subfolder would silently skip the guard.
- They are new classes rather than new methods on `GetCollectionItems` & co.: the export columns differ from the page
  DTOs, and widening the page queries would cost every page view.
- `ExportablePuzzle` is the **one** place that turns a puzzle row into the shared columns (names via `PuzzleNames`,
  codes via `EanList`/`BrandCodeList`, image masking, URL). Every section query selects the same puzzle fragment -
  a `const` SQL snippet on `ExportablePuzzle` so the queries cannot drift.
- `PuzzlerDataExporter` (results) keeps its output shape; it only gets the formula-injection and `no-store` fixes
  (Q4). If we later want results inside an "everything" file, they become one more `ExportSection` (Q2).
- Time: `ClockInterface` for `:now` (image masking), `generated_at` and the filename date - no `date()` /
  `new DateTimeImmutable()` in new code. Timestamps `Y-m-d H:i:s` like the results export (stored values, UTC).
- Nothing caches between requests → no `ResetInterface`. Read-only → no Messenger message.

### Route

```
export_puzzle_library_download
  cs /export-dat-hrace/{playerId}/knihovna/{format}
  en /en/export-puzzler-data/{playerId}/library/{format}
  es /es/exportar-datos-puzzler/{playerId}/biblioteca/{format}
  ja /ja/パズラーデータエクスポート/{playerId}/ライブラリ/{format}
  fr /fr/export-donnees-puzzler/{playerId}/bibliotheque/{format}
  de /de/puzzler-daten-exportieren/{playerId}/bibliothek/{format}
  requirements: format = json|xlsx|csv|xml
```

Same guards as `ExportPuzzlerDataDownloadController`: `IS_AUTHENTICATED_REMEMBERED`, no profile → `my_profile`,
another player's id → 403. Filename `speedpuzzling-library-YYYY-MM-DD.{xlsx|json|zip|xml}`.

### Page

`export-puzzler-data.html.twig` becomes two cards, same 4-button grid each:

1. **Results** (existing buttons + "data included" list, unchanged).
2. **Puzzle library** - buttons JSON / Excel / CSV (ZIP) / XML; "data included" list = collections, wishlist,
   lent/borrowed + history, sell/swap + sold, library settings, "puzzle details and whether you solved it", and a line
   that difficulty is included for members.

The menu label stays "Export data". Also link the library export from the Puzzle library page (`puzzle_library`,
own profile only) - a small "Export" button next to the title. New translation keys in **all 6 locales**.

## Implementation steps

1. `ExportSection`, `ExportFile`, `SectionedExportWriter` + unit tests (each format: section names, header order,
   empty section, booleans/nulls, non-ASCII + `&<>` in comments, `=SUM(…)` stays text in XLSX and gets `'` in CSV,
   ZIP holds one CSV per section + README, sheet names ≤ 31 chars).
2. `ExportablePuzzle` + `GetExportablePuzzleSolveSummary` + tests (solo, pair where I'm a registered member, team
   with only guests besides the tracker, hidden image masked, multi-EAN puzzle, name without a language).
3. The 9 section queries + DTOs, each with a query test on fixtures (`.claude/fixtures.md` has collections,
   lent/borrowed, sell/swap, wishlist data): system vs custom collection, private collection included, borrowed
   excludes own, history roles, sold buyer name variants, custom currency, event rows shown/not shown.
4. `PuzzleLibraryExportBuilder` (+ `about` incl. settings) + query budget test (equal count small vs large library).
5. Controller + route + controller tests (4 formats, content types, `.zip` for csv, 403 for another player,
   anonymous redirect, invalid format 404, `Cache-Control: no-store`).
6. Page cards + Puzzle library link + translations (en first, then cs/de/es/fr/ja).
7. `BlocklistQueryCoverageTest` allowlist entries; results export Q4 fixes; quality
   gates (phpstan, cs-fix, paratest, schema:validate, cache:warmup).
8. Measure on prod-size data (largest library): wall time + peak memory per format; numbers go in this doc.
9. Update this doc (status → shipped) and add a one-liner in CLAUDE.md's feature list.

## Decisions (Jan, 2026-10-07)

- **Q1** Custom collections export regardless of membership - own data.
- **Q2** Results stay a separate download; no "everything" file yet.
- **Q3** `difficulty_tier` included, members only.
- **Q4** The results download gets the formula-safe cells and `Cache-Control: private, no-store` too.

## As built (2026-10-07)

- Files as in "Code layout", plus `Results/Export/ExportDocument` (root name + about + sections, what the writer takes)
  and `Services/Export/SpreadsheetSafeValue` (the one place cells are written: XLSX explicit types, CSV `'` prefix) -
  `PuzzlerDataExporter` uses it too.
- `collections.item_count` is counted in PHP from the exported items - no aggregate query; the builder test checks it
  against `GetCollectionItems::countByCollectionAndPlayer()` for every collection.
- The library settings come from the logged-in `PlayerProfile` (no query) except `collection_display_mode`
  (`GetCollectionDisplayMode`, one tiny query).
- Entry points: second card on the export page (`#puzzle-library`), "Export" button on the own Puzzle library page.
- Tests: `tests/Services/Export/SectionedExportWriterTest.php` (all formats, formula safety, missing column),
  `tests/Services/Export/PuzzleLibraryExportBuilderTest.php` (sections, counts, lending sides, currencies, event marks,
  pair results, members-only difficulty), `tests/Controller/ExportPuzzleLibraryDownloadControllerTest.php` (formats,
  access, `no-store`, query count equal for a small and a large library), two formula tests in
  `tests/Services/PuzzlerDataExporterTest.php`.
- Measured on the dev copy of production (largest library: 1,722 collection items, 1,727 rows in all; debug kernel):
  build (all statements + merge) 58 ms; writing JSON 7 ms / 1.9 MB, XLSX 708 ms / 233 KB / +40 MB peak memory,
  CSV ZIP 25 ms / 175 KB, XML 25 ms / 2.2 MB. No streaming or queue needed.
