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
- What only one look shows carries `result-row-phone` or `result-row-wide`.

## How wide the columns are

The table asks **its own width, never the window's** (`@container result-table`, `_result-row.scss`): beside the side column of a
profile it is 740 to 800 px wide on the widest screen. With widths by the window the name had 79 px there, 19 px at a window of
1200 ("Won|der", December 2026).

- **Narrow** - below 940 px, with Place or Who below 1030, with Who and ⋯ below 1090: the labels stand under the puzzle's pieces and
  brand, applause and comments at the right end of that line. Every row is a grid with the same columns, so times still stand under
  each other. The event stands beside the pills.
- **Table** - every fact in its column; PPM from 1140 px.
- **Wide** - from 1140 px, with Place or Who from 1220: wider columns for the labels, date and time.
- Without container queries (Safari 15): always narrow.
- The name has about 240 px or more; over the full page (1224 px) one's own Results with Place, applause and ⋯ leave it 205, Recent
  activity with ⋯ 220. `ResultTableWidthTest` adds the columns up for every list and allows no less than 200. A column's width is
  said in `_result-row.scss` only; another place gives the narrow form its two words (`--result-when`, `--result-time`: the profile).

## The columns on a computer

- **Puzzle**: a name takes at most three lines, then "…"; the whole one is in `title`.
- **Labels**: the pills, the camera with the number of photos, "Personal best", the event on a line of its own.
- **Applause and comments**: a column of their own after the labels (`.social-fixed`), the hands and the bubble at the same x in every
  row. It is left out where no row has them.
- **Personal best**: faster than every other counted time of the same people on the puzzle, one of them earlier
  (`Services\PersonalBests`, the rule of the result page). Among all their attempts, whatever the filters keep. Never beside
  "1st try", on a time that needs verification, a relax, unfinished or relay result; hidden results are not in this list at all. No query: the
  list has every attempt loaded. On a computer only - the phone's row was picked without it.
- **A column nobody fills is left out**: Place and PPM in a list of relaxed solves only, ⋯ in a list where the viewer may change
  nothing (`PlayerSolvedPuzzles::getFilledColumns()`, asked of the whole filtered list, not of the rows on screen).
- **Place** without its share of the field ("top 7.6 %" is in the result's window).
- **Time**: Relax and relay are a pill, an unfinished result the pieces placed with its estimate under it.

## What stands where on a phone - four lines as a rule

1. The name and, on the right, the time. Relax and relay are a pill in the place of the time; a relay's
   "2 puzzles · total 02:03:04" is a fact of the last line; an unfinished result shows
   "412 / 500 pcs" there.
2. "500 pieces · Brand · 2 Sep". Only the brand is ever cut. A result known to its month or year shows that
   (`data-import/date-precision.md`).
3. The people of a pair or team: two, then "+2".
4. Pills and facts, on one or two lines: needs verification, 1st try, Unboxed, Solved N×, the team, the camera, the
   place, the event, PPM and the estimated finish time, then applause and comments: always at the right end of the last
   line, at one place in every row; without room beside the facts they have a line of their own.

What keeps it short:

- A long name takes two lines, then "…"; the whole one is in `title` and in the result's window.
- **Where no applause and comments follow, PPM and the estimate are shown only where the last line has room for them**, each
  as a whole (`.result-row-spare`: a box one line high; what does not fit wraps below it and is not seen). Nothing one can tap
  ever stands in there. Where they follow, PPM is always shown: without room it takes the next line together with them.
- "Needs verification" stands first, before the other pills, so it is seen at once (`result-badges.md`). The row is not yellow.
- The share next to the place ("top 7.6 %") and "finished later in …" are in the result's window.
- A row gets a fifth line when it has a two-line name, when a pair or team has more pills than one line holds, and at 320 px with
  many pills. Everything left there can be tapped or is a pill, so none of it is hidden.
- Under a prediction sort "4 % faster" takes the place of the rank.
- Large letters (`native-chrome.md`): two storeys as in the lists of puzzles. On top the picture and the time - in a feed under
  who it was -, then the name, the facts, the day, people and pills over the full width, whole.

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
- The team's pill only when the pair or team has a name. No place, no PPM, no "Personal best", and never a photo: the feed's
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

- The profile's results, solo, pairs and teams (`_player_solvings.html.twig`).
- Recent activity: everybody's page and the one on a profile (`components/RecentActivity.html.twig`).
- The results of a pair or team and the ones a guest link is about (`pairs_and_teams/_results.html.twig`): the same classes, its
  own markup - the people are the same in every row, and that query knows no photos, place or applause.

A few results in a narrow place are the row of the puzzle lists at every width, never the table: `.result-rows.result-rows-small`
(`_puzzle-row.scss`) around `.puzzle-row.puzzle-row-small`, the time in `.puzzle-row-time` at the end of the name's line.

- The solves of the calendar's month and of its chosen day (`activity_calendar/_solve.html.twig`, `my-months.md`): in the month also the date, Solo / Pair / Team with the dot of the month's legend,
  the pills, the pencil beside the row. A tap opens the result.
- "Hidden for now" (`hidden_results/_profile_block.html.twig`): its actions under the row, nothing is a link.

Tests: `ResultTableWidthTest`, `ResultRowTest`, `RecentActivityTest`, and the profile's own (`PlayerSolvedPuzzles*Test`, `ProfileSocialTest`, `PlayerProfileRenderCharacterizationTest`).
