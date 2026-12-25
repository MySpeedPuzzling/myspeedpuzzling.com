# Event results import (an organizer's results spreadsheet)

**Status:** live since 2026-11-13 (PR #342), run on demand (no cron); unfinished teams imported since step 3 of the
unfinished results (2026-11-16, see "Unfinished results (D9)"). Progress in [implementation-plan.md](implementation-plan.md) "Status".

An organizer who runs many casual events keeps the results in a Google Sheet: one tab per event, one row per team -
the team's name, its time and how many people it had. Nobody's MySpeedPuzzling account is known. MySpeedPuzzling reads
the sheet on a schedule and turns every tab into a one-time event of the organizer's organization, with one round and
**one solving time per team**. The time belongs to nobody until the puzzlers claim their spots.

The imported rows are ordinary solving times (`puzzle_solving_time`), never `CompetitionTeam` entries. For the
organizer's events they **are the official results** - she publishes her results only on MySpeedPuzzling (Jan,
2026-11-13) - so the round page ranks them with gap lines under an "Official results" label.

## Decisions (Jan, 2026-10-30 - 2026-11-12)

| # | Decision |
|---|---|
| D1 | A result is a real `PuzzleSolvingTime` with **no tracker** (`player_id` NULL) and anonymous slots - not official results shown beside times (they would miss the global statistics), not the organizer as tracker (it would count on her profile), not a hidden account (it would leak as a person everywhere) |
| D2 | A tab whose puzzle is not on MySpeedPuzzling is **skipped with a warning** - the organizer adds the link, the next run imports it. Every run is an **upsert**: nothing twice, changes applied |
| D3 | The sheet's format may be adjusted to our needs: a tab that does not follow it is skipped with a warning |
| D4 | Global "fastest pairs/teams" boards and the Hub's recent activity show an imported result **only once somebody claimed it** |
| D5 | Puzzle page wording: "Puzzle Pals · <event> · 4 puzzlers" |
| D6 | Claims: no approvals, the gates below (one team per round, cap = team size, co-claimers and the organizer's team can remove, two removals = no more claiming, rate limit, audit log) |
| D7 | First try is always false on import; the claim modal has a toggle to mark it |
| D8 | Every tab = a one-time event under the organizer's organization (series per venue maybe later - a small change in the import) |
| D9 | Unfinished results (time ran out) count their **pieces placed and time spent** in global and personal statistics, but are never a completed puzzle, never ranked by time, never in medians - see "Unfinished results" |
| D10 | A smaller team / single person at a team event is ranked in the event; the result is of its own type (Jan, 2026-11-16) - see "A pair at a teams event" and "A single person". Built for a pair at a Teams event (2026-11-16) and a single person at a Teams or Pairs event, plus Solo events (2026-11-17, [solo-and-relays.md](solo-and-relays.md) §1) |
| D11 | A relay total is "not a correct real time that should be presented on the puzzle detail" - not on the puzzle's pages, on profiles as two linked results, above all on the event, ranked by the total (Jan, 2026-11-17) - see "Relays" |

## The sheet

### What we read

The sheet must be shared "Anyone with the link: Viewer". Two unauthenticated requests per run, no Google credentials:

1. `GET https://docs.google.com/spreadsheets/d/<id>/htmlview` - the tab list, each tab's **gid** and title (the gid is
   Google's id of the tab: it never changes when the tab is renamed or moved, so it is the tab's identity).
2. `GET https://docs.google.com/spreadsheets/d/<id>/export?format=csv&gid=<gid>` per tab - the values as the sheet
   shows them (`1:10:13`, `10/5/26`).

The `htmlview` page is not a documented API. If Google changes it, the fallback is the Sheets API v4 with a plain API key
(`spreadsheets.get` with `fields=sheets.properties` gives the same gid + title list) - one secret, no OAuth.
The xlsx export is not used: it has no gids.

### Format (one tab)

A tab whose name starts with `Template` (any case, trimmed: `Template`, `Template Relay`, `Template Solo`) is the
organizer's blank copy for the next event and is never read as an event (2026-11-16, widened 2026-11-17).

Header row, matched case-insensitively and trimmed (`Team Size` = `team Size`). Row 2 carries the event's fields and
its own team; every further row is one team.

| Column | Row | Required | Meaning |
|---|---|---|---|
| Name | every | yes | the team's name |
| Time | every | one of Time / Pieces placed | `h:mm:ss` or `m:ss` |
| Pieces placed | every | | the team did not finish: pieces placed when the time ran out (Time empty) - a whole number, fewer than the puzzle has; needs the tab's `Time limit` |
| Team Size | every | yes | people in this team (1-20) - a 3-person team at a 4-person event is normal, so is a pair or a single person at a Teams event (D10); a Pairs event takes 2 and 1, a Solo event 1 only |
| Contest Name | 2 | yes | the event's name |
| Location | 2 | yes | venue |
| City and State | 2 | yes | `Saint Paul, MN` - the country is the organization's |
| Date | 2 | yes | `M/D/YY`, `M/D/YYYY` (the sheet is US) or `YYYY-MM-DD` |
| Start time | 2 | no | `7:00 PM` / `19:00`, local time of the organization's country. Without it the round starts at noon of the day (`competition_round.start_time_known = false`) and pages show the day without a time |
| Time limit | 2 | no | minutes; the round's limit and the time spent of an unfinished team. Without it the round has no limit (`minutes_limit` NULL, shown nowhere) |
| Competition Type | 2 | yes | `Pairs` / `Teams` / `Solo` (also `Individual`) - the round's category |
| Link to MySpeedPuzzling | 2 | yes | `https://myspeedpuzzling.com/<locale>/puzzle/<uuid>` |
| Link to MySpeedPuzzling 2 | 2 | no | a relay's second puzzle - filled = every team solved both puzzles at the same time and its Time is the total (see "Relays"); empty or no column = one puzzle |
| Brand, Puzzle Title, Puzzle Link- manufacturer | 2 | no | informational; the link decides the puzzle |

**What the organizer has to add** to today's sheet: the MySpeedPuzzling link on every tab. `Start time` and `Time limit`
are optional (an unreadable value is still a `problem` - a typo must not drop it quietly) - **except that a tab with
unfinished teams ("Pieces placed") needs its `Time limit`**, otherwise the whole tab waits as a `problem`. Everything
else already matches. These rules are Sarah Does Puzzles' **format** (`SarahDoesPuzzlesFormat`, key
`sarah_does_puzzles`, one tab = one event keyed by its gid) - the only per-organizer code; the read, the import and the
data model underneath are shared (`ResultsFormat`, [results-import-page.md](results-import-page.md)). Command
`myspeedpuzzling:sync-results-source [<sourceId>] [--dry-run]`.

Tolerated without a warning: row order (the ranking is computed from the times), trailing spaces, empty rows.

### Tab outcomes

| Status | When | Warning |
|---|---|---|
| `imported` | every check passed, the event and its results match the tab | - |
| `waiting_for_puzzle` | no link, or the link's puzzle does not exist (deleted puzzles follow `puzzle_redirect`) | yes |
| `problem` | a missing header or required event field, an unreadable time/date, more than two at a Pairs event or more than one at a Solo event (`team_size_does_not_fit_category`, that row only), a team name twice in the tab, a row with neither Time nor Pieces placed, unfinished teams without a `Time limit` (`unfinished_without_time_limit`), unreadable pieces placed (`unreadable_pieces_placed`), pieces placed not fewer than the puzzle has (`pieces_placed_out_of_range`, found while applying), a relay whose two links are one puzzle (`relay_same_puzzle_twice`, also after a merge) or with a team without a Time (`relay_needs_time`), a tab that turned into a relay or back after it was imported (`puzzle_changed_after_import`) - each listed | yes |
| `detached` | the event made from this tab was deleted on MySpeedPuzzling - it is never re-created | yes |

A tab with a `problem` is not imported at all, so a half-fixed tab never shows half its results. The exceptions: a
team name twice and a row with neither value skip **those rows only** (listed as problems, rest imported).

**A warning is logged when a tab's status or its list of problems changes** - not on every run - so Sentry
gets one issue per thing to fix (the stored problems are compared key by key: jsonb gives them back in its own key
order, which made every run of a tab with a problem warn again until 2026-11-16). The console command prints every tab's
status on every run; `--dry-run` counts unfinished teams ("5 (2 unfinished)").

## Data model

### New tables

- `event_results_sheet` - a spreadsheet to read: `organization_id` (the events land there; its creator is the events'
  `addedByPlayer`), `spreadsheet_id`, `added_at`, `last_fetched_at`, `last_fetch_error`. Managed through the internal
  API. The spreadsheet ids live in the database only, never in the repo.
- `event_results_sheet_tab` - one row per gid: `title`, `status`, `problems` (jsonb), `content_hash` (of the parsed tab -
  unchanged = nothing to do), `competition_id` (`SET NULL`; null after an import = `detached`).
- `event_imported_result` - the upsert key of a row: `tab_id`, `team_key` (the team name folded like `SearchText::fold()`),
  `solving_time_id` (unique, `CASCADE`). A renamed team = a removed row + a new row.

### `puzzle_solving_time`

- `player_id` becomes **nullable**: a time nobody has claimed yet. Every reader handles it (audit 2026-10-30: 94 files
  never see such a row, 52 count it correctly, ~30 places need a change - [implementation-plan.md](implementation-plan.md) phase 2) and
  `TrackerlessTimeQueryCoverageTest` keeps it that way.
- `source` gains `event_import` (`SolvingTimeSource`): the result belongs to the event, not to its claimers.
- `seconds_spent` (nullable int, new): an unfinished result's time spent - see "Unfinished results".
- `tracked_at` and `finished_at` = the round's start (the event day, not the import day: monthly statistics read
  `tracked_at`).

### Anonymous slots

An imported team of N gets a `puzzling_team` of N members with `member_key = "a:" + <slot uuid>`, no player, no guest
name, and the `team` snapshot holds N puzzlers `{player_id: null, player_name: null}`. The keys are unique, so two
anonymous teams never share a composition key (nameless guests would: `TeamComposition` keys them `g:`, `g:#2`, ... -
every anonymous team of four would become one team). The team's name is the sheet's name (`puzzling_team.name`,
≤ 50 characters - a longer name is a `problem` row, the organizer shortens it).

## Claiming a spot

"This was my team" (`event_result_claim/_claim_button.html.twig`) sits on a result that still has an anonymous slot -
puzzle page Pairs/Teams tab, round results page, result detail - for a signed-in viewer who is not in it and holds no
spot of an imported result of the same event (`EventResultClaimability`: one statement per request, only once such a
row is rendered for a signed-in viewer; guests and every other page view pay nothing). It opens a confirmation in the
modal (`ClaimEventResultSlotController`, `/{_locale}/event-result/{timeId}/claim`, a page of its own without the
modal): the event, the team, the time, who already claimed it, **"This was my first try at this puzzle"** (off) and -
when the viewer has their own result of the puzzle from the day before to the day after the event - **"Is this the same
result?"** with those results to pick from. The POST (stateless CSRF `event_result_claim`) dispatches
`ClaimEventResultSlot` (`SerializedByLock` on the result - claims, releases and removals of one result take turns);
a refusal is answered 422 in the modal with the reason, a success closes the modal and refreshes the page.

`ClaimEventResultSlotHandler` checks everything before anything changes, then:

1. refuses (`EventResultClaimRefused`, reason `EventResultClaimRefusal`) an ordinary result, a player blocked from
   claiming, a "same result" that is not the player's own result of the puzzle, a player already in any result of the
   round (one spot per round - the "same result" about to go does not count), a full team, a first try somebody of the
   result already holds elsewhere, a block between the player and anybody already in the result in either direction
   (`GetUserBlocks::blockedEitherWay()`, reason `not_available`: "This spot cannot be claimed from your account. If
   this was your team, please contact the organizer of the event." - it never tells that a block exists nor who
   blocks whom; "This was my team" is not offered on such a result either, `EventResultClaimability` reads the
   viewer's blocks both ways in its one statement); over the rate limit `event_result_claim` (10 a day per player)
   `EventResultClaimLimitReached` (429);
2. deletes the "same result" (`PuzzleSolvingTimeRepository::delete()`, `SolvingTimeDeletedVia::EventResultClaim`) -
   the imported result stays;
3. turns the first anonymous slot (in the order of the result's people) into the player -
   `PuzzlingTeamMemberConversion::anonymousSlotToPlayer()`: member row, composition key and the result's group snapshot
   (`{player_id, player_name: null}`, byte for byte what `PuzzlersGroupDoctrineType` writes). Once every slot is claimed
   the people may be a pair/team that already exists - the result then joins it (the anonymous team is merged into it,
   the name goes over when the existing one has none);
4. the first claimer becomes the tracker (`PuzzleSolvingTime::slotClaimedBy()`);
5. first try: a pair's/team's result is a first try only if it is everybody's - the first claimer's answer sets it
   (checked by `FirstTryAssessor` like a save), a later claimer keeps the tag or takes it off and is never asked while
   the result has none;
6. logs `claimed` in `result_claim_log`; `EventResultSlotClaimed` (async) tells every other claimer
   ("Ann joined Puzzle Pals at <event>", `NotificationType::EventResultClaimed`, nothing for a claimer who blocks the
   new one); achievements and the XP chain of the result are recalculated like after a group edit.

### Gates (D6)

- **The result is the event's.** `PuzzleSolvingTime::canBeModifiedBy()` / `canBeDeletedBy()` refuse it, and so do the
  read models' `isEditableBy()` (`PuzzleSolversGroup`, `PuzzleResultAttempt`, `SolvedPuzzle`, `SolvedPuzzleDetail`,
  `RecentActivityItem` - they carry `importedFromEvent`): no edit button anywhere. Every edit or delete link of an
  imported result leads to **"Remove from my profile"** (`ReleaseEventResultSlotController`,
  `/{_locale}/event-result/{timeId}/remove-from-profile`; the ⋯ menu of the profile's results and of the recent activity
  - Hub, profile, `/recent-activity`, `isReleasableBy()` - shows it instead of Edit/Delete, the result detail next to the
  people) =
  `ReleaseEventResultSlot`. Only the sheet changes the result; claim-then-delete sabotage is impossible.
- **Releasing** (`EventResultSlotRelease`, the one way for a release, a removal and a deleted account):
  `PuzzlingTeamMemberConversion::playerToAnonymousSlot()` puts a new `a:` slot in the player's place - in place when the
  pair/team has no other result, otherwise (a fully claimed result that joined the people's existing pair/team) the
  result gets a pair/team of its own under the same name and the people's other results keep theirs. The tracker moves
  to the next claimer in the order of the people, or to nobody - then the result is nobody's again and loses a first
  try (D7).
- **Account deletion** (`DeletePlayerHandler`) releases every spot of the player first (`account_deleted`), so the
  rest of the deletion never sees the player in an imported result: it is never deleted, never handed to another
  member, never gets a named guest.
- **Wrong claims:** one spot per person per round; claims ≤ team size; claimers shown publicly; **"Not on our team"**
  (`RemoveEventResultClaimController`, `/{_locale}/event-result/{timeId}/not-on-our-team/{claimMark}`, links next to
  every other claimer on the result detail, and for the event's team and admins a ⋯ menu on every result row with a
  claimer on the round's results - `round_results/_organizer_claims_menu.html.twig`, which asks for the viewer's
  permissions only on such a row) = `RemoveEventResultClaim`, allowed for another claimer of the result, the
  organizer's team of its event (`GetCompetitionPermissions::canEditCompetition()` - the creator, maintainers, the
  organization's team) and admins; never for the player themselves (that is the release); 404 to anybody else, for GET and
  POST. The address names the claim by its mark (`EventResultClaimMark`, Twig `event_result_claim_mark()`). The removed
  player is told without who did it ("Your spot in Puzzle Pals at <event> was removed", `NotificationType::EventResultClaimRemoved`).
  A player removed twice (`RemoveEventResultClaimHandler::REMOVALS_UNTIL_BLOCKED`) can no longer claim
  (`player.event_claims_blocked_at`). Admins see every blocked player with their newest removals (when, by whom, the
  note, a link to the result) on **Claim blocks** (`/admin/event-claim-blocks`, admin menu, English only) and lift a
  block with "Allow claiming again" = `AllowEventResultClaimsAgain` (`Player::unblockEventClaims()`). The removals stay
  counted, so the next removal blocks the player again (to be confirmed by Jan, 2026-11-17).
- **Audit:** `result_claim_log`, append-only, no foreign keys (copied ids and names, like
  `puzzle_moderation_decision`): `solving_time_id`, `slot_key`, `player_id`, `player_name`, `action` (claimed /
  released / removed / account_deleted), `by_player_id` (null = the system), `reason` (the remover's optional note,
  ≤ 500), `at`. A deleted account's name is erased from its rows (`''`, Jan 2026-11-16) - id, action and time stay.
- Later if needed: claim codes the organizer hands out per team.

### Display

| Surface | Unclaimed | Partly claimed |
|---|---|---|
| Puzzle page Teams/Pairs tab | "Puzzle Pals · <event> · 4 puzzlers" + "This was my team" | the team badge "Puzzle Pals" + the claimers + "+2" |
| Round results page | ranked like any time, the same line | the team badge (`data-round-team-name`) above the claimers + "+2" |
| Result detail | the team's results, no person | same |
| Global fastest pairs/teams, Hub recent activity | **not shown** (D4) | shown |
| Profiles, Players page, ratings, insights, XP | nobody's | the claimer's, like any team time; the profile's results and recent activity show the claimers + "+2" and the PPM counts every person (`SolvedPuzzle::$anonymousCount`) |
| Pairs & teams, the add form's picker (`GetCoPuzzlers`) | nobody's | Pairs & teams: "Anna, +2", with nobody else known "4 puzzlers"; a spot without a name is nobody to pick, rename or link, and a team that is not whole (`isWhole()`) cannot be chosen for a new time, which would be saved smaller: not offered by the picker, no "Add time" on its card and page, nobody filled in from an old `?team=` address |

**The team's name at the event never changes** (Sarah Does Puzzles, 2026-12-05: "when people claim a time it changes
it to their name"): it is the sheet's name, `event_imported_result.name`, read through `Value\EventResultsImport\EventTeamName`
(falling back to the pair's/team's own name) by the round results, the puzzle page, the result detail and the profile.
A claim never touches it: neither a rename of the people's pair/team nor a full claim that merges the result into
their own team (`PuzzlingTeamMemberConversion`) replaces it on these pages. Guarded by
`TrackerlessTimeCanaryTest::testAClaimedTeamKeepsTheNameItHadAtTheEvent`. Rows imported before 2026-11-17 have no
stored name and fall back to the team's name until a one-off copy fills them.

## A pair at a teams event (D10)

At a team event a pair sometimes competes too; the sheet gives it Team Size 2. Since 2026-11-16 such a row is imported
(before, `team_size_does_not_fit_category` left it out):

- **The result is of its own type**: two people = a pair's result (`puzzling_type = duo`), with its own anonymous
  `puzzling_team` - the puzzle page shows it on the Pairs tab ("Just Us Two · <event> · 2 puzzlers"), statistics and
  leaderboards count it as a pair's. A team that turns into a pair in the sheet (or back) is the same result with other
  anonymous people (`replaceAnonymousGroup()`), as for any size change.
- **It stays in the event's round**: the import links every result of the tab to the tab's one round, whatever its
  category, so the round page ranks the pair with the teams by time ("N results" counts it, claims are one spot per
  round as before). **An imported result's round is the import's, never derived again**:
  `PuzzleSolvingTime::keepsItsRound()` (imported + has a round) and its SQL twin
  `SolvingTimeRoundResolver::SQL_ROUND_IS_DERIVED` - `SolvingTimeRoundResolver::resolve()` returns the round it has
  (every add/edit/duplicate/undo path), `RoundResultsReconciler` neither re-links nor unlinks it (the
  `CompetitionRoundsChanged` reconcile, the cron, puzzle merges). A round move takes it along (it is linked);
  claiming and releasing never touch the round. Ordinary results follow the category rule exactly as before.
- **The round's team size** (`competition_round.team_size`) is the most common size of the tab's teams of 3 and more -
  a pair says nothing about the event's teams; a Teams tab of pairs only has none.
- **A single person**: built 2026-11-17 - see "A single person" below.
- Content hashes: a tab that had a pair row skipped now parses differently (the row is in, the problem gone), so it shows
  as Changed once and imports the pair; every other tab hashes as before.

## A single person (Team Size 1) and Solo events

Built 2026-11-17 by [solo-and-relays.md](solo-and-relays.md) §1 (shape A, Jan's decisions there):

- **Where**: a row of Team Size 1 at a Teams or a Pairs event (ranked in the tab's one round, D10 - never derived
  again, `keepsItsRound()`), and every row of a `Competition Type: Solo` tab (round category `solo`, named
  "Individual"). More than one person at a Solo event is `team_size_does_not_fit_category`. The round's `team_size`
  rule is unchanged (most common of 3+).
- **The row**: `PuzzleSolvingTime::importedSoloFromEvent()` - an ordinary solo result without its player:
  `puzzling_type = solo`, `player_id` / `team` / `puzzling_team_id` NULL, `created_via = event_import`. "Solo = no
  team" stays true for every reader. Once claimed it is the claimer's ordinary solo result - still the event's (only
  the sheet changes it, "Remove from my profile" instead of Edit).
- **The name**: `event_imported_result.name` (≤ 50) - written by the import for every row (team rows too), shown only
  while a single person's result has no player; after a claim the player is shown.
- **Read models**: an unclaimed single person is shown like an anonymous team of one - one person whose anonymous slot
  is `s:<time id>` (`Value\EventResultsImport\UnclaimedSolo`: `slotOf()`, `sqlSlot()`, `sqlName()`), so two of them
  never read as one person and every template that shows anonymous teams shows them (the name, no "1 puzzler" line,
  "This was me"). The puzzle page's solo tab lists them as a `PuzzleSolversGroup` of that one spot (ranked; the
  bottom rows for an unfinished one), the round page by `GetRoundResults`, the result detail by its focus row - its
  standing counts them on the solo board like the tab does.
- **D4**: the global solo board (`GetFastestPlayers`), a player's rank on a puzzle (`GetRanking`), the MSP rating,
  insights, predictions, the Hub feed and profiles leave them out until claimed - they inner-join the player or read a
  given player's results. The batch jobs that read every solo time without a player filter (baselines, skill,
  improvement ratios, derived metrics, prediction reconstruction, pending predictions, insights profiles and
  snapshots, close calls) leave a time without a tracker out at the source (`player_id IS NOT NULL`).
- **Counted**: global statistics, the puzzle's statistics (each one their own solver,
  `COALESCE(player_id, puzzling_team_id, id)`), the solve time distribution and the XP speed percentiles
  (`COALESCE(player_id, id)`).
- **Size changes**: the same result in place - a team the sheet turns into one person becomes an anonymous solo
  result (`becomeAnonymousSolo()`), one person who becomes a team gets anonymous people (`replaceAnonymousGroup()`);
  a claimed result is never touched (`claimed_team_changed_size`). A single person's renamed name ("jane doe" ->
  "Jane Doe") follows the sheet like a team's.
- **Claim** ("This was me", texts `event_result_solo.*`): `ClaimEventResultSlotHandler` takes no slot conversion -
  only `slotClaimedBy()`, logged with slot key `s:<time id>`; every gate the same (one spot per round, rate limit,
  the "same result" swap, first try, blocks). `EventResultClaimability` / `claimabilityOf()` find the player's claimed
  single results by `pst.player_id`. **Release** / "Not on our team" / a deleted account: `EventResultSlotRelease`
  takes `slotReleasedBy($player, null)` - nobody's again, no first try; `DeletePlayerHandler::importedResultsOf()`
  finds a claimed single result by its tracker too, so it is released, never deleted with the player.
  A release that leaves the result without a tracker also forgets its stored prediction (it was predicted as the
  claimer's solo result) - a time without a tracker never carries one.
- **Content hash**: unchanged for every tab without a size-1 row (`EventResultsImportParityTest`); a tab that had a
  size-1 row skipped (or a `Solo` type it could not read) shows as Changed once and imports it.
- **The Results import page**: the preview ranks a single person by the name without "1 puzzler"; a size change shows
  as "Team size 3 → 1".

## Relays

Built 2026-11-17 by [solo-and-relays.md](solo-and-relays.md) §2 (D11). A relay team solves two puzzles at the same
time; only its total is known.

- **The sheet**: `Link to MySpeedPuzzling 2` on row 2 (see "Format"). Both puzzles must be on MySpeedPuzzling, else
  `waiting_for_puzzle` naming the missing one; the same puzzle twice is `relay_same_puzzle_twice`; a team without a
  Time (pieces placed) keeps the whole tab out (`relay_needs_time` - unfinished relays are not in v1; skipping the row
  would remove an imported team). `Competition Type` stays Teams / Pairs (Solo works too: single people).
  **Content hash**: the second puzzle is appended only when present - every other tab hashes exactly as before.
- **The event**: one round (Teams / Pairs) with **both puzzles** as round puzzles (`SetCompetitionRoundPuzzles`; the
  toolkit's `puzzle_format` stays `total`). Each puzzle is only in that round. A tab that turns into a relay or back
  after its import is `puzzle_changed_after_import` (the round's puzzles are compared as a set) - a person decides.
- **The results**: a team = **one result per puzzle** (`PuzzleSolvingTime::importedRelayFromEvent()`) linked by
  `relay_result` (`id`, the total `seconds`, `created_at`; `puzzle_solving_time.relay_result_id`, a plain foreign key -
  no cascade: the import deletes the results through `PuzzleSolvingTimeRepository::delete()` first, then the relay;
  partial index `custom_pst_fk_relay_result_id`). Each result: `seconds_to_solve` NULL, `pieces_placed` NULL (a solve,
  `CountsAsSolve`), `seconds_spent` = its share of the total (`RelayResult::shares()`: even, the remainder on the first
  puzzle - "time spent" counts the total once). The entity's invariant allows a time spent without pieces placed only
  for a relay result. Both results share **one** anonymous `puzzling_team` and snapshot (a single person: two solo
  results). `event_imported_result` has a row per result, `leg` 0 / 1 (unique `tab_id, team_key, leg`); the upsert
  (total, size, name, removal, the `p:` re-key) moves both together.
- **Not on the puzzle's pages** (Jan): the tabs and their relax / unfinished counts (`GetPuzzleSolvers`), the puzzle's
  statistics (`PuzzleStatisticsCalculator` - "Completed N×", averages), the result detail (`GetPuzzleResultDetail`: not
  found, never listed - `PuzzleResultDetailController` then sends a relay result to its round via `GetRelayResultRound`:
  a redirect, or in the modal a short "Relay · total" card linking the round, so every link into it - feeds,
  notifications, the claim screens - lands on the round) leave them out through `Query\IsRelayResult`;
  `IsRelayResultCoverageTest` keeps every reader of
  the puzzle family decided. Leaderboards, ranks, medians, difficulty, rating and predictions never see them
  (`seconds_to_solve` NULL).
- **On the event**: the round page (`GetRoundResults::forRoundWithRelays()`, the same one statement as before) ranks the
  relay teams by the total, one row each (read from the team's first result - the lowest id), under the two puzzles'
  cards ("Relay · 2 puzzles"); times players logged themselves on one of the puzzles stay listed under it.
- **On profiles**: both puzzles are listed, each as "Relay · 2 puzzles · total 1:23:45" linked to the event's round
  (`SolvedPuzzle::isRelay()`, never relax). Global and personal statistics count both puzzles and their pieces like any
  team result, the time spent once.
- **Claiming** ("This was my team"): every read model links the team's first result; `GetEventResultClaims::context()`
  reads any of its results as that one, so the lock (`ClaimEventResultSlot::lockKeyOf()`) is one per relay team. The
  gates run once (one spot per round, rate limit, blocks); the same anonymous slot becomes the player on both results;
  logged once, the other claimers told once; never a first try, no "same result" swap. Release, "Not on our team" and
  account deletion release both (`EventResultSlotRelease::resultsOfTheSameSpot()`, the same new slot on both - still
  one team). The claim screens show "Relay · 2 puzzles · total" and both puzzles' names.
- **The Results import page**: a relay event shows both puzzles ("Relay · 2 puzzles" on its list line and on the
  confirmation); its teams are ranked by the total; a stored team's time is its relay's total.
- **Recent activity** (Hub, profile, `/recent-activity` - `GetRecentActivity`, the relay columns read after the limit in
  the same statement): "Relay · 2 puzzles · total", linked to the round (`RecentActivityItem::isRelay()`, never relax).
  **Team page**: the same label, linked to the result detail (= the round). **API v1** result lists
  (`/me/results`, `/players/{id}/results`): `time_seconds` null and `relay_total_seconds` = the total (additive, null on
  every other result).
- **Known, not done**: the results export and API v0 still read a relay result like a relax one (docs/TODO.md).

## Unfinished results (D9)

Builds on [unfinished-results-plan.md](../competitions-management/unfinished-results-plan.md) (2026-09-18), which stays
the plan of record for the form, validation, the puzzle page's bottom rows and the round page - with **one change**:
its tier 2 said an unfinished result counts nowhere. Jan's decision splits the counts:

| Number | Finished | Unfinished |
|---|---|---|
| Puzzles completed, "Completed N×", most solved, solved flags, wishlist removal, unsolved lists | counts | does not count |
| **Pieces puzzled** (global, monthly, personal) | `puzzle.pieces_count` | `pieces_placed` |
| **Time spent puzzling** (global, monthly, personal) | `seconds_to_solve` | `seconds_spent` |
| Leaderboards, ranks, medians, difficulty, skill, MSP rating, predictions | yes | never (`seconds_to_solve` is NULL) |
| Puzzle page | ranked rows | after every ranked row, by pieces placed (most first), no rank |

`seconds_spent` is stored on the row so the statistics stay one scan without a join: the round's limit (an unfinished
result needs a round with a limit - the import's tab, the form's resolved round), or the later finish time
(`finished_later_seconds`) when they finished afterwards (the form only - the sheet has no such column).

### How the import writes them (step 3, 2026-11-16)

- A row with `Pieces placed` and no `Time` is an unfinished team: `PuzzleSolvingTime::importedFromEvent(…, unfinished:)`
  with `Value\UnfinishedResult` - `pieces_placed`, `seconds_spent` = the tab's `Time limit` × 60, no `seconds_to_solve`,
  no later total. The same rule as the form's (`UnfinishedResult::fromInput()`).
- **A tab with unfinished teams and no `Time limit`** is a `problem` (`unfinished_without_time_limit`, naming the first
  such team): nothing of it is imported - an already imported tab keeps its results as they are, the warning is logged
  once. Unreadable pieces (`0`, `412.5`, words) are `unreadable_pieces_placed`, also for the whole tab.
- **Pieces placed must be fewer than the puzzle has** - checked once the puzzle is known, *before* the event is created
  or anything changes (`pieces_placed_out_of_range`, "Out of Time: 500 / 500"): a new tab leaves no event behind, an
  imported tab changes nothing (not even another team's corrected time - half a tab is never applied).
- **The upsert keeps the row**: a team that goes from a time to pieces placed or back is the same result, changed in
  place (`correctImportedTime()` / `correctImportedUnfinishedResult()`); a changed `Time limit` changes the time spent of
  the tab's unfinished teams. As for a corrected time, the result follows the sheet also once somebody claimed it - its
  people never do. A claimed result that changed has its claimers' achievements and XP recalculated
  (`RecalculateBadgesForPlayer`, `RecalculateXpChainForSolve` - an unfinished team earns nothing).
- The tab's content hash takes the pieces placed only of unfinished rows, so the hash of every tab without them is
  unchanged (no needless re-apply after the deploy).
- The claim screens show "412 / 500 pcs" instead of a time.

## Not in scope

- Unfinished relay teams (the time ran out) - a `problem` (`relay_needs_time`) in v1.
- A Solo tab without a Team Size column (every row 1) - the column stays required.
- Series per venue (D8).
- Writing back to the sheet; the organizer editing results on MySpeedPuzzling (the sheet is the source).
