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
  people), `league_ranking_left_out_round`, `league_ranking_event_pair` (one event from two sources, with the organiser's
  answer), `league_ranking_taken_out` (somebody whose brought points the organiser removed - left out of every next list
  until "Bring back"). A line found twice carries `double_key` + `double_rank` (which source counts).
- **What counts as one event** (Jan, 2026-12-17; `RankingRules::$eventCounts`, settings "What counts as one event"):
  preset **an event counts once, with the person's best result of it** (best = most points by the ranking's scoring); the
  other choice is every round counts. The minimum, the best N and the words follow it (with every round counting the
  sentences say "results", `RankingResolvedRules::words()` = `league_ranking.in_results.*`). The round that does not
  count stays in the person's lines with "Does not count - only your best round with this puzzle at this event counts"
  (`RankingLineStatus::OtherRound`).
  **Each solo round counts (Jan, 2026-12-20):** under the preset one competition is the event **and the round's
  puzzles** (`GetRankingRounds::sqlCountKey()`: competition id + the round's sorted puzzle ids), so every solo round
  with a set of puzzles of its own counts toward the minimum and gives its points, while two rounds of one event with
  the same set (a qualifier and its final) still count once, with the better one. **Different sets are different
  competitions**: {A, B} and {A, C} count twice. **A round without a puzzle on record adds no competition**: in an event
  with at least one solo round with puzzles it takes the first set (text order) of the event's solo rounds; only in an
  event without any puzzle on record do its rounds count as the event, once (decided 2026-12-20, test
  `RankingRoundsTest::testEverySoloRoundWithAPuzzleOfItsOwnIsACompetitionTowardTheMinimum`). Puzzles put right on a
  round later move its key, so standings change after the fact like any correction of results. One event from two
  sources (`RankingDoubles`) still pairs by the event (`RankingEvidence::eventKey`): the source that counts keeps all
  its lines, and the published results' rounds then count by their own keys (`RankingListsTest::
  testAListBesideAnEventOfTwoSoloRoundsWithOtherPuzzlesKeepsBothRounds`). The stored value stays `once` (no migration); the key is read in
  both statements of `GetRankingTable` (the `rounds` CTE, no statement more) and in `RankingSettingsPreviewer` - never
  in `RankingEvidence::eventKey`, which who-is-who and the doubles read and which stays the event. Only rankings with the
  preset change, and only where an event had solo rounds with different puzzles. Deploy: such a ranking's numbers change at once (points per round, the minimum met sooner).
- **The calculator is pure** (`RankingCalculator::compute(RankingResolvedRules, list<RankingPersonInput>, today)`):
  a line of a source that does not count for an event found twice is out, lines outside the period are out, the best
  round of each event (unless every round counts), then the leagues' count policy picks the best N as if every line were a week, then sum
  or average (`RankingTogether`), then the minimum. Same points = same place, the next place left out; no tie-breaks.
  `verdicts()` says per line why it counts or not (`RankingLineStatus`: counts, older than the period, not among the best,
  partly counted, another round of the event, the published results / the organiser's points / a newer list count).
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
  linked to an account, a category changed). Cron on lily: `30 3 * * *`, production and sandbox (since 2026-12-18).

## Who is who

`RankingWhoIsWho` (pure) decides for every line, strongest evidence first (Jan, 2026-12-17: "prevent name collisions"):

1. The same account = the same person, always; two accounts are never one person. **The account wins over an earlier
   answer**: whom the organiser meant is kept as "may be one person" and asked about (merge or "Two people",
   `KeepRankingPeopleApart`), never melted and never an exception. One account is given to one person in one write
   (`RankingSettlement`), so the unique index never fails and one broken line never stops the count of the others.
2. The organiser's answer (`league_ranking_decision`).
3. The same name twice in one event (or round, or on one day at overlapping times) is proof of two people: both become
   persons and the name is **shared** from then on - nothing more is added to it by the name alone. A name that becomes
   shared later splits nothing by itself: the people joined before are listed for the organiser ("Joined by the name").
4. Evidence that contradicts (another account, another country, another e-mail or ticket in the organiser's own event
   data) = not joined; evidence that agrees (the same e-mail or ticket, the same MySpeedPuzzling code in an import) =
   joined. E-mails and tickets are compared inside one query (`GetRankingEvidence`) and never stored or shown.
5. Only a full name (first name and surname or initial) with nothing against it = joined, marked "by name"
   (`RankingMatch::Name`) and reversible. A first name alone is never joined by itself. The same names in another order
   ("Novak Peter" / "Peter Novak") are compared without regard to the order and **asked about** (`RankingWait::OtherOrder`).

What is left **waits** (`RankingWait`: shared name, another country, other contact, first name only, other order): counted
to nobody, listed on "Who is who?" (`ranking_who`) with each person it may be told apart by their place, points, flag and
events with days (`RankingCandidate`); "Most likely - the same country" only when exactly one of them has the line's
country, "Same person" / "Somebody
else" per row, several rows saved at once, remembered for the next events and for the other waiting lines of a first name
("Mia" answered once is answered for all). The lines are asked about in one order, `RankingWhoIsWho::inOrder()`, in the
import's preview and in the real thing: accounts, then two of one name in one event, then by day. The overview and the settings' preview say
how many lines wait. An account linked later moves its lines to its person.

People pages: `ranking_people` (search, "Is also ..." = merge, the most alike names first; refused when both are in one
event), `ranking_person` (every line with how it got here, split chosen lines off, the shown name, connect an account by
its code, remove a person's imported lines). Two people of one shown name: the flag when the countries differ, else
"Anna K. (2)".

## Repairs hold

`RankingSettlement` (pure) is the one place giving lines to people; `RankingPeople` writes it, `RankingDryRun` previews
it, so a preview never promises something else. A line keeps its person until its own name, event or account changes;
people keep their ids. Every answer of the organiser (confirm, merge, split, connect, name, who is who) is remembered for
**all lines of everybody involved** (`RankingAnswers`), so it holds over the same list brought again, a corrected list, a
round taken back and published again, and the nightly check (`RankingRepairsTest`: every repair, then the same file, then
a corrected one, then the nightly check - nothing changes). Merging back, a person who stays after a merge, a replaced
participant of an event with two rounds stay one person.

## One event from two sources

`RankingDoubles` (pure, on every write) finds the same person with points of a list and of published results - or of two
lists - at most a day apart (review of #1013, 2026-12-18):

- **The same name on the same day** (the same words and numbers in any order, the year left out: "Spring Cup 2026" and
  "Spring Cup") = **counts once** before anybody answers - published results before a list, the newer list (by when it
  was first brought, its UUIDv7 id - a list brought again in place of itself keeps its place) before an older one.
- **A similar name** (one name's words inside the other's: "Spring Open" and "Spring Open Cup") or **a day apart** = both
  count until the organiser answers. A number or a stage word ("final", "semi", "round", "heat", "kolo", ... in the six
  languages) that only one name has makes another event: "Monthly 3" / "Monthly 4" and "Spring Open" / "Spring Open
  Final" are not asked about by their names.
- **Another name, but the same day and mostly the same people** (≥ 2 and ≥ half) = both count until answered.

The organiser is asked about every pair (overview notice, "Points you bring" `#twice`, the tab's count): "One event, the
published results count", "One event, my list counts", "Two events, both count". The answer is per pair of events, holds
for everybody in them and over every next list, and can be changed. It is about the event, not about the people of both
sources (Jan, 2026-12-18): "the published results count" leaves every line of that list at that event out, also of
somebody who did not start in the published rounds, and "my list counts" leaves every published round of it out, also of
somebody the list does not have; of two lists, "one event" leaves the older list's lines out for everybody. Such a line
carries the double key `out:results` / `out:brought` / `out:newer` (`RankingDoubles::OUT_*`) and the person's page shows
it as not counting, with the reason ("the published results of this event do" / "the organiser's points for this event
do" / "a newer list has this event too"). Before an answer, only the lines of the people in both sources are counted
once. When a corrected list moves an event to another name
or day (`RankingListDiff::$moved` keeps the event it was of), the answer moves with it and the old row goes. Found in both
orders: a list whose event is published later, and a list brought after the results. The import's preview names them
before anything is added.

"An event counts once, with the best result of it" applies to the rounds of an event on this site (one `competition`)
with the same puzzles - since 2026-12-20 a solo round with a puzzle of its own is a competition of its own - and, across sources, to the lines one event has in a list and in published results or another list (`double_key`).
Within one imported list two lines of one person at one event stay two lines, by design: the organiser's list says so.

## Import

`ranking_import` → preview → apply (`docs/features/leagues/ranking.md` "Import"):

- CSV or Excel through the participant import's reader and stash (`ParticipantImportStash::leagueScope`). Columns are
  found by their headings in 6 languages (`RankingImportField`), the organiser can choose others, the sheet and whether
  the day or the month comes first (asked only when the file does not tell). Days as people write them (ISO, dots,
  slashes, words, Excel's numbers, `2026年3月7日`), points with a comma or a point.
- The workbook's first sheet with the needed columns is read (a cover sheet is skipped); headings such as "When",
  "MSP ID", "Remarks" are known. "Surname, First" is turned around; "Names: the surname goes first" turns the whole file.
  **One separator with three digits** ("1,234") is asked about once for the whole file when nothing else in it tells, and
  nothing can be added before the answer.
- The preview (`RankingImportPreviewer`, nothing written) says on top **which list it goes in place of** - preselected when
  ≥ 80 % of a stored list's lines are in it again (≥ 50 % with the same file name), with "It is another list" and "In place
  of …" as buttons - then the counts (lines ready, the same, corrected, new, going away, people new, waiting, refused,
  counted without a value, left out because the person was taken out), events already in the ranking, all refused and
  incomplete rows first (up to 1,000), then the lines.
- **The same list again** (`RankingListComparison`, pure): rows are matched to the stored lines by name + event, then one
  thing put right (the event's name or day, a typo in the name); only what differs is written, a line that stays keeps its
  person, and lines no longer in the file go. The list keeps one id from the preview on, so a second tap adds nothing
  twice; a new list is checked again under `LeagueLock` against the lists the preview saw (`RankingListsChanged`). "Put it
  in place" tapped twice does nothing the second time: the list says all of it already.
- **Somebody taken out** ("Remove the points you brought for this person", `league_ranking_taken_out`) is left out of the
  next lists by name - of their country, when the lines removed had one and the new line has one too - and by the rows
  removed. The preview lists everybody it would leave out with "Let them in" (`ranking_person_bring_back` back to the
  preview).
- **Names are public list by list** (`league_ranking_import.names_public_at`, `ShowRankingImportedNames`): the checkbox on
  apply (prefilled from the list it replaces), the switch on "Points you bring" and in the settings, the overview's notice
  and the organisers' preview counting lists whose names are hidden; guests' cache key includes them.

## Settings

`ranking_settings`: scoring, period, what counts as one event, best N, the minimum, sum or average (a number out of
range says the range: "Choose a number from 1 to 120."), the lists and whether their names may be shown, the rounds (each can be left out), name,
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
