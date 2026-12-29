# Artists - status

The living record of what is built (design of record: [README.md](README.md)).

| Phase | Branch / PR | State |
|---|---|---|
| P1 foundation | `feature/artists-1-foundation` | built 2026-12-01, PR open |
| P2 "Suggest a change" | `feature/artists-2-proposals` | built 2026-12-01, PR open |
| P3 add form | `feature/artists-3-add-form` | built 2026-12-01, PR open |
| P4 public pages | `feature/artists-4-pages` | built 2026-12-01, PR open |
| P5 filters, search, API | `feature/artists-5-filters` | built 2026-12-01, PR open |
| P6 claims | `feature/artists-6-claims` | built 2026-12-01, PR open |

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
  (`ApprovePuzzleFormType`, `ApprovePuzzle::$artists`) have the picker; the change request review had **no** artists
  field in P1 (it has since P2 - see "P2 as built"). Merge review: since 2026-12-08 an "Artists" card
  (`PuzzleMergeReviewFormType` + `artistsShown` marker), prefilled with the union (survivor first, cap 5);
  `ApprovePuzzleMergeRequest::$mergedArtists` (null = the union) replaces it, resolved by `ArtistResolver` credited
  to the reviewer; the reported puzzle cards show each one's artists.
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

## P2 as built

- **Migration** `Version20261201013417`: `puzzle_change_request.proposed_artists` + `original_artists` (jsonb, null).
- **Field** `PuzzleProposalField::Artists` (`artists`, label `puzzle_report.form.artists`), holds the internal API while pending;
  `PuzzleProposalChanges` (two required parameters - every producer passes them), `GetPendingPuzzleProposals`
  (`locks()` waiting value = the names, `forPuzzle()` summary "Artists").
- **Entity** `PuzzleChangeRequest::$proposedArtists` / `$originalArtists` (+ `proposedArtists()`, `originalArtists()`,
  `artistMergedInto()`), `hasProposedChanges()`, `nothingLeftToApply()`.
- **Values / services**: `ChangeRequestArtists` (`keys()`, `equals()`, `sameAs()`, `withArtistMergedInto()`, `sql()`),
  `ArtistProposals` (`normalize()`, `choicesToApply()`).
- **Form**: `ProposePuzzleChangesFormData::$artists`, `ProposePuzzleChangesFormType` `artists` + marker,
  `ProposeChangesController` (`$changedFields` Artists, field error on a gone artist), template block under the brand
  code; `ArtistPickerType::addShownMarker()` (also on the change request review - `PuzzleRecordFormType` option
  `artists_shown_marker`).
- **Submit / approve**: `SubmitPuzzleChangeRequest::$proposedArtists`, handler stores proposed only when it differs;
  `ApprovePuzzleChangeRequestHandler` (`proposedValues()` artists when selected and changed, `reviewedValues()` passes
  the review's picker on, `artistsAddedBy` = the proposer when the request proposes artists, else the reviewer).
- **Review**: `PuzzleChangeRequestDetailController` `with_artists`, `PuzzleRecordFormData::fromChangeRequest()`,
  `PuzzleChangeRequestOverview` (`puzzleArtists`, `proposedArtists`, `originalArtists`, `hasArtistsChange()`,
  `reviewArtists()`, `*ForPicker()`, `artistsChangedSinceProposed()`, in `otherProposedChanges()` / `hasAnyChange()` /
  `changedSinceProposed()`), card in `admin/_puzzle_change_request_review.html.twig` (`data-proposed` in
  `_puzzle_record_fields.html.twig`), badge in the queue list, `PuzzleChangeRequestOutcome` (`judgeArtists()`).
- **Internal API**: submit `artists`, approve `selectedFields` `artists` (automatic - every `PuzzleProposalField`), list
  `proposedArtists` (`GetChangeRequestsForInternalApi`); there is no single-request GET endpoint. Docs + OpenAPI.
- **Merges**: `ArtistMerger` repoints proposals + closes the ones made true (`movedProposals` in the decision).
- **Translations** (6 locales): `puzzle_report.form.artists`, `.artists_help`, `.artists_invalid`,
  `puzzle_report.locked.no_artists`.
- **Tests**: `ArtistProposalsTest` (existing id / new name / typed name of an artist / unchanged / reorder, lock,
  review approval creates + credits the proposer + outcome, a name the reviewer adds is credited to the reviewer, internal API only when selected, remove all, reject leaves
  nothing, outdated by an edit, not outdated in another order, merge repoints + de-duplicates + closes, deleted artist
  recreated on both approve paths, stale review refused), `ProposeChangesControllerTest` (form round trip + locked
  display, a form without the marker proposes nothing), `PuzzleChangeRequestControllerTest` (card prefilled + marked,
  approved through the form), `SubmitPuzzleChangeRequestControllerTest` (names / ids, nothing to change, invalid),
  `PuzzleChangeRequestPipelineInternalApiTest` (list `proposedArtists`).

## P3 as built

- **Untouched**: `AddPuzzle`, `AddPuzzleSolvingTime`, `AddPuzzleTracking`, `EditPuzzleSolvingTime` + handlers,
  `PuzzleAddFormType`, the form's existing tests. The other new-puzzle paths (multiscan quick-add, unlisted "Add to the
  catalogue", competition round puzzles) have no artists.
- **Form**: `templates/_solving_time_form.html.twig` renders `puzzle/_artist_picker.html.twig` (`name: puzzle_artists`)
  inside the `newPuzzle` block right under Brand code (label "Artist" + a help line) when the controller's
  `add_form_artists` is not null - so only in the add form (the edit form has no new-puzzle block) and it shows / hides
  with the block. Nothing picked = a `<select>` without options = nothing posted. No statement on a GET.
- **Saving**: `PuzzleAddController` keeps `$addedPuzzleId` (set after `AddPuzzle` returned) and calls
  `AddFormArtists::saveSubmitted($request, $addedPuzzleId)` as the last step, after the custom fields, on the new-result
  path (every mode) and the resend path. Message `SetNewPuzzleArtists` (lock `PuzzleRecordVersion::lockKey()`, own
  transaction) → `SetNewPuzzleArtistsHandler`: puzzle read `FOR UPDATE` (refreshed - a moderator may have approved it
  since), applied only while unapproved, added by this player, not secret, no artists yet and ≤ 5 values - else nothing,
  without a word; then `ArtistResolver::assertResolvable()` + `resolve()` (`added_by_player` = the player) and
  `Puzzle::changeArtists()`.
- **Never throws**: the reading of `puzzle_artists` (a scalar, nested arrays, invalid UTF-8 are left out), more than five
  / too long names left out and named in a flash, an artist gone since (`InvalidPuzzleValues`) = flash + info log,
  anything else = warning + flash, a failing logger swallowed.
- **Kill switch** `ARTISTS_IN_ADD_FORM` (default on, `docs/features/feature_flags.md`).
- **Translations**: `artists.add_form.{label,help,some_not_saved,not_saved}` in all 6 locales.
- **Tests**: `SetNewPuzzleArtistsHandlerTest` (own unapproved puzzle in order + new name created, approved / foreign /
  already artisted / > 5 / unknown puzzle left quietly, an unknown artist id refused before anything is created),
  `Services\AddFormArtistsTest` (never throws: bus failure, refusal, failing logger, garbage input, switch off; > 5 and
  too long named), `Controller\Artists\AddFormArtistsTest` (placement under Brand code; switched off = the page byte
  for byte without the block; no artist statement on the page; existing + new artist saved; **parity**: the same
  new-puzzle submit with and without artists stores the same result and puzzle row; an existing puzzle's result never
  touches its artists even with values posted; 422 keeps them and the corrected submit saves them; resend stores what
  the first save lost and nothing more; pair, relax without a time and collection; garbage never refuses; switched off
  saves nothing).
- **Browser walk (2026-12-01, own Selenium on the branch, fixture database)**: new puzzle + "mil" → Milo Inkwell (1) and
  a typed "Iris Charcoal" offered as a new artist → saved in order, the puzzle page line "Artists: Milo Inkwell, Iris
  Charcoal"; new puzzle without artist → nothing posted, saved; existing puzzle → block and picker hidden, nothing
  posted, saved; brand → typed new name shows the picker with the other fields, picking an existing puzzle hides both
  (a picked artist is still posted then - the server ignores it), a new name shows them again; Enter in the artist
  search never submits the form (TomSelect picks the highlighted option); no photo → 422 with both artists kept as chips,
  nothing created, the corrected submit saves the result and both artists; the same form posted twice at once → one
  result, one puzzle, the artist once, "This result was already saved"; pair (`#player3`) with an artist; relax without
  a time with an artist; `ARTISTS_IN_ADD_FORM=0` → no picker, the new puzzle saved without artists. No warning in the
  log.
## P4 as built

- **Routes** (6 locales, `priority: 10` against `puzzle_detail`'s catch-all, like the brand pages):

  | Route | en | cs | de | es | fr | ja |
  |---|---|---|---|---|---|---|
  | `artists` | `/en/puzzle/artists` | `/puzzle/autori` | `/de/puzzle/kuenstler` | `/es/puzzles/artistas` | `/fr/puzzle/artistes` | `/ja/パズル/アーティスト` |
  | `artist_detail` | `/en/puzzle/artist/{slug}` | `/puzzle/autor/{slug}` | `/de/puzzle/kuenstler/{slug}` | `/es/puzzles/artista/{slug}` | `/fr/puzzle/artiste/{slug}` | `/ja/パズル/アーティスト/{slug}` |
  | `artist_detail_page` | `…/page/{page}` | `…/strana/{page}` | `…/seite/{page}` | `…/pagina/{page}` | `…/page/{page}` | `…/ページ/{page}` |
  | `for_artists` | `/en/for-artists` | `/pro-umelce` | `/de/fuer-kuenstler` | `/es/para-artistas` | `/fr/pour-artistes` | `/ja/アーティスト向け` |

  Czech says "autor obrázku" in the UI (P1's puzzle line), so its URLs are `autori` / `autor`; the landing page is
  "Pro umělce".
- **One read class `GetArtistPages`**: `bySlug()` (header + counts: puzzles, solves = sum of `solved_times_count`,
  brands), `piecesCounts()`, `brands()`, `puzzles()` / `countPuzzles()` (the catalogue pages' two-step page query and
  row shape, starting from `puzzle_artist`), `directory()`, `indexableForSitemap()`, `redirectedSlug()`. **Every
  statement filters `NOT PuzzleArtists::sqlHidden('puzzle')`** - stricter than the brand pages, which list a puzzle
  whose picture alone is hidden: an artist page never lists nor counts a puzzle hidden or with its picture hidden.
  Not cached (Jan: names public at once, moderators rename and merge - a live read of a small table), so the
  rename/merge/delete handlers need no cache clearing.
- **`ArtistPageStats::MIN_INDEXABLE_PUZZLES = 3`** (like `BrandHubStats`; no solves condition - the artist is the
  point, not the times): below it, for an artist without puzzles and for every piece-filtered view the page is
  `noindex, follow`; `isIndexableArtist()` is the one rule, the sitemap applies it too.
- **The list** (`ArtistDirectoryController`, `artist/directory.html.twig`): A–Z by the unaccented first letter (others
  under "0–9 & other"), each with its non-secret puzzle count; only artists with ≥ 1 such puzzle (one without is
  reachable by its URL; one whose puzzles are all secret answers 404, like the picker leaves it out). `?q=` = the
  picker's comparison (folded `name_key` contains), the view is noindex.
- **The page** (`ArtistPuzzlesController`, `artist/detail.html.twig`): breadcrumb Puzzle database › Artists › name;
  photo (`|thumbnail('avatar')`, round) or the initial; name; flag + localized country; links - **only http(s) with a
  host, ≤ 5, `rel="nofollow ugc noopener noreferrer"`, label = the host** (`ArtistPageStats::safeLinks()`, in PHP);
  bio autoescaped + `nl2br` (also the meta description when set); three stat cards; "Published by" brand badges; the
  piece-count chips = links `?pieces=<PiecesRange::PRESETS key>` with counts, only chips that have puzzles (any other
  value = the whole list), carried by the pagination; the list = `puzzle/_search_result_items.html.twig` +
  `_page_numbers.html.twig`. `/page/1` 301s to the page keeping the query string; a page past the end 404s.
  JSON-LD `BreadcrumbList` + `CollectionPage` with `about: Person`, all through `|json_ld`.
- **Old slugs**: `ArtistSlugRedirectSubscriber` (on the 404 of `artist_detail` / `artist_detail_page` only) 301s an
  `artist_slug_redirect` slug to the artist's current one, same route, locale, page and query string.
- **For artists** (`ForArtistsController`, `for-artists.html.twig`, the for-organizers layout): what a page shows, how
  artists get onto puzzles (add form, "Suggest a change", moderators), and "Is one of the pages yours?": artists will be
  able to claim their page (no date), until then a mailto button - **P6 adds the claim / request button next to it**
  and drops the "until then" sentence.
- **Puzzle page**: the line's names link `artist_detail` (`PuzzleArtists::sql(withSlugs: true)` in
  `GetPuzzleOverview::byId()` only - the record queries and the internal API keep `{id, name}`; same statement, the
  budget test unchanged), `creator: [{@type: Person, name, url}]` on `ItemPage` and `Product` through `|json_ld`;
  both empty for a secret puzzle (masked by `PuzzleOverview`).
- **Footer**: "Puzzle artists" second in Discover, "For Artists" after "For Organizers" (`SiteFooterTest`,
  docs/features/site-footer.md). The round results goldens were rewritten (`UPDATE_GOLDEN=1`) - the footer links.
- **Sitemap**: `sitemap_artists` (`/sitemap-artists.xml`, in the index after the brands): the list + every indexable
  artist page, page 1, `lastmod` = `artist.updated_at`; `for_artists` in `SitemapStaticController::STATIC_ROUTES`.
  The puzzle sitemap floor (`PAGE_LAST_REBUILT_AT`) is not bumped.
- **Moderators**: "View page" per artist on `/admin/artists` and on an artist's moderator page.
- **Tests**: `GetArtistPagesTest` (list, secret puzzles neither listed nor counted - hidden and picture-hidden, an
  artist with only secret puzzles neither listed nor given a page, counts, chips, pages, sitemap threshold, redirects, safe links),
  `ArtistPagesControllerTest` (list, search noindex + escaping, thin/indexable/filtered robots, no puzzles, 301s and
  404s, bio/link escaping, For artists in 6 locales, the puzzle page links + `creator` with 1 and 2 artists, none
  without), `SecretPuzzleRoutesTest::testAnArtistPageNeverCarriesTheSecret` (both hide modes, guest / player /
  organiser / admin: the artist only the secret has is a 404, not in the list nor the sitemap), `SitemapArtistsControllerTest`, `SitemapControllerTest`,
  `SitemapStaticControllerTest`, `SiteFooterTest`.

## P5 as built

- **Read side**: `GetArtists::forFilter()` (public options, ≥ 1 non-secret puzzle), `forFilterLabel()`, `ofPuzzles()`
  (batch, `= ANY(:ids::uuid[])`, secret puzzles left out); `GetPuzzleListInsights` carries `PuzzleListInsight::$artists`
  (same statement, masked); `GetArtistPages::anyListed()`; `PuzzleArtists::searchLines()` / `idsAndNames()`.
- **Filters**: `SearchPuzzle::artistFilter()` (`AND false` for a non-UUID), `GetMarketplaceListings::filters(artistId)` +
  `getArtistsWithActiveListings()`; `PuzzleSearchCriteria::$artistId` (`?artist=`, in `isDefault()` - the cached first
  page stays the default view's); `PuzzleSearch::$artistId`, `MarketplaceListing::$artist`,
  `PlayerSolvedPuzzles::$artist` (in the paged-list key, `resetFilters()`, the active-filter count).
- **UI**: `/puzzle` select `#puzzle-search-artist` (tomselect-sync `searchUrl`), `ArtistFilterOptionsController`
  (`artist_filter_options`), `_artist_filter_client.html.twig` in the five list pages, the marketplace select (only with
  options), the profile's filter dropdown (only with options), the header search's Artists group.
- **Text search**: `PuzzleSearchQuery::$artistContains` (3+ characters), `PuzzleTextSearch::artistTest()`.
- **API**: `PuzzleArtistResponse`, `PuzzleResponseFactory` (`ofPuzzles()` once per page, `card()` reuses the overview's),
  `PuzzleListResponse` `artist` parameter, `PuzzleSearchResponseProvider` (`EAN_EXCLUSIVE_WITH`).
- **Budgets bumped deliberately**: API `/v1/puzzles` + 1 (`PuzzleSearchEndpointTest`), the profile + 1
  (`PlayerProfileQueryBudgetTest`, `ProfileProgressionTest`).
- **Translations**: `artists.filter.{label,any}`, `artists.global_search.title` in all 6 locales.
- **Tests**: `ArtistFiltersTest` (filter counts, secret puzzles never found by filter nor name, the artist tier and its
  3-character floor, marketplace filter/search/options, batch reads, `anyListed()`, criteria),
  `ArtistFilterSurfacesTest` (/puzzle + load-more + options endpoint, dropped artists, list `data-artists`, marketplace,
  profile filter/search, header search group), `PuzzleSearchEndpointTest::testCardsCarryTheirArtistsAndTheArtistFilter`,
  `PuzzleDetailEndpointTest::testTheDetailCarriesTheCardsArtists`, `ArtistPagesControllerTest::testAnEmptyListIsNotIndexedNorInTheSitemap`.

## P6 as built

- **Tables** (`Version20261201022029`): `artist_maintainer` (id, artist_id, player_id, since; unique (artist_id,
  player_id), index player_id; both FKs ON DELETE CASCADE) and `artist_claim` (id, player_id CASCADE, artist_id null
  CASCADE, proposed_name null, note, proof_url null, status, created_at, decided_at, decided_by_id SET NULL,
  decision_note; indexes (player_id, status), (status, created_at)). Doctrine's single-column FK indexes are kept (tiny
  tables).
- **Entities**: `ArtistMaintainer` (`artistMergedInto()`), `ArtistClaim` (`approve()`, `reject()`,
  `artistMergedInto()`, `MAX_NOTE_LENGTH` 1000, `MAX_PROOF_URL_LENGTH` 500, `MAX_PENDING_PER_PLAYER` 3),
  `Artist::editProfile()` (moves `updatedAt`), `Value\ArtistClaimStatus`.
- **Messages** (all `SerializedByLock` on `ArtistName::LOCK_KEY`): `ClaimArtist`, `RequestArtistPage`,
  `ApproveArtistClaim`, `RejectArtistClaim`, `EditArtistProfile`, `RemoveArtistMaintainer`. Refusals:
  `ArtistClaimRefused` / `InvalidArtistProfile` (422, the message = a translation key, shown on the form field by
  `ArtistClaimFormErrors`). Input rules: `ArtistClaimInput` (note, proof URL = the page links' rule, proposed name),
  `ArtistProfileLinks` (one per line, each must pass `ArtistPageStats::safeLinks()` unchanged, ≤ 5).
- **E-mails**: `ArtistClaimMailer` → `emails/artist_claim_approved.html.twig` / `artist_claim_rejected.html.twig`
  (`emails.*.yml`, 6 locales, preheaders < 90 characters).
- **Merges / delete**: `ArtistPageTeamMerger` (one call in `ArtistMerger::merge()` before the duplicate is deleted);
  `DeleteArtistHandler` refuses an artist with maintainers or a pending claim.
- **Reads**: `GetArtistMaintainers` (`isMaintainer()`, `viewerState()` - one statement for "This is me" / "Edit page",
  `onPage()` - private (unless revealed) and hidden players left out, `pagesOf()`, `sqlPagesOf()` - in
  `GetPlayerProfile::byId()`, `allForAdmin()`), `GetArtistClaims` (`pending()` + the existing artist of a request's
  name, `recentlyDecided()`, `ofPlayer()`, `countPending()` - listed in `BlocklistQueryCoverageTest`: the admin queue and
  the player's own rows). `GetAdminQueueCounts` `artist_claims` (admins only). `GetStoredFileReferences` +
  `artist.photo`.
- **Web**: `ClaimArtistController` (`artist_claim`), `RequestArtistPageController` (`artist_page_request`),
  `EditArtistPageController` (`edit_artist_page`, `ArtistEditVoter`), `LeaveArtistPageController` (`artist_page_leave`),
  `Admin\ArtistClaimsController` (`admin_artist_claims`), `Admin\DecideArtistClaimController`
  (`admin_artist_claim_decide`, approve|reject), `Admin\RemoveArtistMaintainerController`; the key menu's "Artist
  claims" with its badge (and "Artists" is active only on its own pages now). Templates `artist/claim.html.twig`,
  `artist/request.html.twig`, `artist/edit.html.twig`, `admin/artist_claims.html.twig`; the artist page's
  "On MySpeedPuzzling: …", "Edit page", "This is me" / "Your claim … is waiting" (page 1 only); For artists' last
  section; the profile's "Artist" link (`data-player-artist-pages`, since 2026-12-27 under the line of numbers).
- **Golden files**: the round results pages' goldens were rewritten (`UPDATE_GOLDEN=1`) - the key menu's "Artist
  claims" link for the admin entrant, and the GlobalSearch live component's id (it follows the lines of
  `base.html.twig`).
- **Tests**: `ArtistClaimsTest` (claim saved / resend once / second pending refused / maintainer refused / limit 3 per
  player / note required / unsafe proof URLs / secret-only artist / approve + e-mail / admins only and only once /
  request makes nothing until approved / a request of an existing (folded) name hands over that artist / same request
  twice / reject + e-mail / approving twice adds nobody twice / maintainer edits / admins + moderators edit, strangers
  not / refused links save nothing / bio + country / photo stored under `artists/{id}-{ts}.png` + referenced + kept +
  removed / leave + admin remove / merge moves maintainers + claims / delete refused / header pages only those that
  exist), `Controller\Artists\ArtistClaimPagesTest` (guest → login, claim 422s + saved + pending state, request from
  For artists, admin queue (403 for players, escaped note, forged token 403, approve), maintainer edit (403 stranger,
  422 bad link, saved + escaped bio + links + country, both profile links, Your artist pages, leave), moderators edit),
  `ModeratorAccessTest` (`/admin/artist-claims` admin-only), `GetAdminQueueCountsTest`, `PrivateProfileCanaryTest`
  (artist page + header link), `BlocklistCanaryTest` (artist page), `Emails\ArtistClaimEmailTemplatesTest` (both
  e-mails in 6 locales, the admin's words escaped).
- **Browser walk (2026-12-01, own Selenium on the branch's own build, fixture database)**: a guest's "This is me" →
  sign-in; claim of Clara Brushwood (empty note refused, saved, "Your claim … is waiting" on the page); "Request your
  artist page" for Iris Charcoal from For artists (listed under "Your claims and requests"); the admin queue (key menu
  badge, both cards) → approve both → two maintainer rows; the maintainer's "Edit page": a `javascript:` link refused
  with the chosen photo kept, then photo + bio (`<b>` shown as text) + Portugal + two links saved, the page shows them
  and "On MySpeedPuzzling: John Doe"; the profile header "Artist: Clara Brushwood, Iris Charcoal", with one page a
  single "Artist" link; a private maintainer (Jane on Milo Inkwell) is named neither for a guest nor a stranger, and
  the friend on her allow list sees her on the page and the link on her profile. 375 px (device emulation): no
  horizontal scroll on the artist page, the edit page, the claim and request forms, For artists and the admin queue;
  the header's #CODE line wraps inside the viewport. (A player profile page scrolls 8 px sideways at 375 px on main
  too - its results table, not the header.)

## Other names (2026-12-11)

Built - [other-names.md](other-names.md) "As built" (promised to Vroni, MSP #623, F296).

## Open

- Nothing from P2 / P6.
