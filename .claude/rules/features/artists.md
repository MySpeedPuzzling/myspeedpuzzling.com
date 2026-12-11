---
paths:
  - "src/**/*Artist*"
  - "src/**/*PuzzleArtist*"
  - "templates/**/*artist*"
  - "assets/**/*artist*"
  - "tests/**/*Artist*"
  - "templates/artist/**"
  - "templates/for-artists.html.twig"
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
  `PuzzleRecordValues::$artists` null = keep;
  `PuzzleRecordVersion` appends the ids **only when there are some** (every SQL producer through `PuzzleArtists::sql()`);
  snapshots `artistIds` + `artistNames`, history "Artists". Merges union (survivor first, cap 5) unless the reviewer's
  `ApprovePuzzleMergeRequest::$mergedArtists` (the merge review's picker, prefilled with that union) replaces it;
  revert restores from the audit. Picker = `artist_picker_controller.js` + `puzzle/_artist_picker.html.twig` (`name`, `id`, `selected`, `max`,
  `create`) + `ArtistPickerType` + `artist_autocomplete` (`/-/artists/autocomplete`, signed in, counts without secret
  puzzles); in the record forms the card `artists: true` (puzzle_record_controller.js marks it). Moderator tools
  `/admin/artists` (rename, merge - `ArtistMerger`, delete unused; own access rule above `^/admin`; decisions
  `artist_*` with no puzzle, no karma; lock `ArtistName::LOCK_KEY`). Secret puzzles (`PuzzleArtists::sqlHidden()`)
  never show nor count their artists. The ready-made custom field Artist is no longer offered
  (`StandardCustomField::offered()`), Puzzle Tracker's artist column is not imported. **A new reference to an artist
  (claims P6) must be moved by `ArtistMerger`** (the proposals' are, P2). The puzzle page line uses two keys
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
- **Public pages (P4, 2026-12-01)**: `artists` (A-Z list, `?q=` search = noindex; since 2026-12-07 the list narrows
  while typing - `directory_search_controller.js`, shared with the brands A–Z, catalogue.md: the whole list is always
  rendered, `?q=` only hides), `artist_detail` / `artist_detail_page`
  (`/en/puzzle/artist/{slug}` + `/page/{n}`, `priority: 10`; `?pieces=` = a `PiecesRange::PRESETS` key = noindex),
  `for_artists` landing (P6 adds the claim button to its last section) - `ArtistDirectoryController`,
  `ArtistPuzzlesController`, `ForArtistsController`, templates `artist/*.html.twig` + `for-artists.html.twig`. One read
  class `GetArtistPages`: **every statement `NOT PuzzleArtists::sqlHidden('puzzle')`** (a picture-hidden puzzle too -
  stricter than the brand pages; an artist whose puzzles are all secret has no page - 404), not cached. `ArtistPageStats::MIN_INDEXABLE_PUZZLES = 3` is the one rule for the
  robots meta and `sitemap_artists` (`SitemapArtistsController`, `lastmod` = `artist.updated_at`, never the puzzle
  floor). Links only through `ArtistPageStats::safeLinks()` (http(s), ≤ 5, `rel="nofollow ugc noopener noreferrer"`),
  the bio autoescaped + `nl2br`. Old slugs 301 via `ArtistSlugRedirectSubscriber` (404 of the artist routes only). The
  puzzle page links each name (`PuzzleArtists::sql(withSlugs: true)` only in `GetPuzzleOverview::byId()` - the record
  queries and the internal API keep `{id, name}`) and emits `creator` (Person) on `ItemPage` / `Product`. Footer:
  "Puzzle artists" in Discover, "For Artists" after "For Organizers"
- **"Suggest a change" (P2, 2026-12-01)**: field `PuzzleProposalField::Artists` (locks while pending, `selectedFields`
  `artists`); `puzzle_change_request.proposed_artists` / `original_artists` jsonb `[{id, name}]` (`ChangeRequestArtists`;
  null = not proposed, `[]` = remove all) - **a new name stays a name until approval** (the approving handler resolves it,
  credited to the proposer), so a rejected/outdated proposal creates nothing. One rule for "what is proposed":
  `ArtistProposals::normalize()` (form, internal API, submit handler; a typed name an artist has is that artist, stored
  only when it differs from the puzzle's); `choicesToApply()` turns an artist deleted since into its name. The form's
  picker sits under the brand code with a hidden `artistsShown` marker (`ArtistPickerType::addShownMarker()` - a form
  without it never proposes "remove all"; the change request review has it too, option `artists_shown_marker`). The review has the "Artists" card
  (prefilled `reviewArtists()`, `data-proposed`), the overview reads the lists through `ChangeRequestArtists::sql()`
  (names of now, a deleted artist `id` null). `ArtistMerger` repoints both lists (`findNamingArtist()`, jsonb
  containment) and closes requests the merge made true. A request with artists is never "picture only"
- **Claims and the artists' own pages (P6, 2026-12-01)**: a player claims an existing artist ("This is me",
  `artist_claim`) or requests a new page (artist null + `proposed_name` - **no artist exists until an admin approves**,
  then `ArtistResolver` finds the same folded name or makes it); **admins only decide** (`/admin/artist-claims`, under
  `^/admin`, badge `AdminQueueCounts::$artistClaims`; handlers check `isAdmin` again) and the player gets
  `artist_claim_approved` / `_rejected`. Approved = `artist_maintainer` (several per artist). `ArtistEditVoter`
  (`ARTIST_EDIT`) = admin OR moderator OR maintainer edits photo / bio / country / links on `edit_artist_page` (the name
  stays the moderators'; `Artist::editProfile()` moves `updated_at`; links must pass `safeLinks()` unchanged or the form
  refuses - `ArtistProfileLinks`; photo `artists/{id}-{timestamp}.{ext}`, `GetStoredFileReferences` knows it). Limits:
  one pending claim per player + artist, ≤ 3 waiting per player, no claim of an artist without a page. **Every P6
  message locks `ArtistName::LOCK_KEY`.** `ArtistMerger` hands maintainers + claims to the survivor
  (`ArtistPageTeamMerger`); delete refuses an artist with maintainers or a pending claim. Profile link both ways:
  "On MySpeedPuzzling: …" = `GetArtistMaintainers::onPage()` (`sqlIsPublic` + `HiddenPlayers`), the player header's
  "Artist" link = `PlayerProfile::$artistPages` from `GetPlayerProfile::byId()` (subselect, no statement more), hidden
  when `PlayerHeader::$isHidden`; in `PrivateProfileCanaryTest` + `BlocklistCanaryTest`. The edit page never lists the
  co-maintainers (one may be private) - admins manage them in the queue
- **Filters, search, API (P5, 2026-12-01)**: every artist filter is a semi-join on `puzzle_artist` **plus `NOT
  PuzzleArtists::sqlHidden()`** (lists show picture-hidden puzzles - the filter must not): `/puzzle` (`?artist=`,
  `PuzzleSearchCriteria::$artistId`, `SearchPuzzle`), marketplace (`artist`, options = artists of published listings),
  profile results (`PlayerSolvedPuzzles::$artist`, one `GetArtists::ofPuzzles()` batch for the whole history), the five
  puzzle lists client-side (`data-artists` from `GetPuzzleListInsights`, `_artist_filter_client.html.twig`). Public
  options only through `GetArtists::forFilter()` (≥ 1 non-secret puzzle; endpoint `artist_filter_options`, guests too,
  tomselect-sync `searchUrl`). The puzzle text search finds an artist's name from 3 characters
  (`PuzzleTextSearch::artistTest()`, `= ANY(ARRAY(…))` to keep the trigram BitmapOr, gated by `codesPublic()`, score
  0 = lowest tier). Header search: "Artists" group ≤ 5. API v1: `artists` last on the cards (batch; detail reuses its
  overview), `artist` filter. The A-Z list is noindex + out of the sitemap while nobody is listed (`anyListed()`)
- **Other names (2026-12-11, Vroni)**: `docs/features/artists/other-names.md` - `artist.other_names` (jsonb list, ≤ 20,
  no language) + `other_name_keys` (`"\nkey\n…"`, `''` none); changed only via `Artist::changeOtherNames()` (also
  `rename()` callers). One person per key across artists: checked under `LOCK_KEY` (`findOtherHavingAnyNameKey()`), a
  typed name is looked up by `findByAnyNameKey()` (main first, then oldest - never throws). **Every artist "contains"
  search uses `ArtistName::sqlMatches()`** (picker, admin list, filters, header/site search, A-Z, `PuzzleTextSearch`),
  lists' `searchLines()` include them (`sql(withOtherNames: true)` / `ofPuzzles()`); a hit by an other name says
  "Matched: …" (`ArtistOption::$matchedOtherName`). Moderators edit them on `/admin/artists/{id}` ("Make main" = rename
  to it = swap); merges keep the merged names (`keepNames`, untick for a typo); artist page "Also known as" +
  `alternateName`. Picker searches `text` + `otherNamesText` (never a constant score - its options persist across queries),
  refreshes options it holds (`updateOption`), drops stale answers (forgetting `loadedSearches[query]`), shows counts on
  chosen artists (`GetArtists::pickedByIds()`), and never offers "Add" for a known name
