# Standings and bracket (competition toolkit A6-A9)

Jan's two ways of deciding a competition over several rounds, both opt-in per event
([toolkit/STATUS.md](toolkit/STATUS.md); design `toolkit/A-round-formats.md` §3; binding `toolkit/R-review-and-plan.md`
§2.2, §2.3, §2.9, §3):

- **Sum up** - a *standing* adds every entrant's results over chosen rounds of one category; the lowest sum wins
  (World Series: 6 solo + 6 pair + 6 team rounds = three standings, "Create one standing per category" in one click).
  Organiser preview live, a public page once published.
- **Spider** - *advancement steps* declare who moves from which rounds to which (groups → semifinals → final); the
  results desk turns a step into presets for the organiser's own qualification, and the event gets a *bracket* page.

Both are managed from the toolkit hub's "Standings & bracket" card (`competition_toolkit`), behind
`COMPETITION_TOOLKIT_MANAGE` (= `COMPETITION_EDIT`: every organiser of the event, admins). Public pages work for
everybody once published / declared. Public surfaces read official entries **only** through `OfficialEntrantsView`
(published rounds, ranked results, hidden players dropped without renumbering, private players masked - see
[round-formats.md](round-formats.md) "Public round page of `pick` rounds + the entrants view"); a "Did not start" is
never shown - it counts as missing in a standing and names nobody in a bracket box. An event without standings or steps renders its event, round and overview pages byte-identically and
pays no statement (`DetailPagesQueryBudgetTest`).

## Standings - sum of rounds (competition toolkit A6)

Design: `toolkit/A-round-formats.md` §3.1-3.4, §3.6; binding `toolkit/R-review-and-plan.md` §3 (no stages
classification, no standings Mercure topic, no public JSON in v1). Jan's World Series: 6 solo + 6 pair + 6 team rounds,
no qualification, the winner per category has the lowest sum.

- **Model:** `competition_standing` (`CompetitionStanding`, FK `competition_id` ON DELETE CASCADE): name (≤ 80), slug
  (unique per event, kept on rename), `category`, `mode` (`StandingMode::Sum`; `Stages` - v2 S5 below), `round_ids` jsonb (ordered,
  validated on write by `CompetitionStandingRounds`: ≥ 1, ≤ 50, rounds of the event and the standing's category, a
  repeated id kept once), `unfinished_penalty_seconds_per_piece` 0..600, `order_rule` (`finished_rounds_first` default /
  `total_only`), `missing_rule` (`incomplete` default / `as_zero_pieces` - the World Series no-show, below), `position`, `published_at` (the public
  page's switch, A7). At most 20 per event.
- **Writes:** `CreateCompetitionStanding` / `EditCompetitionStanding` / `DeleteCompetitionStanding`, all under
  `CompetitionParticipantsLock` (deviation from A §3.6 "no lock": they take turns with `DeleteCompetitionRound` /
  `MoveRoundToCompetition`, which prune standings, so a round going away is never saved into one). Refusals
  `InvalidCompetitionStanding::$reason` (`no_rounds`, `too_many_rounds`, `unknown_round`, `wrong_category`,
  `limit_reached`, `invalid_name`); a standing of another event = `CompetitionStandingNotFound`. Deleting or moving a
  round prunes it from the event's standings (+1 statement on a round delete); readers also skip ids that are no round
  of the event and category any more (a round whose category changed - the page says so).
- **The rule:** `StandingCalculator::sum()` (pure, stateless): finished = seconds (+ penalty × pieces missing from it
  when `penalise_finished_missing`); unfinished = limit × 60 + penalty × missing pieces (unknown pieces = no penalty part; a round without a limit cannot score it - missing); DNS / no result
  / not entered = missing. Complete entrants first, ranked (`finished_rounds_first`: rounds finished desc, then total;
  `total_only`: total; equal keys share a rank, "1, 2, 2, 4"); incomplete ones after without a rank ("5 of 6 rounds"),
  by rounds scored, then the rule. An entrant with no score at all is left out. Entrants across rounds: the participant
  (solo) or the exact line-up (`CompetitionLineupId` - a substitute is another entrant); name and people of the last
  round they are in. A round that does not count scores nobody and makes nobody missing.
- **Missing pieces and the penalty** (competition toolkit T6, Jan 2026-11-17: "an unfinished round in a sum shows BOTH the
  total time and the total missing pieces; an organiser-configured penalty per missing piece (may be 0) converts missing
  pieces to time"): every round score keeps its parts - `timeSeconds` (finished seconds / the limit of an unfinished
  result), `missingPieces` (not placed at the time's up, or missing from a finished puzzle - official-results.md
  "Finished with pieces missing") and `penaltySeconds`; `scoreSeconds` = time + penalty. A row sums them
  (`totalTimeSeconds`, `totalMissingPieces`, `totalPenaltySeconds`, `totalSeconds` = the penalised total, the ranking
  key). Pieces missing from a **finished** puzzle cost the penalty only with the standing's switch
  `penalise_finished_missing` on (**default off** - shown, never timed); a finished round with pieces missing is still a
  finished round for `finished_rounds_first`. Penalty 0 = the missing pieces are shown, the order is by time alone (no
  hidden tie-break). Pages: a round cell shows the time with "· N pieces missing"; the total cell the penalised total and,
  when pieces are missing, "time + penalty · N pieces missing" under it (`standing/_total.html.twig`, shared by the
  organiser preview and the public page); the rule line (`standing/_rules.html.twig`) "+30 s per missing piece; pieces
  missing from a finished puzzle are (not) penalised". Organiser JSON: the new keys on `perRound[]`, the rows and
  `rules.penaliseFinishedMissing` (additive). The form has the switch; "Create one standing per category" uses the
  default (off); duplicate copies it. A standing where nothing is missing renders as before.
- **No-show = `missing_rule = as_zero_pieces`** (Real events W1, [world-series-rules.md](world-series-rules.md) §4 +
  amendments W1-a/b/c; Jan's World Series: "no-show = limit + 5 s × every piece, stays ranked"): a counted round without
  a score becomes `StandingScoreStatus::NoShow` (`"no_show"`, scores) = limit × 60 + penalty × the round's no-show pieces
  (`StandingRoundInput::$noShowPiecesCount`: the round's pieces, a `pick` round's K largest puzzles via
  `RoundEntryPuzzles::roundPiecesBound()`; unknown = no penalty part). An explicit "Did not start" is a no-show at once;
  no result / not entered only once the round is **final** (`StandingRoundInput::$final`: organiser view = its results
  are published, public view = always) - entrants still solving in the live preview are "not yet", and the preview says
  "No-shows count once a round's results are published" (`StandingTable::noShowsWaitForPublishing()`). Stays missing: a
  round without a time limit, an unfinished result without a limit, a pair/team without people (`t:` key, W1-a). An
  entrant without any finished/unfinished score (only no-shows) is left out - so the preview and the public page (which
  never sees an absentee) list the same people; ranks = preview pinned by `NoShowStandingTest`. Order: the configured
  `order_rule` (a no-show is no finished round for `finished_rounds_first`). **Substitutes (W1-a):** a changed line-up
  is another entrant, so with this rule each gets no-shows where the other played - the organiser preview warns
  "N pairs or teams appear in only some rounds - check substitutes" (`StandingTable::lineupsInSomeRounds()`: `l:` rows
  missing from a counted round). Form: "Rounds without a result" (two radios, default `incomplete`; "Create one standing
  per category" keeps the default; duplicate copies it). Rule line: "· a round without a result counts as the time
  limit + 5 s × all pieces". Cells: "No-show" + the limit (organiser and public; the penalty is in the total and its
  breakdown). Organiser JSON: `perRound[].status = "no_show"`, nothing else added. **Results desk (W1-b):** the publish
  dialog's readiness line "N entries without a result will count as no-shows in <standing>" (`round.noShowStandings` on
  the desk's state, from `GetRoundStandingRules` - one statement). **Defect pieces (W1-c):** no new field; the desk's
  "Pieces missing" in the result editor gets the help "Only pieces that cost a penalty under your rules." when a standing
  of the round penalises them (`penalise_finished_missing` on, penalty > 0) - `round.penalisedMissing: true` on the desk
  state only (additive, absent otherwise). `official_results_round_state` is unchanged (the judge page's hot path - no
  statement more per poll), so the judge card does not show the help line yet.
- **Organiser view** (`GetStandingResults::organiserView()`): every round of the standing, published or not, through
  `GetRoundResultEntries` (people going to the event, the official in-round rank shown per cell); a round counts once
  anything is recorded in it; "provisional" while a round does not count or is unpublished. Piece totals: a `pick`
  round's entry piece count, else the sum of the round's puzzles.
- **Pages:** hub card "Standings & bracket" (list + link); `competition_standings_manage`
  (`/en/manage-event-standings/{competitionId}`): each standing with its live preview, "Create one standing per
  category" (all rounds of each category without one, default rules - the World Series in one click), New / Edit
  (`add_competition_standing`, `edit_competition_standing` - form + preview) / Delete (CSRF). All behind
  `COMPETITION_TOOLKIT_MANAGE`. Organiser JSON `official_results_standing_state`
  (`GET /{_locale}/official-results/standings/{standingId}`, `COMPETITION_RESULTS_ENTRY`, `no-store`; referees get no
  `playerCode` of private players) - shape `StandingTable::toArray()` (A §6.4 with `includesUnpublished`, `perRound[].status`).
- The bracket: "Bracket (competition toolkit A9)" below.
- Tests: `tests/Services/CompetitionToolkit/StandingCalculatorTest.php`, `tests/CompetitionToolkit/CompetitionStandingsTest.php`
  (World-Series fixture `WorldSeriesSetup`: handlers, prune, duplicate, cascade), `CompetitionStandingsPagesTest.php`,
  `NoShowStandingTest.php` (as_zero_pieces: preview, public = preview, substitutes warning, form, desk/state keys).

- **Per division (real events L2a):** `competition_standing.division_id` - a `sum` standing of one division counts
  only the entries carrying it, each cell with the place within the division; see
  [shared-puzzles-and-divisions.md](shared-puzzles-and-divisions.md) "As built: D7".

## Count the best N (leagues J10)

A `sum` standing may count only each entrant's best N round scores (`competition_standing.count_best`, smallint, null =
every round - every standing before, on the very same code path; `StandingRules::$countBest`, 1..50). Made for weekly
leagues run as event standings ("best 4 of 5 weeks") - the same selector the leagues reuse.

- **The selector** `Value\CountBest::select(scores, n, lowerIsBetter, order)` - pure; each score `{index, value,
  finished, order}`, returns the kept indices in the input's order. Sort key: under `finished_rounds_first` finished
  before unfinished (a fast unfinished score of a short-limit round never pushes out a finished one), then the value,
  then `order` (round position / week), then the index; under `total_only` the value only. Shared with
  `LeagueCalculator`, which also reuses the round score `StandingCalculator::scoreOf()` (public since this change).
- **`count_best` null = every round counts** (the meaning of every standing before; the internal API keeps it when the
  key is left out and clears it with an explicit `null`).
- **When the rest is dropped** = a setting, `competition_standing.drop_timing` (`StandingDropTiming`, leagues J14,
  meaningful only with `count_best`): **`at_end`** (default - the organiser's own rule): until every round of the
  standing is counted, all scores add up and whoever missed a round is listed after as incomplete ("3 of 4"); once all
  M are counted, the best min(N, M). **`every_week`** (plan review #6 option ii): max(1, k − (M − N)), at most k, after
  k counted - the rounds that may be dropped are spent first, so best 4 of 5 needs 1 score after 2 rounds, 2 after 3,
  4 after 5; everybody keeps exactly that many best scores, a team that missed a week stays ranked. One rule:
  `CountBest::required()`. N ≥ M = every counted round either way (rounds may be added later). The table stays
  "Provisional" until every round counts; the organiser JSON carries `standing.roundsRequired` (only on such a
  standing).
- **Complete** = scored ≥ required: the total and all its parts (time, missing pieces, penalty) sum the kept scores
  only, `roundsFinished` = kept finished, `roundsScored` = every score present; the others are
  `StandingRoundScore::$dropped` (`toArray()` adds `dropped: true` only then).
  **Incomplete** (scored < required): listed after without a rank, every score counts, the badge says "1 of 2"
  (`StandingTable::roundsRequired()`).
- `as_zero_pieces`: a NoShow is a normal score - the largest, dropped first. A division standing applies it after
  `forDivision()`. `mode = stages` refuses it (`InvalidCompetitionStanding('count_best_with_stages')` - a form error,
  internal API 422).
- **Pages**: the form fields "Count only the best … rounds" (empty = all) + "When is the slowest dropped?" ("Once every
  round is in" / "Round by round" - Jan's wording; a form loaded before the setting existed saves as `at_end`); in
  stages mode the hidden field is ignored (a `SUBMIT` listener nulls it, as a division is dropped there; the internal
  API keeps its 422). The rule line "Best 4 of 5 rounds count - the slowest dropped once every round is in / … dropped
  round by round" (`standing/_rules.html.twig`, `rounds_total`); a dropped cell struck through (`<s data-standing-dropped>`) on the
  organiser preview, the public page, its fragment and the embed (`_score.html.twig`), legend line
  `public_standing.legend.dropped`. JSON: `rules.countBest` + `rules.dropTiming` and `perRound[].dropped` only when set - the organiser JSON,
  the guest snapshot, `public_standing_state` and the displays' payload, plus `roundsRequired` (the "x of y" of an
  incomplete row) in the snapshot, the public JSON and the displays' payload; the display renderer strikes a dropped
  cell through and counts the "x / y" against `roundsRequired` when present.
- A did-not-start or unfinished-without-limit cell has no score, so it is neither scored nor dropped: once `at_end`
  counts every round, a row with 4 real scores + such a cell is complete on its 4 (the missed round is the dropped
  one) - the cell is just not struck through. Duplicate copies it; the wizard's later-rounds edit carries it through
  `CompetitionStanding::rules()`.
- **Internal API**: `GET|POST /internal-api/competitions/{id}/standings`, `PUT|DELETE /internal-api/standings/{id}`,
  `POST /internal-api/standings/{id}/publish|unpublish` (`internal-api.md` "Standings").
- Tests: `CountBestTest`, `StandingCalculatorTest::testCountBest*` (a missed first week after 2, 3, 5 rounds, both timings), `CompetitionStandingsTest::testCountBest*` +
  `testDuplicatingTheEventCopiesCountBest`, `CompetitionStandingsPagesTest::testTheFormSetsAndClearsCountBest`,
  `PublicStandingsTest::testCountBestStrikesTheDroppedRoundsThrough`, `PublicStandingStateTest::testCountBestAddsItsKeysOnlyWhenSet`,
  `StandingsInternalApiTest`.

## Public standings (competition toolkit A7)

Design: `toolkit/A-round-formats.md` §3.4, §3.6, §8; R §2.2, §2.3, §2.9 (no public JSON, no Mercure topic in v1).

- **Publishing:** `PublishCompetitionStanding` / `UnpublishCompetitionStanding` (under `CompetitionParticipantsLock` like
  every standing write; publishing again keeps the first moment), `publish_competition_standing` (POST, field
  `publish` 1/0, CSRF `_publish_token` = `publish-standing-{id}`, `COMPETITION_TOOLKIT_MANAGE`) from buttons on the
  standings page, which also shows Published / Not published and a "Public page" link.
- **Pages:** `event_standing` `/{_locale}/events/{slug}/standings/{standingSlug}` (cs `/eventy/{slug}/poradi/…`; an
  edition's event URL redirects 301) and `edition_standing` `/{_locale}/series/{s}/{e}/standings/{standingSlug}`, both
  through `StandingPageBuilder`: 404 for an event that is not public (drafts, unapproved - its team too, like the round
  results pages) and for an unpublished standing. Tabs to the event's other published standings (a 6+6+6 World Series
  has three). `noindex` while no round counts.
- **Computation:** `GetStandingResults::publicView()` = `StandingCalculator::sum()` over the standing's rounds whose
  official results are published and have something ranked, entries ONLY from `OfficialEntrantsView::forRounds(...,
  keepHidden: true)` (ranked results, private players masked, removed people left out); the rows hidden from the viewer
  (blocklist group rule) are dropped **after** the standing's ranking, without renumbering. Unpublished rounds show "–"
  and make nobody missing; "Provisional · after 3 of 6 rounds" until all count, then "Final". With every round
  published its keys, ranks and totals equal the organiser preview (pinned by `PublicStandingsTest`). For this,
  `PublishedRoundEntry` carries `participantIds` (lower case, never rendered) and `hiddenFromViewer` - the round page's
  output is unchanged (goldens). Entrant keys: `p:{participantId}` / `l:{CompetitionLineupId}` / `t:{teamId}`, like the
  organiser view; never in the HTML. Statements: event lookup, visibility, the event, the standing, its rounds, ≤ 2 for
  the entries.
- **Links:** the published standings ride on `GetCompetitionEvents::byId()` as JSON (`CompetitionEvent::$publishedStandings`,
  `PublishedStandingRef`) - no statement of their own (`DetailPagesQueryBudgetTest::testPublishedStandingsAddNoStatement…`).
  Event/edition page: a "Standings:" row under the rounds heading (`event_parts/_standings_links.html.twig`, appended to
  the heading's line, so untouched events render byte-identically; public pages only); round page: "Part of … →" for
  each published standing that includes the round (`round_results/_standings_links.html.twig`); results overview: a
  Standings button once one is published (toolkit voter); sitemap: published standings of public events with at least
  one published round (`GetCompetitionSlugsForSitemap::standingSlugs()`).
- **Layout:** mobile first - rank, name (the round page's `_leaderboard_player`), total; the round columns from `lg`
  up, below that a compact "R1 … R2 …" line per row and a legend naming the rounds; there a line of its own names the ones not published yet (their
  columns say it on a computer).
- Known edges: the public view counts people with `deleted_at IS NULL` (the organiser view: people going to the event),
  so a waitlisted person with a published result is in the public sum only; the penalty per missing piece of an
  unfinished pick-round entry uses its chosen puzzles' pieces (a number inside the total, never a puzzle name).
- Tests: `tests/CompetitionToolkit/PublicStandingsTest.php` (publish/unpublish, organiser buttons, provisional, ranks =
  preview, drafts/unapproved 404, links, sitemap, edition URL), canaries `BlocklistCanaryTest`,
  `PrivateProfileCanaryTest`, `DraftCanaryTest` (`…InAPublicStanding`, `…StandingOfADraft…`), `DetailPagesQueryBudgetTest`.
- **Challenge times (real events W4):** a pick round of K ≥ 2 with splits shows each puzzle's own time by label on a line of the round's cell (organiser + public, `StandingRoundScore::$challengeTimes`, `challengeTimes` in the JSON only when present) - display only, the total stays the round's ([world-series-rules.md](world-series-rules.md) "As built: W4").

## Guest snapshot + public standing JSON (competition toolkit v2 S1)

Design of record: `toolkit/` v2 note `displays-standings.md` §2.1-2.2, §3.1. As built 2026-11-17:

- **Guest view:** `GetStandingResults::publicView($standing, null, asGuest: true)` → `OfficialEntrantsView::forRounds(...,
  asGuest: true)`: no viewer, the signed-in user's blocklist ignored and nobody unmasked by an allow list (raw
  `is_private`) - `HiddenPlayers` / `PrivateProfileAccess` read the signed-in user, not the viewer argument, so a shared
  answer needs the explicit switch. Default `false` keeps the page byte-identical.
- **Snapshot:** `PublicStandingSnapshots` (readonly) → `PublicStandingSnapshot` (plain arrays; rows keep the internal `key`,
  never rendered; statuses passed through as the calculator's values). Pool `competition_standings_cache` (60 s):
  `gen_{cid}` random generation (1 day), `snap_v1_{standingId}_{gen}` (60 s), `event_{standingId}` (1 day),
  `list_v1_{cid}_{gen}` (`listFor()`, for the display element's `auto` pick). `changed(cid)` deletes the generation -
  no stale window after a signalled write; unsignalled edits (participant rename, a player turning private, the results
  import) heal within 60 s. A failing cache = computed every time (warning). Head query `GetPublicStandingHead` (standing +
  event/series slugs, 1 statement).
- **After-commit hook:** `CompetitionStandingsLiveUpdates` (the bump; since S4 also the public signal below), reached through
  `CompetitionDisplayLiveUpdates`, which forwards first for every event: `resultsChanged` → when a published standing
  counts the round and the round is published; `roundChanged` → forgets the round's presence, then when a published
  standing counts it; `resultsChangedInCompetition` / `roundsChanged` (the latter forgets the event's presence) → when
  the event has a published standing; new `standingsChanged(cid)` (the 5 standing controllers, the 3 step controllers,
  wizard extras/structure) → always, + a `display.signal` `what: standings` when the event has displays. Gate
  `CompetitionStandingsPresence` (`competition_standings_presence_cache`, tagged per event, 5 min, `ResetInterface`) +
  `GetCompetitionStandingsPresence` - an event without published standings runs 0 statements warm.
- **JSON `public_standing_state`:** `GET /api/competition-standings/{standingId}` (stateless firewall,
  `PublicStandingStateController`, whitelist `PublicStandingJson`): `standing {id, name, category, mode, published,
  provisional, roundsCounted, roundsTotal, rules, url}`, `rounds [{id, name, slug, minutesLimit, counted, url|null}]`,
  `rows [{rank|null, complete, name, countries, entrants [{name, country, playerCode|null}], totalSeconds (penalised),
  totalTimeSeconds, totalMissingPieces, totalPenaltySeconds, roundsScored, roundsFinished, perRound [{roundId, status,
  scoreSeconds, timeSeconds, missingPieces, penaltySeconds, rank, result {seconds, piecesPlaced}|null}]}]`,
  `generatedAtMs`. No row key, player / participant / line-up / entry ids. 404 `{error: not_found}` for unknown,
  unpublished, not public (visibility checked every request). `public, max-age=0, must-revalidate` + ETag (sha1 of the
  body) → 304; CORS `*`; `noindex`; `?locale=` for the URLs (default en). Statements: warm 1, cold ≤ 5.
- **Exemptions:** the JSON has no viewer (`BlocklistCanaryTest::testThePublicStandingJsonHasNoViewerAndSoNoBlocklist`);
  private players masked for everybody incl. the allowed friend (`PrivateProfileCanaryTest::testThePublicStandingJsonNeverNamesHer`);
  drafts 404 (`DraftCanaryTest::testTheStandingsOfADraftAreNotThere`).
- Tests: `PublicStandingStateTest`, `PublicStandingSnapshotsTest`, `CompetitionStandingsLiveUpdatesTest`.
- **On the displays (v2 S2):** the `standings` element shows a guest snapshot (`DisplayStandings`) - see
  [displays.md](displays.md) "Standings element".

## Live push (competition toolkit v2 S4)

Design of record: `toolkit/` v2 note `displays-standings.md` §4.2. As built 2026-11-18:

- **Topic:** after the generation bump `CompetitionStandingsLiveUpdates` publishes one **public** Mercure update on
  `/competition-standings/{competitionId}` (`CompetitionStandingsLiveUpdates::topic()`, lower case), payload
  `{"type":"standing.signal"}` - no data, no standing or round id. Same gate as the bump (a results write of an
  unpublished round sends nothing). Sent once the answer went out (`AfterResponse`, like the other pushes; the bump itself
  is before the response, so a fetch the signal starts reads the new data), at most one per event and request
  (`$pending`, `ResetInterface`). A hub failure = `warning`, never fails the write. Deferred work outside an HTTP request
  (none today) would never be sent. A lost signal reaches an open page on its next poll: within 5 minutes (±20 %) with a
  live stream, within ~60 s without one.
- **Fragment `public_standing_table`:** `GET /{_locale}/standing-table/{standingId}` (main firewall,
  `PublicStandingTableController`) = `standing/table_fragment.html.twig`: `<turbo-frame id="standing-table" target="_top">`
  around `standing/_public_table.html.twig` - the page's table part (state line, rules, table, legend) extracted from
  `standing.html.twig`; the page includes the same partial with `calm: true` (the site's small table; the embed passes
  nothing and keeps the look it has on other sites), its output is otherwise unchanged apart from the live wrapper
  (`PublicStandingsTest::testTheTablePartRendersAsBeforeTheExtraction` renders the pre-S4 template copy
  `tests/fixtures/standing-page-before-v2-s4.html.twig` against the new one).
  With `calm` a dash means one thing, no result in that round (a line under the table says it); a round not published yet shows
  nothing, only words for a screen reader, and is left out of the phone's line of rounds. The viewer's own row says "You". 404 like the page through
  `StandingPageBuilder::buildById()` (unknown, unpublished, not public - drafts for their team too); visibility read on
  every request. **Guests** (nobody signed in): the HTML cached per generation and locale
  (`PublicStandingSnapshots::guestHtml()`, `html_v1_{standingId}_{locale}_{gen}`, 60 s) - warm 1 statement; **signed in**:
  rendered for the viewer (blocklist, allow list, own row) every time. `Cache-Control: private, max-age=0, no-cache` (the explicit max-age keeps `AnonymousCacheHeadersSubscriber` from making a guest answer `public, s-maxage=60`), `noindex`.
  Unsignalled edits (a participant renamed, a player turning private, the results import) can stay up to 60 s in the
  guests' HTML - the same window as the snapshot behind the JSON; signed-in viewers see them at once.
- **Client:** the page wraps the table part in `<div data-controller="standing-live">` (url, topic, hub) + an
  `aria-live="polite"` "Updated at …" line (`public_standing.live.updated`). Lazy `standing_live_controller.js` (fetch,
  `DOMParser`, swaps the frame's content only when it differs - no scroll jump) over the pure `assets/standing_live.js`
  (harness `tests/standing-live-harness.mjs`, `StandingLiveScriptTest`): anonymous stream via `OfficialResultsEvents`
  `{url, topics, public: true}`; signal on a visible page → fetch after a random 0-4 s, signals meanwhile coalesce, one
  fetch at a time (+ one more after it); hidden → dirty, fetched 0-1 s after `visibilitychange`; no live stream
  (refused, down, still opening) → the fragment every 60 s ±20 % while visible; live stream → a safety fetch once the
  last fetch is 5 minutes ±20 % old (visible only - a lost signal heals); stream re-opened → one fetch 0-4 s;
  404 → everything stops.
- **Herd:** 500 open pages × one signal ≈ 125 fetches/s over 4 s, each warm = 1 statement + cache reads + a cached
  string; one render per generation and locale. **Not measured** (S4 was built without Docker: the planned
  `tools/competition-load/` scenario - 500 viewers + 30 publishes, fragment p95 < 50 ms - is still to run).
- **External listeners (OBS browser source, vMix, a script):** subscribe to the topic and re-fetch the public JSON
  (`public_standing_state`, CORS `*`, ETag) on every message. The event id is the standing's event (the JSON does not carry
  ids - take it from the organiser's URL `/manage-event-toolkit/{competitionId}`). A script (no CORS involved):

  ```bash
  curl -sN 'https://myspeedpuzzling.com/.well-known/mercure?match=/competition-standings/<competitionId>' \
    | while read -r line; do
        case "$line" in data:*) curl -s 'https://myspeedpuzzling.com/api/competition-standings/<standingId>' > standing.json ;; esac
      done
  ```

  A browser source page:

  ```js
  const hub = new URL('https://myspeedpuzzling.com/.well-known/mercure');
  hub.searchParams.append('match', '/competition-standings/<competitionId>'); // the parameter assets/official_results_events.js uses
  const load = () => fetch('https://myspeedpuzzling.com/api/competition-standings/<standingId>', { cache: 'no-cache' })
      .then((r) => r.json()).then(render);
  new EventSource(hub).onmessage = () => setTimeout(load, Math.random() * 2000);
  load();
  setInterval(load, 60000); // the stream may be down - never rely on it alone
  ```

  The signal says only "something changed": always fetch, never parse it. An EventSource from another origin needs the
  hub's `cors_origins` to allow that origin (lily's hub config - not checked from here); a page served by OBS from a local
  file or another site may be refused - then the 60 s poll of the JSON alone still works.
- Tests: `PublicStandingsTest` (extraction, fragment = the page's frame, 404s, cs locale, edition links, guests once per
  generation: cold ≤ 7 / warm 1, a signalled write seen at once, signed in = own render), `CompetitionStandingsLiveUpdatesTest`
  (one public data-free signal after the response, gated, hub failure = warning), canaries
  `BlocklistCanaryTest::testTheStandingTableFragmentAppliesTheBlocklistLikeThePage`,
  `PrivateProfileCanaryTest::testTheStandingTableFragmentLinksHerProfileForTheFriendOnly` (both with a kept cache: no
  viewer's render reaches the guests or back), `DraftCanaryTest::testTheStandingsOfADraftAreNotThere` (+ fragment),
  `StandingLiveScriptTest`.

## Embeddable standing (real events L3)

For an organiser's own website (the SPWS Wix site): one published standing as a page made for an `<iframe>`. As built
2026-11-18 (no Docker - not walked in a browser yet).

- **Route** `standing_embed` `GET /embed/standing/{standingId}` (English) or `/embed/standing/{standingId}/{locale}`
  (cs, de, es, fr, ja), `?theme=dark` optional (anything else = light; the dark theme stripes every other row a subtle dark `#262b33`
  instead of the site's light `#f9fafb` - real events L5). By id, not by slug: the organiser's copy stays
  valid when the event's slug changes. `StandingEmbedController` on the **stateless firewall** (no session, no cookie, no
  viewer).
- **Content:** `StandingPageBuilder::buildEmbed()` - the public page's table part (`_public_table` / `_public_stages`,
  the same partials) from `GetStandingResults::publicView(…, asGuest: true)`, so exactly what a guest sees on the public
  page: published rounds only, private players by the organiser's name for everybody. The event's name (an edition with
  its series' - from `GetPublicStandingHead`, two more columns, no statement more), the standing's name + category badge,
  "Results by MySpeedPuzzling" = the public standing page. Own lean layout `templates/standing/embed.html.twig` (no
  `base.html.twig`: no navigation, footer, cookie banner, service worker, Turbo), transparent background, compact table,
  `<base target="_blank">` - every link (players, rounds, the brand line) opens a new tab, never inside the frame.
  Encore entry `standing_embed` (`assets/standing_embed.js` + `styles/standing_embed.scss`: Bootstrap core + the site's
  `_leaderboard.scss`, dark overrides), no split chunks, in `PRECACHE_SKIP_ENTRIES`.
- **Live:** the existing data-free signal (S4 "Live push") - `assets/standing_embed.js` drives `StandingLive` (the
  public page's own module): on a `standing.signal` it refetches **this page** (0-4 s jitter, `cache: no-cache`) and swaps
  `[data-standing-embed-table]` only when it differs; without a stream every 60 s ±20 %, with one a 5-minute safety
  poll; a 404 stops it. "Updated at …" line (`public_standing.live.updated`).
- **Cache:** rendered once per generation, locale and theme (`PublicStandingSnapshots::embedHtml()`, key
  `embed_v1_{standingId}_{locale}_{theme}_{gen}`, 60 s) - warm 1 statement (the visibility, read on every request before
  anything cached). `Cache-Control: public, max-age=0, must-revalidate` + ETag (sha1 of the body) → 304 while nothing
  changed. Chosen over a short `max-age`: with the signal, a refetch must never be served a stale copy.
- **Headers:** `Content-Security-Policy: frame-ancestors *`, no `X-Frame-Options`, `X-Robots-Tag: noindex, nofollow`.
  The rest of the site's framing behaviour is unchanged (the app sends no framing header elsewhere; a site-wide
  `SAMEORIGIN` was considered and left out - it could break pages someone frames today; Jan's call).
- **404:** unknown or unpublished standing, an event that is not public (drafts, unapproved) - a lean, still frameable
  page "This standing is not available." (`private, no-store`).
- **Exemptions:** no viewer, so the blocklist does not apply (`BlocklistCanaryTest::testTheStandingEmbedHasNoViewerAndSoNoBlocklist`
  - a third-party frame carries no MSP cookie anyway); private players masked for the allowed friend too
  (`PrivateProfileCanaryTest::testTheStandingEmbedNeverNamesHer`); drafts 404 (`DraftCanaryTest::testTheStandingsOfADraftAreNotThere`).
- **Organiser:** the standings page (`competition_standings_manage`) shows per published standing of a public page an
  "Embed on your website" box: the `<iframe src="…" width="100%" height="600" style="border:0" loading="lazy">` snippet
  (URL in the organiser's language), Copy (`clipboard` controller), Preview, a hint on `?theme=dark` and the language part.
- **Sandbox:** `/embed/` is an open path of the sandbox's welcome gate (`SandboxGate`), so a framed demo works without the
  gate's cookie; the demo command prints a `Standing embed` URL per standing (`docs/features/sandbox/README.md`).
- Tests: `tests/CompetitionToolkit/StandingEmbedTest.php` (headers incl. another page still SAMEORIGIN, stateless, ETag
  304, locale + theme, 404s, once per generation, snippet), the three canaries, `ServiceWorkerInstallTest`.
- Not built: an auto-height (postMessage resize) - the organiser sets the height; divisions (L2a) show once the standing
  carries them (the view model is the public page's).

## Advancement steps (competition toolkit A8)

As built in [results-desk.md](results-desk.md) "Declared advancement steps". In short: `competition_advancement_step`
(`CompetitionAdvancementStep`) declares once what the "Advance the qualified" dialog takes - source rounds, target
rounds, distribution (`balanced` / `single` / `by_source`), the by-source map, the country rule - plus how many qualify
(top N of each source round, top N of all source rounds together, or empty = by hand). `AdvancementStepGraph` checks
every write (one category, sources and targets disjoint, one feeding step per round, no cycles) and gives the stages
(longest path: groups 1 → semifinals 2 → final 3). Pages `competition_advancement_steps_manage`
(`/en/manage-event-advancement/{competitionId}`), `add_/edit_/delete_competition_advancement_step`, behind
`COMPETITION_TOOLKIT_MANAGE`. **A step is a preset, never a write path** (Jan, PR #136): the desk of a source round shows
a banner with "Mark top N" (the Top N dialog preset, ties as checkboxes; overall: `official_results_advancement_step_preset`,
`AdvancementSeeding::topOverall()`) and "Advance" (the dialog prefilled, `prefillFromStep()`); the organiser still applies.
Rounds deleted or moved are pruned; `DuplicateCompetition` copies the steps (`copyAdvancementSteps()`); a round feeding no
step renders the desk byte-identically. Tests: `AdvancementStepGraphTest`, `AdvancementStepsTest`,
`AdvancementStepsPagesTest`, `AdvancementSeedingTest::testTopOverall*`.

## Bracket (competition toolkit A9)

Design: `toolkit/A-round-formats.md` §3.5 (bracket part); R §2.2, §2.3, §3 (no final classification across stages in v1).
Built from the declared advancement steps (A8, "Advancement steps" above) - nothing to switch on:
an event with steps has a bracket.

- **Layout:** `BracketLayout::of(steps, rounds)` (pure, `src/Services/CompetitionToolkit/`) → one `Bracket` per category
  (by its earliest round): `stages` = columns by `AdvancementStepGraph::stages()` (groups 1 → semifinals 2 → final 3), the
  rounds of a stage in schedule order, `gaps` = the lines between neighbouring stages (`BracketConnector`, y in a 0-1000
  viewBox = (index + ½) / rounds; `balanced`/`single` = every source to every target, `by_source` = its own target), `feeds`
  = the step feeding each round ("Top 8 of each round: Group A, Group B"). A step a later round change broke is left
  out (the steps page marks it); steps clashing with each other give no bracket. A round feeding past a stage gets no line
  (its target's "from" line names it).
- **Rendering** (`templates/bracket/_bracket.html.twig`, `_round.html.twig`, `assets/styles/_bracket.scss`): CSS grid,
  stage columns with equal slots (rows `1fr`, columns stretched), an inline SVG per gap (`preserveAspectRatio="none"`,
  non-scaling strokes) - no JS, no library. Below md the stages stack with an arrow between them (375 px: no horizontal
  scroll). Box: name, start (round's zone), status (`BracketRoundStatus`: upcoming / live now / results coming / results
  via `RoundStopwatchStatus::at()`) as the shared label, the feed line. White cards without coloured edges; the viewer's own row
  is pale coral and has the label "You" behind their name.
- **Public page:** `event_bracket` `/{_locale}/events/{slug}/bracket` (cs `/eventy/{slug}/pavouk`; an edition's event URL
  redirects 301) and `edition_bracket` `/{_locale}/series/{s}/{e}/bracket`, through `BracketPageBuilder`: 404 for an event
  that is not public (drafts, unapproved - its team too) and for an event without steps; every step broken = an empty
  page. A box names entrants **only once its round's results are published**: its qualified (✓) - or the top 3 of a round
  that qualified nobody (a final) - at most 32, from `OfficialEntrantsView::forRounds()` only (hidden players dropped
  without renumbering, private players by the organiser's name), and links the round page. `noindex` until a round is
  published. Statements: visibility, the event, the steps, the rounds (`GetBracketRounds`, no puzzles), ≤ 2 for entrants.
- **On displays (v2 S6):** the `bracket` element shows the same layout and the same guest rule on a timer screen or
  stream overlay (`DisplayBracket`, displays.md "Bracket element").
- **Organiser view:** the steps page (`competition_advancement_steps_manage`) shows the bracket instead of A8's stage strip,
  each box with "Results x / y · qualified n" (`GetRoundResultsOverview`, published or not), Results desk / public
  results links, and a "Public page" link (not for a draft). Only with steps: an event without them asks nothing more.
- **Links:** `GetCompetitionEvents::byId()` brings the rounds of the steps along (`CompetitionEvent::$bracketRoundIds`,
  `hasBracket()`, `bracketIncludesRound()`) - no statement of its own (`DetailPagesQueryBudgetTest::testDeclaredAdvancement…`).
  Event/edition page: a "Bracket" button in the standings row under the rounds heading (public pages only; untouched events
  byte-identical); round page: "Bracket of the event →" on rounds that take part in a step; sitemap: public events with steps
  and at least one of their rounds published (`GetCompetitionSlugsForSitemap::bracketSlugs()`).
- Tests: `tests/Services/CompetitionToolkit/BracketLayoutTest.php`, `tests/CompetitionToolkit/PublicBracketTest.php`
  (published-only marks, top 3, 404s, links, organiser view, sitemap, edition URL, statement budget), canaries
  `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest` (`…Bracket…`), `DetailPagesQueryBudgetTest`.

## Final classification across the bracket (competition toolkit v2 S5)

Design of record: `toolkit/` v2 note `displays-standings.md` §4.3; A-round-formats.md §3.5. As built 2026-11-18:

- **Model:** `StandingMode::Stages` + `competition_standing.numbered_across_stages` (bool, default false - migration
  `Version20261118150000`, hand-written under no-Docker mode). A `stages` standing stores `round_ids = []`: its rounds
  are the bracket's of its category, read at compute time through `BracketLayout::of(GetCompetitionAdvancementSteps,
  GetBracketRounds)` - the bracket page's own stages (groups 1 → semifinals 2 → final 3). Writes: `CreateCompetitionStanding`
  / `EditCompetitionStanding` carry `mode` + `numberedAcrossStages` (edit: null = kept - the wizard's "rounds added later"
  never changes a mode; a `stages` standing never joins new rounds, its list is empty). `CompetitionStandingRounds`
  refuses `no_steps` (no step of the category that works as declared, or the event's steps clash); round prune/move find
  nothing to prune. Duplicate copies the mode and the switch.
- **The rule:** `StandingCalculator::stages(Bracket, rounds, numbered)` (pure). A stage is *classified* once every round of
  it counts (public: published; organiser: somebody is in it); rounds of other stages are ignored. An entrant's stage =
  the deepest classified stage it has an entry in (any entry - a "did not start" in the final keeps the organiser's
  preview's finalist in the final; the public never sees a DNS, so there he is out where he last had a ranked result).
  Marked qualified there while the next stage is not classified: one unranked group "Qualified for <next stage>", by name,
  in that stage's place. Others: deepest stage first, `stageRank` = the own round's place (`OfficialResultsRanking`);
  not numbered = grouped per round of a stage with parallel rounds, no combined number; numbered = one 1..N (`rank`) over
  everybody, within a stage by `AdvancementSeeding::crossRoundKey()` (the seed's own key - extracted, the seed itself
  unchanged), equal keys share ("1, 2, 2, 4"), every row listed ahead counts, a row without a ranked result in its stage
  round has no number. An entrant with no ranked result in any classified round is left out. Stage names = the rounds'
  names joined " / " (max 3, then "+N") - no invented "Semifinal". Rows: additive `StandingRow::$stage`, `$stageName`,
  `$stageRoundId`, `$stageRank`, `$qualifiedForStage`; `perRound` holds the stage round only (its time, missing pieces,
  challenge times, status - `no_show` never arises: the missing rule is a sum's). `StandingTable::$stages`
  (`StandingStage`: number, name, rounds, classified) - `[]` = no bracket ("the advancement steps of this category are
  missing or clash", nobody listed, provisional).
- **Views:** organiser (`GetStandingResults::organiserView()`): every bracket round through `GetRoundResultEntries` (+2
  statements over a sum of the same rounds: the steps, the rounds in schedule order - pinned). Public (`publicView()`):
  published rounds through `OfficialEntrantsView` (ranked results, private masked), hidden rows dropped **after** the
  numbering (`StagesStandingTest`, `BlocklistCanaryTest::testBlockedPlayerIsNowhereInAStagesStanding`); provisional
  until every stage is classified ("after 1 of 2 stages").
- **Pages:** `standing/_stages_table.html.twig` (a header row per stage reached / "Qualified for", a sub-header per round
  of a stage with parallel rounds when not numbered, linking its published results) inside `standing/_public_stages.html.twig`
  (the public page's and the `public_standing_table` fragment's table part - chosen by the includer, the sum's
  `_public_table.html.twig` untouched) and `competition_toolkit/_stages_preview.html.twig` (organiser list + edit page).
  Form: "How it is decided" - "Sum of rounds" / "Final classification across the bracket" (disabled with a hint while
  the event has no bracket; "Possible for: Solo") + "Number everybody across the stages"; the other mode's fields hide
  with CSS `:has()` (no script), a `stages` form needs no rounds (`Assert\When`).
- **JSON / displays:** organiser JSON rows + `standing.numberedAcrossStages` + `stages[]`; the public JSON
  (`public_standing_state`) rows gain `stage`, `stageName`, `stageRoundId`, `stageRank`, `qualifiedForStage` and the
  standing `numberedAcrossStages` - only for `stages` (a sum's JSON unchanged); the displays' `standings` element rows
  `stage`, `stageName` ("✓ " in front for a "qualified for" row - the renderer's `stage` column) and `stageRank`.
  **Displays (v2 S5b):** the display standing adds `stages: {classified, total, numbered}` (snapshot keys
  `stagesClassified` / `stagesTotal`, `stages` only) and the text `standingStagesOf`; `assets/displays/render.js` shows
  a `stages` standing as the public page does - the place = `rank` when numbered, else `stageRank` ("–" for a
  qualified row), the podium in the last stage only, "(n.)" = the round place under the result when numbered, no
  column per round, no "x of y rounds" under a name, the subtitle "after 1 of 2 stages" (final: "Final - all N rounds"
  like the public page), each stage named on its first row when the `stage` column is off. A sum renders as before
  (`display-render-harness.mjs` stages scenarios, `DisplayStandingsTest::testAStagesStandingCarriesItsStagesAndEachRowsStagePlace`).
- **Live:** `GetCompetitionStandingsPresence` counts every round of a published `stages` standing's category (its round
  list is empty) - a round of the category outside the bracket only costs a needless generation. Sitemap: a `stages`
  standing with a published round of its category.
- **Not built:** the round page's "Part of …" link for a `stages` standing (it lists `round_ids` only); the bracket page
  does not link the classification.
- Tests: `StandingCalculatorStagesTest`, `AdvancementSeedingTest::testTheCrossRoundKeyOrdersTheSeedAndAStagesStandingAlike`,
  `StagesStandingTest` (writes, public classification by published stages, qualified group, numbers + ties, hidden
  after numbering, fragment, organiser JSON, public JSON whitelist, no bracket, form, duplicate, statement cost), canaries
  `BlocklistCanaryTest::testBlockedPlayerIsNowhereInAStagesStanding`,
  `PrivateProfileCanaryTest::testAStagesStandingLinksHerProfileForTheFriendOnly`,
  `DraftCanaryTest::testTheStagesStandingOfADraftIsNotThere`.

## Deferred to v2 (R §3, docs/TODO.md "Competition toolkit v2")

~~"Drop the worst round"~~ (count the best N above) and season standings (leagues), a bracket overlay element for the displays (the standings element is built -
v2 S2; the standings Mercure topic - v2 S4; the `stages` classification - v2 S5 above).
