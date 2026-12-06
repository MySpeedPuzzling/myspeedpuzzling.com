# Relax solves on the statistics page and the puzzle page

A relax solve is a solve logged without a time (`seconds_to_solve` NULL, no `pieces_placed`, no relay -
`SolvedPuzzle::isRelax()`). Built 2026-12-04 from two players' feedback: Feifei (MSP #519: the statistics page
counted relax solves in "Puzzle solved" and "Total pieces" but not in the pieces chart or the size cards) and Riley
(feedback form 2026-11-26: see which puzzles were speed and which relax, and find own relax solves on a puzzle page -
she needed it while cleaning duplicates after a spreadsheet import).

## Statistics page (`PlayerStatistics`, `_player_statistics_category.html.twig`)

- **Every solve counts for its puzzle size** (`PerCategoryStatistics::$perPieces`, `PiecesStatistics`): `count` is
  every timed and relax solve, `timedCount` the timed ones, `relaxCount` the rest. Fastest / average come from the
  timed solves only and are null for a size solved only relaxed. The pieces chart (`perPieces` per tab,
  `OverallStatistics::$perPiecesCount` overall) reads `count`, so it matches "Total pieces".
- Size card: fastest + average (2+ timed), "Time" (1 timed), "+ N relax (no time)" under them; a relax-only size says
  "Relax only · no time" instead of a time. Sorted by `count`, then timed count, then the bigger size.
- "Puzzle solved" shows "N timed · M relax" under the label when the period has a relax solve
  (`SolvedPuzzleStatistics::$relaxCount`, `_player_statistics_timed_relax_split.html.twig`).
- "Time spent solving" can only add measured times: a note under it says how many relax solves are left out
  (`_player_statistics_time_relax_note.html.twig`).
- Unchanged: unfinished results (no solve) and relay results (the event's) are neither timed nor relax; suspicious
  results count nowhere; pair/team pieces stay the full puzzle (Jan 2026-12-03: nobody knows who placed how many).
- A relax solve without a date (finished_at cleared) is in no period, like before.

## Puzzle page, "My attempts" (`PuzzleTimes`)

- The viewer's own relax solves of the tab (`GetMyRelaxSolves::forPuzzle()` → `MyRelaxSolve`): a solo row they own, a
  pair/team row they are a member of. Loaded only when the tab's relax count under the table is above 0 - no
  statement more otherwise. Never part of `$myAttempts`: the best, latest, new PB, deltas and the chart stay about times.
- In the list as `kind: relax` ("Relax · no time", date, edit button unless imported from an event); the summary line
  says "N× relax"; a viewer with relax solves only sees "Your result ☕ Relax · no time (date)". The toggle says "All
  my results (N)" when the list holds a result without a time (relax or unfinished), "All my times (N)" otherwise.
- Free for everyone signed in, like the rest of "My attempts".

## Puzzle page, who solved it relaxed (`PuzzleTimes`, `RelaxSolvesBoard`)

Built 2026-12-06 from Jan's request ("we do not show who solved in the relax mode"). Proposal with mockups and the
production numbers behind it: artifact "Relax solvers on puzzles" (claude.ai). Jan's calls, 2026-12-06:

- **Where:** a list "Solved in relax mode (N×)" after the leaderboard, its "Show more / Show all" buttons and the
  unfinished rows - never one of the paged rows, so it is there on page one of a long leaderboard. The relax count above
  the table became a link down to it (`href="#relax-solves"`, `data-turbo="false"` like "Jump to me"; both jump at once
  through `jump_link_controller.js` - the page's smooth scroll over a long leaderboard was stopped half way on phones and
  needed a second tap). On screen it says only "6× relax mode" (`relax_solvers.link`, the sentence is its `aria-label`)
  so Filters fit next to it on a phone, after the faces of the three newest solvers; no link while the tab has no
  time (the list then follows right away). On phones the list runs edge to edge like the times table.
- **Rows:** one per player or exact pair/team (`RelaxSolvesBoard::keyOf()` = the ranked rows' key), a cup where the
  rank would be, the date where the time would be ("No date" for a cleared date), `×N` for several relax solves, a
  camera when one has a finish photo; the row opens the result detail like a ranked row. Newest first, undated last
  (Jan: newest first). The first 10 rows, the rest behind "Show all (N)" (a Bootstrap collapse, no request; 99 % of
  tabs have at most 10, the most on one puzzle was 37 - production 2026-12-06).
- **Both places:** a player with a time and a relax solve is on the leaderboard and in the list (Jan; 9 % of solo
  relax solves on production).
- **Tab counts stay times only** (Jan): "Solo (128)" is the leaderboard; a tab with relax solves only is clickable at
  "Solo (0)" and says "No times yet - N× solved in relax mode…" instead of "be the first" (5,163 solo tabs on production).
- **Rules:** `GetPuzzleSolvers::relaxByPuzzleId()` = the rows `untimedCountsByPuzzleId()` counts (no time,
  `CountsAsSolve`, not a relay, not suspicious) with `HiddenPlayers` + `PrivateProfileAccess`; private players are left
  out like on the leaderboard (`filterOutPrivateProfiles()` rule, the viewer's own rows stay). Loaded only when the
  puzzle's raw relax count is above 0 - no statement more otherwise; every tab's rows are then counted with the
  filters (like the unfinished rows), so a tab whose relax solves are all hidden from the viewer stays disabled. An
  imported event result is never a relax solve (`PuzzleSolvingTime::importedFromEvent()` takes a time or an unfinished
  result), so no relax row is trackerless today; the query and the row still handle one (anonymous slots, team name). The number on the link and the heading is counted
  from the rows the viewer sees (blocklist, filters), not from the raw count. The page's filters (country, favourites,
  first tries, unboxed, my pairs/teams) narrow the list too.
- Free for everyone, guests included - relax solves were public already (profile, activity feed, result detail).
- Guards: `PuzzleTimesRelaxTest`, `BlocklistCanaryTest::testBlockedPlayersRelaxSolvesAreNowhereOnThePuzzlePage`,
  `PrivateProfileCanaryTest::testHerRelaxSolveOnThePuzzlePageNamesHerForTheFriendOnly`.

Fixed with it: a tab with unfinished results only no longer says "No one has solved these puzzles yet" above them.

