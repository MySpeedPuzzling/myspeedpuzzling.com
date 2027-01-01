# Compare: a line-up of players, pairs and teams

Replaces the old 1:1 page `compare_players` ("you vs one player, solo best times, no filters").
Solves feature requests [Filter for Comparing Times](https://myspeedpuzzling.com/en/feature-requests/019d1f2f-9193-7225-ba37-441a10e6b566)
and [Compare First Try times only with a friend](https://myspeedpuzzling.com/en/feature-requests/019dbf3d-fa7c-7222-8c99-d3a6df2b06bc).
Supersedes the stale PR #131 (session bucket, no blocklist/allow-list handling - not merged).
Design canvas (Jan's picks recorded below): https://claude.ai/artifact/N15GRFoqXfDUqdgZ9pVihD

## Why

Comparison is a high-engagement, high-intent moment. Turning it from a 1:1 dead end into **"a league table
among my friends"** drives retention, gives well-timed membership upsells and is a puzzling-specific
differentiator (no generic stats tool compares pairs/teams). The line-up is **persistent** (stored per player,
every device), so you keep adding people while browsing and open the comparison from a floating launcher.

## Decisions (Jan, 2026-10-03)

| # | Decision |
|---|---|
| Kinds | **Like with like**: three separate line-ups - **Solo** (players' solo times), **Pairs** (exact pairs = `puzzling_team.size = 2`), **Teams** (exact teams, size ≥ 3). A segmented switch Solo · Pairs · Teams (with counts) picks which one is compared. Never mixed. |
| Cap | Per kind. Members **10** subjects (yourself included when present). Free: **Solo = you + 1 other** (you cannot remove yourself), **Pairs = 2**, **Teams = 2**. |
| Yourself | You are a row like any other (added automatically the first time you open Solo). Members may remove themselves and compare other people. |
| At the cap | Adding another one offers a **swap** (never a dead end) - free players and members alike, from the page's add sheet and from the entry points (`?swap=`). Members may swap themselves out; free players stay in their Solo line-up. Free players also get one quiet line about membership. |
| D1 Results layout (3+ subjects) | **Two views - Table (default, first) and Cards** - the first two of the one switch above the filters (Table · Cards · Charts, 2026-12-25; `comparison/_view_switch.html.twig`, the shared `_seg_switch.html.twig` with an icon above the word), remembered per player (`player.comparison_view`, default `table`). **Table**: sticky puzzle column, one column per subject, horizontal scroll inside its box, header row pinned under the site header while the page scrolls; its cells: "The table" below. **Cards**: per puzzle a ranked mini-leaderboard. With exactly 2 subjects the list is always side-by-side rows (`_duel_rows.html.twig`), following "puzzles to show", and the switch says Puzzles · Charts. **The Duel view (3+) was removed on 2026-10-03 after user feedback**: it listed only what the highlighted pair both solved under a league table counting the whole line-up, so "N puzzles you both solved" and the wins above it never added up, and people did not understand which pair it followed. Every stored `duel` (and every other value - nobody had chosen deliberately yet) was reset to `table` by `Version20261003113151`. |
| D2 Launcher | **Floating pill** bottom-right on every page except the comparison itself: 3 newest mini avatars + "Compare" (from 576 px up) + count; slips away while scrolling down, can be put aside as an edge tab ("Launcher out of the way", 2026-12-12). Shown once any line-up holds someone other than you. A page opts out with `{% set hide_comparison_launcher = true %}` at its top (read by `base.html.twig`): the comparison, every page whose main content is a form (add/edit time incl. relax/collection, puzzle change proposal, edit profile + its settings and list-settings pages, marketplace/collection/wishlist/lend-borrow forms, feedback/contact/feature-request forms, event/round/series forms, voucher, API access request), a chat (conversation, new message), a bottom bar (multiscan) or a running clock (stopwatches) - the pill would sit over their controls. New form pages add the line too. |
| D3 Which try | Filter is **members-only** (consistent with the profile): Fastest, 1st try, 2nd try, 3rd try, Repeats only ("Which try" below, 2026-12-26). Everyone sees the "1st try" badge / "fastest of N tries" on every time (the table: the 1st try as a sign, the number of tries behind the tap, 2026-12-26), and a line above the list says what every time is: "Each time is their fastest on that puzzle.", with a try picked "… their first try …", "… their 2nd try …" and so on. |
| D4 Charts | **Members-only**. Free users get the head-to-head card / league table. |
| D8 "Someone at your speed" | Members-only "Roll the dice": a random player of similar skill. **Never use the word "rival"** in UI or code (reserved for another feature). |
| D9 Old URL | `/compare-with-puzzler/{id}/` → **302** to the no-write preview `?with=<you>,<them>` with "Keep in line-up". |
| D10 Default "puzzles to show" | 2 subjects → **solved by both**; 3+ → **solved by 2+**. Reason (measured on the prod copy): two random active players share a median of 3 puzzles (25 % none) and 10 heavy players have 5,242 puzzles in their union but only 1,504 solved by ≥ 2 and 4 by all 10 - "everyone" is near-empty for big line-ups, "all" is mostly one-subject rows that compare nothing; 2+ keeps every row a real comparison. When the default yields nothing, an empty state offers one tap to "Show all puzzles" (never a silent switch). |
| D11 Profile entry | ⋯ menu keeps "Add to comparison" / "Remove from comparison" + "Open comparison"; **plus a visible icon-only compare button** in the header actions (44 px, label in `aria-label` + `title`). Not in your line-up → POST add (stay on the page, flash with "Open comparison"); already in → link to the comparison. "Favorite" collapses to a star-only button below a breakpoint **measured in all 6 locales** so the action row never wraps at 320 px (record the numbers in this doc). |
| D12 Pairs & teams search | Add sheet in Pairs/Teams searches **any visible pair/team** by member name/#code or team name. Your own pairs/teams are listed first and marked **"You're in it"** (legit: compare your own groups to see which is fastest). |
| D13 Share | "Share" on the page copies a link with the subjects + filters (`?with=…`). Opening it (signed-in) shows that comparison as a **preview** (no write) with "Add to my line-up" (merge up to the cap). The recipient's own visibility rules and caps apply. |
| D14 | No feature flag - public immediately. |
| D15 | All 6 locales in the same delivery. |
| D16 Pair picker (2026-10-03) | The highlighted pair (`a`/`b` URL props) is picked **only where it matters**, as a plain sentence with two selects (word order per locale, `_pair_picker.html.twig`): at the top of the **charts** "Compare [You ▾] with [Vanja ▾]", and above the list only while the sort is a lead/lag and there are 3+ subjects: "Biggest lead: [You ▾] vs [Vanja ▾]". The sort options say whose ("Biggest lead: You"). Never above the switch, no explanatory hint; the A/B coral/indigo rings are drawn only where the pair is in play (two subjects, the charts, a lead/lag sort). |
| D17 Clear (2026-10-03) | "Clear" at the end of the caption row ("7 / 10 · Clear"), only when the shown line-up has someone besides you; it clears at once and the message has Undo, like × on a chip (since 2026-12-26, `docs/features/undo.md`). Only when somebody could not come back it asks first in the site's own question: "Remove all 6 from your comparison? This can't be undone. Their results stay as they are.", Remove / Cancel. `ClearComparisonLineUp(playerId, kind)` (same `SerializedByLock` key as the adds) deletes the owner's rows of that kind; Solo keeps the owner's own row for everyone - clearing means "nobody to compare with", back to the empty state. Never in a shared preview. |
| D18 "+ Add" first (2026-10-03) | The "+ Add" button (white, `btn-outline-secondary`) leads the line-up strip, so it is seen without scrolling the strip on a phone. |
| D19 Difficulty on the thumbnail (2026-10-03) | Members see the puzzle's difficulty tier on the bottom-right corner of its thumbnail (cards, rows and the table's puzzle column) instead of a small icon after "Brand · pieces": `_difficulty_corner.html.twig` + `.diff-corner` in `_user.scss` (white disc, tier name as tooltip and accessible name; reusable on any thumbnail inside a `.diff-corner-host` - the site had no thumbnail-corner pattern before). Free players see no tier there, as before. |

### In a player's header (D11)

Since 2026-12-27 a line behind the header's ⋯ (`docs/features/player-header.md`), on every page of the player. Until then it was an icon
button beside Follow and Message, on the profile only. On somebody's profile the row "You both solved 12 puzzles" leads to the comparison.

## Page `comparison` - `/{_locale}/compare` (the same English slug in every locale, like other newer routes), `IS_AUTHENTICATED_REMEMBERED`, `noindex`

Top to bottom (mobile first, 320-390 px; desktop: line-up + league/head-to-head in a left column, list right):

1. Title "Compare" + Share icon button.
2. Kind switch Solo · Pairs · Teams (the shared `_seg_switch.html.twig`, icon above the word, counts per kind).
3. Line-up strip of the active kind: the white "+ Add" button first, then white chips (avatar or people icon, the whole name, yours with the coral line, "You're in it" tag for own pairs/teams, ×); under it "n / cap · Clear" (D17). A subject no longer visible to the viewer = neutral "No longer available" chip (row id only).
4. Summary: 2 subjects → **head-to-head card** (wins split bar in coral `$primary` / indigo `$accent` with ties in grey; under it a fact per line: "N puzzles solved by both", "3 ties", "X is N % faster on the median puzzle" - the ties are stated so wins + wins + ties visibly make N); 3+ → **league table** (# · subject · Wins · Solved · Gap = median % behind the fastest; the calm `small-table`, the wins its strongest number, a name is whole, on two lines where it has to be, your row tinted; "N puzzles had a shared fastest time - nobody won them" under it when there are any). Free for everyone.
5. One switch: Table · Cards · Charts, with 2 subjects Puzzles · Charts (D1). A tap on Table or Cards leaves the charts and keeps the "Show more" pages; only the charts are in the address (`tab=charts`, any other `tab` = the list). Charts: members, with a padlock behind the word for everybody else; free users see the members-only lock with one button, membership-page.md "How a lock looks").
6. Filters (`comparison/_filters.html.twig`, [filters.md](../design-system/filters.md)): period ▾, then every filter as a pill, the count and the order ▾ (not above the charts, none of them follows it); under it the pair picker while a lead/lag sort is on (3+, D16); then which puzzles are shown and the line saying what every time is (D3).
7. Results (50 per "Show more"). Tapping a time opens the existing `puzzle_result_detail` modal (all attempts). Every time shows the day it was solved (`result_date(…, 'compact')`: this year without its year) and "1st try", in the cards and rows also "fastest of N tries" (the table: "The table" below). The gap to the fastest carries the crown, as in every list of times (`comparison/_gap.html.twig`: the words for a screen reader). **Large letters on a phone** (cards; in the apps from 115 % at 390 px, 130 % at 412 px, in a browser from about 125 %): the name has a line of its own beside the place and the flag, and a second one where it needs it; under it the time with the gap at the end of its line, then the day and the signs - as in the lists of times, because a name has to be readable ("C…" and "Y…" before). "3 of 3 solved" goes under the brand; at the largest sizes the words of the head stand under the picture, as in a puzzle's row (`$cmp-two-lines`, `$cmp-two-storeys` in `_comparison.scss`).
8. Charts: the pair picker at its top ("Compare [You ▾] with [Kateřina ▾]", any two when you're not in the line-up) - the 2-series charts follow it.

### The table (3+, 2026-12-26)

`comparison/_table.html.twig`, why: [decisions](../design-system/decisions/puzzles-and-results.md) `cmpt`. Three lines in a cell:

1. the time, bold when it is the fastest of the row;
2. the target of a 1st try, then the gap behind the crown, or for the fastest the solid crown and "fastest" (German
   "Bestzeit": "am schnellsten" makes every column a third wider);
3. the day, written as in the cards and rows.

- The fastest stands on a pale green field, your column (head and cells) on pale pink; both can meet. Equal fastest times
  are both marked; a puzzle only one of them solved has no fastest, there the first try is said in words.
- How many tries a time took is not in the table: a tap anywhere on the field opens all of them.
- The line of signs above the table explains the target and the crown. With a try picked, the target is gone from the
  line and from the cells: the sentence above says it of every time.
- A person's name takes its whole column and ends on the line of the times; only the times decide how wide a column is.
- The puzzle's column takes the room the times leave on a computer (from 768 px, at most 36 %) and gives way when more people
  come; there a long person's name has two lines. On a phone it keeps 135 px and the puzzle's name has up to three lines. It
  stays in view when the table slides.

### Filters (URL is the state; flat scalar Live props + `normalizeState()` like `PuzzleSearch`; members-only values stripped server-side)

| Filter | Values | Free | Members |
|---|---|---|---|
| Puzzles to show | both/everyone · 2+ · all (default per D10) | ✓ | ✓ |
| Which try | fastest · 1st · 2nd · 3rd · repeats only (`times=first`, `second`, `third`, `repeats`) | lock | ✓ |
| Solved in (a select, "Clear all" leaves it) | all · 12 · 6 · 3 months | ✓ | ✓ |
| Solved in - custom range | from-to, its days under the row | lock | ✓ |
| Pieces | `PiecesRange` chips + custom | ✓ | ✓ |
| Brand | multi-select with logos | lock | ✓ |
| Difficulty | tier chips (reuse `SearchPuzzle::difficultyFilter` semantics incl. unrated) | lock | ✓ |
| Sort | recent · biggest lead · biggest lag · name · pieces | ✓ | ✓ |
| Sort - difficulty | | lock | ✓ |

Date and first-try filters apply to times **before** aggregating ("best" = best within the filter).
Lead/lag = highlighted A minus B.

### Which try (members, 2026-12-26)

Wins, gaps, the league table and the charts follow the picked time. The league table's "Solved" is called "Puzzles" then: it
counts the puzzles that have that try. For the same reason "Solved by both / everyone / 2+" reads "Times from both / everyone / 2+"
(`Comparison::showLabel()`) and the head to head says "12 puzzles compared". Without a membership the filter is a locked line, and an
address with `times=…` shows the fastest and says so.

1. The number of a try is its place among **all** valid times of the person (or exactly that pair / team) on the puzzle, by
   the day, then by when it was added. Valid as everywhere here: with a time, not waiting for verification.
2. Counted before the period: a 2nd try from March stays the 2nd one under "Last 12 months".
3. **Never a guess.** A number is known only when the earliest time is marked as a 1st try. Two tries known only to the same
   month or year (or one of them on a day of it) may be the other way round: then neither has a number. The marked 1st try
   is the first one however little is known of its day.
4. "1st try" is the time marked as one, the earliest of several, also when an earlier unmarked time exists.
5. "Repeats only" is the fastest of all but the first; when the number is not known, the fastest one not marked as a 1st try.
6. Without such a try "–": "no such try known" in the line of signs, never "Not solved" (they may have solved it,
   and may have the try without us knowing its number), and the person does not count as a
   solver of that puzzle, so "Puzzles to show" lists only puzzles enough of them have that try on.
7. The numbers count only what the viewer may see: the same conditions in the same statement. A 1st try that waits for
   verification or is hidden until later leaves the next one without a number; one missing in between is not told, the next
   simply takes its number. Guards: `GetComparisonResultsTest`, `HiddenResultCanaryTest`.
8. "Fastest of N tries" and the 1st try sign stand only where they are true: under "Fastest" (the pill of a 1st try also
   under "1st try").

### Charts (members; built in PHP from the same aggregate rows - no extra query; only rendered while the charts are open)

Emphasis encoding: highlighted A coral `#fe4042`, highlighted B indigo `#4e54c8`, everyone else gray `#c3c8d1`.
(a) Who's ahead, puzzle by puzzle - horizontal diverging bars sorted lead → lag (top/bottom 10 + count);
(b) A's time vs B's time - scatter + dashed parity line; (c) pace by piece count - dot plot, % vs line-up median per
bucket; (d) form over time - monthly median pace (% vs line-up) lines, last 12 months; (e) head-to-head grid (3+) -
HTML table heat map (one-hue indigo ramp). Legends always (HTML legend like the leaderboard chart), texts in ink colours.

(f) **By difficulty** (after pace by piece count; user feedback "compare on which puzzle difficulty"): the dot plot of (c)
with a row per `DifficultyTier` instead of a piece-count bucket (puzzles without a tier are left out; fewer than 3 rated
compared puzzles = the "too thin" note), under it the highlighted pair's head to head per tier as an HTML table (tier
icon + name, A's wins, split bar coral / gray dead heats / indigo, B's wins; each row read out as one sentence "Very
Hard: You 8 – 3 Kateřina"). Takeaway: each of the pair's best tier against the line-up, counted only on tiers with 2+
of their compared puzzles and only with two such tiers ("You're strongest on Hard puzzles; Kateřina on Very Easy").
The tier comes from the same aggregate statement: `GetComparisonResults::forSubjects(…, withDifficulty: true)` on the
members' charts - one `LEFT JOIN puzzle_difficulty` restricted to rated rows (a sixth of the table), the same join
the difficulty filter/sort uses. Measured on the prod copy (medians of 25 runs): ten heaviest players +3 ms, about 7 %
("2+" 41 → 44 ms, "all" 43 → 46.5 ms; joining the whole table cost +6-7 ms), two typical players +0.3 ms.

### "Someone at your speed" (members)

Nearest 50 players by `player_skill.skill_percentile` at 500 pc (fallback: `player_baseline` at the viewer's most
solved piece count), shuffled with a seed, first that passes: ≥ 5 shared solo puzzles, a solo solve in the last 12
months, public profile (`is_private = false` - global-ranking semantics), `ranking_opted_out = false`, no
`user_block` row in either direction, not the viewer, not in the Solo line-up. `MATERIALIZED` CTEs + lazy `LATERAL`
check (the naive shape took 820 ms; measured shape 1.5-12 ms). Card says why: similar speed (tier / top N %),
N puzzles in common, solves this month. "Add to line-up" / "Roll again". No candidate → friendly empty text.

## Data rules

- Solo subject: `pst.player_id = :p AND pst.puzzling_type = 'solo'`. Pair/team subject: `pst.puzzling_team_id = :t`.
- Valid time: `pst.suspicious = false AND pst.seconds_to_solve IS NOT NULL`. Puzzle `hide_until > now` excluded,
  `hide_image_until > now` masks the image.
- Day: `COALESCE(pst.finished_at, pst.tracked_at)`, tie-break `pst.tracked_at`, then `pst.id`.
- First try: `first_attempt = true`, earliest if several (legacy duplicates); none → "—". 2nd, 3rd, repeats: "Which try" above.
- Per (subject, puzzle): attempts, best time + its id + day, first-try time + id + day.
- Wins: the unique fastest subject of a puzzle solved by ≥ 2 subjects (ties = no win). The numbers add up: Σ wins +
  ties (`ComparisonResult::$ties`, a shared fastest time) + puzzles only one subject solved ("all puzzles") = listed
  puzzles; head to head: wins A + wins B + ties = puzzles both solved. Checked on the prod copy 2026-10-03 for real pairs
  (155 and 260 shared, best / first tries / 12 months) and a trio (2+ / all / everyone) - all consistent; ties are rare
  but real (1.7 % of pairs with 20+ shared puzzles have one, at most 2).
- Gap: median over the subject's compared puzzles of (time / fastest time − 1).

## Visibility (fail towards hiding; re-checked on every read, never only at add time)

- Player subject: blocked in either direction → gone; private → only when revealed to the viewer (allow list,
  `PrivateProfileAccess`).
- Pair/team subject: **any** member hidden by the blocklist → hidden, even when the viewer is in it (shape of
  `GetCoPuzzlers` `hidden_member`); all registered members private-and-unrevealed → hidden unless the viewer is a
  member; otherwise private members masked (name → "Private puzzler"-style mask used elsewhere).
- Handlers resolve visibility with **explicit** ids (viewer id, `GetUserBlocks`, allow list) - never the ambient
  security-token based `HiddenPlayers`/`PrivateProfileAccess` (they see nobody under async/console).
- Pickers never offer something the handler would refuse: a private player hidden from the viewer is never found
  (the pairs/teams search does not match them even by the exact #code - that would tie the code to their pairs);
  revealed ones (allow list) and the viewer are found like anybody else; guests are never subjects on their own.

## Model

- `comparison_subject`: `id` uuid7, `player_id` (owner, FK CASCADE), `subject_player_id` (nullable FK → player,
  CASCADE), `subject_team_id` (nullable FK → puzzling_team, CASCADE), `added_at`. Two unique constraints:
  `(player_id, subject_player_id)` and `(player_id, subject_team_id)`.
- Team merges (`PuzzlingTeamMemberConversion::mergeInto()`) repoint rows to the surviving team before deleting the
  merged one (skip owners who already have the survivor); `DeletePlayerHandler` deletes the owner's rows explicitly.
- `player.comparison_view` (table|cards, default table) via `ChangeComparisonView`.
- The viewer's line-up rides on the profile row (`GetPlayerProfile::byUserId`, one sub-select like
  `hidden_player_ids`): subject ids per kind + the 3 newest for the pill (avatar/initial/tint or people icon) →
  launcher, header button state and team page state cost **0 extra queries**.

## Performance budgets (asserted in tests)

- Compare page query count is **identical at 2 and 10 subjects**: line-up + one aggregate statement (all
  subject×puzzle rows, filters applied, ≤ ~9k rows worst case, measured 20-50 ms) + one hydration statement for the
  50 shown puzzles (+ list insights for members). Builder/sort/summary/charts in PHP.
- "Which try" numbers the times inside that one statement. Measured on a production copy (2026-12-26, a busy machine, the
  fastest of 15 runs, ten heaviest players): fastest 56 ms, 2nd 35, 3rd 28, repeats 44; last 12 months 32, 27, 26, 35, with
  five hidden players 31, 32, 29, 40. Two typical players ≤ 1.2 ms. Estimated cost ≤ 28k, far below jit_above_cost.
- Profile, team and every other page: **+0 queries** for the launcher/header state.
- No new index needed (`custom_pst_intelligence`, `idx … puzzling_team_id` cover it).

## Guards

`BlocklistQueryCoverageTest`, `PrivateProfileQueryCoverageTest` registrations; bespoke `BlocklistCanaryTest` /
private-profile cases for the compare page (blocked subject disappears, private subject only for allow-listed
viewer); `RobotsTxtTest` + `robots.txt` for the new paths (old Disallow lines stay); `PlayerHeaderTest` retargeted to
the new button/menu item; query budgets.

## As built (2026-10-03)

Built in one PR from four parallel streams (write side, read side, page, charts + similar speed, entry points),
then integrated and checked in a browser at 375 px and 1280 px against a copy of the production data.

### Write side
- `ComparisonSubject` entity (`comparison_subject`, two unique constraints), `ComparisonSubjectRepository`,
  `player.comparison_view` (`ComparisonView`, default table since 2026-10-03).
- Messages `AddComparisonSubject(playerId, subjectRef, ?replaceSubjectId)`, `RemoveComparisonSubject`,
  `ChangeComparisonView`, `ClearComparisonLineUp(playerId, kind)` (D17). Exceptions are Symfony HTTP exceptions (they arrive unwrapped from the bus):
  `ComparisonSubjectNotAvailable` 404, `ComparisonLineUpFull` 409 (kind + cap, drives the swap prompt),
  `ComparisonSubjectNotFound` 404, `CanNotRemoveYourselfFromComparison` 403.
- `ComparisonSubjectVisibility` decides with **explicit** ids as seen by the owner: only the owner's own blocks
  hide (being blocked by someone never makes them unavailable - the blocked side must never be able to tell);
  private players only when revealed (allow list counts only without a block either way); a pair/team with a member
  the owner blocked is unavailable even when the owner is in it.
- First Solo add into an empty Solo line-up adds the owner too. Already-present → no-op before the cap check.
  `AddComparisonSubject` is `SerializedByLock` (`comparison-line-up-<owner>`): two adds of one owner never overlap,
  so the cap cannot be exceeded by a race.
- `PuzzlingTeamMemberConversion::mergeInto()` repoints rows to the surviving team; `DeletePlayerHandler` deletes the
  player's rows (own and as someone else's subject).
- The viewer's line-up rides on `GetPlayerProfile::byUserId` (`PlayerProfile::$comparisonLineUp`, one sub-select):
  `count()`, `hasOthers()`, `countForKind()`, `contains()`, `rowIdOf()`, `refsForKind()`, `recent()` (3 newest for the
  pill, `isMasked` for blocked/unrevealed), `newestKind()`.

### Read side
- `ComparisonCriteria::fromUserInput()` (+ `ComparisonShow/Times/Period/Sort`), `normalized()` reflected back into the
  URL, `toQueryParameters()` for share links. Members-only values from free players are dropped silently.
- `GetComparisonSubjects::byRefs()` (identities, viewer visibility, `isAvailable`), `GetComparisonResults::forSubjects()`
  (one aggregate statement for up to 10 refs of one kind; 2 typical players ~2 ms, 10 heaviest 40-49 ms on the prod
  copy), `GetComparisonPuzzles::byIds()` (hydrates the shown page), `ComparisonBuilder` (pure: ranks, ties = no win,
  wins, ties, league, head-to-head with the geometric median of time ratios, highlight pair, sorting, paging),
  `ComparisonChartsData` + `ComparisonChartsFactory` (Chart.js models), `FindSimilarSpeedPuzzler` (seeded, 5-8 ms),
  `SearchComparisonTeams` (`search()` by team name or member name/#code, `forViewer()`).

### UI
- Page: `ComparisonController` (`comparison`, `/{_locale}/compare`, `noindex`, `private, no-store`) + Live component
  `Comparison` (URL-mapped flat props, add/remove/swap/view/preview actions, listens to `comparisonAddSubject`),
  partials in `templates/comparison/`, `_comparison.scss`, Stimulus `comparison_page|sheet|add`.
  `ComparisonTeamSearchController` (`/{_locale}/compare/teams.json`, `private, no-store`).
- Charts: `ComparisonCharts` (Twig component) + `comparison_chart_controller.js` + `_comparison-charts.scss`.
  `ComparisonSimilarSpeed` (Live component; no query before the first roll; membership checked on every roll).
- Entry points: `AddComparisonSubjectController` / `RemoveComparisonSubjectController` (POST, stateless CSRF ids
  `comparison_add` / `comparison_remove`, PRG with flash, `return` validated; a full free line-up redirects to
  `comparison?kind=…&swap=<ref>`), header compare button + Favorite star rule (`PlayerHeader::$compare`), ⋯ menu,
  team page button, floating pill `templates/comparison_entry/_launcher.html.twig` (not on the compare page, multiscan,
  stopwatches, form and chat pages; hidden while a modal or the site search is open).
- Legacy `compare_players` (old 6 locale paths) → `LegacyComparePlayersController` 302 to the `?with=` preview.
- Removed: `ComparePlayersController`, `PlayersComparison`, `Value\Comparison`, `compare_players.html.twig`.

### Feedback round (2026-10-03, same day)

- **Duel view removed** (D1), views Table (default) + Cards with text labels; migration `Version20261003113151` sets
  the column default to `table` and rewrites every stored value to `table`.
- **Pair picker** moved out from above the tabs to where the pair matters (D16); the "The Duel view, the lead and lag
  sort and the charts follow this pair." hint is gone.
- **Table**: pinned header (`comparison_table_controller.js`): the table scrolls sideways in its own box, which clips
  a sticky `<thead>`, so the real header row is copied into a zero-height sticky strip above the box
  (`top: var(--header-height)`, data-live-ignore, aria-hidden), shown while the real header is under the site header,
  columns sized from the real ones via `<col>`s, `scrollLeft` kept in step; its first column is sticky too. Re-copied on
  every re-render (MutationObserver on the real `<thead>`), re-measured on any size change (ResizeObserver). Checked
  in Chrome at 375 px: pins at 97 px, widths and offsets match, unpins after the table. (Its cells were redrawn on
  2026-12-26, "The table".)
- **"best of N" → "fastest of N tries"** + the line above the list (D3).
- **Bug: "Show more" stuck at 100.** Live writes every prop into its non-multiple `<select data-model>` after each
  render and reads the select back; a null `sort`/`period` matches no option, the browser falls back to the first
  option `""`, and from then on every request re-sent `updated: {sort: "", period: ""}`. Their `onUpdated` hook
  (`onFilterUpdated`) reset `limit` to 50 *before* `showMore()` added 50 - every click rendered page two again
  (reproduced on the old code: rows 50 → 100 → 100 → 100 of 168). Fix: paging belongs to a list (`$pagedList` = kind +
  compared subjects + normalized filters): the same list keeps its pages whatever a request carries, another list
  starts on page one; no hook resets paging any more, and `onPeriodUpdated` acts only on a real change (the same
  re-sent `""` used to close the members' custom range on the next interaction). Regression test drives the component
  the way the browser does, select read-back included (`modelsTheBrowserResends()` in `tests/LiveComponentBrowserRequests.php`,
  shared with the puzzle leaderboard, which had the same bug until 2026-10-09).
- **Bug: "wins don't add up".** No counting error (verified on real data, see "Data rules"); the gaps were ties drawn
  only as a grey bar segment and the Duel view's pair-only list under a whole-line-up league. Ties are now stated in
  the head to head and under the league table.
- **Clear** (D17), **"+ Add" first** (D18), **difficulty on the thumbnail** for members (D19).
- League table: the name column takes what the numbers leave, a name wraps and is never cut (the smallest phones leave out the pictures), so no
  locale's column labels push the page sideways at 320 px. The first number's label may reach over the empty end of "Player". When a name of
  the line-up has a word of 12 letters or more, a phone up to 375 px wide shows the numbers under the names (`cmp-league--long-name`), as
  everywhere with large letters.

### Add sheet (feedback round, 2026-10-03)

The window is the stopwatch's puzzle search (`docs/features/stopwatch.md` "The picker"): a tall sheet on a phone's web, the
app's own bottom sheet on iOS, full screen on Android, centred on a computer.

`templates/comparison/_add_sheet.html.twig` + `comparison_add_controller.js`; nothing is fetched before the sheet opens
(the page's first render runs no query for it - `ComparisonAddSheetTest`).

- **Solo lists** - `comparison_people` (`/{_locale}/compare/people.json`, `ComparisonPeopleController`):
  `{favorites, coPuzzlers}` from **one** statement (`GetComparisonPeople::forViewer()`): **every** favorite by name
  (the sheet shows 8, then "Show all (N)" and, from 9 favorites on, a client-side filter "Search your favorites" - no
  request) and up to 6 non-favorite people the viewer shares the most pair/team results with ("People you puzzle with";
  pairs/teams with a blocked member or archived by the viewer count for nobody, guests never). Only who an add would
  accept: nobody the viewer blocked, no private profile hidden from them (allow list reveals), never the viewer.
- **Solo search** - `comparison_player_search` (`/{_locale}/compare/players.json?query=`, `ComparisonPlayerSearchController`):
  `SearchPlayers::fulltext()` (15), a leading `#` is stripped (codes), private players hidden from the viewer are left
  out even by exact code. Pairs/Teams keep `comparison_team_search`.
- **One JSON shape** for both (`ComparisonPersonOptions`): `ref, id, label, code, country, countryName, avatar, favorite`
  + `tier` **only for members** - the leaderboards' rule (`_leaderboard_player.html.twig`): the 500-piece tier,
  `unknown` without one, `null` (no icon) for a player who opted out of rankings; one statement for every list of a response
  (`GetComparisonPeople::skillTierIcons()`). Query count is flat in the number of favorites.
- **Drawing**: avatars are `_player_avatar.html.twig` in JS (`.cmp-avatar--lg` + `.lb-avatar-lg`: photo + corner flag,
  else the round flag `lb-avatar-flag`, else the initial on the id's tint); tier icons are `<template>`s rendered once by
  `skill_icon()` in the sheet (members: every tier + unknown, everybody else none) and cloned **after** the name, as in
  the lists of times, so all names start on one line; the
  global search's `ci-star-filled text-warning` marks favorites in the search results. Whoever is already in the line-up
  stays listed as **"Added"** (disabled, also in the search) - rows never move under a finger. Rows are 44 px, built once
  per load and reused by the filter (images never reload); three placeholder rows hold the space while loading.

### Pull-to-refresh vs. scrolling (installed PWA)

`pwa_lifecycle_controller.js` armed its pull-to-refresh on every touch while `window.scrollY === 0` and then called
`preventDefault()` on every downward `touchmove`. Inside an open modal the page behind stays at 0, so a sheet scrolled
down could never be scrolled back up ("after Add, I can't scroll up"), and a sideways swipe over a table drifting a
few pixels down lost its scroll ("touch works worse in the PWA"). The decisions now live in `assets/pull_to_refresh.js`
(tested under node, `PullToRefreshGestureTest`): nothing is armed while a modal / offcanvas / `dialog` / the site search
is open, nor when the finger lands in an element scrolled itself, in a sideways-scrolling container or under
`[data-ptr-ignore]`; the first 8 px decide the direction and only a clearly vertical downward move (≤ 1:2 sideways,
`touchmove` still cancelable) becomes a pull - other gestures are never prevented. The browser (non-PWA) has no
pull-to-refresh of ours; `.modal, .modal-body { overscroll-behavior-y: contain }` (app.scss) keeps the sheet's scroll
from chaining to the page.

### Launcher out of the way (tester feedback, 2026-12-12)

Rebecca (Android app + mobile web): the pill "sits a bit higher [in the app] than it does in the browser and is a bit
more in the way of things … further down, an option to move or hide it, or just smaller". What changed
(`templates/comparison_entry/_launcher.html.twig`, `_comparison-entry.scss`, `comparison_launcher_controller.js`):

- **Why it sat higher in the Android app**: the shell's tab hosts end above the native tab bar, but `SideInsets.kt`
  consumes only the side insets and passes the bottom one (the system navigation bar under the tab bar) on to the
  WebView, so `env(safe-area-inset-bottom)` there is the navigation bar's height (48 dp with three buttons) although
  nothing of the page is under it - the pill floated 16 + 48 px above the tab bar (screenshot: ~65 CSS px vs ~16 px in
  Chrome). Inferred from the layout and the screenshots, not measured with a probe. **Fix on the server** (every
  installed binary): in the Android app (`is_android()`) the pill and the spacer carry `is-android-app` and keep no
  room for the inset. iOS keeps it (26+: netted to 0 under the glass bar, native-chrome.md "Glass tab bar"), the web
  too. The other fixed bottom bars of the site have the same extra room in the Android app; the shell-side fix
  (consume the bottom inset in `SideInsets` while the tab bar is shown) is a follow-up in `docs/TODO.md` - it needs a
  release and a walk of every page with a bottom bar.
- **Smaller**: on phones (< 576 px) 44 px high (was 52), 12 px from the edges (was 16), avatars + count only - the
  label "Compare" from 576 px up (48 px, 16 px). The link's `aria-label` still names it in full.
- **Slips away while reading**: scrolling down slides the pill under the screen's edge, scrolling up brings it back;
  always out near the top and the end of a page (the end keeps room for it) and never hidden while a keyboard user is
  on it (`:focus-visible`; a tap that leaves focus in it does not pin it). The
  same on the web, iOS and Android - Material's FAB hides on scroll, iOS minimizes its bars on scroll.
- **Away while the keyboard is up** (2026-12-30), pill and tab, with the same move: on a page scrolled for the field it came up
  with the keyboard and lay over the button that posts a comment. The mixin `with-the-keyboard` in `_comparison-entry.scss`:
  `native-keyboard-up` (iPhone app) and `is-typing` (the website on a phone and the Android app, whose web view becomes lower with
  the keyboard: `phone_bar.js`, no release needed). The "Your event is live" pill does the same. Not on the online event pages
  (`links-as-before`) before March 2027.
- **Put aside**: a chevron at the pill's end ("Move the Compare button aside") turns it into a small tab on the right
  edge (chevron + count, 40 px); the tab ("Show the Compare button, N in your line-up") brings it back. Both look small
  but take a finger: an invisible `::after` hit area of at least 48 × 48 px (Android's 48 dp, more than iOS's 44 pt),
  the chevron's ending at the screen's edge (at most 2 px into the link's padding). Focus moves on to the part that replaced the pressed
  button only after Enter/Space (a click with `detail === 0`); a tap leaves focus alone. No long press -
  that is the apps' link menu. Remembered in the cookie `ComparisonLineUp::LAUNCHER_ASIDE_COOKIE` (`msp_compare_aside`,
  1 year, cleared on "show"): the controller writes it at once (the next page is right, also offline) and then posts
  `comparison_launcher_aside` (POST `/compare/launcher-aside`, signed in, no CSRF token - a UI preference, and
  `Sec-Fetch-Site: cross-site` is refused; 204), which sets the same cookie from the
  server - Safari's tracking prevention, in WKWebView too, caps a script-written cookie at 7 days, a server-set one
  keeps its year. Not HttpOnly, as the script overwrites it. The server renders the tab at once, so no page shows the pill
  first and folds it after the load (a blip), and the apps' tabs share it. Right after "Add to comparison" the pill is
  out in full again (with its pop-in); the next page is aside again. Not a database setting: a per-device choice like
  the share card format (`ResultShareFormat::COOKIE`).
- The apps' page refresh (`native_page_refresh.js`) compares the launcher without `is-away` (and `is-new`), so a
  page refreshed in the background keeps it where the scroll left it; a state changed in another tab arrives with the
  refreshed page (same cookie).
- Tests: `PillsWithTheKeyboardTest` (the rule of both pills); `ComparisonLauncherTest` (aside from the cookie until something is added, the server-set cookie of a year
  and its clearing, POST + signed in only, the Android class, the buttons' names); `NativePageRefreshScriptTest`
  (a launcher that slipped away is kept, still away, when the fresh page has the same one; a changed one replaces it).
