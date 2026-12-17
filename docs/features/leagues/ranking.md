# A ranking over time

An organisation's (or a series') own ranking of people over its individual events, for a rolling period - for example "at
least 5 events within the last 2 years". The second kind of league: in "Leagues" an organiser creates **A season** (the
leagues of `README.md`) or **A ranking over time** (this). Design: `docs/features/online-competitions/venue-parts.md` §8
(part K). Words people read: ranking, person, event, points, period - never "rival", "standing", "entrant".

## Two kinds, one league

- `league.kind` = `season` (default, every league before) / `rolling`. A ranking is a `League` with its home, name,
  address `/leagues/{slug}`, rights (`LeagueEditVoter`), `LeagueLock`, publishing and preview, JSON and embed.
  its rules are `RankingRules` in the same `league.rules` jsonb (read through `rankingRules()`); no weeks, divisions, teams, sides, plan.
- **One place decides what belongs to which kind:** `LeagueKindGuard` lists every league message and route as season,
  ranking (`ranking_*` routes) or both. `LeagueKindMiddleware` refuses a message of the other kind inside its transaction
  (`LeagueOfAnotherKind`), `LeagueKindRouteListener` sends a page of the other kind to the league's own page or 404s.
  `LeagueKindGuardTest` fails for a message or route in no list. The league is read from Doctrine's identity map, where the
  voter put it - a season's page costs no statement more.
- Readers that list leagues for seasons only: API v1 (`GetApiLeagueList`, `GetLeagueStructure` - a ranking's detail is
  404 there), the internal API's list (`GetInternalApiLeagues`). The sitemap lists a ranking once it has a counted line
  (`GetCompetitionSlugsForSitemap::leagueSlugs()`). "Your leagues" (`GetManagedLeagues::forPlayer(withRankings: true)`)
  shows both kinds, a ranking linking to `ranking_manage`.
- `LeagueReader`, `LeagueCalculator`, the weeks and teams pages are untouched; the season tests pass without edits.

## Lines of points

- `league_ranking_point` = one line: a person (or nobody while it waits), the day, points (hundredths), `events` (a line
  may stand for several events: "counts as 6 events"), place, field size, unfinished, the name as recorded, and its
  source: a round + entry (made by us) or an import (`league_ranking_import`, file name, who, when). Unique per
  league + entry. `league_ranking_person` (name, shown name, player?), `league_ranking_decision` (an organiser's answer
  per line scope - kept across every recalculation and re-import), `league_ranking_shared_name` (a name proven to be two
  people), `league_ranking_left_out_round`.
- **The calculator is pure** (`RankingCalculator::compute(RankingResolvedRules, list<RankingPersonInput>, today)`):
  lines outside the period are out, then the leagues' count policy picks the best N as if every line were a week, then sum
  or average (`RankingTogether`), then the minimum. Same points = same place, the next place left out; no tie-breaks.
  `verdicts()` says per line why it counts or not (`RankingLineStatus`: counts, older than the period, not among the best,
  partly counted).
- **Rules** (`RankingRuleBook`): scoring = every leagues scoring strategy that compares a round's field
  (`comparesInField()`: points by field size, points table, percent of the best, percent of the median, ...) plus
  **"We give the points"** (`PointsGivenRule`, ranking only - lines only from the import); period (`RankingPeriods`:
  `last_months`, `everything`, ranking only - never registered where a season lists its families); count = `best_n`
  (best N, the minimum = `minWeeks`). Texts `league_ranking.rules.*` in a ranking's words (`RankingRulesInWords::rankingKey()`).
- The period is checked when the page is read, in the home's time zone, from the day of the round in the event's zone
  (`RankingReader::today()`) - an event drops out at midnight without a job. The date of the day is in the cache key.

## Lines by themselves

- A round counts when it is individual (`solo`), its official results are published, its event is publicly visible and
  under the ranking's home (`GetRankingRounds::sqlInRanking()`) and not left out. Each counting round makes one line per
  entry with a result (`RankingRoundPoints` through the leagues' scoring); did not start = no line; did not finish = what
  the scoring strategy says. Results of part H never count (they are not official).
- `RankingRounds::countAgain()` (whole ranking) and `RecalculateRankingRound` (one round, async, under `LeagueLock`)
  write the difference only - a line that is right stays, decisions stay.
- **Triggers:** `CountRankingsWhenRoundResultsPublished` (own handler of `OfficialRoundResultsPublished`, async; the
  notification handler is untouched) and `RankingsFollowingResults`, called by `CompetitionDisplayLiveUpdates` - which
  every results, round and event write already calls (`resultsChanged`, `resultsChangedInCompetition`, `roundChanged`,
  `roundsChanged`): corrections, unpublishing, a round deleted or moved, the participants sheet. It asks a cached "are
  there rankings at all" first (`competition_standings_cache`, 5 min, forgotten when a ranking is counted the first
  time), so events without a ranking pay one cache read; it never fails the write (a warning, the nightly check repairs).
- **Nightly check:** `myspeedpuzzling:recalculate-rankings` queues `RecalculateRanking` for every ranking - this repairs
  what no trigger announces (an event turned draft or approved, moved to another organisation, a participant removed or
  linked to an account, a category changed). Cron on lily: `30 3 * * *` (`docs/TODO.md`).

## Who is who

`RankingWhoIsWho` (pure) decides for every line, strongest evidence first (Jan, 2026-12-17: "prevent name collisions"):

1. The organiser's answer (`league_ranking_decision`) wins.
2. The same account = the same person, always; two accounts are never one person.
3. The same name twice in one event (or round, or on one day at overlapping times) is proof of two people: both become
   persons and the name is **shared** from then on - nothing more is added to it by the name alone. A name that becomes
   shared later splits nothing by itself: the people joined before are listed for the organiser ("Joined by the name").
4. Evidence that contradicts (another account, another country, another e-mail or ticket in the organiser's own event
   data) = not joined; evidence that agrees (the same e-mail or ticket, the same MySpeedPuzzling code in an import) =
   joined. E-mails and tickets are compared inside one query (`GetRankingEvidence`) and never stored or shown.
5. Only a full name (first name and surname or initial) with nothing against it = joined, marked "by name"
   (`RankingMatch::Name`) and reversible. A first name alone is never joined by itself.

What is left **waits** (`RankingWait`: shared name, another country, other contact, first name only): counted to nobody,
listed on "Who is who?" (`ranking_who`) with the most likely person first and the reason, "Same person" / "Somebody
else" per row, several rows saved at once, remembered for the next events and for the other waiting lines of a first name
("Mia" answered once is answered for all). The lines are asked about in one order, `RankingWhoIsWho::inOrder()`, in the
import's preview and in the real thing: accounts, then two of one name in one event, then by day. The overview and the settings' preview say
how many lines wait. An account linked later moves its lines to its person.

People pages: `ranking_people` (search, "Is also ..." = merge, the most alike names first; refused when both are in one
event), `ranking_person` (every line with how it got here, split chosen lines off, the shown name, connect an account by
its code, remove a person's imported lines). Two people of one shown name: the flag when the countries differ, else
"Anna K. (2)".

## Import

`ranking_import` → preview → apply (`docs/features/leagues/ranking.md` "Import"):

- CSV or Excel through the participant import's reader and stash (`ParticipantImportStash::leagueScope`). Columns are
  found by their headings in 6 languages (`RankingImportField`), the organiser can choose others, the sheet and whether
  the day or the month comes first (asked only when the file does not tell). Days as people write them (ISO, dots,
  slashes, words, Excel's numbers, `2026年3月7日`), points with a comma or a point.
- The preview (`RankingImportPreviewer`, nothing written) shows lines refused with the problem per field, what is left
  out of a line, who each line goes to, the rows that will wait (the same who-is-who rule), and "replaces N lines of
  <file>, <date>". **The same file again** (the same file name by default, any earlier list chosen by hand) replaces
  only that list's lines; another file adds beside it. The list keeps one id from the preview on, so a second tap adds
  nothing twice (`ImportRankingPointsHandler`).
- Imported names are public only after the organiser confirmed once that they may be shown (`league.imported_names_public_at`,
  the checkbox on the first apply or the overview's card).

## Settings

`ranking_settings`: scoring, period, best N, the minimum, sum or average, the rounds (each can be left out), name,
address, description, home, delete. "See the table" answers the page with the table these rules would give (422, nothing
saved - `RankingSettingsPreviewer`). Creating: `league_new` asks "A season" / "A ranking over time" (`?kind=rolling`;
not offered from an event's page) and a ranking goes straight to its settings.

## Who sees what

- **Everybody** (published, public home): `league_detail` - "How it works" in words (which events, period, best N,
  minimum, how a point is made, not the MSP Rating), chips, the date of the last change, the ranked rows, "Not ranked
  yet" with "2 of 4", "Show all" after 200 (the embed shows 50). Rows at every width - never a wide table. A row opens the person's lines
  (`ranking_person_points`, a lazy Turbo Frame addressed by the ranking person's id, never a player id): event, day,
  place of field, one sentence why, the grey ones with the reason. The JSON and the embed (rows only) as for seasons.
- **Signed in:** their own place or what is missing on top ("You are 4th of 60", "2 more events to be ranked").
- **The organisation's team:** "Manage this ranking", the organiser pages (`ranking_manage` overview with the to-do
  card, people, who is who, points, settings), the preview of an unpublished one.

### Privacy

As the official results: a private player is the organiser's name, without a link, code or id - also in the opened lines,
the JSON and the embed (`RankingReader`, `PrivateProfileAccess`; the guests' cached answer uses the raw setting); a blocked
player is left out for the viewer and the others keep their places, the lines' address of a blocked person is a 404; a
removed participant's lines are gone (cascade + `deleted_at`); names shortened as the event's participant list shortens
them (`GetPublicParticipantNames`); drafts and non-public events never count (read through `sqlInRanking()` on every
read, not only when lines are written). Canaries: `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`,
`ParticipantNamesCanaryTest`, `HtmlEscapingCanaryTest`.

## Budgets

The public page is one statement for the table (`GetRankingTable::people()`) after the league's head, the same for 3
people as for 2,000 over 100 events (`RankingPagesQueryBudgetTest`); a person's lines one more when opened. Guests share
`LeagueSnapshots` (generation + date); a signed-in page is rendered for its viewer.

## Platforms

A normal page on the web, in the iOS and the Android app: rows with a tap to open (`<details>`), the organiser pages'
shared parts (`templates/organizer/`), "Back to ..." links with `web-back`.
