# Puzzle chess

Two people, one puzzle, one phone between them. A piece each, in turns; each half of the screen is a button with its own clock, and
whoever needed less time wins. Without an account too. Route `puzzle_chess` (`/en/puzzle-chess`), behind `PUZZLE_CHESS`
([feature_flags.md](feature_flags.md)), linked from nowhere, `noindex`.

Built: part 1, one phone, and the server's side of part 2, the saved game: no page uses it yet, so nothing says "Save". Next: saving from the page,
"Our games" and the page of one game. Perhaps later: two phones (part 3).

## Where things are

| File | Does |
|---|---|
| `src/Controller/PuzzleChessController.php`, `src/Services/PuzzleChessFeature.php` | the page and who has it |
| `templates/puzzle_chess/page.html.twig`, `_page.html.twig` | who plays, the limit, the texts the script fills in |
| `templates/puzzle_chess/_game.html.twig` | the game over the whole screen |
| `assets/puzzle_chess/game.js` | the rules: a list of entries and what follows from it. No page, no clock |
| `assets/puzzle_chess/stretch.js` | how long a turn was |
| `assets/puzzle_chess/kept_game.js` | the game on the phone |
| `assets/puzzle_chess/words.js` | what stands on the halves |
| `assets/controllers/puzzle_chess_controller.js` | puts the four together |
| `src/Controller/SavePuzzleChessGameController.php`, `src/Value/PuzzleChess/` | the saved game, below. `PuzzleChessStanding` = the rules once more, in PHP |
| `src/Query/GetPuzzleChessGames.php` | a player's kept games, as they may see them |
| `src/Controller/PuzzleChessCopyController.php`, `templates/puzzle_chess/copy.html.twig`, `assets/puzzle_chess_copy.js` | the page without a signal |

Tests: `PuzzleChessScriptTest` (rules, clock, words, storage), `PuzzleChessTest` (switch, and the whole game on the real page),
`PuzzleChessStandingTest` (the rules in PHP against the script's), `SavePuzzleChessGameControllerTest`, `PuzzleChessGameHandlersTest`,
`GetPuzzleChessGamesTest`, `PuzzleChessReadersCoverageTest`.

## The list

One format for the phone, the saved game and two phones. **Everything shown is worked out from it**; no total, winner or number of
pieces is stored beside it.

```json
{
  "v": 1, "id": "uuid v7, made at Play", "startedAtMs": 1767190000000, "puzzleId": null, "startedBy": null,
  "sides": [
    { "people": [ { "playerId": null, "name": "Anna" } ], "limitMs": null },
    { "people": [], "limitMs": 600000 }
  ],
  "entries": [
    { "step": 0, "by": null, "atMs": 1767190000000, "type": "start", "side": 0 },
    { "step": 1, "by": null, "atMs": 1767190014200, "type": "turn", "side": 0, "tookMs": 14200 },
    { "step": 2, "by": null, "atMs": 1767190020200, "type": "pause", "tookMs": 6000 },
    { "step": 3, "by": null, "atMs": 1767190031000, "type": "back", "of": 1 }
  ]
}
```

Side 0 is the lower or left half, blue; side 1 the upper or right one, amber. `by` = whose phone wrote it, `null` with one phone.
`startedBy` = the player signed in at "Play": another account on the same phone does not see that game, somebody signed out does.

| Entry | Allowed | Means |
|---|---|---|
| `start` | ready | `side` begins |
| `turn` | running | piece in: + 1 piece, the other side is on turn |
| `pause` / `go` | running / paused | both clocks stand / the same side goes on |
| `back` | paused | the turn `of` never happened: its piece goes, the time since belongs to the side that was really on turn |
| `finish` | paused | all pieces in, + 1 piece for the side on turn |
| `out` | running with a limit | `tookMs` = exactly what was left; the other side wins |
| `nolimit` | out | they play on, the winner stays |
| `drop`, `alone` | not over | for two phones |

- **The list only grows.** "Take back the last tap" is an entry too, never a deletion.
- **Times are sums of `tookMs`**, never differences of moments: a phone clock that is changed breaks nothing. `atMs` is for the day and
  for a page that is loaded again.
- A tap that does not count (the half that waits, a double tap) is not written. A turn or a pause at zero or later is written as `out`.
- **Who wins:** `out` decides first. Then less time, by the seconds people read (added up, then rounded down): the same shown time is a
  tie, so nobody wins "by 0:00". The lead is the difference of the two shown times.

## Who plays

Two names, both may stay empty. Whoever is signed in stands on the blue side by name, and that name is their account.

**The people one puzzles with** open under a name at the first touch of it, for whoever is signed in: face, name, "3× together", five at a time, less
with every letter. A name that stands there already hides nobody: whoever is tapped takes its place. A tap puts that account on that side, and only so does "Our games" have a score "3 : 2" and the other one the game, too.

- **Who is offered** is the stopwatch's "Who is solving with you?" (`StopwatchPeopleSuggestions`), so a block, an archived pair and the order are the
  same. Without teams (a side is one field here) and without the search. A player whose profile is hidden from the reader is left out: the game
  needs the id, and that is never printed for them. "Others can start a stopwatch with me" is about a message, and here nobody gets one.
- **Nothing waits for it.** The list has an address of its own (`puzzle_chess_people`), asked when a name is touched. Without an answer there is no
  list. A guest's page and the copy without a signal do not know it at all.
- **The account belongs to the tapped name:** the first letter typed after it makes it a typed name again. One account stands on one side.
- "Which one are you?" offers only a side without an account: nobody says "that was me" about somebody else's.
- **Two accounts, and neither is the reader's:** such a game cannot be saved (`not_theirs`), because it would stand with two people by somebody who did
  not play, and only the people who played may read a game. So a quiet line under the names says it before the game, not only at "Save". Nobody is
  stopped: "Play" plays. It goes as soon as one side is the reader or a typed name, and a screen reader says it when it appears.

Scripts: `puzzle_chess_people_controller.js` (the list), `puzzle_chess_controller.js` (`data-player-id` of a field). Test: `PuzzleChessTest` with
`tests/puzzle-chess-people-harness.mjs`.

## How a turn is measured

Both `performance.now()` and `Date.now()` are read first thing at a tap. Awake all the time (no gap over 2 seconds between two
pictures): the first one. Slept or hidden: the longer of the two. Loaded again: `Date.now()` less the last entry's `atMs`, never under 0.
**No tap for more than 12 hours:** the phone was put away. That time is not added; the game waits, paused, where it stood at the last tap
(a `pause` with `tookMs` 0).

## On the phone

- `localStorage` `puzzle-chess-game`: one game, written in the same breath as the tap, before the screen changes. The page opens straight
  into it (`is-opening` in the first paint, so that "Who plays" is never seen for a moment).
- A private window or a full storage stops nothing: the game goes on without being kept.
- What does not add up, or has another `v`, is not opened and not thrown away: "it cannot be opened", with Delete.
- `puzzle-chess-seats`: "Side by side" or "Opposite", of the device and not of a game.

## The game's screen

- **A tap counts when the finger touches** (`pointerdown`), so two hands at once work. The `click` after it is ignored; one without a
  finger (keyboard, screen reader) counts.
- The strip in the middle takes no taps round its button. What has just appeared under a finger is not pressed by it (half a second, and
  the finger has to come down after it was there).
- **The one button stops both clocks from the moment it is touched.** The window turns to whoever is on turn.
- Side by side the window lies under both times, 24 px above the halves' lower edge; where it would cover them, in the middle.
- Words shrink until they fit, never under 14 px (pixels, a `rem` grows with the letters of a browser); then the pieces and seconds go. They are never cut (a name has two lines).
- Whose turn it is: the filled half, thick numbers, the words. The colour is never alone; blue has a circle, amber a triangle.
- Blue carries white words, amber always the dark ones: `$chess-blue…`, `$chess-amber…` (`_variables.scss`), for this page only.
- Above and below with the upper half turned round; wider than high: left and right. "Side by side" turns nothing round.
- Space ends the turn, Escape stops the clocks, also the Escape that leaves the browser's whole screen.
- **Nothing from elsewhere over the halves:** the rest of the page is hidden while the game is there, messages and windows with it, no announcement is
  shown on this route (`ResolveAnnouncementModal`).
- The screen stays on while a clock runs: `assets/online/wake_lock.js`, no second script.
- Nobody "loses", there is no "rival": "Anna wins by 0:34!" and "Only 0:34 more. Well played!".

## Back

- In the apps the arrow in the bar belongs to the app. The page asks for it with the bridge component `leave-guard` while a clock runs: Back
  stops the clocks, the next one leaves. The game stays on the phone.
- In a browser Back leaves the page and the clock goes on, as after a reload; opened again, the game is there. It is not held with an entry of
  our own in the history.
- No `<dialog>` and no Bootstrap window in the game: `open_overlays.js` would close it on Back and leave the clocks standing without it.

## Without a signal

On the website the page opens without a signal too, once somebody has opened it with one. The service worker (`public/service-worker.js`,
the same way as the referees' live entry) keeps **a copy without a person**: `puzzle_chess_copy`, one address per language, no session, no
cookie, an empty name field. The real page is never stored.

- **Stored** each time the page is opened with a signal (`assets/puzzle_chess/offline_copy.js`): first every file the copy lists, then the
  copy. One set: an old copy keeps its files and is shown until the new one is there whole.
- **Shown** only for the six addresses of the page, when the network fails or says nothing for 4 seconds.
- **There only while `PUZZLE_CHESS` is `everybody`**, because the copy cannot ask who is looking. A 404 of the page or of the copy throws the
  stored one away. A visit through Turbo does not go through the service worker; the page loaded as a whole does.
- `templates/puzzle_chess/_page.html.twig` is the page and the copy, `is_copy` the difference. The copy's script is an entry of its own
  (`assets/puzzle_chess_copy.js`): the same controller and modules in one file, because a lazy file would be missing.
- `CACHE_VERSION` stays as it is.
- The copy does not know who is signed in: it shows any game kept on this phone, and a game begun there belongs to nobody (`startedBy` null).
- The apps run no service worker: without a signal they show their own screen "no connection".

Tests: `ServiceWorkerPuzzleChessCopyTest`, `PuzzleChessCopyTest`.

## The apps' whole screen

**Android: yes** (`NativePathConfiguration::ANDROID_FULL_SCREEN_ROUTES`), in every installed app: they all read the server's list. The bar has only
the way out, and that and the system's Back ask the page first (`leave-guard`). The page ends above the phone's own buttons (`is-whole-screen`;
`is-over-bar` for a WebView before 144, which does not say how high they are, as in the picture editor). Tried on a phone on 1 January 2027: the halves, "Play", Back and the ✕ are right.

- **A window of such a page needs the room as well.** It lies on the edge of the screen and not in the page, so "Done" stood under the phone's
  buttons and a tap on it left the app. The page's script puts `windows-over-bar` on the body (`_window.scss`): every window has the room, also
  one that is opened in the site's frame. The next page has a body of its own and looks as always.
- The strip under the lower half stays empty. With gestures the phone's own line is lower than three buttons, and an old WebView does not say
  which of the two it is: a strip nobody can tap is better than a half under the buttons.

**iPhone: not yet**, there it is an ordinary screen of the app, with its bars. A page over the whole screen is alone in its stack:
`LeaveGuardComponent.swift` holds Back only with a screen below, and the ✕ (`ModalClose.swift`) leaves without asking. The clocks would run on.
So it waits for a ✕ that asks, and then only apps that have it may get the entry, because an older one cannot be repaired:

- The list cannot tell them apart: the apps fetch it without our user agent, and the answer is one per platform, built once per release and
  cached for everybody (`NativeConfigurationCache`).
- The pages can. Links to the game carry a mark in the address from that version on, and the iPhone's list opens only the marked address over the
  whole screen (as `NativePathConfiguration::AFTER_FORM`). The other way is a second list, `ios_v2.json`, that the new app asks for.

## The saved game

`puzzle_chess_game` has the taps and the limits as the phone sent them (`record`), the winner and both times worked out of them once, the puzzle and
who kept it. `puzzle_chess_player` has the people, up to 15: an account or a typed name. A side with nobody is one row without either, and "another
puzzler" is words of the page, never stored.

**The rules stand twice**, in `game.js` and in `PuzzleChessStanding`, because the server believes no result it did not work out. Both tests read
`tests/puzzle-chess-games.json`, and 600 random games (the same ones every time) go through both. Change one, add a game there, change the other.

**`POST /api/puzzle-chess`** takes the game as it lies on the phone, whole:

| Answer | Means |
|---|---|
| 200, `puzzleLeftOut` | kept, also when it was kept before. `puzzleLeftOut`: without its puzzle, which is gone or a secret for this player |
| 409 | another game has this id. Nothing else is said about it |
| 422, `reason` | it can never be kept as it is: not over, a tap that cannot be, older than 30 days, longer than the database can count (24 days) |
| 429, or the way to the sign-in | later. The game stays on the phone. `fetch` follows that way and ends with a page and 200, so the phone believes `ok: true` alone |
| 404 | `PUZZLE_CHESS` is off for them, asked before the sign-in |

- The same game = the same player, limits and taps. Names and the puzzle are not compared, they may have changed here since. Compared before the
  game's age, so a phone that lay in a drawer still gets its answer.
- How long they played comes from the taps alone. The phone's clock says only which day it was, and a day in the future is held at now.
- An account deleted since the game stays as the name the phone had for it.

**Who reads it:** the people who played, nobody else, and a stranger gets the same 404 for a game and for none. Nothing of it is in the feed, a
profile, statistics, records, the rating, a recap, an e-mail, the search or the API (`PuzzleChessReadersCoverageTest` lists the readers). A private
player and somebody the reader blocked have no name and no id there; oneself is always there by name. A secret puzzle is asked per reader.

**Who goes:** whoever kept a game deletes it for everybody; the others leave it ("Remove from my games") and stay as a name, a private player without
one. A deleted account does the same. Without anybody who has an account the game goes. A merged puzzle takes its games along, the revert brings them back.
A name is found and deleted for good through the internal API (`internal-api.md` "A person's name"); it cannot be hidden there, only its people read it.

**"Add the puzzle to our solved ones"** (`AddChessPuzzleToSolved`) makes one result without a time for everybody who played, by whoever taps first,
through the add form's own `AddPuzzleTracking`. Once per game; the result deleted, again. Typed names lose a comma and a "#" at the start on this way,
there they would mean two people and an account. Not for a game with nobody else to write down: a pair's result needs a second person. Not while the
puzzle is a secret (again), without saying why. Two typed
names that are the same fall together there, as in the form. Everybody with an account gets the usual bell row ("added a time with you").

**A block between whoever saves and somebody else, either way,** keeps that account out: saved with a block, they are the name the phone had for them;
blocked since, they are a guest in the result, and a private player is left out of it. They are not in the result, get no bell row about it, and nobody is told why
(the rule of an import, `data-import/people.md`; stricter than the add form, where somebody types a code on purpose).

**"Which puzzle was it?"** (`ChooseChessPuzzle`) is asked after the game, because "Play" asks for no puzzle. One field across every brand, as on the
stopwatch, with a button: a game keeps its puzzle for good, so a tap on the wrong one must not be enough.

### From the finish to the server

"Save" stands beside "Play again" for everybody. The game stays where it is on the phone, marked `isWaiting`, and the page forgets it only after
`ok: true` (`send_game.js`). What is still missing is asked in the window over the halves, one face at a time:

| Face | When |
|---|---|
| `guest` | nobody is signed in: an account or the sign-in, both lead back here and the game then goes on its way by itself |
| `who` | none of the names is the account: "Which one are you?". Saving needs the reader among the people |
| `later` | no answer, no signal, or the session is over. Sent again by hand, when the signal is back and when the page opens. The copy without a signal, and a page whose session is over, load the page anew for it: only a new page knows who is signed in |
| `refused` | 409 and 422. The game stays on the screen until it is closed, and is not sent again |
| `waits` | the next game or the × would throw it away: there is room for one on the phone |

- "Not now" means it no longer waits: the × closes it unasked from then on. "Save" stays in the strip as long as the finish is on the screen.
- The × also asks about a finished game nobody has decided about, and "Keep it" saves it. "Play again" does not: it stands beside "Save".
- A game another account on this phone has not saved yet is not shown, so "Play" asks about it (the site's own question, on a button
  of its own: the question itself stays out of the script, which the copy without a signal loads too).
- A finished game older than 30 days goes without a word: the server would not take it. An unfinished one stays.

### The pages

`puzzle_chess_kept_games` ("Our games") and `puzzle_chess_kept_game`, with `_puzzle`, `_solved`, `_delete` and `_leave` below it. Not named
`puzzle_chess_game`, which is the table and its guard (`PuzzleChessReadersCoverageTest`). 404 while the switch is off, asked before the sign-in.
Ordinary pages in both apps, only the game itself lies over the whole screen on Android.

- **The score "3 : 2"** counts games one against one with an account the reader may see. Two typed names may be two people, "another puzzler" says
  nothing about who it was, and a tie counts for nobody.
- **Nothing on "Our games" grows with the games:** 20 of them and "Show more" (`GetPuzzleChessGames::page()`), the score counted in SQL over all of
  them (`scores()`), five people at once and at most 50. Only the download reads every game (`ofPlayer()`).
- **The question before deleting** says what is true for this game: gone for everybody who played, or "It cannot be brought back" when nobody else
  has it. The solved puzzle is named only when there is one.
- **"The game is saved"** is said once, right after saving: the line goes with the puzzle.
- **A game stands once in Back.** Saving opens it with `?saved=1`, and "Which puzzle was it?" and "Add the puzzle to our solved ones" keep that in
  their address. Both apps go back by themselves when a form leads to the page under it, but another query is another page to them: the game lay
  over itself, three times after both forms. The forms have `data-turbo-action="replace"`, also the two that delete or leave, so Back never
  opens a game that is gone. The link to "Which puzzle was it?" replaces nothing: Back from it has to lead to the game, and in the apps there is no
  other way back. In a browser one Back after choosing the puzzle therefore still shows the same game.
- **"Another puzzler"** has a capital where it begins a heading or a line (`_words.html.twig`), never in the middle. A name is not touched.
- **Who sees it** has three sentences: "Only you" (everybody else is a typed name), "Only you and Tom" (one account with a name), else "Only the
  people who played" - a person without a name may be a private one, and the page does not tell.
- "By 0:34" is the difference of the seconds people read, as on the halves. Not said when the time was up: less time left decided then.

**In the player's own download** the games are a list after the results (`data-export.md` "Puzzle chess"). Our own
`.xlsx` brought back into the data import: their sheet is known and left out (`KnownExportLayout`), it would pass for puzzles they own.
