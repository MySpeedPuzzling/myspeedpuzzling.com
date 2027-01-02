# Stopwatch: names, the puzzle, several puzzles at once

The player's own stopwatch (`/stopwatch`, `/puzzle-stopwatch/{puzzleId}`, `templates/stopwatch.html.twig`,
`stopwatch_controller.js`). Competition rounds have their own stopwatch (`round_stopwatch`), not this one.

## Decisions (Jan, 2026-12-18)

Many puzzlers work on several puzzles side by side and leave a stopwatch stopped for days. Before this, the rename
pencil was hidden in a corner (8 of ~2,900 stopped stopwatches had a name) and a puzzle could only be attached at the
start (from the puzzle's page) or at Finish.

- **Every stopwatch has a title**: its own name, else its puzzle's name, else "Stopwatch · <day it started>". A tap on
  the title renames it (Enter saves, Escape cancels; empty = back to the puzzle's name or the day).
- **Which puzzle**: picked, changed or taken off any time before the time is saved - running or stopped, never
  finished (`Stopwatch::assignPuzzle()`, `AssignStopwatchPuzzle`, `POST /api/stopwatch/{id}/puzzle`
  `{"puzzleId": "…" | null}`; only the owner, a secret puzzle only for its organisers like at Start). Finish already takes
  the puzzle into the add form. A puzzle not in the database is not made here: the player names the stopwatch and adds
  the puzzle at Finish, as before.
- **While running the screen stays compact**: the time first, the members' rank and milestone bar; "Which puzzle?" is one
  small link under the title. After Stop, a quiet line (dark words, coral icon) "Which puzzle is this? ›" under the title - no pop-up.
  A bigger redesign of the running screen comes later.
- **Nothing moves under the thumb** (review item 01, Jan 2026-12-18): the block above the clock is always there and
  always 4rem (`.stopwatch-header`) - before Start it shows the title the stopwatch will have (no pencil: `is-fresh`)
  or the puzzle's picture and name (the puzzle page's own banner is gone); Start, Stop, Continue and renaming change
  only what is inside it. The rename field is exactly as tall as the title line. Walked: card top and Start / Stop /
  "Add time" at the same pixel in every state, on a puzzle's page too. The second line keeps its height whatever it
  holds; "· Change" never shortens - only the puzzle's words do (item 05).
- **"Display always on" says what the player wants**, not what the browser holds just now (`ScreenWakeLock`, the online
  competitions' own): every browser takes the screen lock from a hidden page, so after the phone was locked or another tab was
  open it is asked for again and the switch stays on all the time. Start and Continue ask for it, Stop lets it go (the switch
  goes off, as ever). Switched off by the player it stays off through Stop, Continue and Back, until it is switched on. Lost
  while the page is in sight it is asked for once more (a frozen iPhone page hears "visible" before it hears of the lost lock);
  refused, or lost again without having been away: off, never a false "on". Safari may refuse without a tap, and choosing the puzzle
  loads the page again: the next tap anywhere on the page asks. Pinned in `tests/live-card-harness.mjs`.
- **With large letters, and on the narrowest phones (up to 328 px)** the block is as tall as its words, but still one height
  before Start, running and stopped: what a state hides keeps its place there (`visibility`), so the clock and its button
  stand still. Brand and pieces stay whole, "Change" takes a line of its own when there is no room. With large letters only:
  the title takes up to three lines (the rename field lies over it) and the big buttons have less room at their sides, so no
  word breaks. On every screen the digits
  are never wider than the card (`cqi`): a browser's own letter size makes the rem in their size grow past the screen, and the
  first and last digit were cut off.
- **A large clock where there is room, in the apps** (2027-01-01, for an iPad on the table, read from across it): from 744 px the clock goes over the
  whole page, Start, Stop, Add and Continue grow with it (`.stopwatch-page--clock`, `_stopwatch.scss`). The width of the window decides, never
  the device, so an Android tablet has it too; not in a window lower than 500 px, whose own rule is older. The digits are as wide as the card
  allows and never higher than a third of the window: on its side an iPad shows Start, and after Stop all three buttons, without
  scrolling (there Add and Continue stand beside each other as long as their words fit). **With large letters** the clock keeps its size and
  its room at the sides, the words of the big buttons grow only once the player's letters are larger than they, and where the height is
  short the clock gives way, so that on a mini on its side all three buttons are in sight at 200 % too (`--stopwatch-around`: what stands
  above and below the digits). It is never another size running than stopped. Upright a mini has room for 1.4 times the old size, on their sides the iPads for
  about twice. **Each their own time** has a lower limit for the height (`--party`), the same from the code to the end: under the clock
  stand the code and later the others, and the clock must not grow at the start. The list of others, the code and the shelf keep the width of
  a list. The website in a browser has the clock of before, at every width.
- **The picker** is the site's puzzle search (name, brand code, EAN; a scanner's digits + Enter pick the one
  result), the results in the dialog right under the field (item 04): a phone's web a tall sheet
  (`modal-sheet-sm-down`, the site's `data-modal-sheet`: 12px of the page above it) so the first results fit
  above the keyboard (walked in the iOS simulator's Safari with the on-screen keyboard: field at the top, results under
  it, above the keyboard, no pan; about three results show before the list scrolls - Tom Select's 200px list); the iOS
  app its own bottom sheet (`_native-app.scss` sizes modals above the keyboard - no class of ours over it); the Android
  app Material's full-screen dialog (× then the title, system Back closes it through `native_overlay_controller.js`); a
  desktop the centred dialog. **Not walked inside the apps yet** (`docs/TODO.md`) - `stopwatch_puzzle_search_controller.js` on `puzzle_search_autocomplete`. After a pick the page reloads
  itself (Turbo replace) so the picture, rank and milestones are there; a running stopwatch goes on from the server's laps.
- **Not in the database yet? Name the stopwatch** (under the search): the stopwatch goes on without a puzzle, called by
  the player's own name, and the puzzle is added in the save form. One tap closes the picker and opens the name field
  (`nameInstead()`: Bootstrap drops its focus trap at `hide()`, the picker was opened from code so no button takes the
  focus back, and the focus inside the tap raises the iOS keyboard).
- **The shelf** ("Your other stopwatches"): every other stopwatch not saved yet - picture (the placeholder for a puzzle
  without one, a piece for no puzzle), title (2 lines), time on its own line, "Running" as a green dot + dark green
  word or when last worked on; round 44px **Continue** in one tap, or **Stop** on a running row (item 02: stops at the
  tap, offline too, through the same path as the dialog - `_pauseRowAt()`); a grey trash "Delete “X”" (red only in its
  question); every row button named after its stopwatch. "+ New stopwatch" is the list's last row; running first, then by last activity (`GetStopwatch::allForPlayer()`).
  Untouched for 30 days folds under "Older (N)". "New stopwatch" (`?new=1`) shows a fresh stopwatch even while another
  runs; so does another puzzle's Start (`/puzzle-stopwatch/{id}` redirects only to a stopwatch running for that puzzle).
- **Another stopwatch running**: Start, Continue (button, Space/Enter or a shelf row) asks "“X” is still running" and
  names what goes on ("Stop it at this moment and continue “Y”" / "… start the new one") - *Stop and continue* (or
  *Stop and start*) / *Keep both running* (*Keep them all running*) / Cancel - **only** when another one runs. Each paused stopwatch saves what
  it showed at the answer's tap (below).

## Precise and offline (Jan, 2026-12-18: "critical is reliability")

The rule: **the moment of the tap is the time**, and the screen never waits for the network.

- Every Start / Stop / Continue reads the clock as its first statement and changes the screen at once
  (`stopwatch_controller.js`). Start used to wait for the server's answer before counting (a visible lag; offline it
  did nothing): the page now makes the stopwatch's id itself (UUIDv7) and counts from the tap, offline too.
- **The outbox** (`assets/stopwatch_sync.js`, localStorage `stopwatch-outbox`): every tap is stored first, then sent;
  one at a time, in order; removed only when the server answered with our JSON (a redirect to sign-in is never "sent");
  a failure keeps it first with everything after it and tries again after 1, 2, 5, 10, 30, 60 s (60 s from then on),
  at once when the phone is back online, shown again, or on "Try now"; a request has 15 s. A 4xx is dropped (the
  stopwatch is gone) and the page says one change was not taken. Any page sends what waits (`app.js`, only when the
  key exists). The old queue (`stopwatch-queue`, which lost every tap after a failed one and cleared itself before
  sending) moves in once.
- **Sent twice changes nothing**: Start carries its id (same owner = no-op, another player's = 409); Stop and
  Continue carry `lap` (the laps at the tap) and the server skips one whose lap is gone (`StopStopwatchHandler`,
  `ResumeStopwatchHandler`). Stop carries what it showed (`shownTotalMs`), Start / Continue when they were tapped
  (`tappedMsAgo`, counted when sent, a day at most) - a tap sent an hour later saves the tap's moment. The server
  counts back from when it handles the request, so a Start / Continue is stored late by the request's own travel time
  (tens of ms; the walk on a slow local server: 4-6 s). Nothing the player sees moves: this phone goes on from its
  anchor, and the Stop stores the total that was shown, so the saved time is exact; only another device would show a
  running stopwatch that much behind until it is stopped.
- **No jump on a reload**: the page keeps what it showed per stopwatch (`stopwatch-anchors`); loaded again with the
  same laps and status on the server it goes on from exactly that (not from the server's moment moved by the page's own
  delay); taps still waiting are applied on top (`applyPending`, the server's lap rule). A page rendered just before
  this phone's last tap reached the server (a row's Continue opens the page while its tap is on the way - found in the
  walk: the page said "paused" while the server ran) is exactly one tap behind the anchor: the anchor wins for 30 s
  (`isOneTapAhead`); another device's change never looks like that. Picking the puzzle reloads the
  page without the digits moving; a row's Continue opens that stopwatch already running from the tap.
- **"X is still running"**: the answer's tap is the moment - the other stops and this one starts at the same instant,
  read when the button is tapped (not when the dialog has faded). Without another stopwatch running nothing is asked
  and the tap's path is the same as before. A row is paused with what it showed at that instant (its laps from the
  page + the phone's clock), never "when the server hears of it". A running row counts on once a second (its own
  timer, apart from the main clock's frames).
- **The status line** under the buttons: nothing while taps go through (shown only after 1.5 s or a failure - no
  blip), "You're offline… saved on this device" (the apps say "phone"), "Not sent yet - next try in N s · Try now", "Saved" for 2.5 s once a
  delayed tap went through (`_savedUntil`: the outbox tells twice at the end of a send). Screen readers hear each
  change once from a hidden live region (`syncAnnounce`): "Not sent yet.", then "Saved" - never the countdown or each
  retry. "Try now" is a pill with a 44px tap area; the line is `$gray-700`, "Saved" dark green (item 07). "Completed! Add time" sends what waits first (the add form reads the server's time); offline it says
  the time is safe and needs the connection. A row's Continue and the puzzle picker need the server: offline they say so.
- Reset asks first everywhere: the site's question on the web, the system's box in the apps (`assets/question.js`).
- Also closed: Stop / Continue / rename of somebody else's stopwatch (only reset checked the owner) answer 404.
- **Who may**: `StopwatchUsers::isUsedBy()` (name it, say which puzzle, save its result; the read side asks `GetStopwatch::usedBy()`) and
  `Stopwatch::isOwnedBy()` (everything else: back to 0:00, delete, its list). Two people only with one clock on several phones ("The same
  clock"). In doubt ask `isOwnedBy()`: a forgotten place is then closed, not open. `StopwatchAccessTest` pins every address for owner,
  somebody else and nobody, `SharedStopwatchControllersTest` those that who joined may use.
- **One that never ran** (`not_started`, no lap): nothing makes one yet. The queries return it, last in the list; Start
  with its id starts it at the tap's moment (any other repeated Start changes nothing); it has no time to save (404).
- **A deleted puzzle** leaves the stopwatch and its time (`ON DELETE SET NULL`); a merge moves it to the kept puzzle.
- Not done: a reload while offline shows the site's offline page (the stopwatch page is not kept offline by the service
  worker) - the taps are safe in the outbox and sent when the page is opened again online.

## Still running

"Your stopwatch passed 12 hours. Still puzzling?" - a line in the bell and a push with a switch of its own
(`PushCategory::StopwatchRunning`, on by default). `myspeedpuzzling:send-reminders`, every five minutes, `GetForgottenStopwatches`:

- **Running for 12 hours without a pause**, told once per stopwatch. A paused one is never told.
- **Nobody is woken up**: between 8 and 22 by the player's own clock (`player.timezone`). When we do not know it: 24 hours after
  the start, the time of day at which they pressed Start.
- **Only up to 30 hours after the start.** Those forgotten weeks ago, before this was built, are never told.
- Named by the player's own name of it, never by its puzzle (it may be secret). The tap opens the stopwatch.
- A line nobody opened is marked read once the stopwatch is paused or saved. It goes with the stopwatch when that is deleted.

## The join address

`https://myspeedpuzzling.com/s/<32 lower-case hex characters>` (route `stopwatch_join`, one address for all languages) is what the QR
code of a stopwatch with a clock for each leads to ("Joining" below). A code is a secret (whoever has it may join): redacted in the
logs and in Sentry (`OnlineTokenRedactor`), never cached, no Google Analytics (`PrivateAddress`), no referrer to other sites. The GET
changes nothing.

**In the apps:** a scanned code opens in the app, tab Add (`NativeAppLinks`): on the iPhone in every version, on Android from 1.6.0
(its list of links is part of the app); an older Android app leaves it to the browser. A long press on such a link offers no menu.

## On the lock screen (apps 1.6.0)

The running or just stopped stopwatch as a card on the phone's lock screen, with the player's own best time for the puzzle: the page tells the app after
every change, and does what was tapped on the card or said to the phone, with the moment of that tap. The contract, the cases and what is where:
docs/features/mobile-apps/lock-screen.md. For the stopwatch page two things matter: the tap, the outbox and the screen come first (the page only says
`stopwatch:changed`), and a stopwatch is started or continued in one place, whoever asks for it. A change made on another device reaches the
card by a push (docs/features/mobile-apps/push-notifications.md "Lock screen cards"), once `LIVE_CARD_PUSHES` is on.

## Pins

`RemindOfRunningStopwatchesTest` (still running), `StopwatchTest` (assign while running/stopped, refused when finished), `ApiStopwatchControllersTest` (assign, take off,
somebody else's = 404, invalid id = 400), `GetStopwatchTest` (picture/brand/first start, last activity),
`StopwatchControllerTest::testTitlePuzzleRowAndShelf` / `testNewStopwatchWhileAnotherRuns` (steady block, row Stop and
labels, the live region, web "device" / app "phone", sheet on the web / full-screen dialog in the Android app), `StopwatchSyncScriptTest`
(node harness `tests/stopwatch-sync-harness.mjs`: order after a flaky reconnect, nothing lost, redirect never sent,
backoff, timeout, duplicates, reload without a jump, a page one tap behind, the switch at the answer), `ApiStopwatchControllersTest` (Start
with the page's id twice = one stopwatch, 409 for another player, a lost Stop/Continue sent again skipped, owner checks).

## Together

A stopwatch for several people is there for everybody since 2027-01-01 (switch `STOPWATCH_TOGETHER`):

- **The list** (`stopwatch_person`): a player or a guest by name, in the order they were added. The owner has no row. It is read exactly
  as the add form reads its people (`PuzzlersGrouping`: "#CODE", a name, "Anna, Ben" are two), and as many
  (`PuzzlersGrouping::MOST_CO_PUZZLERS`), because it becomes the people of the result. Goes with the stopwatch; a deleted account
  leaves it.
- **Prepared** = `not_started` with people: `PrepareStopwatch`. The window makes the id, a second tap finds the same one.
- **Added and taken off** any time before the result is saved, by the owner (`AddStopwatchPeople`, `RemoveStopwatchPerson`).
- **A player taken off keeps a row that no list shows** (`gone_at`, `removed_by_owner`), a guest's is deleted. Once people can join by
  a code it is what keeps somebody out whom the owner took out. Adding them again clears it, and "Back to 0:00" takes it along. Their
  place is free at once. Every statement on the table says what it does with these rows (`StopwatchPeopleGoneCoverageTest`).
- **A list is not always a group.** Whoever reads it asks `StopwatchKind::isOneResult()` (or `StopwatchDetail::isSoloTime()`) before
  anything that is true of a pair or team only: the people in the save form, no rank and no best time. `StopwatchPeopleAreAGroupCoverageTest`.
- **One without people costs nothing more**, page or tap: `StopwatchQueryBudgetTest` pins its statements.
- **Back to 0:00** (`SetStopwatchBackToZero`, `POST /api/stopwatch/{id}/back-to-zero` `{"newStopwatchId": "…"}`): a new stopwatch that
  never ran, with the same puzzle, name and people. A new id, so a tap of the old one still in the outbox changes nothing.
- **Two windows** (`StopwatchPeopleWindow`, `templates/stopwatch_people/`): "Who is solving with you?" with the teams and people the
  add form's picker offers (`StopwatchPeopleSuggestions`; a pair is its one person, nothing archived) and the players' search
  (`stopwatch_people_controller.js`), and "Who is solving" with a × for everybody but the player. On a phone the found rows stand over the
  keyboard (`docs/design-system/windows.md` "A list over the keyboard"), and "… is not added yet" comes only for a press of the button.
- **Who sees what:** only the owner sees the list, who joins sees how many they are. A private player is their code, hat and glasses; a blocked one is not offered. Who
  was on the list before a block stays there: the owner put them there, and a result being edited keeps them too.

On the stopwatch's page (`stopwatch.html.twig`, `stopwatch_people/_row.html.twig`), all of it only with the switch on or people in the list:

- **Before Start** the puzzle can be chosen and changed. Nothing is saved by looking around: without a stopwatch the pick opens the page
  of a stopwatch on that puzzle. Adding people is what prepares one.
- **One row under the clock** in every state: "Solving with somebody? Add people", or who it is with and when it was started,
  continued or stopped. The script writes the time in the device's own zone. The clock and its button stay where they are.
- **No name is cut** in the row and in the list (`_with.html.twig`, `names_fit_controller.js`): two lines, then "With Eva, Tom and 3 more".
  The server writes every shorter text, the script only measures which one fits. Four lines with large letters.
- **Start takes the prepared one's own id**, so it stays one stopwatch with its people. The request is the same as from any Start.
- **The window needs a stopwatch the server knows:** a tap on the row sends what waits in the outbox first; offline it says so.
- **"Back to 0:00"** instead of Reset with people. It goes through the outbox like a tap, so it works offline and comes before the
  next Start. The lock screen card of the old one ends.
- **No rank, no names to catch up with, no best time** (page and lock screen card) with people: those are solo times.
- **Among the other stopwatches** a prepared one says "Prepared" and has "Open", never a start of its own. It stands by when it was
  prepared (read from its id) and folds under "Older" after 30 days like the others.
- **The save form** opens with the people filled in, each can be taken out there. Its handlers know nothing of the list.
- **The saved result** names the others with an account, who find it under the bell. A guest has no profile it could count for. The
  names are those of the people right above it (a private player is "Hidden Puzzler"), and somebody who has blocked the player is named
  like everybody else: a missing name would tell of the block. A result kept back ("Don't show this result yet") is no result yet:
  it leads to the profile, not to this page, and nobody hears of it before its moment.

### Joining

`StopwatchKind::Each`: everybody puzzles for themselves on their own phone, with one common start ("Own pace" below).

- **The code** (`StopwatchJoinCode`): 32 hex characters made from a random nonce of the stopwatch and the app's secret; the database has
  the nonce and the SHA-256. Valid for 30 minutes, shown again it is the same one for another 30 (`ShowStopwatchJoinCode`). Taking a
  player out ends it, "Back to 0:00" too.
- **Before joining** (`StopwatchJoinPage`, `stopwatch_people/join.html.twig`): who starts, how many they are, the puzzle unless it is
  secret for the viewer. Whoever is on the owner's list gets it at the stopwatch's own address without a code, asked only once the
  stopwatch turned out not to be theirs, so the page of an own one waits for nothing.
- **One answer to every code that opens nothing:** never was, ran out, started more than 12 hours ago, a block between owner and viewer in
  either direction, taken out by the owner. `GetStopwatchToJoin` for the page, `JoinStopwatchHandler` again for the tap. 300 such tries in 10 minutes
  from one network, looking or joining, then good codes get the same page (`StopwatchJoinAttempts`). It is against noise, nobody
  guesses 128 random bits, and so high because a club sits behind one address: all of them may scan a code that just ran out, and the
  next one must open. Good ones do not count.
- **A tap that comes too late** (the owner deleted it, or took them off): "Join" leads to the stopwatch's address, which decides what
  they see, "Leave" to their own stopwatch. Never a bare 404.
- **"Join", "Not with me" and "Leave this stopwatch" (also in the window) replace the page in the history** (`data-turbo-action="replace"`): afterwards the code's
  address and, once they have left, the stopwatch's own send the person on, so the first Back showed the same page again (two phones, 1 January
  2027). The apps take it the same way.
- **Somebody who has joined and opens the code's address again** (scanned once more, or Back: an app asks for the address anew) gets "You are in
  already" with a button, and is never sent on by itself. The owner's own code still leads to their stopwatch.
- **Large letters:** the digits keep the card's width on every page of a stopwatch (`assets/stopwatch_text_zoom.js`), and without a puzzle
  the line of "Which puzzle?" keeps its place before the start, so the clock stands where it will run.
- **"Not with me" and "Leave this stopwatch"** (`LeaveStopwatch`): the code lets them in again. A full list takes only who is on it.
- **Names:** the owner is named also with a private profile (showing the code is their choice), without face and id. Of the others
  only the number. "Somebody you blocked is in this stopwatch" goes by the viewer's own blocks; that somebody blocked them is not said.
- **Signed out**, a good code asks to sign in and names nobody. Somebody blocked or taken out can learn from it that the code itself is
  good, never why it does not open for them. Accepted: "Sign in" on every dead code would mislead everybody else.
  A browser on Android adds one sentence: the app before 1.6.0 leaves the code to the browser, where its sign-in does not count
  (`is_android_browser()`).
- **Live** (`StopwatchNews`): the player's topic `/stopwatches/<player id>`, sent after the answer to the owner and who joined, with
  the stopwatch's id and nothing else. The page asks the server again (`stopwatch_waiting_controller.js`), also when a phone wakes up.
  From the tap on "Leave this stopwatch" it asks nothing and hears no answer any more, until that did not get through: the answer would be a
  404, and its page says "no longer there" to somebody who just left.
  One topic for each player, because the subscribe cookie is written anew by every page; only for whom the switch is on, and not on
  the pages of online events until 28 February 2027.
- **Before any page shows a code**, a condition and not a wish: the waiting page of somebody without the live topic asks by itself
  (`GET /api/stopwatch/{id}/party`, "Own pace"). While the switch says `admins`, whoever is no admin has no topic and would miss the start.
- **Joining one that runs** is possible for 12 hours after the start, also when the owner has saved their time by then
  (`StopwatchKind::canBeJoined()`; the same in SQL in `GetStopwatchToJoin`). "Back to 0:00" for everybody and deleting it end it.
- **Switched to `nobody`** no code opens anything, and who has joined stays in.

### Own pace

One start, and a time for everybody. **Everybody who joined gets an ordinary stopwatch of their own** (`StopwatchCommonStart`), only its first
lap begins at the common moment. From there on it is today's stopwatch with all that belongs to it: Stop, Continue, puzzle, save, the
reminder after 12 hours, the lock screen card. Turned down: one stopwatch with everybody's laps in it. It would be a second stopwatch
inside the first, with a save, a reminder and a card of its own.

- **The kind is chosen before the first Start** (`ChooseStopwatchKind`), never after it. Back to one result, who joined stays as a name
  and the code is over; they are told nothing by the bell until a result with them is saved.
- **The start** is the owner's tap plus `countdown_seconds` (4: "Get ready", then 3, 2, 1), added by the server, so the request is the one
  every Start sends. The laps hold a moment still to come for these seconds: a clock reads 0:00, a Stop ends at 0:00, and the card is
  told when it comes (`TellPhonesOfStopwatchChange`), or it would count from the future.
- **A secret puzzle** is on somebody's own stopwatch only if they may use it. The owner's name for the stopwatch is on nobody else's: it is
  a free text.
- **Coming later**, somebody gets the same start. Left and come back by the code, they find the clock they had.
- **Somebody without a phone in it** is stopped by the owner's ("Tom is done", `MarkStopwatchPersonDone`): the time that phone showed, kept as a
  length, because our dates keep whole seconds. The first tap counts, `null` takes it back. Joining later, their own clock begins stopped
  at that time. Who has joined is stopped by their own phone alone.
- **Going:** who leaves or is taken out keeps their clock. Who resets or deletes their own clock is off the list. The owner deletes the
  stopwatch or their account: the list is gone, everybody's clock goes on. A block between the
  owner and somebody who joined: who waits finds nothing any more and gets no clock, who puzzles keeps theirs without the list. One between two
  of the others hides only the name.
- **"Back to 0:00" for everybody** deletes the others' clocks, so it is refused (409) later than a minute after the start, and once anybody has
  stopped. The moment the server hears of it counts: one that waited on a phone without a connection would stop a table in the middle.
- **`stopwatch.countdown_seconds` on somebody's own stopwatch says that it has a common start** (`Stopwatch::hasCommonStart()`). Only then
  a tap looks for the others. Every other stopwatch costs what it did, `StopwatchQueryBudgetTest`.
- **News:** whatever changes one of these clocks is told to the others from one place (`TellOthersOfStopwatchChange`), still with the
  stopwatch's id and nothing else.
- **`GET /api/stopwatch/{id}/party`** answers the stopwatch, the start, the asker's own clock, the server's time and a mark that changes with the list. No
  names, and not that somebody saved. With the live topic a page asks when it is told to, without one every few seconds, so there is one
  way for both. It costs two statements, the account and one row by its keys (`StopwatchPartyControllerTest` pins it). Who
  joined asks with their place on the list (`?person=`), which goes along when "Back to 0:00" goes on with a new stopwatch: a phone that
  slept missed the message. Not in it, taken out, deleted, never there: the same 404.
- **The list** (`GetStopwatchParty::members()`) is for the owner and who joined. It shows what the clocks stand at, never a result: a corrected
  time, a result kept back or another puzzle do not reach it. Done by time, then who still puzzles; "no time" 24 hours after the start.
- **Names in it:** a private player is another puzzler, for the owner their code as in the owner's own list. A private owner is named without
  face and profile, as before joining. Blocked by the viewer (`HiddenPlayers`) = another puzzler for the viewer; the other one is told nothing.
  A guest is the name the owner typed, and everybody who joined reads it.

#### Its pages

- **The choice** stands first in the window "Who is solving with you?" (`_kinds.html.twig`), before the first Start only: "Together" or "Each
  their own time", a line of explanation under each. Plain choice rows and no switch, so a third kind is one more row. With "Each" nobody has to be
  chosen: the button says "Show the code".
- **The code** (`StopwatchCodeController`, `stopwatch_code_controller.js`) is under the clock until the start. Showing it makes it valid, so
  that is a POST: the page sends it by itself, again after 20 minutes while somebody looks at it, and its button stays when it did not get
  through. An old token is a 422 and the sign-in page no code: both leave the button, and a tap loads the page anew. Its place has its size before it is there. Only the picture, dark on white in the dark look too: no link and no address in words,
  because a long press in the apps would share it. On a phone it is 207 px wide, so that it stands whole above the apps' tab bar at 390 x 844;
  the squares have whole dots there (`_stopwatch-people.scss`). For who comes late it is in the window behind the row, also once the owner has saved.
- **Get ready, 3, 2, 1** lies over the digits, which keep their place. There is nothing to stop until it is over, also not by a second tap or a
  key. The outbox item has `lead`, this phone's own knowledge of the four seconds; the request is that of every Start. The card on the
  lock screen is told when the clock begins, not at the tap; with the phone locked then, at the first look at the page
  (`docs/features/mobile-apps/lock-screen.md` "Rules for the cases nobody asks about").
- **The row under the clock** (`_party.html.twig`) says who is in, who is done and who still puzzles. Who stops reads the list with everybody's
  time in its place; the window "Who is solving" behind the row says "done" without a time to somebody who still puzzles, or it
  would tell them what they have to beat. No place numbers: it is no competition, only the first one reads "fastest". "Undo" stands under the
  name, so the times stay under each other; with large letters the time and the button go there too, and names keep their words whole. The
  owner's two ways (show the code, add or remove somebody) are under the list and in the window, each a finger high.
- **How it stays fresh** (`stopwatch_party_controller.js`): the same question as the waiting page (`stopwatch_party.js`), slower, every 10 s without
  the live connection and about every minute with it, because nobody waits at 0:00 for it. A new mark draws the frame again, morphed. It
  only listens: nothing that happens on another phone starts, stops or changes this clock or is told to its card. One exception, somebody set
  everybody back to 0:00: then this part is over, and the page waits for the next start.
- **"Ida is done"** (`stopwatch_person_done_controller.js`) reads the clock first and goes through an outbox of its own (`doneOutbox()`), so a tap about
  somebody else never stands in front of the player's own and, refused, never touches their clock. It waits for a Start still on its way.
  The moment of the common start stays on the element (`beganAt()`): Turbo's Back shows an old line again, and how long ago it was is old too.
- **"Started by mistake? Back to 0:00 for everybody"** is there for the owner in the first minute. It asks the server at once and is never kept
  for later: once the others puzzle, it must not reach them. Without an answer the next tap sends the same new id, so a second try is no
  second stopwatch.
- **Gone** (404): somebody who joined goes on alone with their own clock. The owner's own one is the shared one: its card hears `over` and the
  page says that it is no longer there, also on their second device.
- **Reset without a connection** leaves a fresh stopwatch of their own on the page: no countdown, no list, no "everybody" in its words
  (`_partWithTheOthers()`), or the phone would count four seconds that the server does not know.
- **Saved**, the page has no clock any more (`party_saved.html.twig`): the list, and the way to the own result. A result does not know its
  stopwatch, so the link is the newest one of that puzzle since the start (`GetResultSavedFromStopwatch`).
- **On the page of a fresh stopwatch** a row "2 of 3 are done" leads back to the list while anybody puzzles, for 24 hours
  (`GetStopwatchParty::goingOnWithout()`): one statement, there only and only with the switch on.
- **Joining a running one** the page shows the clock as it would be theirs, before "Join": it counts from the same start.
- **A session that ended** answers the question with the sign-in page, which `fetch` can follow to a page with 200. That is no "not started
  yet": the phone goes on asking, more slowly, and after the third time in a row it says so with a way to sign in, until it is answered
  again (`onSignedOut` of `stopwatch_party.js`).
- **"This stopwatch is no longer there."** is the one sentence for deleted, taken off the list, a block and never there. It must not tell which.

### The same clock

One stopwatch and one result, on several phones: anybody in it starts, stops and continues it (`StopwatchKind::Together`). Behind
`STOPWATCH_SAME_CLOCK`, for the stopwatches of admins: whoever joins one need not be an admin.

- **Nobody chooses it.** "Together" in the window is one thing. The stopwatch of one phone (`own`) becomes one of several (`together`) when
  the first other person joins, and stays that, so a stopwatch nobody joined changes in nothing. Joining is possible until the result is
  saved, also while it runs and on another day: there is one time, nobody comes too late for it. Before the start the kind can
  change and who joined stays. Somebody's own clock out of a common start ("Own pace") is never joined: it is their time beside the others'.
- **A tap names the tap it was made on** (`on`, the last one its phone knew of) and counts only when that is still the last one
  (`SharedStopwatchClock`). So it may arrive an hour later and still count at its own moment, and one made on a clock that went
  another way meanwhile changes nothing. Turned down: "the last one wins", where a Stop that waited in a phone without a signal would stop
  the others in the middle of their puzzle.
- **Two at once:** of two Stops (or two first Starts) made on the same tap within 10 seconds the earlier moment counts, whoever is heard first. Both
  looked at the same finished puzzle. Later than that they meant two different moments, and the first one heard stays.
- **The time is what the phone showed.** The moment of a Stop comes from two clocks; what stood on the screen is exact and is taken when it is within 1.5
  seconds of the server's sum. "Keep going" sends the moment of the Stop back as its own (`tappedAtMs`), so no millisecond is lost.
- **Not counted is no error:** the answer is a 200 with the clock as it is, and the phone goes by it.
- **`POST /api/stopwatch/{id}/taps`** `{"id", "on", "action": "start|stop|continue", "atMs", "shownTotalMs"}` (`agoMs` in the place of `atMs` from a phone that has
  never heard the server's clock) and **`GET /api/stopwatch/{id}/clock`** answer the same clock: status, laps, time, the last tap, whose it was
  and how late it came, the server's time, and a mark that changes with its name, its puzzle and its people. No names: `tappedBy` is the id of a row on the list, or
  `owner`. `?person=` leads on after "Back to 0:00" as in `/party`. Two statements, pinned.
- **Who is not in it gets a 404**, whatever the reason: never joined, left, taken out, a block with the owner in either direction also after joining.
  Who joined can also name it, choose the puzzle and save. "Back to 0:00", deleting it and the list are the owner's alone.
- **The switch is asked only for joining** (`StopwatchSameClock`), and for the owner: whoever scans an admin's code may join. Switched off,
  nobody new comes in and who is in it goes on until it is saved.
- **The owner's page from before somebody joined** sends the Start, Stop and Continue of one phone. They are written as taps (`StopwatchOldPage`); what does not
  fit is left out and answered as done, or the phone would send it for ever. A Continue after somebody else's tap is left out: the owner has not seen
  what they would go on from. A Stop of it at the very moment of the first joining may be written beside the lock: the clock then stands with
  the time it showed, and the next tap of any phone counts on that.
- **Everybody hears of a tap**, also who made it, with the moment of the tap beside the stopwatch's id.
- **Nobody is rung for a name on the list.** Mostly one phone lies on the table and whoever is on its list sits there. An invitation goes out only
  when the owner asks for it (`isInviting`).
- **Saving:** anybody in it opens the form, with the others filled in. The result is saved as from any form, after that the stopwatch is finished in a
  step of its own (`SharedStopwatchResult`, `FinishSharedStopwatch`), also when the form is sent again: the handlers that save results know only a
  player's own stopwatch and stay as they are. Whatever goes wrong in that step, the answer is the usual one, or people would save again. The first result
  stays, and whoever comes later is led to the stopwatch's page, which says whose it is. Two people who send in the same second make two results, the
  check for duplicates finds them.
- **The owner saves when somebody would be missing.** Who joined has put nobody on the list, and no page names to them whom they blocked or a private
  player. A form without these would save a wrong result, three people as a pair, and they could not add who is missing. So they get no form, also when somebody is
  added while it stands open: their page says "Anna saves the result of this stopwatch" and not why, because the reason would tell about a block or a
  private profile. One place knows it, `GetStopwatchPeople::groupWithout()` is null.
- **A deleted account** leaves the clock, without its name.
- **The phone works with the same rule** before it has an answer: `assets/stopwatch_same_clock.js`. Both are tested with
  `tests/stopwatch-same-clock.json`, the cases and sixty random games played with the rule as it was written down before the code.

#### Its page

The page of one phone with one row more to say and one question. `SharedStopwatchViews` reads what it shows, the script goes by what the server
says (`assets/stopwatch_shared_clock.js`) and keeps no anchor of its own.

- **A tap waits for nothing.** It is kept in an outbox of its own (`sharedOutbox()`, after the taps of one phone), shown, then sent. The clock on the
  screen is the newest answer with the waiting taps of this phone on top.
- **How the others' taps arrive:** the live news says "ask now", and without it every phone asks every few seconds (`createPartyAsker()`, as in "Own
  pace"). The moments are turned into the phone's own clock with the best of the last answers (`createServerClock()`), so phones with a wrong clock show the same time.
- **"Stopped by Eva, 15:31"** under the names, written by the server and then by the script. Somebody this player may not read stays out of it:
  the moment alone is said.
- **For one second after somebody else's tap** the buttons do nothing: another one has come under a finger that was on its way.
- **A Stop that came late** (10 s and more after it was made, from a phone without a signal) has taken minutes off a clock that went on. The time
  follows it at once and the page asks, in the place of the buttons, for ten minutes: "Still puzzling, keep going" or "Eva's stop is right".
  Turned down: to ask before the time changes, because then two phones at one table show two times. Asked once per Stop, also after a reload.
  A screen reader hears it, once. The tip about Space and Enter is away meanwhile, the keys answer no question.
- **Kept going, the row says no time:** "Continued by Eva". The clock goes on from the moment of the Stop, and that one beside "Continued" would read
  like a mistake. The answer says it (`keepsGoing`: the lap begins where the last one ended). An ordinary Continue has its time.
- **A Stop of this phone that did not count** is said for some seconds: "Eva stopped at 1:00:00. This device showed 1:05:00."
- **Another name, puzzle or list of people** draws the page again, not while somebody types, has a window open or reads the question.
- **On the shelf it only opens.** A wrong tap in a list would start or stop it for everybody, so no row starts, stops or deletes it, and a start of
  one's own never asks about it. "With Anna and 2 more" on the row of somebody else's.
- **Saved,** its page shows the time, who saved it and the way to the result. A hidden one is said to be there and not shown yet: everybody in it puzzled along.
- **Who has it on no phone is told quietly:** the face stays grey and the window says so. Only before the start, and only once somebody has
  joined, the row says it too ("Eva is in, Tom not yet"): then they may still be waited for. While it runs nobody is missing, mostly one
  phone lies on the table. That somebody was invited stands nowhere (see "The invitation").
- **The first who joins** turns the owner's page into this one: `stopwatch_first_join_controller.js` asks `/clock`, which answers 200 only then.
  It is there only with the switch on.
- **The card on the lock screen** hears only the taps of its own phone as such. What others did is told as `opened`, and where the clock went back,
  `over` comes first (to the card an older state is no news).
  But as long as our server pushes nothing to the cards (`LIVE_CARD_PUSHES`) this clock has none at all: on a locked phone it would count on after
  somebody else's Stop (docs/features/mobile-apps/lock-screen.md "One clock on several phones").
- **For admins** one line under the names says how long the last 20 taps of others needed (`assets/stopwatch_tap_lag.js`): until the live news
  was here and until the screen changed. One of more than 10 s (a phone without a signal) is only counted. It is for the try with two real
  phones and goes when that is done.

Tests: `SameClockForAdminsTest` (the whole way, from the list to the saved result), `SharedStopwatchScriptTest` (the real pages and the real script), `SharedStopwatchClockTest` (two phones and a server without pages),
`SharedStopwatchPagesTest`, `SharedStopwatchControllersTest`.

### The invitation

Somebody puts a player on a stopwatch where everybody has a clock, and the player hears of it: "Eva wants to puzzle with you", in the bell, as a
push and on the shelf of their own stopwatch page. All three lead to the page with "Join".

- **Who is told:** a player on the list, once `kind` = each. A name without an account is only a name. In "Together" (one phone) there is nothing
  to join, so nobody is told; changed to "Each their own time", they are. Starting, stopping and joining tell nobody anything.
- **One message per person and stopwatch, for ever** (`stopwatch_person.invited_at`). Taken off and added again, the kind changed back and
  forth or "Back to 0:00" for everybody (which moves the line in the bell to the new id) send no second one. The reason: each of these is the
  owner's to repeat as often as they like, and for the other person it would be the same news again. Added again, the row on the shelf is back.
- **A tap never waits for it.** `StopwatchInvitations::send()` puts `InviteToStopwatch` into the queue after the transaction. Its handler locks the
  stopwatch, reads the person again and only then asks every rule, so two tries of the job are one line and one push. It locks the stopwatch
  before the person, in the order of "Back to 0:00", or the two could wait for each other.
- **Silent, and the owner never learns why:** a block either way, the switch below, an audience of `STOPWATCH_TOGETHER` the receiver is not in, a
  limit. Each leaves the same rows behind, an empty `invited_at` and no notification
  (`StopwatchInvitationTest`), and nothing on the owner's pages differs (`StopwatchInvitationPagesTest`, with the switch and with a block).
- **The switch** "Others can start a stopwatch with me" (`player.allow_stopwatch_invitations`, on by default) is in Settings → Privacy → "Who can
  contact you", not with the notifications: it is about what others may do. It rules the message, not the list, and says so. A page that was open
  before the switch came cannot turn it off (`changed[]`). The phone alone: the kind "Puzzling together" of the phone notifications.
- **Limits** (`stopwatch_invitations_pair` 5 and `stopwatch_invitations_sender` 30 in a day): counted in the rate limiter's cache and not from the
  rows, or "prepare, invite, delete, again" would be endless messages to one person. A message that was stopped uses up a number too, so
  what is left tells the sender nothing.
- **The push asks again at the moment it goes out** (`PushOnNotificationCreated`): deleted, taken off, joined, blocked or switched off in between =
  none. It stands on a locked screen, so it says the owner's name and the puzzle and nothing else.
- **As long as the page it opens** (`StopwatchJoinRules`, the one place for the rule): the line in the bell goes when the page would say "no longer
  there", 12 hours after the start at the latest. Joining marks it read.
- **On the shelf** (`GetStopwatchInvitations::ofPlayer()`), on the page of a fresh stopwatch only and only with the switch on: one statement. The
  invitations stand first, the newest on top, until they are answered with "Join" or "Not with me", or for two weeks: a prepared stopwatch may
  never be started, and somebody else's forgotten plan does not stand on a person's page for ever. Its page and the line in the bell stay.
- **A private player** who invites is named, with hat and glasses and without a link: they ask themselves. **A secret puzzle** looks like no puzzle
  chosen.

### One phone stays as it is

One phone on the table is how most people use it. Until a second person joins, a stopwatch sends the same requests and saves the same result as
before several phones could share one clock, to the byte. `StopwatchOnePhoneTest` plays a whole afternoon on the real page with the real scripts
(`tests/stopwatch-one-phone-harness.mjs`), alone and with people: without a signal, with the phone in the pocket, renamed, back to 0:00, from the
list, saved. What the phone sends goes to the real server at its moment. Everything sent, kept, shown, told the lock screen, answered and stored is
compared with `tests/stopwatch-one-phone.json`, recorded before the first line of the same clock. **That file is never recorded again to make the
test pass.**
