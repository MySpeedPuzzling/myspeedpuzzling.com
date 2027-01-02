# One result in a list

Jan, 2026-12-23, "Like the puzzle list": a result in a list looks like a puzzle in a list - the picture in its own shape, the
name, the time on the right, and a quiet ⋯ instead of the coral menu on the picture. On phones it runs from edge to edge
(DESIGN.md "The Edge to Edge Rule").

On a computer (Jan, the same day: "One row, every fact in its column") the list is one white card with a table in it: results
are read to compare them, and times that stand under each other are the quickest to compare.

`templates/result/_row.html.twig` is the row, `templates/result/_list_head.html.twig` the column names,
`assets/styles/_result-row.scss` the look of both, `.result-rows` the class on the card around `table.result-table`.

## Two looks, one markup

- **From 992 px: a real table.** Picture · Puzzle (with the people of a pair or team under it) · labels · Place · PPM · Date ·
  Time · ⋯. Numbers are right-aligned with figures of one width, "–" stands where there is nothing to say. PPM is the first
  column to go. Pairs and teams have no Place. A picture, the labels and ⋯ have a column name for screen
  readers only.
- **Below 992 px: the row of the puzzle lists.** The table's cells give up their boxes (`display: contents`) and their content
  joins one grid. A white card until 576 px, from edge to edge on phones.
- **From 992 px with large letters: the phone's row again**, when the table has no room for the letters ("When letters are large" below).
- What only one look shows carries `result-row-phone` or `result-row-wide`.

## How wide the columns are

The table asks **its own width, never the window's** (`@container result-table`, `_result-row.scss`): beside the side column of a
profile it is 740 to 800 px wide on the widest screen. With widths by the window the name had 79 px there, 19 px at a window of
1200 ("Won|der", December 2026).

- **Narrow** - below 940 px, with Place or Who below 1030, with Who and ⋯ below 1090: the labels stand under the puzzle's pieces and
  brand. Applause and comments keep their column, in the middle of every row like the numbers. Every row is a grid with the same columns, so times still stand under
  each other. The event stands beside the pills.
- **Table** - every fact in its column; PPM from 1140 px.
- **Wide** - from 1140 px, with Place or Who from 1220: wider columns for the labels, date and time.
- Without container queries (Safari 15): always narrow.
- The name has about 240 px or more, beside a side column at a window of 1200 px 212; over the full page (1224 px) one's own Results with Place, applause and ⋯ leave it 205, Recent
  activity with ⋯ 220. `ResultTableWidthTest` adds the columns up for every list and allows no less than 200. A column's width is
  said in `_result-row.scss` only; another place gives the narrow form its two words (`--result-when`, `--result-time`: the profile).

## When letters are large

A table's columns are px, its words grow: from 130 % on the date ran into the time, at 165 % it lay under it in every row (measured in German,
January 2027, windows of 1024 to 1366 px). So the table gives way to the rows that an iPad standing up already has:

| | The table stays | The rows come |
|---|---|---|
| the apps on an iPad lying down | 100 and 115 % | from 130 % |
| a browser, the table over the whole page | until it is 45.5rem wide (about 125 %) | below |
| a browser, the list beside a profile's side column | until it is 36rem wide (100 %) | below, so from 125 % |

- **One question for both worlds** (`result-table-too-small`): em in a container query is the letter size of the container itself. `.result-rows`
  takes 1rem, beside the side column .7912rem (`--result-letters`, 36 / 45.5), in the apps 3rem from 130 % on, and the query asks for 45.5em.
  A new place with a narrower table says its own size there, or it gets the rows at usual letters (`ResultTableWidthTest`).
- **The phone's rules stand once**, in the mixin `result-phone-rows`, and are printed twice. So no rule in it may look for "anything" inside `:has()`:
  a row without a pill and a fact has the class `result-row-no-tags` from its template (`HasRulesGuardTest`).
- **No fact of the table is left out**: "Personal best", the place beside a prediction and everybody of a team stay in these rows. A phone's row does without them.
- **A browser at 125 %** (Chrome's "Large") keeps the table, and the day's column grows with the letters (`result-day()` in `_result-row.scss`): in px alone
  the day lay on the time in another player's list, in German by 16 px, in Japanese by 38. At usual letters it is as wide as before. Beside a side column the
  day takes two lines and needs no more; at 125 % the rows come there, because names of people were cut and the longest words of a puzzle's name broke.
- **The labels' column grows with a browser's letters too** (`max(130px, 6.8rem)`, 126 px with Who), or "Blind gelegt" and "Resuelto 12×" stood over the edge of their
  pill at 125 %. At usual letters the px are the larger number.
- **115 % in the apps**: the table stays, with a wider date column in Japanese ("2026年10月28日") and German, and a wider one for the labels in German
  ("Überprüfung" broke inside the word).
- Safari 15 has no container queries: it keeps the table.

## The numbers of a row

Coordinator, 28 December 2026: **a list is never sorted by a number no row shows.** Three steps, each reasonable alone, had taken the
share, PPM and the place of a repeated puzzle out of the row. And Jan, the same day: a useful detail does not depend on the device.
So every row that has them shows them, on a computer and on a phone, whatever the list is sorted by:

- **The share** ("top 14.7 %", from ten people on): small and grey under the place; on phones after it, "#12 of 66 · top 18.2%".
  Under the words lies a short bar, filled with the share of the others behind; in the Place column it is as wide as the column in every
  row, so the bars can be compared down the list. Coral on the own list, grey on somebody else's. It takes no room: no row is taller and
  no line breaks because of it.
- **PPM**: a column from 1140 px, else small and grey under the time - always so on a profile. On phones at the end of the first line of
  labels, right-aligned with the time; a row with one line below the name has it on the line "500 pieces · Brand · 2 Sep". A pair's
  or team's "11.80 PPM (2× 5.90)" is too long for that: a fact after the labels. `_pace.html.twig` has the words, always two decimals.
- **The best time** ("best 01:02:11 · #204 of 1391 · top 14.7%") stands after the pills when the row shows another attempt than the
  best one: newest first shows the last. The place stays out of its column there, it is not the shown time's
  (`PlayerSolvedPuzzles::bestOf()`). Pairs and teams have no place, only the time.
- On a computer a number stands in the middle of its row whether something is under it or not (`.result-row-number`).
  With more than one line under it (an unfinished result's estimate) the number and its lines stand in the middle together, except in
  the widest table: the room kept above the number would double the row.

Tests: `ResultRowNumbersTest`.

## The columns on a computer

- **Puzzle**: a name takes at most three lines, then "…"; the whole one is in `title`.
- **Labels**: the pills, the camera with the number of photos, "Personal best", the event on a line of its own.
- **Applause and comments**: a column of their own after the labels (`.social-fixed`), the hands and the bubble at the same x in every
  row. It is left out where no row has them. With large letters in the apps their places grow as far as "25" and "4" need; a
  longer number moves the hands of its own row to the left, so a number never lies on the next sign.
- **Personal best**: faster than every other counted time of the same people on the puzzle, one of them earlier
  (`Services\PersonalBests`, the rule of the result page). Among all their attempts, whatever the filters keep. Never beside
  "1st try", on a time that needs verification, a relax, unfinished or relay result; hidden results are not in this list at all. No query: the
  list has every attempt loaded. On a computer only - the phone's row was picked without it.
- **A column nobody fills is left out**: Place and PPM in a list of relaxed solves only, ⋯ in a list where the viewer may change
  nothing (`PlayerSolvedPuzzles::getFilledColumns()`, asked of the whole filtered list, not of the rows on screen).
- **Time**: Relax and relay are a pill, an unfinished result the pieces placed with its estimate under it.

## What stands where on a phone - four lines as a rule

1. The name and, on the right, the time. Relax and relay are a pill in the place of the time; a relay's
   "2 puzzles · total 02:03:04" is a fact of the last line; an unfinished result shows
   "412 / 500 pcs" there.
2. "500 pieces · Brand · 2 Sep". Nothing in it is cut: without room the day goes to the next line. "now" counts up in the
   page, so a result saved this very hour has the room of "59 minutes ago" from the start (`data-longest`): "now" may stand on the next line
   beside free room, but no row below ever moves. A result known to its month or
   year shows that (`data-import/date-precision.md`).
3. The people of a pair or team: two, then "+2".
4. Pills and facts: first the pills (needs verification, 1st try, Unboxed, Solved N×, the team, the camera) with PPM at the end of
   the line, on the next line the place, the best time, the estimated finish time or, in its place, "finished in 2:15:00" (both before the event's name: after it, it read as if the event had finished). **Applause and comments stand at the bottom right in every
   row**, beside the last line. PPM takes its room from the pills alone, applause and ⋯ theirs from the last words
   alone; every line between them is as wide as the row, so "best 00:30:00 · #32 of 34 · top 94.2%" needs two lines at 360 px, not three. In a row without pills
   (Recent activity) only the day leaves them the room.

What keeps it short:

- A long name takes two lines, then "…"; the whole one is in `title` and in the result's window.
- "Needs verification" stands first, before the other pills, so it is seen at once (`result-badges.md`). The row is not yellow.
- A row gets more lines with a two-line name, many pills or a narrow phone. No fact is left out for want of room.
- Under a prediction sort "4 % faster" takes the place of the rank.
- Large letters, first step (the limit is Home's, 21.25rem): no word of a puzzle's name breaks for the time beside it and no name is
  cut. The time goes under the name, PPM at the end of its line. The people of a pair stand under each other where one line is too short
  for both names whole, at every width under 992 px.
- Larger letters (`native-chrome.md`): two storeys as in the lists of puzzles. On top the picture and the time with PPM - in a feed under
  who it was -, then the name, the facts, the day, people and pills over the full width, whole.
  The pieces of an unfinished result ("1000 / 2000 Teile") never run under the picture: where the line is too short, the unit goes under the number.

⋯ is there for whoever may change the result, in a 44 px target (48 in the Android app) at the end of the row.

## Recent activity: the same row as a feed

`feed: true` in both templates. What differs from a list of one's results:

- **When** instead of the date: when it was saved ("12 minutes ago", counted up by `relative_time_controller.js`). A result known
  to its month or year only shows that ("September 2026").
- **Who** (`with_who`, everybody's Recent activity): a column of its own on a computer, all people of a team under each other. On
  phones they are the first line, above the puzzle: two, then "+2". On a player's own profile the puzzle leads, the people of a pair
  or team stand under it, and there is no column Who.
- **Your own results** among other people's (`own`): a coral tint, a coral line on the left edge and the pill "You". Not on
  a profile - everything there is that player's.
- **My time** (`my_time`): your best time on the puzzle beside somebody else's solo time - under the time on a computer, among the
  facts on a phone.
- The team's pill only when the pair or team has a name. No place, no "Personal best", PPM only on a profile, and never a photo: the feed's
  query does not ask who may see it.
- ⋯ only for whoever may change the result; on an imported one it offers only "Remove from my profile".

## The search above the list

`templates/filters/_search.html.twig` + `_search-field.scss` + `search_field_controller.js`: a field of its own in front of the
Filters button (300 px from 768 px, a row of its own below), never inside the filters. It is not counted on the Filters button and
"Reset filters" keeps it; the × in the field clears it and leaves the cursor there. Nothing found: "No puzzle found"
with a button that clears the search, or resets the filters where only those are on; "No puzzles solved? …" is for a list with
nothing in it. A list with another search gives the partial its own `model` and `placeholder`. The brand and artist
directories, "Add puzzles" of a shared or an event's collection, "What will you bring?", an event's competitors and "Same box" take
the same field: `attributes` for their script or GET form, `scan_button` where the page around it has the barcode scanner.

## Where

- The profile's results, solo, pairs and teams (`_player_solvings.html.twig`, its rows `result/_solved_rows.html.twig`).
- Recent activity: everybody's page and the one on a profile (`components/RecentActivity.html.twig`).
- The results of a pair or team and the ones a guest link is about (`pairs_and_teams/_results.html.twig`): the same classes, its
  own markup - the people are the same in every row, and that query knows no photos, place or applause.

A few results in a narrow place are the row of the puzzle lists at every width, never the table: `.result-rows.result-rows-small`
(`_puzzle-row.scss`) around `.puzzle-row.puzzle-row-small`, the time in `.puzzle-row-time` at the end of the name's line.

- The solves of the calendar's month and of its chosen day (`activity_calendar/_solve.html.twig`, `my-months.md`): in the month also the date, Solo / Pair / Team with the dot of the month's legend,
  the pills, the pencil beside the row. A tap opens the result.
- "Hidden for now" (`hidden_results/_profile_block.html.twig`): its actions under the row, nothing is a link.
- Large letters, first step (21.25rem, as in a player's results): the time goes under the puzzle's name, so no word breaks for it.

Tests: `ResultTableWidthTest`, `ResultRowTest`, `RecentActivityTest`, and the profile's own (`PlayerSolvedPuzzles*Test`, `ProfileSocialTest`, `PlayerProfileRenderCharacterizationTest`).
