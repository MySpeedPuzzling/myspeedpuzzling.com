# Artists

Design of record for the artist/designer of a puzzle's picture - feature request
[019d3e3f-5fa8-715f-8989-518ecce8e517](https://myspeedpuzzling.com/en/feature-requests/019d3e3f-5fa8-715f-8989-518ecce8e517)
(61 votes), GitHub issue #513. "The artist/designer name should be another information to be added to the puzzle data.
I would like to be able to filter by or search for puzzles designed by a specific artist."

**Other names** (aliases, other spellings - added 2026-12-11): [other-names.md](other-names.md).

Built in six phases, each its own PR, merged and deployed before the next that depends on it. What is built is in
[STATUS.md](STATUS.md); the as-built summary for every session is `.claude/rules/features/artists.md`.

## Decisions (Jan, 2026-12-01 - binding)

- **Artist = a new catalogue entity; a puzzle has 0..5 artists, in order.** Highly optional: an empty artist input never
  blocks or warns anywhere.
- **Everything is free for everybody.**
- **Existing custom fields:** production (read-only, 2026-12-01, re-counted the day P1 was built) has 2 players with the
  ready-made "Artist" custom field (`StandardCustomField::Artist`) and 0 values in it. The ready-made Artist field is no
  longer offered (the enum case stays - a stored key); the two empty fields stay the players' own. The import's Puzzle
  Tracker `artist` column is not imported: a private value never silently becomes public catalogue data (docs/TODO.md
  "Artists": offer imported artist values as change proposals).
- **Add form:** only when adding a **new puzzle**, an optional "Artist" typeahead right under **Brand code**; options
  loaded remotely, shown as `Name (count)`, most puzzles first (secret puzzles never counted); a typed new name creates
  the artist.
- **Existing puzzles: every artist change goes through moderator review** ("Suggest a change" = a normal field-level
  proposal). Moderators and admins set artists in the direct edit, the approval queue and merge review.
- **New artist names are public immediately** (Jan overrode "pending"). Protection = a noindex threshold (thin pages
  noindex and out of the sitemap until they have N non-secret puzzles, like `BrandHubStats::MIN_INDEXABLE_PUZZLES`) +
  the moderator tools: rename (slug redirect), merge (`ArtistMerger`), delete when unused.
- **Artist page content:** name, photo, short bio, country, up to 5 links. A player may **claim an existing artist** or
  **request a brand-new artist page**; an admin approves every claim/request (admin queue, e-mails on decision).
  Approved players become maintainers (several per artist) and edit the page. A page without puzzles stays noindex.
- **Profile link both ways:** the artist page shows "On MySpeedPuzzling: <player>", the player header a small "Artist"
  link - hidden for private profiles and blocked players (`PrivateProfileAccess`, `HiddenPlayers` + canaries).
- **Public pages:** "For artists" landing page, "Artists" list (A-Z with counts, a name search), artist detail (their
  puzzles, paginated, pieces filter). Footer links + sitemap.
- **Puzzle page:** a small, quiet line ("Artist: X, Y", linked from P4) - never a big block. JSON-LD `creator` (Person)
  through `|json_ld`.
- **Filters by artist:** `/puzzle`, collections, marketplace, profile results; the global search shows artists as their
  own group and an artist's name finds their puzzles.
- **No backfill now.** The data for later is in docs/TODO.md "Artists".
- API v1: additive `artists: [{id, name}]` on puzzle responses (batch read, no N+1) and an `artist` filter on
  `/v1/puzzles`. Internal API: `artists` on puzzle create and change-request submit.

## Model

- `artist` - `id` (uuid7), `name` (≤ 120, cleaned: trimmed, inner whitespace one space - `ArtistName::clean()`),
  `name_key` (`SearchText::fold()` of the cleaned name, **unique**), `slug` (unique, never re-used), `photo`, `bio`
  (≤ 2000), `country_code`, `links` (jsonb list ≤ 5), `created_at`, `updated_at`, `added_by_player_id` (ON DELETE SET
  NULL). Every profile column lands in P1, so no later phase changes the table.
- `puzzle_artist` - `puzzle_id` (FK ON DELETE CASCADE), `artist_id` (FK), `position`; primary key (puzzle, artist),
  index (artist_id, puzzle_id). Doctrine's single-column FK indexes are left out (both prefixes of an index).
- `artist_slug_redirect` - `slug` (PK), `artist_id` (ON DELETE CASCADE), `created_at`: the old slug of a renamed artist
  or of an artist merged away. Never handed out again; artist pages (P4) answer 301 from it.

**Writes.** A puzzle's artists change only through `Puzzle::changeArtists(list<Artist>)` - at most `Puzzle::MAX_ARTISTS`,
each once; rows of artists that stay are kept and moved (the key is puzzle + artist, and Doctrine inserts before it
deletes), rows of artists that left are removed (orphan removal), new ones added. For the record only
`PuzzleRecordUpdater` (moderation) and, from P3, the add form's own step write them. **`ArtistResolver` is the only place
a typed name becomes an artist**: the artist whose `name_key` is the folded name, else a new artist with a fresh slug
(`GenerateArtistSlug`, `-2`, `-3`, … for a taken one, redirect slugs taken too). Two steps: `assertResolvable()` checks
(count, name length, ids that exist) without changing anything, `resolve()` then finds or creates - a refused save
creates nothing. A whole list is resolved in one call, so two names folding the same, or two new artists slugging the
same, know of each other before the flush.

**Input contract** (`ArtistChoices`, the same for every form and API): a list of values in order - an existing artist's
id, or a typed name, either with the picker's prefix `new:` or as plain text (the add form's `puzzle_artists[]`, the
internal API's names). Empty values are dropped, an id or a folded name sent twice counts once. A UUID-looking value of
no artist is refused, never made a name.

## Record, history, merges

- `PuzzleRecordValues::$artists` - `null` keeps the artists (an internal API approval of a request proposing none, a
  restored picture, any form without the field); an empty list removes them all.
- `PuzzleRecordVersion` - the artists' ids in order, **appended only when there are some**: every version of a puzzle
  without artists is what it was before, so forms open during the deploy stay valid. All five producers pass them the
  same way (`ofPuzzle()` from the entity; `PuzzleRecord`, `PendingPuzzleApproval`, `PuzzleChangeRequestOverview`,
  `PuzzleMergeReviewCandidate` from one SQL fragment `PuzzleArtists::sql()`).
- Snapshots (`PuzzleRecordUpdater::snapshot()`, `PuzzleMergeSnapshotBuilder`) hold `artistIds` + `artistNames`;
  `PuzzleHistoryChange` shows "Artists" when the ids differ (a renamed artist is the same artist), by the names recorded
  then. Older snapshots have neither - left out.
- **Merges** keep every artist of every merged puzzle on the survivor - the survivor's first, each once, at most five.
  The merged puzzle's rows go with it. **Revert** restores the merged puzzle's artists from the audit (an audit from
  before the artists has none; an artist merged or deleted since is found by its name, else left out - never created)
  and the survivor's by the usual before/after/current rule (`kept: artists` when edited since).

## Picker

`artist_picker_controller.js` + `templates/puzzle/_artist_picker.html.twig` (variables `name`, `id`, `selected`, `max`,
`create`): a TomSelect on a multiple `<select>` that loads its rows (name, number of puzzles, "Also: …") from `artist_autocomplete`
(`GET /-/artists/autocomplete?q=`, signed-in players, ≤ 20, folded name contains the folded query, most non-secret
puzzles first then by name, an empty query = the most common artists; `Cache-Control: private, no-store`). A typed name
nobody has can be added as `new:<name>`; one the list already has exactly is picked instead. Drag to reorder. The posted
values are the `<select>`'s own options - a refused form shows each again (`ArtistPickerType` looks up the names of the
ids). Reusable outside a Symfony form: the `<select>`'s name is whatever the template gives it. In the moderators'
record forms the card is `artists: true` of `admin/_puzzle_record_fields.html.twig` and `puzzle_record_controller.js`
marks it like any field ("Your edit", "Undo my edit", the summary).

## Suggest a change

Every artist change on an existing puzzle goes through moderator review (Jan): the artists are a field of "Suggest a
change" like the brand or the codes (`PuzzleProposalField::Artists`, `selectedFields` name `artists`).

- **Stored** on `puzzle_change_request` as `proposed_artists` (jsonb `[{id, name}]` in order - null = not proposed,
  `[]` = every artist removed) and `original_artists` (the puzzle's when filed; null on requests from before) -
  `Value\ChangeRequestArtists`. **A new name stays a name** (`id` null) until approval: the approving handler resolves it
  through `ArtistResolver` (credited to the proposer - a name the reviewer types into a request proposing no artists to
  the reviewer), so a rejected or outdated proposal leaves no artist behind.
- **One rule for "what is proposed"** (`Services\ArtistProposals::normalize()`), shared by the form, the internal API and
  `SubmitPuzzleChangeRequestHandler`: an id is that artist, a typed name an artist has (folded) is that artist - found,
  never created; the list is stored only when it differs from the puzzle's (compared in order by id, a name by its
  folded key - `ChangeRequestArtists::equals()` / `sameAs()`). An id of no artist (merged or deleted while the form was
  open) is a field error (`puzzle_report.form.artists_invalid`, 422), nothing is filed.
- **The form** (`_propose_changes_form.html.twig`): an optional picker under the brand code, opened with the puzzle's
  artists, never required, no warning. A hidden `artistsShown` = 1 next to it (`ArtistPickerType::addShownMarker()`):
  a form posted without it - rendered before the field existed - proposes no artists, never "remove them all" (the same
  marker guards the change request review, which got the field in P2 too - `PuzzleRecordFormType` option
  `artists_shown_marker`; the direct edit had it since P1 and has no marker). While a pending proposal changes the artists,
  "Waiting for review: <names>" stands under the open picker (`puzzle_report.waiting.no_artists` for "remove all").
- **Review**: the "Artists" card of the record form (`with_artists` on the change request review now too), prefilled
  with the proposal (`PuzzleChangeRequestOverview::reviewArtists()`), marked Proposed / Your edit / Kept by
  `puzzle_record_controller.js` (`data-proposed` = `[{value, text}]`). The overview reads the stored lists through
  `ChangeRequestArtists::sql()` - an artist renamed since by its name now, one deleted since by its name then with `id`
  null, so the review offers it as a new name. "Changed since proposed" names "Artists" when the puzzle's artists moved
  since filing. The decided request's outcome judges the artists by the snapshot's `artistIds` / `artistNames`.
- **Internal API**: `POST /internal-api/puzzle-change-requests` `artists` (names or ids), approve's `selectedFields`
  `artists`, the list's `proposedArtists`.
- **Outdated** (`PuzzleChangeRequest::nothingLeftToApply()`): the puzzle has the proposed artists in that order (a name
  counts as the artist of that folded name, created since).
- **Merges and deletions**: `ArtistMerger` repoints the ids in both lists of every request naming the merged artist
  (`PuzzleChangeRequestRepository::findNamingArtist()`, jsonb containment), each artist once, then closes pending
  requests the merge made true (`OutdatedPuzzleRequests::afterRecordChange()` for every puzzle it touched). An artist
  deleted (unused) while a proposal names it is its name again on approval (`ArtistProposals::choicesToApply()`) - created
  anew, never a broken proposal.
- **Picture proposals** stay as they were: a request with artists is no picture-only request
  (`otherProposedChanges()` lists "Artists"), so the picture review sends it to the request's page.

## Secrets

Artists of a secret puzzle (`hide_until` / `hide_image_until` in the future - `PuzzleArtists::sqlHidden()`, the rule that
masks codes) are masked wherever codes are masked (`PuzzleOverview`) and never counted (`GetArtists`). Moderators' lists
show such puzzles only as a count. The public artist pages (`GetArtistPages`) never list nor count such a puzzle, and an
artist only secret puzzles have has no page (404 for everybody, like the picker leaves it out) and is not in the list
nor the sitemap.

## Phases

### P1 - foundation (moderator side)
Entities + migration, `ArtistResolver`, slugs, `Puzzle::changeArtists()`, record/version/snapshots/history, merges and
revert, the picker + JSON endpoint, the moderators' direct edit and approval queue, moderator artist tools
(`/admin/artists`: list with counts, rename with slug redirect, merge, delete unused - access rule above `^/admin`),
internal API `POST /internal-api/puzzles` `artists`, the quiet line on the puzzle page (plain text), custom field no
longer offered + import column ignored, docs.

### P2 - "Suggest a change"
`PuzzleProposalField::Artists` (holds the internal API while pending), `PuzzleChangeRequest` proposed/original artists (jsonb
`[{id|null, name}]` - a new name stays a name until approval; the approving handler creates it through
`ArtistResolver`, so a rejected proposal leaves nothing behind), `PuzzleProposalChanges`, `GetPendingPuzzleProposals`,
`nothingLeftToApply`, `PuzzleChangeRequestOverview`, review card, `ApprovePuzzleChangeRequestHandler` (`reviewedValues`
+ `proposedValues`), outdated-request detection, internal API submit + `selectedFields`, **`ArtistMerger` repoints the
proposals' artist ids**. The field in `_propose_changes_form.html.twig` with the picker.

### P3 - add form (highest care - the add-result form must never break)
`AddPuzzleSolvingTime`/`AddPuzzleTracking`/`AddPuzzle` + handlers + `PuzzleAddFormType` untouched. Plain inputs
`puzzle_artists[]` inside the `newPuzzle` block under Brand code, the picker loads remotely (no statement more on the add
page). Saved by its own step as the controller's last step on both paths, like `AddFormCustomFields::saveSubmitted()`:
message `SetNewPuzzleArtists` (`SerializedByLock` on the record version key), applies only while the puzzle is
unapproved, added by this player and still has no artists; never throws; kill switch `ARTISTS_IN_ADD_FORM`. Browser walk
before merge.

**As built** (`Services\AddFormArtists`, STATUS.md "P3 as built"): the step gets the id of the puzzle **this submit
created** (`$addedPuzzleId`, set only after `AddPuzzle` returned; null for a result of an existing puzzle - so values
left in the hidden block are never read), runs after the custom fields' step on both paths and in **every mode**
(Speed, Relax, Collection - each creates a new puzzle the same way). What the picker never sends (more than five, a
name over 120 characters) is left out and named in a warning flash ("The puzzle is saved without these artists: …"),
the rest is saved; an artist gone since the form opened (`InvalidPuzzleValues`, arrives unwrapped - an HTTP exception)
= the generic flash + an `info` log, nothing saved; any other failure = `warning` with `'exception' => $e` + the
generic flash. The handler's silent guards (no puzzle, approved, another player's, kept secret, artists already set,
more than five) are what a resend and a crafted request meet. A refused submit (422) shows the picked artists again
(`forForm()`: one `namesByIds()` read only when ids were posted - a GET reads nothing).

### P4 - public pages
Routes in 6 locales: `artists` (A-Z, counts, name search), `artist_detail` `/{slug}` (+ `/page/{n}`, pieces filter,
noindex below the threshold, slug-redirect subscriber 301 from `artist_slug_redirect`), `for_artists` landing. Secret
puzzles hidden entirely. The puzzle page line becomes links; JSON-LD `creator`; footer links; sitemap.

As built (details in STATUS.md): one read class `GetArtistPages`, every statement `NOT PuzzleArtists::sqlHidden()`
(a picture-hidden puzzle is left out too - stricter than the brand pages); **threshold
`ArtistPageStats::MIN_INDEXABLE_PUZZLES = 3` non-secret puzzles** (no solves condition), the same rule for the robots
meta and `sitemap_artists`; a piece-filtered view (`?pieces=` = a `PiecesRange::PRESETS` key, chips with counts) and
a name search on the list are noindex (since 2026-12-07 the list narrows while typing -
`directory_search_controller.js`, on the list the page rendered, like the brands A–Z); links http(s) only (`ArtistPageStats::safeLinks()`), bio escaped; nothing
cached (a small table, names public at once). For artists ends with "Is one of the pages yours?" - P6 put the claim /
request buttons there.

### P5 - filters, search, API
`/puzzle`, collection-like lists, marketplace, profile results (semi-join `puzzle.id IN (SELECT puzzle_id FROM
puzzle_artist WHERE artist_id = :artist)`), global search artist group + an artist-name tier of the puzzle text search
(semi-join on `artist.name_key`, no change of the search key format, no `SearchText::VERSION` bump), API v1 `artists` +
`artist` filter.

As built (details in STATUS.md "P5 as built"):

- **Filters = semi-joins** `puzzle.id IN (SELECT puzzle_id FROM puzzle_artist WHERE artist_id = :artistId)` **plus
  `NOT PuzzleArtists::sqlHidden()`** - the puzzle list and the marketplace list a picture-hidden puzzle, so the filter
  itself must leave it out, or it would tell the artist. `/puzzle`: LiveProp `artistId` (`?artist=`),
  `PuzzleSearchCriteria::$artistId`, `SearchPuzzle` (+ the load-more endpoint, API v1). Options: the public endpoint
  `artist_filter_options` (`/-/artists/filter-options?q=`, guests too, `GetArtists::forFilter()` = only artists with a
  puzzle that is not secret, ≤ 20, cacheable 5 min) through `tomselect_sync_controller.js`'s new `searchUrl` mode
  (per-query remote options); the picked one is rendered with its label (`GetArtists::forFilterLabel()`); an artist the
  filter does not offer (unknown, no puzzle, only secret ones) is dropped on the deferred render.
- **Puzzle lists** (collections, wishlist, sell/swap, solved, unsolved - client-side `collection_filter_controller.js`):
  each item's `data-artists` (`[{id, name}]`, `[]` for none, absent on stream re-renders = never hidden) from the lists'
  one batch `GetPuzzleListInsights` (no statement more, masked for a secret puzzle); the filter
  (`filters/_list.html.twig`) is offered once some of the puzzles, not all, are by one artist (`ListChoices`); the text filter matches artist names
  (`PuzzleArtists::searchLines()` appended to `data-search`).
- **Marketplace**: prop `artist`, options `GetMarketplaceListings::getArtistsWithActiveListings()` (artists of published
  listings, a secret picture's never), shown only when there are some; an artist not among them is dropped.
- **Profile results** (`PlayerSolvedPuzzles`): one batch `GetArtists::ofPuzzles()` for the **whole history** (the
  filter, its options and the search run over all of it in PHP), prop `artist`, options with distinct-puzzle counts,
  search matches artist names; + 1 statement on the profile (budget tests bumped).
- **Text search**: `PuzzleTextSearch::condition()` ORs `puzzle.id = ANY(ARRAY(SELECT … WHERE artist.name_key LIKE
  :ptsArtistContains))` gated by `codesPublic()`, from **3 characters** (`PuzzleSearchQuery::MIN_ARTIST_LENGTH`). The
  array form keeps the trigram BitmapOr (`IN (SELECT …)` inside the OR turned it into a seq scan: 0.3 → 9 ms); score
  unchanged - an artist-only match falls to `ELSE 0`, the lowest tier. Every caller of `condition()` inherits it
  (/puzzle, the header search, the marketplace, My data, the import screens). Worst case measured on a 41k-puzzle copy
  with 12k synthetic artist links: a 3-letter query matching nearly every artist ~190 ms (the array is compared per
  row) - fine while artists are few; revisit if `puzzle_artist` grows past ~10k rows.
- **Header search**: an "Artists" group (≤ 5, `GetArtists::forFilter()`, linking `artist_detail`) between players and
  puzzles, only when something matches.
- **API v1**: `artists: [{id, name}]` last on `PuzzleResponse` / `PuzzleDetailResponse` (one batch per page; the detail
  reuses its overview's artists), `artist` filter (hex-id regex, 422 otherwise; exclusive with `ean`).
- **The artists list** is `noindex` and out of `sitemap-artists.xml` while it lists nobody (`GetArtistPages::anyListed()`,
  like the organizations directory).

### P6 - claims + self-service profile
`artist_maintainer` + `artist_claim`, "This is me" / "Request your artist page", admin queue `/admin/artist-claims` with
e-mails (6 locales), maintainer edit page (photo, bio, country, links ≤ 5), profile link both ways with
`PrivateProfileAccess` / `HiddenPlayers` + canaries.

As built (details in STATUS.md "P6 as built"):

- **Model.** `artist_maintainer` (own uuid id, unique (artist, player), `since`; cascades with the artist and the
  player) - made only by an admin's approval. `artist_claim` (player, artist **null for a request of a new page** +
  `proposed_name`, `note` ≤ 1000 required, `proof_url` ≤ 500 optional - http(s) with a host by the page links' rule,
  status pending / approved / rejected, `decided_at`, `decided_by` (SET NULL), `decision_note`; cascades with the
  player and the artist). A request makes **no artist** until it is approved - then `ArtistResolver` finds the artist of
  the same folded name (it may have been added since; "ondrej PALETKA" is Ondřej Paletka) or makes it, public at once.
- **Limits.** One pending claim per player and artist, one pending request per player and folded name, at most
  `ArtistClaim::MAX_PENDING_PER_PLAYER` = 3 waiting claims + requests per player; a maintainer cannot claim their own
  page; an artist only secret puzzles have cannot be claimed (no page = no claim). A resend of the same claim id
  (hidden field from the first GET) is answered as saved. Every P6 message is `SerializedByLock` on
  `ArtistName::LOCK_KEY` - the same lock as rename/merge/delete, so a merge never deletes an artist under a new
  claim, an approval's `ArtistResolver` never races another, and a double submit cannot pass the limits twice.
- **Who.** Admins only decide (the handlers check `Player::$isAdmin` again, the queue is under `^/admin`).
  `ArtistEditVoter` (`ARTIST_EDIT`, subject = artist id) = admin OR moderator OR maintainer; `EditArtistProfileHandler`
  checks the same again. A maintainer leaves the page themselves; an admin removes any maintainer
  (`RemoveArtistMaintainer`, from `/admin/artist-claims`). The edit page never lists the other maintainers (one may be
  private).
- **Edit.** Photo (raster images only, ≤ 10 MB, `ImageOptimizer`, key `artists/{id}-{timestamp}.{ext}`, kept across a
  refused submit by `FormPhotoStash` field `photo`, "Remove the photo"), short bio (≤ 2000, trimmed), country
  (`CountryChoices`), links (one per line, ≤ 5, **each must pass `ArtistPageStats::safeLinks()` unchanged - a refused
  one is a form error, never silently dropped**, `ArtistProfileLinks`). `Artist::editProfile()` moves `updated_at` (the
  sitemap's lastmod). The name stays the moderators'. `GetStoredFileReferences` knows `artist.photo`.
- **Merges** (`ArtistMerger` → `ArtistPageTeamMerger`): the duplicate's maintainers look after the survivor (one
  maintaining both keeps the survivor's row), every claim of the duplicate - waiting or decided - points at the
  survivor. **Delete** ("unused") is refused while the artist has maintainers or a pending claim.
- **Profile link both ways.** The artist page: "On MySpeedPuzzling: <player>" for each maintainer the viewer may see
  (`GetArtistMaintainers::onPage()` - `PrivateProfileAccess::sqlIsPublic()` + `HiddenPlayers::sqlExclude()`). The player
  header on the profile (the small header of the other pages has none): a small "Artist" link (several pages = "Artist: A, B") from `PlayerProfile::$artistPages` - a subselect of
  `GetPlayerProfile::byId()` (`GetArtistMaintainers::sqlPagesOf()`, no statement more; only pages that exist), shown
  only when the profile is not hidden from the viewer (`PlayerHeader::$isHidden`); a blocked player's profile is a 404
  anyway. Canaries: `PrivateProfileCanaryTest` (artist page + header), `BlocklistCanaryTest` (artist page).
- **Pages.** `artist_claim` (`/en/puzzle/artist/{slug}/this-is-me`, sign-in required - a guest goes through the login
  and back), `artist_page_request` (`/en/for-artists/request-a-page`), `edit_artist_page`
  (`/en/edit-artist-page/{artistId}`) + `artist_page_leave` (POST, CSRF), all 6 locales, full pages (422 on a refused
  submit, redirect on success). For artists: "Find your page" (→ the list, then "This is me"), "Request your artist
  page", the e-mail address for questions; a signed-in player also sees their pages ("Edit page") and their waiting /
  rejected claims. Admin queue `admin_artist_claims` (English): waiting claims (claimed artist with its puzzle count
  and current maintainers; a request's existing artist of the same name, "approving hands over that artist"), approve
  / reject with optional words for the e-mail (CSRF per claim), every page's maintainers with "Remove", the last 30
  decisions; badge `AdminQueueCounts::$artistClaims` (admins only).
- **E-mails** `artist_claim_approved` (link to the edit page, the admin's words) / `artist_claim_rejected` (the reason,
  a link to For artists), 6 locales, `ArtistClaimMailer`, transactional.

## Cross-phase rules

CLAUDE.md conventions (CQRS, persist-only repositories, `Uuid::uuid7()`, `ClockInterface`, single-action controllers,
`ResetInterface` for state, `'exception' => $e`); every new translation key in all 6 locales in the same PR; messages
changing a puzzle are `SerializedByLock` on `PuzzleRecordVersion::lockKey()` (the moderators' artist tools on
`ArtistName::LOCK_KEY`); PR body `Part of #513` (the last one `Closes #513`) + the feature request link + a test plan;
no Claude attribution in this flow.
