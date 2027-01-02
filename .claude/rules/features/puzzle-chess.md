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

`docs/features/puzzle-chess.md` has it all. Behind `PUZZLE_CHESS`: part 1 (one phone) and part 2 (saving, "Our games", one game).

- A game is **a list of entries that only grows** (`assets/puzzle_chess/game.js`), also "take back". Everything shown is worked out from it,
  never stored beside it. Times are sums of `tookMs`, never differences of moments. Another format = another `v`.
- A tie = the same shown second; `out` (time is up) decides before it.
- Written to `localStorage` before the screen changes, and a storage that refuses stops nothing.
- A game is no stopwatch: never among the running ones, in the 12-hour reminder, the stopwatch's outbox or on the lock-screen card.
- The window over the halves is no `<dialog>` and no Bootstrap window (Back in the apps, `open_overlays.js`). Nothing from elsewhere covers the halves.
- Words: "wins", never "loses" or "rival".
- A finished game is never dropped in silence: `isWaiting` until the server said `ok: true` (never the status), and the ×, the next game and "Play"
  ask first, also about one this account does not see (`startedBy` of another account). Only "Not now" and "Throw it away" end that.
- Signed out, a game an account started on this phone stays open on purpose: a session that ends must not take the game away.
- Without a signal (website): the service worker's copy `puzzle_chess_copy` holds nothing of a person and is there only while the switch is
  `everybody`. What the page needs goes into `_page.html.twig`; its script has no lazy file (`PuzzleChessCopyTest`).
- **The rules stand twice** (`game.js`, `PuzzleChessStanding`): a change goes into both and into `tests/puzzle-chess-games.json`, which both tests read.
- `POST /api/puzzle-chess`: the same game again = the same answer, anything else under a known id = 409 without a word, 422 = never as it is.
- A form on a kept game's page keeps the address's `saved` and has `data-turbo-action="replace"`, else the game stands twice in Back.
- A kept game is for who played it: nothing of it anywhere else (`PuzzleChessReadersCoverageTest`). A private or blocked person has no name and no id.
- The people offered under a name (`puzzle_chess_people`) are the stopwatch's, by its service. The page never waits for them, and a hidden player's id is
  never printed. An account is a field's `data-player-id`, gone with the first letter typed.
- Two accounts picked, neither the reader's: the server keeps no such game, and a line under the names says so before it. "Play" is never stopped.
- A block either way: a name instead of the account, in the game and in the result made of it. "Our games" comes in steps, its score from SQL.
- Its pages say who sees a game: only what is surely true. Somebody without a name may be a private player (`KeptPuzzleChessGame::readers()`).
- `AddPuzzleTracking` reads "," as two people and "#" as an account: typed names go through `AddChessPuzzleToSolvedHandler::othersAsInputs()`.
