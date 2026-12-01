---
paths:
  - "src/**/*Artist*"
  - "src/**/*PuzzleArtist*"
  - "templates/**/*artist*"
  - "assets/**/*artist*"
  - "tests/**/*Artist*"
  - "docs/features/artists/**"
---

# Artists

Loaded automatically when you read or edit files of this area (the artist entity, the picker, the moderators' artist
tools). Design of record: `docs/features/artists/README.md` (all six phases, Jan's decisions), what is built:
`docs/features/artists/STATUS.md` - update both when behaviour changes.

- **Artists (P1 foundation, 2026-12-01)**: a puzzle has 0..5 artists in order (`puzzle_artist`, PK puzzle + artist,
  index (artist_id, puzzle_id)); `artist` (`name` ≤ 120, `name_key` = `SearchText::fold()` of the cleaned name - unique,
  `slug` unique and never re-used - an old one is an `artist_slug_redirect`; photo/bio/country/links for P6 already
  there). **Artists change only through `Puzzle::changeArtists()`** (rows that stay are moved, never removed and added -
  the key is puzzle + artist and Doctrine inserts before it deletes) and **a typed name becomes an artist only in
  `ArtistResolver`** (`assertResolvable()` first, `resolve()` after the record's own checks - a refused save creates
  nothing; one call per list). Input contract `ArtistChoices`: an id, `new:<name>` or a plain name; public at once.
  `PuzzleRecordValues::$artists` null = keep (the change request review has no artists field until P2);
  `PuzzleRecordVersion` appends the ids **only when there are some** (every SQL producer through `PuzzleArtists::sql()`);
  snapshots `artistIds` + `artistNames`, history "Artists". Merges union (survivor first, cap 5), revert restores from
  the audit. Picker = `artist_picker_controller.js` + `puzzle/_artist_picker.html.twig` (`name`, `id`, `selected`, `max`,
  `create`) + `ArtistPickerType` + `artist_autocomplete` (`/-/artists/autocomplete`, signed in, counts without secret
  puzzles); in the record forms the card `artists: true` (puzzle_record_controller.js marks it). Moderator tools
  `/admin/artists` (rename, merge - `ArtistMerger`, delete unused; own access rule above `^/admin`; decisions
  `artist_*` with no puzzle, no karma; lock `ArtistName::LOCK_KEY`). Secret puzzles (`PuzzleArtists::sqlHidden()`)
  never show nor count their artists. The ready-made custom field Artist is no longer offered
  (`StandardCustomField::offered()`), Puzzle Tracker's artist column is not imported. **A new reference to an artist
  (proposals P2, claims P6) must be moved by `ArtistMerger`.** The puzzle page line uses two keys
  (`artists.puzzle_line_one` / `_many`): a plural message would drop a leading "Artists:" (Symfony reads `word:` as a
  rule label)
- **Artists in the add form (P3, 2026-12-01)**: only for a **new** puzzle - the picker (`puzzle_artists[]`, plain
  values, never a Symfony child) inside the `newPuzzle` block under Brand code, saved by `AddFormArtists::saveSubmitted()`
  as the controller's **last** step (after the custom fields; new result in every mode + the resend path) with the id of
  the puzzle **this submit created** (null otherwise - values left in the hidden block are ignored). Message
  `SetNewPuzzleArtists` (record lock, own transaction): applies only while unapproved, the player's own, not secret, no
  artists yet, ≤ 5 - else nothing, silently. The step never throws (`InvalidPuzzleValues` arrives **unwrapped** -
  catch it, not `HandlerFailedException`); a 422 shows the picked artists again; kill switch `ARTISTS_IN_ADD_FORM`.
  `AddFormArtistsTest` pins the page byte for byte without the block when off and the result/puzzle parity
