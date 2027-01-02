---
paths:
  - "templates/stopwatch_people/**"
  - "assets/controllers/stopwatch_people_controller.js"
  - "assets/styles/_stopwatch-people.scss"
  - "src/**/*Stopwatch*"
  - "src/Controller/Stopwatch/**"
  - "templates/stopwatch.html.twig"
  - "assets/controllers/stopwatch_controller.js"
  - "assets/controllers/stopwatch_puzzle_search_controller.js"
  - "assets/stopwatch_sync.js"
  - "assets/stopwatch_same_clock.js"
  - "tests/stopwatch-sync-harness.mjs"
  - "assets/styles/components/_stopwatch.scss"
  - "docs/features/stopwatch.md"
  - "src/Services/LiveCard/**"
  - "src/**/*LiveCard*"
  - "assets/live_card_tokens.js"
  - "assets/live_card.js"
  - "assets/controllers/native_live_card_controller.js"
  - "tests/live-card-harness.mjs"
---

# Player's stopwatch

As built (2026-12-18, `docs/features/stopwatch.md`); round stopwatches (`*RoundStopwatch*`) are the competition toolkit's.

- **Title** = own name ?? puzzle's name ?? "Stopwatch · <day it started>" (`stopwatch.untitled`); a tap renames.
- **Puzzle any time before Finish**, running or stopped: `Stopwatch::assignPuzzle()` (refuses finished),
  `AssignStopwatchPuzzle` (owner only - somebody else's = `StopwatchNotFound`; secret puzzle = `assertPuzzleUsableBy`
  like Start), `POST /api/stopwatch/{id}/puzzle`. A puzzle not in the database is made only at Finish.
- **Who may**: ask `StopwatchUsers::isUsedBy()` (name, puzzle, save; reading = `GetStopwatch::usedBy()`) or `Stopwatch::isOwnedBy()`
  (the rest; in doubt this one), never compare players in a handler. Every address: `StopwatchAccessTest`, `SharedStopwatchControllersTest`. A stopwatch may have no lap (`not_started`): a query never drops it, Start starts it.
- **Running screen stays compact** (Jan): time, members' rank/milestones, one small "Which puzzle?" link. After Stop a
  quiet line, never a pop-up. **The block above the clock is always there and always 4rem** - never show, hide
  or resize anything above the clock or its button on a tap (the button must not move under the thumb). With large letters and
  up to 328 px it is as tall as its words, the same in every state: what is hidden keeps its place (`stopwatch-header-in-lines`).
- **Large clock in the apps from 744 px** (`.stopwatch-page--clock`, docs "A large clock where there is room"): on every page with a clock, the website
  as before. What stands under the clock goes into the list of parts there that keep the width of a list. With large letters the button's room
  (`.stopwatch-actions`) grows by `--letters`, so Start and Stop swap at the same place. Higher parts around the digits: raise
  `--stopwatch-around`, the clock's height is what it leaves.
- **Shelf**: other unsaved stopwatches with picture, title, time, last activity, round Continue / Stop (a running row
  stops at the tap, `_pauseRowAt()`), grey Delete; buttons named after their stopwatch; running first; >30 days
  under "Older". `?new=1` = a fresh stopwatch while another runs; `/puzzle-stopwatch/{id}` redirects only to a stopwatch
  running for that puzzle.
- **Start / Continue while another runs asks** (stop it / keep both / cancel, naming what goes on) - only then (`_decide()`).
- **Picker per platform**: sheet on a phone's web, the iOS app's own bottom sheet (no class of ours), full-screen
  Material dialog in the Android app (`is_android()`). Under its search "Not in the database yet? Name the stopwatch"
  closes it and opens the name field in the same tap (`nameInstead()`) - no puzzle, the save form adds one.
- The list names/pictures a stopwatch's puzzle only when `SecretPuzzleAccess` lets the viewer see it.
- **Together** (`STOPWATCH_TOGETHER` = everybody, docs "Together"): `stopwatch_person` = who solves with the owner, read as the
  add form reads its people (`StopwatchPeople` over `PuzzlersGrouping`, never a parser of its own); windows `StopwatchPeopleWindow`;
  "Back to 0:00" = a new id with the same people. The list is the owner's alone; a later block takes nobody off it - except own pace: with the owner, who waits is off it at the start. A player taken
  out keeps a hidden row: read `GetStopwatchPeople`, or say `gone_at IS NULL` (`StopwatchPeopleGoneCoverageTest`).
  The page: Start uses the prepared id (never a new one), people = no rank and no best time, everything new only with the switch on
  or people in the list.
- **The invitation** (docs "The invitation"): one message per person and stopwatch for ever, sent by the queue, every rule asked in the job and again
  before the push; the owner never learns why nobody was told. Whether its page is there: `StopwatchJoinRules` only, for page, bell, push and shelf.
- **Precision is the first rule** (Jan): every tap reads `Date.now()` as its first statement and changes the screen
  at once; never `await` anything between a tap and the clock. All taps go through the outbox
  (`stopwatch_sync.js`: stored first, sent in order, `lap` + page-made start id make repeats no-ops, `shownTotalMs` /
  `tappedMsAgo` carry the tap's moment). Anchors keep reloads exact (and win for 30 s over a page rendered one tap behind). Asked "X is still running", the answer's tap is the
  moment for both. Pinned by `StopwatchSyncScriptTest` - extend the harness for any change to timing or sending.
- **Still running** (12 hours, once, 8-22 by the player's clock, never older than 30 hours): `GetForgottenStopwatches`,
  `RemindOfRunningStopwatches`, docs/features/stopwatch.md "Still running".
- **`/s/<token>`** (`stopwatch_join`) and joining (docs "Joining"): the token is a secret, never in a message, a log or a live
  update; the apps know the address from 1.6.0. Every refusal has the words of a code that never was; a new reason goes into
  `GetStopwatchToJoin` and `JoinStopwatchHandler` both. Every change of a clock is told to the others by `TellOthersOfStopwatchChange`;
  a change of the list, or a deletion, tells them itself through `StopwatchNews` (ids only) before it lets anybody go. Every form that joins or
  leaves has `data-turbo-action="replace"`, and the code's page never sends on who has joined: Back came to the same page again.
- **No announcement window on a page of a stopwatch or of puzzle chess**: a new route goes into `ResolveAnnouncementModal::QUIET_ROUTES`
  (`AnnouncementModalTest` reads the routes). Large letters: every page with `.stopwatch-digits` calls `undoTextZoom()`.
- **Own pace** (`StopwatchKind::Each`, docs "Own pace" and "Its pages"): everybody who joined has an ordinary stopwatch with the common start
  (`StopwatchCommonStart`). People are a group only when `StopwatchKind::isOneResult()` says so (`StopwatchPeopleAreAGroupCoverageTest`). The start
  lies 4 s ahead of the tap: whoever reads a lap copes with a moment still to come. A tap asks for the others only after `hasCommonStart()`.
  `/api/stopwatch/{id}/party` is asked every few seconds by every phone that waits: no name in it, no statement more. The list shows clocks,
  never that somebody saved, and no time to who still puzzles. Another phone's news never moves this clock or calls `_tell`, except "everybody is back at
  0:00" (`StopwatchPartyScriptTest`). "Ida is done" has its own outbox. The code is only a picture: no link, no address in words.
- **The same clock** (`StopwatchKind::Together`, `STOPWATCH_SAME_CLOCK` = admins, by who made it, docs "The same clock" and "Its page"): `own` becomes it
  when the first person joins, nobody chooses it. Which tap counts: `SharedStopwatchClock` and `assets/stopwatch_same_clock.js`, one rule, both
  by `tests/stopwatch-same-clock.json`. Only joining asks the switch. Start, Stop and Continue of one phone stay untouched, on a shared clock they are
  written as taps (`StopwatchOldPage`). `tests/stopwatch-one-phone.json` is never recorded again.
  The page goes by the server (`_shared` in the controller, `stopwatch_shared_clock.js`): no anchor, an outbox of its own, others' taps reach the card
  as `opened` only. No card at all without our pushes: `StopwatchCardAccess::mayHaveCard()` is the one place that says so. It never counts down. No name for somebody the player may not read, and never that somebody was invited.
- **The names window on a phone**: while somebody types the button steps aside and the field stands at the top, nothing moves with the number of
  found people (`liftField()`, windows.md "A list over the keyboard"). "… is not added yet" only for a press of the button (`StopwatchPeopleScriptTest`).
- **The card on the apps' lock screen** (1.6.0, docs/features/mobile-apps/lock-screen.md): after every change `_tell(cause, …)` once the tap is in the
  outbox - a new way to change a stopwatch calls it too. Never wait for the app; a noted tap goes through `_doNotedTap()`. A start
  with the phone locked is said once at the next look (`_tellStart()`; who joined: `carryStart()` on the waiting page), never at every look. Pinned by `LiveCardScriptTest`.
- **Other phones' cards** (push-notifications.md "Lock screen cards"): every method of `Stopwatch` that changes it records `StopwatchChanged`, a new
  one too; the words are made when sent (`StopwatchCards::push()`), "may they open it" only in `StopwatchCardAccess`. Off until `LIVE_CARD_PUSHES=1`. `LiveCardPushesTest`.
