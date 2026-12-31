---
paths:
  - "src/**/*PuzzleChess*"
  - "templates/puzzle_chess/**"
  - "assets/puzzle_chess/**"
  - "assets/controllers/puzzle_chess_controller.js"
  - "assets/styles/_puzzle-chess.scss"
  - "tests/**/*PuzzleChess*"
  - "tests/puzzle-chess*"
  - "docs/features/puzzle-chess.md"
---

# Puzzle chess

`docs/features/puzzle-chess.md` has it all. Part 1 (one phone) is built, behind `PUZZLE_CHESS`; the server keeps nothing.

- A game is **a list of entries that only grows** (`assets/puzzle_chess/game.js`), also "take back". Everything shown is worked out from it,
  never stored beside it. Times are sums of `tookMs`, never differences of moments. Another format = another `v`.
- A tie = the same shown second; `out` (time is up) decides before it.
- Written to `localStorage` before the screen changes, and a storage that refuses stops nothing.
- A game is no stopwatch: never among the running ones, in the 12-hour reminder, the stopwatch's outbox or on the lock-screen card.
- The window over the halves is no `<dialog>` and no Bootstrap window (Back in the apps, `open_overlays.js`). Nothing from elsewhere covers the halves.
- Words: "wins", never "loses" or "rival". No "Save" before part 2; with it the × at the end must not drop an unsaved game without a word.
- Part 2 also: "Play" asks first as soon as the kept game waits to be saved, also one this account does not see (`startedBy` of another account).
  Signed out, a game an account started on this phone stays open on purpose: a session that ends must not take the game away.
- Without a signal (website): the service worker's copy `puzzle_chess_copy` holds nothing of a person and is there only while the switch is
  `everybody`. What the page needs goes into `_page.html.twig`; its script has no lazy file (`PuzzleChessCopyTest`).
