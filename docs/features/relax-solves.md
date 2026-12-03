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
