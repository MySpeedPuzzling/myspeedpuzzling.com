# Artists - status

The living record of what is built (design of record: [README.md](README.md)).

| Phase | Branch / PR | State |
|---|---|---|
| P1 foundation | `feature/artists-1-foundation` | built 2026-12-01, PR open |
| P2 "Suggest a change" | `feature/artists-2-proposals` | not started |
| P3 add form | `feature/artists-3-add-form` | not started |
| P4 public pages | `feature/artists-4-pages` | not started |
| P5 filters, search, API | `feature/artists-5-filters` | not started |
| P6 claims | `feature/artists-6-claims` | not started |

## P1 as built

- **Tables** (`Version20261201002804`): `artist`, `puzzle_artist`, `artist_slug_redirect` - Doctrine's single-column
  indexes on `puzzle_artist.puzzle_id` / `.artist_id` are left out (prefixes of the primary key and of
  `(artist_id, puzzle_id)`), dropped by name in `tests/bootstrap.php` too.
- **Entities**: `Artist` (`rename()`), `PuzzleArtist` (`moveTo()`), `ArtistSlugRedirect` (`artistMergedInto()`,
  `pointsAt()`); `Puzzle::changeArtists()` / `artists()` / `artistIds()`, `Puzzle::MAX_ARTISTS` = 5, the collection
  `Puzzle::$puzzleArtists` (cascade persist, orphan removal, ordered by position).
- **Names**: `ArtistName::clean()` / `key()`; `ArtistChoices` / `ArtistChoice` = the input contract; `ArtistResolver`
  (`assertResolvable()` → `resolve()`, `findExisting()`); `GenerateArtistSlug` (`$alsoTaken`, `$for` = a renamed
  artist's own old slugs are free for it).
- **Record**: `PuzzleRecordValues::$artists`, `PuzzleRecordUpdater` (`$artistsAddedBy`), `PuzzleRecordVersion::of(...,
  artistIds:)`, `PuzzleArtists` (`sql()` used by `GetPuzzleRecord`, `GetPuzzleApprovals`, `GetPuzzleChangeRequests`,
  `GetPuzzleMergeReviewQueue`, `GetPuzzleOverview::byId()`; `sqlHidden()`), `PuzzleHistoryChange` "Artists".
- **Merges**: `ApprovePuzzleMergeRequestHandler::preserveDetailsFromMergedPuzzles()` (union, cap 5),
  `PuzzleMergeSnapshotBuilder` (`artistIds`, `artistNames`), `RevertPuzzleMergeRequestHandler` (`artistsOf()`,
  `artistIdsOf()`), `PuzzleMergeForeignKeyCoverageTest` (`puzzle_artist.puzzle_id`).
- **Moderators**: the direct edit (`PuzzleRecordFormType` option `with_artists`) and the approval queue
  (`ApprovePuzzleFormType`, `ApprovePuzzle::$artists`) have the picker; the change request review has **no** artists
  field (nothing proposes artists before P2 - the approval keeps them). Merge review: none in P1 (the merge keeps every
  artist anyway).
- **Picker**: `ArtistPickerType`, `templates/puzzle/_artist_picker.html.twig`, `artist_picker_controller.js`,
  `ArtistAutocompleteController` (`artist_autocomplete`, `/-/artists/autocomplete`), `GetArtists::autocomplete()` - never
  names an artist only secret puzzles have (one without any puzzle is found).
- **Moderator artist tools** (`/admin/artists`, access rule `^/admin/artists` above `^/admin`, link in the key menu
  after "Box-text mismatches"): `ArtistsController` (list, search, counts - "+N" = kept secret), `ArtistDetailController`,
  `RenameArtistController` / `RenameArtistHandler`, `MergeArtistController` / `MergeArtistsHandler` / `ArtistMerger`,
  `DeleteArtistController` / `DeleteArtistHandler`. All three messages lock `ArtistName::LOCK_KEY`; `MergeArtists` also
  holds the record lock of every puzzle it changes (`SerializedByLocks`, ids read by `GetArtists::puzzleIdsOf()` before
  the dispatch - a puzzle that got the artist in between refuses the merge). Decisions
  `artist_renamed` / `artist_merged` / `artist_deleted` in `puzzle_moderation_decision` (no puzzle - the artist in
  `details`; not in any puzzle's history, no karma).
- **Internal API**: `POST /internal-api/puzzles` takes `artists` (names, ≤ 5, each ≤ 120) - `AddApprovedPuzzle::$artists`;
  the answer lists them as `[{id, name}]`.
- **Puzzle page**: a small muted line under "pieces · brand" - `artists.puzzle_line_one` / `_many` (two keys, no
  `%count%`: a plural message drops a leading "Artists:" - Symfony reads `word:` as a rule label), plain text, nothing
  when none, masked for a secret puzzle. Loaded in the same statement (`PuzzleDetailQueryBudgetTest` unchanged).
  `initial_puzzles_v6` (the `PuzzleOverview` shape changed).
- **Custom fields**: `StandardCustomField::offered()` / `isOffered()` (Artist not offered: manage page, the direct add
  URL 404s, the import's column choices and header words); Puzzle Tracker's `artist` column is not imported. Production
  re-count on 2026-12-01: 2 fields, 0 values. A generic sheet's "Artist" column is now an unknown column like any other
  (never the puzzle's name - `HeaderMatcherTest::testAnArtistColumnIsNoFieldOfOurs`).
- **Golden files**: the round results pages' goldens were rewritten (`UPDATE_GOLDEN=1`) - the key menu's "Artists" link
  for the admin entrant, and the GlobalSearch live component's id, which follows the lines of `base.html.twig`.
- **Fixture**: `ArtistFixture` - PUZZLE_4000 by Clara Brushwood + Milo Inkwell, Ondřej Paletka without puzzles
  (`.claude/fixtures.md`).
- **Tests**: `ArtistResolverTest`, `PuzzleArtistsTest` (edit, reorder in place, keep on null, refused save creates
  nothing, change request approval keeps them both ways, approval queue, internal API add, merge union + cap + revert),
  `ArtistModerationTest` (incl. the merge's puzzle locks), `GetArtistsTest` (autocomplete, folding, LIKE wildcards, secret puzzles never counted nor
  shown, puzzle page order), `PuzzleRecordVersionTest` (all producers agree with artists, a puzzle without artists keeps
  its pre-artist version `ec1bbaf602b2555f`), `EditPuzzleControllerTest` (a refused form keeps a typed new name),
  `ModeratorAccessTest` (moderators reach and use `/admin/artists`, players get 403, the menu link).
- **Browser walk (2026-12-01, Selenium on the branch)**: direct edit - the picker shows the current artists, remote
  search folds accents (`ondr` → Ondřej Paletka (0)), a typed name offered as "Add … as a new artist", the card marked
  "Your edit" and listed in the summary, "Undo my edit" restores the list; saved → the puzzle page line; approval page
  renders the picker; `/admin/artists` list and an artist's page with the merge picker (existing artists only).

## Open

- P4 adds the slug redirect subscriber (no artist route exists yet - redirects are stored, nothing reads them).
- P2: `ArtistMerger` must repoint the proposals' artist ids.
