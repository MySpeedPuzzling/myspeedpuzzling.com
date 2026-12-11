# Artists: other names

Vroni (community moderator, MSP #623, follow-up F296, 2026-12-11) found one artist under several names while reviewing:
"Higgins Bond" = "Barbara Higgins Bond", "J. Charles" = "Jim Walsh", "Tom Shifter Wood" = "Tom Wood", "Behind Zirkus
Design" = "Chasima", "Eva Nikolskaya" = "Eva Nikolskaia". Proposal: an artist has one **main name** shown everywhere and
any number of **other names** (aliases, other spellings, pen names) that every search finds. Like a puzzle's
alternative names, without the language (it does not matter for a person).

## Decisions

- **Model, like `puzzle.alternative_names`**: `artist.other_names` jsonb `list<string>` (cleaned by `ArtistName::clean()`,
  ≤ `Artist::MAX_NAME_LENGTH` each, ≤ `Artist::MAX_OTHER_NAMES` = 20, none folding equal to the main name or to each
  other) + `artist.other_name_keys` text: the folded keys of the other names, one per line, wrapped in `\n`
  (`"\nkey\nkey2\n"`, `''` for none) - the shape of `puzzle.search_names`. `name_key` stays the main name (unique).
  "Contains" = `name_key LIKE '%q%' OR other_name_keys LIKE '%q%'`, "is exactly" = `name_key = k`, then
  `other_name_keys LIKE '%\nk\n%'`. Both new columns default to empty, so the migration is generated as is (no
  backfill) and an artist the old release creates during the deploy is still found. Changed only through
  `Artist::rename()` / `Artist::changeOtherNames()`, which rebuild the keys. No trigram index: the table is small and
  `name_key LIKE '%…%'` already scans it.
- **One person, one key**: no key (main or other) of an artist may be any key of another artist. Checked in PHP under
  the existing `ArtistName::LOCK_KEY` (every moderator artist tool takes it). `ArtistRepository::findByAnyNameKey()` (main name
  first, then an other name, oldest artist - never throws on two hits, the resolver does not take the lock) replaces `findByNameKey()` wherever a typed name is looked up: `ArtistResolver` (a typed "Tom Shifter Wood" is Tom
  Wood - never a new artist), `ArtistProposals` via `findExisting()`, rename collision, artist page requests and the
  claims queue (`GetArtistClaims`), revert of puzzle merges.
- **Who edits**: moderators and admins only, on `/admin/artists/{id}` (the name is the moderators', P6 decision -
  maintainers keep editing photo/bio/country/links). A new card "Other names": a row per name, × to remove, "+ Add
  name" (`optional_rows_controller`, like the brand codes), one Save. Each row has "Make main": the name becomes the
  main name and the old main name becomes an other name (a rename - the slug follows, the old slug redirects).
  Message `ChangeArtistOtherNames` (lock, `PuzzleModerationAction::ArtistOtherNamesChanged` in the decisions log).
  A name another artist has is refused with that artist's name: "…is the artist <name> already - merge instead".
- **Rename** to one of the artist's own other names swaps them (old main → other names). To another artist's name or
  other name: refused, merge instead (as today).
- **Merge keeps the names**: the survivor gains the merged artist's main name and other names as other names (the
  point: merging "Tom Shifter Wood" into "Tom Wood" keeps the box's spelling findable) - a checkbox "Keep … as another
  name", on by default; off for a typo ("Tom Wod"). Over the cap: the first 20 (survivor's first) - a merge never fails
  on names.
- **Rename / Make main** back and forth: the artist's own old slug (a redirect of itself) is taken back, never
  `tom-wood-2`.
- **Search everywhere matches every name**: picker autocomplete, admin list, public filter options (`/puzzle`,
  marketplace), header search, site search (ranking by the best-matching name), the puzzle text search's artist tier,
  the A-Z list (server `?q=` and the client-side `data-search` = all folded names, newline-joined), the five
  client-side puzzle lists' text filter (`PuzzleArtists::searchLines()`) and the profile results search. Proposals:
  a typed other name of an artist the puzzle already has is no change (`ChangeRequestArtists`).
- **Shown**: the main name everywhere. When a search matched only through another name, the result says so quietly:
  picker option "Tom Wood (12) · Tom Shifter Wood", header/site search "also: Tom Shifter Wood" (like puzzles'
  "Matched: …"). The artist page shows a small muted "Also known as: …" under the title (existing key
  `…also_known_as`) and `alternateName` in its JSON-LD `Person`.
- **Picker**: TomSelect searches the main name and the other names (`otherNamesText`), so an option found by an other
  name is not filtered out by the main name; "Add new" is not offered for a typed name an option has as main or other name.
- **Not built**: a nickname dictionary (Dave → David, Bob → Robert). Such a pair is just another other name when a
  moderator knows it; a generic dictionary would match wrong people. Players do not propose other names through
  "Suggest a change" (moderators' field); API v1 keeps `artists: [{id, name}]`.

## As built (2026-12-11)

- Entity `Artist::$otherNames` / `$otherNameKeys`, `changeOtherNames()`, `allNameKeys()`; helpers on `ArtistName`
  (`cleanOthers()`, `keysLine()`, `sqlMatches()`, `likePattern()`, `matchedOtherName()`). Migration
  `Version20261211185808` adds both columns with empty defaults (generated, nothing to backfill).
- `ArtistRepository::findByAnyNameKey()` (resolver, `findExisting()`), `findOtherHavingAnyNameKey()` (rename, other
  names). `ChangeRequestArtists::sameAs()` and `GetArtistClaims` (existing artist of a requested page) know other names.
- Moderators: `ChangeArtistOtherNames` → `ChangeArtistOtherNamesHandler` (decision `artist_other_names_changed`),
  route `admin_artist_other_names`; "Make main" posts the rename form with that name (`RenameArtistHandler` swaps,
  decision detail `previousNameKeptAsOther`); merge checkbox `keepNames` (`MergeArtists::$keepNames`, decision detail
  `keptNames`). The admin list shows "also …" under a name.
- Search: `GetArtists` (`autocomplete`, `forModerators`, `forFilter`, `forFilterCounted`, `byId`, `ofPuzzles`),
  `GetArtistPages::directory()` + the A-Z `data-search` (every name folded, one per line) + `ArtistDirectoryController`,
  `PuzzleTextSearch::artistTest()`, `SiteSearch` ranking, `PuzzleArtists::searchLines()` via
  `GetPuzzleListInsights` / `ofPuzzles()` (the profile results).
- Shown: site search and header search add "Matched: <name>" / "· <name>" (escaped by `highlight()`), the picker option
  "Name (count) · other name", the artist page "Also known as: …" (`puzzle_detail.summary.facts.also_known_as`, all
  locales already) and JSON-LD `alternateName`. API v1 unchanged.
- Picker (`artist_picker_controller.js`): searches `text` + `otherNamesText`; refreshes an option it already holds
  (`updateOption`, else a removed-then-searched artist keeps no other names and stays hidden) and drops an answer for an
  older query (the empty preload on focus must not wipe the "matched" name). Chosen artists show their puzzle count
  "(12)" (Vroni's 6 Dec ask): `GetArtists::pickedByIds()` → `data-count` on the selected `<option>`.
- Admin hint and the moderator guide's "An artist under another name" say: only names printed on a box or used
  publicly by the artist.
- Tests: `tests/MessageHandler/ArtistOtherNamesTest.php`, `ModeratorAccessTest::testModeratorGivesAnArtistOtherNamesAndThePagesFindIt`.
