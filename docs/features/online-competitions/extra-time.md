# Extra time after the limit

A round may give "up to N minutes after the limit" (1-60, off by default). Whoever is not done at the limit may keep
going; a finish in the extra time counts with its full time and is marked **Extra time**. Doing nothing at the limit
means keeping going; when the extra time runs out too, the result ends as not finished (the phone asks for the pieces).

Jan's decisions (2026-12-23), they win over anything older:

- **Ranking**, four groups: 1) finished within the limit, by time; 2) finished in the extra time, by time; 3) stopped
  at the limit and unfinished, by pieces; 4) kept going into the extra time and still unfinished, by pieces.
- "I have not finished" within **2 minutes** after the limit counts as stopping at the limit (group 3).
- **The host may leave**: the end of the extra time, the results and the automatic confirmation work with no control
  room open.
- With the setting off nothing changes. Leagues keep their own scoring.

## As built: PR 2, the server (2026-12-23)

**Setting.** `online_round.extra_minutes` (`null` = off, 1-60, `OnlineRound::changeExtraTime()`), fixed from the round's
start until a Reset like the finish detection (`extraTimeLockedAt()`, `OnlineExtraTimeLocked` 409). Copied by
`copyTo()`. **Until PR 4 only the internal API sets it**: `PUT /internal-api/rounds/{id}/online-timing` with
`extraMinutes` (1-60, `null` = off, left out = kept); its answer and the competition's GET carry it. The participant
state's settings carry `extraMinutes` only when set, so the settings hash of every other round stays the same.

**The mark.** `competition_participant_round.result_in_extra_time` / `competition_team.result_in_extra_time` (boolean,
default false, `HasOfficialResult`). It rides on `RoundEntryResult::$inExtraTime` (`withExtraTime()`; only a time or
pieces placed carry it), **never in the result's wire format nor in `equals()`** - conflicts compare the result as
before. Written through `RecordRoundResults` as the field `extra_time` (`RoundResultField::ExtraTime`, true/false), in
the result's group (result, puzzles, missing pieces, line-up, extra time); refused as `extra_time_no_result` when there
is no time or pieces to mark; dropped when the result becomes did not start or none; kept when a time is corrected.
JSON of the desk, the participants sheet and the live updates: `inExtraTime: true` only when set.

**The clock.** `RoundClock` keeps "ended = the limit" (or a stop before it) for its ~130 readers and adds
`extraEndsAtMs` (`RoundClock::ofOnlineRound()`, `fromRound(…, $extraMinutes)`): none without the setting or a limit,
none when the host stopped before the limit, the stop when the host stopped inside it. `isInExtraTime()`,
`isOverForEverybody()`, `finalEndsAtMs()`, `isInExtraTimeAt()`. The clock's `toArray()` gains `extraEndsAtMs` only when
set. **`stateHash()` is unchanged on purpose** (the design said it gains the minutes): the hash is the shared formula of
every producer of the clock (PHP readers without the online round, the stopwatch push), and the minutes cannot change
while it runs; they reach the phone with the settings hash.

**Which rule moves to the end of the extra time:**

| Rule | Where | At |
|---|---|---|
| Finished taps count | `OnlineResultConfirmation::decide()`, `OnlineReviewAssessment::window()` | until the extra time ends |
| Safety net `AutoConfirmOnlineRound` | `OnlineRoundEndSafetyNet::plan()` | at the limit as ever, and again at the extra time's end |
| Publishing by itself | `planPublishing()`, `PublishOnlineRoundWhenDoneHandler`, `OnlineRoundDecided` | from the extra time's end (the message carries that end) |
| Time-lapses of the round | `planTimelapses()`, `PlanOnlineTimelapseRenderHandler`, chunks in `RegisterOnlineMediaHandler` | from the extra time's end |
| Finish pictures of an automatic result | `RegisterOnlineMediaHandler::isOfAnOpenRun()` | until the extra time's end |
| The live board's rows (publishing waits for them) | `OnlineBoard` (its clock reads `extra_minutes`) | finishes until the extra time ends |
| Page hold, next round | `OnlineAccess::endMs()` | from the extra time's end |
| Late-times window | `UnofficialResultWindow` (+ its two queries read `extra_minutes`) | opens at the extra time's end |
| Release of solves in advance, join link "closes at round end" | unchanged | at the limit |

**Who is in extra time** - one rule, `OnlineExtraTime`, written by the online confirmation:

- a finish whose moment lies after the limit (`isInExtraTimeAt()`);
- an unfinished result unless its puzzler said "I have not finished" within `STOP_GRACE_MS` (2 min) after the limit:
  the last `timeup.stopped` not taken back by `timeup.stopped.undone` (`{eventId}`) - `OnlineExtraTime::standingStop()`
  via `GetOnlineEntryRecordedMoments::standingStop()`, one statement, asked only in a round with extra time. **Pieces
  are never a stop**: the pieces the phone asks for when the extra time runs out fall inside the grace when the extra
  time is 2 minutes or less, and still mean keeping going. No stop = kept going.
- **A stop told late** (received more than `MAX_LATE_MS` = 15 s after its claimed moment, `OnlineTimeUpStop::isLate()`)
  never counts as stopping at the limit, and the result waits for a host (`OnlineLateReport::ofPiecesOrStop()`, kind
  `stopped`, review text `online_devices.late.review.stopped`; the board's and the phone's finish events read the stop
  types for it). Confirmed by a host it is marked as kept going; the desk takes the mark off.
- **An undo takes the pieces along**: `RecordOnlineEntryEventsHandler` clears the entry's reported pieces sent from the
  stop on (also in one batch from a phone that was offline), so the automatic confirmation the pieces queued finds
  nothing and a later Finished is the result. An undo after that confirmation (30 s) leaves the result to a host.
- PR 3's phone sends `timeup.stopped` at "I have not finished". The phone needs no twin of the grace rule: it never
  shows the group, only the server's mark after the confirmation.

`OnlineResultConfirmation::write()` sends the `extra_time` change next to the result in a round with extra time (or
to clear a mark the entry had) - a round without it writes exactly the one change it always wrote.

**Ranking.** `OfficialResultsRanking` groups: finished → 0, finished in extra time → 1, unfinished → 2, kept going → 3,
did not start 4, none 5; JS twin `assets/official_results_ranking.js` (`rankEntries` reads `entry.inExtraTime`), pinned
by `OfficialResultsRankingParityTest::testTheBrowserRanksExtraTimeLikeTheServer`. Who reads the mark:

- reads it: the round's results page and its JSON, the desk, the participants sheet, the live updates, the competitor
  page, the export, advancement seeding and qualification (they follow the round's ranks), competition-toolkit
  standings (the published ranks);
- ranks without it: **leagues** (`LeagueReader` strips it from the published entries - a league keeps its own scoring),
  the online live board (`OnlineBoard`), displays (`GetCompetitionDisplayState`) and the studio's live results until
  published - they read the columns without the mark (PR 3/4).

**Tags.** "Extra time" under the result on the round's results page (`data-official-extra-time`) and on the competitor
page; on the desk a quiet note on its own line under the result, outside the underlined value (`data-extra-time`,
`.results-desk-extra-time`). The desk's row menu switches it ("Mark as extra time" / "Remove the extra time mark", our
own `time` icon handed over by the template - `extraTimeIcon` value) in a round with extra time, for a time or pieces
placed; a pending change reads "Extra time" / "No extra time" (`desk_none`). Export: a last column "Extra time" (Yes) only when some
result has the mark. The overview JSON carries `extraMinutes` only for a round with extra time.

**Tests.** `tests/OnlineCompetitions/ExtraTimeTest.php` (the four groups end to end, 1:59 vs 2:01, a taken-back stop,
the second safety net and publishing from the extra time's end with no host, nothing published during it, the setting
off unchanged, the `extra_time` field's rules), `tests/Value/OnlineExtraTimeTest.php`, `RoundClockTest`,
`OfficialResultsRankingTest`, the parity test, `OnlineTimingInternalApiTest::testExtraTimeIsSetOffAndLockedFromTheStart`.

## As built: PR 3, the phone (2026-12-24)

**The state.** `round.extraEndsAtMs` (= `RoundClock::$extraEndsAtMs`: the limit + the minutes, or a host's stop inside
the extra time) and `entry.runStops` (every `timeup.stopped` of the run, any device: `{eventId, momentMs, deviceId,
undone}`) - **both only in a round with extra time**, so every other round's state keeps its keys. A stop and its undo
signal the entry's other devices (`RecordOnlineEntryEventsHandler`, as a Done does). `round_state.js` `readClock()` takes
the extra end from the state only (practice and a solve in advance keep the hard limit); `deriveView()` stays `ended` at the limit,
as the server says, and adds `inExtraTime`, `extraLeftMs`, `totalMs` - a reader that means "still competing" asks
`view.inExtraTime` too (heartbeat, state check, video, the pairing and desk polls, camera lost, the reload event,
"keep this page open").

**The screens** (`compete_flow.js` `screenFor()`, extra branch):
- At the limit the page stays on the round screen: **one alarm** (`away.alarm()`, today's time's-up rule: the device
  with the sound, through the silent switch - not the start beeps' switch, the 2-minute grace needs the signal; not when
  the page came more than 10 s after the limit) and, on the same terms, an end photo at the limit; the clock runs on as the total time in the warning
  colour, "Time is up · up to 1:48 more" under it (one line, fits 360 px in every locale). Finished stays, unchanged.
- **"I have not finished"** (`btn-outline-secondary` under Finished, a completed tap like Finished - `FinishTap`, never
  on pointerdown; ignored for 1.5 s after the limit) sends `timeup.stopped` at once and opens the pieces question
  without "Stop puzzling.". **"Back, I'm still going"** sends `timeup.stopped.undone` (the pieces go with it, as on the
  server) and is offered until the pieces are sent and for 10 s after (a countdown in its label), never in the first
  1.5 s after the stop. A Finished tap right after it counts (never swallowed - a wrong one has its undo). The
  stop that stands is `pageStop()`: the state's `runStops` + this device's own + its taken-back ones, the latest not
  undone - so every device of a pair/team asks for the pieces and only one stop is sent. Pieces sent in the extra time
  count only while a stop from before them stands (`localPiecesStand()`): another device's way back drops them on this
  one too, so a new stop or the extra time's end asks again.
- A device not ready in the extra time (a new phone, a reload) gets ready and takes over as in a running round
  (`autoReadyStep()`, the lobby / "I'm ready", "Use this device instead") until the extra time's end.
- A Finished tap in the extra time = the round's usual finish screen with its undo, then "Thank you!". A finish within
  the limit goes to "Thank you!" at the limit once its undo window passed, as without extra time; a person's decision
  too.
- **The extra time's end** = today's time's up: the alarm (sound device only; not for someone already on the pieces
  question by their own stop, nor "Stop puzzling.") and an end photo at the extra end, then the pieces question.
- Never shown: the group, the grace. Practice keeps the hard limit (no practice button in the extra time).

**Tests.** `tests/online-extra-time-harness.mjs` (`OnlineExtraTimeScriptTest`: the view, the screens with the setting on
and off, stop / undo / two devices, sound gating, the real `finish()` in the extra time and after the way back),
`ExtraTimeTest::testThePhonesStateCarriesTheExtraTimeEndAndTheStops`,
`TwoDevicesTest::testAStopAndItsUndoReachTheOtherDevice`. The characterisation tests stay untouched.

## As built: PR 4, the hosts' pages (2026-12-24)

**Settings.** A line "Extra time after the limit" on the round's Online timing settings (`_setting_extra_time.html.twig`,
after "When time is up"): a switch, off by default, and the minutes (1-60, 10 offered) shown only while on
(`online_round_settings_controller.js`). The fields exist only on the round's page (form option `extra_time`; the
season page shares the form type without them). `UpdateOnlineRoundSettings::$extraMinutes`: 0 = off, null = keep -
a page from before the line sends no `extraTimeShown` marker and keeps what is stored (PRE_SUBMIT fills the fields from
the data); a page drawn locked (from the round's start until a Reset, `OnlineRound::extraTimeLockedAt()`) has the fields
disabled, sends nothing and the rest saves; a page opened before the start and sent after it sends the marker, so the
handler refuses (`OnlineExtraTimeLocked`, 409) and the page answers 422 with the reason - nothing saved.

**Control room.** `control_rows.js` `extraPhase(view)` = `extra` while `view.screen` is `ended` and `view.inExtraTime`
- a phase beside the screen (the reveal and every screen reader keep `screen`). In it: the badge "Extra time", the clock
the total time with "Time is up · extra time: 1:48 left" (m:ss, `extraLeftText()`; after its end "Time is up - the extra time ended after …"),
the running round's parts (`data-online-control-when="running extra"`: End now, Review), no "Publish results", "Hold to
talk" stays solid. Rows: "Still going" (nobody done, no stop), "Stopped at the limit" / "Stopped in extra time"
(the stop that stands, from the server: `OnlineLiveState` → participant `timeUpStop: {momentMs, atLimit}` by
`OnlineExtraTime::keptGoing()`; one LATERAL in the participants' statement, only with extra time -
`OnlineLiveQueryBudgetTest`), "Finished in extra time" (`participantView()` `finishInExtraTime`; a finish after the
extra time's end is the one "after the end"). The summary counts "Still going: N" (`summaryOf()` `stillGoing`, only in
the phase); "Offline" chases nobody who stopped. **End now** in the extra time is the same stop (`CompetitionRound::stop()`
while the stored status runs): the extra time ends at the click (`extraEndsAtMs` = the stop); its dialog says "End the
extra time?" (`data-extra-text` swapped in `askToEnd()`), its done line "The extra time has ended."
(`StopRoundStopwatchHandlerTest::testEndNowInTheExtraTimeEndsIt`). Every new key of the state and of a participant
exists only in a round with extra time.

**Phases and attendance.** Online timing's row of the round stays Running until the extra time's end
(`OnlineTimingRounds::phaseOf()`, minutes from `GetOnlineRoundsWaiting`'s statement); the venue's attendance treats a
team round as running until then (`GetVenueAttendance::teamRounds()`, `changesAtMs` = the extra end), and a host's word
still changes its pairs/teams until then (`VenueTeamPlanner::hostMayChange()` takes the online round: the same end).

The filter chips (control room and review, `.online-rounds-filters`) wrap onto a second line where they do not fit -
German at 320 px cut "Fertig" while they scrolled sideways.

**Live results.** `OnlineBoard` ranks with the mark: the official row's column (`result_in_extra_time`, also of a team
via `OnlineTeamEntrants`), else what the confirmation will write (`OnlineExtraTime::finishedInExtraTime()` for a
finish, `keptGoing()` for pieces) - so the four groups hold before the confirmation and nothing jumps at it. A row says
`inExtraTime: true` only then; `counts.stillGoing` only while the extra time runs (an entry that made contact without a
row and without a stop that stands). Nobody still going gets a row: every reader of the rows (the lounge, the
publishing) takes a row for done. `board_panel.js`: the tag "Extra time" in the row (a row's tags wrap onto the next line, the name keeps
one line with an ellipsis - "just now…" hid the tag at 390 px), "2 finished, 1 still going" while it
runs. The studio's results (`stage_results.js`) read the same answer, so the order comes with it.

**Displays.** `GetCompetitionDisplayState` reads the mark (people and teams) and ranks with it; `DisplayResultRow`
says `inExtraTime: true` only then; the round is "over" for its board only after the extra time
(`online_round.extra_minutes` beside the round, one statement as before). `render.js` `resultText()` adds
" · Extra time" (text `extraTime`).

**Lounge.** `LoungeDays` reads each round's minutes in its one statement
(`CompetitionRoundRepository::withOnlineTimingAndExtraTimeOf()`), `LoungeDay::clockOf()` is every clock of the lounge's
rules: a round in its extra time counts as solving (`solvingRoundsOf()`, `isStillSolving()`, `roundNow()`), its end is a
next change (`nextChangeAt()`) and the day's span ends after it. Who has a board row is done, as ever. Every
`isStillSolving()` caller hands it the clock with the extra minutes (`LoungeSolvingAgain` the link's `clock`,
`InviteToStudioHandler` `ofOnlineRound()`): "Keep puzzling" after a finish in the extra time takes the microphone, hand,
table, lounge camera and stage invitation away as before the limit. The puzzle wall (`LoungeWall::finishedOf()`, the
finishers' and the stage's cameras) stays up while the extra time runs.

**Results desk.** The row's "Extra time" is the shared label (`_label.html.twig`, new kind `extra_time`: the `time`
icon, `extra_time.tag`; `labels.md`), drawn by the server as the controller's `extraTimeLabel` value and printed by the
script as it is; `data-extra-time` stays the hook, `.results-desk-extra-time` is gone.

**Tests.** `OnlineRoundSettingsControllerTest` (saved, an old page, locked, a stale page), `online-round-settings-harness`,
`online-review-harness` (phase, words, summary, setting off), `OnlineControlRoomScriptTest::testTheExtraTimeIsNoEnd`
(the real controller), `ExtraTimeHostsTest` (the control room's stops, the board's ranking and count),
`online-board-panel-harness`, `display-render-harness`, `LoungeHandlersTest::testWhoKeepsGoingInTheExtraTimeIsStillSolving` + `testGoingBackToSolvingInTheExtraTimeTakesTheMicrophoneAway` (also the hosts' wall),
`OnlineVenueTeamsCheckInTest::testARoundInItsExtraTimeStillTakesThoseTheHostLetsIn`,
`ExtraTimeDeskScriptTest`, `LabelTemplateTest`.

## As built: polish after the sandbox walk (2026-12-24)

- **Pace of keeping going.** On the round's results page an unfinished result that kept going into the extra time
  (group 4) has its PPM and estimated finish over the time it solved, never over the limit:
  `OnlineExtraTime::keptGoingSeconds()` = from the start to the stop that stands (kept between the limit and the extra
  time's end; a late one too - its moment is the puzzler's word), else to the extra time's end (a host's "End now" inside
  it included). Read by `GetKeptGoingSolvedSeconds` (two statements, only when such an entry is shown) into
  `PublishedRoundResults::unfinishedSeconds()`; unknown (a Reset took the clock, or a host's mark on an entry whose
  phone wrote nothing in the run) = the pace over the limit, as before. Group 3 keeps the
  limit. No other surface shows a round entry's PPM (desk, participants sheet, competitor page, export). The result on
  the player's profile takes that time along since 2026-12-25 - see "As built: the profile keeps the time kept going".
- **"Saved" with the way back open.** While "Back, I'm still going (9)" stands under the pieces sent, the line says
  "Saved. Changed your mind? You can go back for a few seconds." (`online_devices.saved.pieces_back`); once it closes,
  "Your result is saved." - one rule for both, `compete_controller.js stillGoingAfterShown()`.
- **The place on the finish window.** A finish in the extra time gets its place from the live board like any other; the
  walk's missing place reads as a board answer from before the finish reached the server (its window's board had no own
  row and the counts had not moved; not reproduced - the next sandbox walk confirms, `docs/TODO.md`). A finish IN the
  extra time says "so far" until the extra time ends (`ownPlace()`: its row's `inExtraTime` + the board's
  `counts.stillGoing`, only while the extra time runs) - the clock's status is `ended` from the limit, which made it read
  as final. A finish within the limit is settled once the limit passed (every extra-time finish ranks after it): no "so
  far" then; before the limit everything is as it was.

## As built: the hosts' leftovers (2026-12-25)

- **Review page.** A result in the extra time carries an "Extra time" pill (the shared `_label.html.twig` kind
  `extra_time`, drawn by the server into the controller's `extraTimeLabel` value, as the desk does) beside the name in the
  list and in the detail. The pill follows the mark the confirmation will write: an official result's own mark wins
  (a host's word at the desk), else the suggestion - a finish in the extra time (`OnlineExtraTime::finishedInExtraTime()`),
  or an unfinished result that kept going (`keptGoing()` over `standingStop()`). `OnlineReviewEntry::$inExtraTime`, in
  the JSON only when true (a round without extra time keeps its keys; `GetOnlineReviewData` selects
  `result_in_extra_time` of the row / team). The timeline names the limit "Time limit" and adds "Extra time ended" once
  that moment has passed (`review_logic.js roundMarks()`); a round without extra time keeps "End".
- **Stopwatch screen and Round stopwatch page.** In the extra time the clock counts on past the limit and the line says
  "Extra time 7:47 · 1 still going" instead of "Time's up!": m:ss to the extra time's end (`extraLeftText()`), N =
  the live board's `counts.stillGoing` - the control room's rule, never a copy (`round_stopwatch_extra.js` asks
  `deriveView()` + `extraPhase()` of the control room's modules). The state (endpoint + every Mercure push,
  `GetRoundStopwatchState`, still one statement) carries `extraEndsAtMs` only in a round with extra time, the hash is
  unchanged. The count comes from its own endpoint `round_stopwatch_still_going` (`/round-stopwatch-still-going/{id}`,
  `OnlineBoard::of()` - cached 2 s, `no-store`), asked every 5 s while the page is shown and the extra time runs. After
  the extra time the clock stays at its end and the line says "Time's up!". Not on the competitor's phone.
- **Tooltips.** A kept-going unfinished row's PPM and estimate say "over the time solved, into the extra time after the
  limit" (`unfinished_result.*_title_kept_going`), never "within the time limit": `PublishedRoundResults::placedPastTheLimit()`
  (the mark + a known solved time) - the same rule that picks the seconds.

## As built: the profile keeps the time kept going (2026-12-25)

Before, a kept-going unfinished result on the player's profile had the round's limit as its time limit, so its PPM there
(and in "puzzlers' own times" under the official results, on the puzzle page and the result detail) was over the limit
while the round page showed it over the time solved. Jan decided on 2026-12-25 to fix it with a column.

- **The value.** `puzzle_solving_time.kept_going_seconds` (nullable int, migration `Version20261225200428`, no backfill):
  null = the pieces were placed in the limit - every other result and every row from before. Set = how long the result
  solved in the extra time, always over `time_limit_seconds`. `time_limit_seconds` stays the round's limit and keeps
  following the round (`UnfinishedResultsFollowRoundLimit`); `kept_going_seconds` is the result's own and a change of
  the round's limit never overwrites it. PPM and estimated finish read `placedInSeconds()` = `kept_going_seconds ??
  time_limit_seconds` (entity, `UnfinishedResult` and every read DTO: `SolvedPuzzle`, `SolvedPuzzleDetail`,
  `PuzzleResultAttempt`, `RoundResult`, `UnfinishedPuzzleResult`). `seconds_spent` = later total ?? kept going ?? limit.
- **The one rule.** `UnfinishedResult::fromInput(..., keptGoingSeconds)` keeps it only while it is over the limit and not
  over a later total - so a new round limit at or past it drops it (they stopped within the new limit). Entity guard:
  only an unfinished result with a limit, only past it (`assertKeptGoingFits()`).
- **Never typed by a person.** It comes from the official entry on the server: `PublishedRoundResults::keptGoingSecondsOf()`
  (unfinished + `inExtraTime` + `GetKeptGoingSolvedSeconds` knows it). Writers: "Add to my profile"
  (`OfficialEntryTimePrefill` → `OfficialEntryTime::$keptGoingSeconds` → `PuzzleAddController` →
  `AddUnfinishedPuzzleSolvingTime::$keptGoingSeconds`; the handler keeps it only when the message's `roundId` is the
  round the result lands in and the limit is the round's, not typed), the automatic result to the profile
  (`AddOnlineResultToProfileHandler` reads `GetKeptGoingSolvedSeconds` for the entry), a hidden result (the payload's
  optional `kept_going_seconds`, `HiddenResultPayload::VERSION` unchanged - an older payload reads null) and a removed
  result's snapshot (`RemovedResultSnapshot`). An edit keeps it while the result stays in its round with its puzzle
  (`EditUnfinishedPuzzleSolvingTimeHandler`); a result put into another round - the player's choice
  (`ChooseSolvingTimeRoundHandler`) or the reconciler linking it anew (`RoundResultsReconciler`) - keeps it while it is
  over that round's limit (the same rule; how long they solved is a fact of the attempt).
- **Readers.** The profile list, the result's page (hero "placed within", estimate, recap words, share card + its
  version), the puzzle page's own times, the result detail, the round page's puzzlers' own times, API v1
  (`estimated_finish_*` over it, additive `kept_going_seconds` on results and on the answers of `POST`/`PUT
  /me/solving-times`) and the results export (`kept_going_seconds`, last column). Their PPM and estimate tooltips say
  "over the time solved, into the extra time" like the official rows (`kept_going` = `keptGoingSeconds` is set, handed to
  the shared `_unfinished_result_ppm` / `_estimate`, also through `_unfinished_result_badge` / `_facts`); the profile
  row's PPM is a bare number, as for a finished time.
- **Left as they were:** the insights batch (pace timelines, predictions, difficulty, baselines) reads the limit - still
  a valid bound of a censored try. A host's mark changed after the result reached the profile does not move
  `kept_going_seconds` (the automatic profile result is replaced only when its time or pieces change). Pick rounds never
  carry it (their pace is not shown on the round page).

## As built: the displays (2026-12-25)

The competition toolkit's displays (hall TV, OBS overlays - `docs/features/competitions-management/displays.md`) count on
past the limit like the Stopwatch screen, with the same parts, never a copy of the rule:

- **The clock.** `GetCompetitionDisplayState` hands the round's `extra_minutes` (already read with the rounds - no
  statement more) to its `RoundStopwatchState`, so the state's `stopwatch` carries `extraEndsAtMs` exactly like the public
  stopwatch payload and its pushes (which the display applies as they come) - only for a round with extra time.
- **The words and the count's address**, only for a shown round with extra time (`CompetitionDisplayPayload`):
  `texts.extraTimeLeft` (`competition.stopwatch.extra_time`, "Extra time %time%"), `texts.stillGoing` (the raw
  `compete.board.still_going` with every plural form + its catalogue's locale, as `browser_translation()` gives it - the
  form is picked in the browser by `translation_choice.js`) and `stillGoingUrl` (`round_stopwatch_still_going`). No new
  translation. Every other display's answer is byte for byte the one before
  (`CompetitionDisplayStateControllerTest::testAnOnlineRoundWithExtraTimeCarriesItsEndTheLineAndTheCountsAddress`).
- **`render.js`**: `context()` adds `stopwatchExtra()` (`round_stopwatch_extra.js`) beside `stopwatchView()`; the phase
  stays `times_up` (every `when.phases` and phase colour keeps its meaning). A timer in `auto` / `elapsed` shows the total
  time, counting on, and stays at the extra time's end once it is over; `remaining` stays at 0:00. The status element says
  "Extra time 1:48 · 3 still going" (`extraTimeText()`; the number only once an answer said it) - also over an organiser's
  own times_up text, which was written for the end and comes back after it. The line always shrinks to fit its frame
  (`fitText()`, as `fit: shrink` does - the OBS lower third's narrow status cut "Nachspielzeit 1:46 · 1 macht weiter" off)
  and gets the element's own size back after; its digits are tabular meanwhile, so neither the line nor its shrunk size
  wobbles each second. A plural helper that throws (an old TV engine) leaves the time alone, never a stopped clock.
  `nextChangeMs()` ticks every second while the extra time runs. Same element, same style, no new colour; the timer keeps
  the design's times_up colour.
- **Sandbox.** `SandboxGate` opens `/round-stopwatch-still-going/{roundId}` like the display's own JSON: fetched without
  cookies, closed it would never say "N still going" on a sandbox display.
- **`runtime.js`** asks `stillGoingUrl` at once and then every 5 s (`STILL_GOING_POLL_MS`, one timer slot) while the
  extra time runs - never per tick, never while the page is hidden, rate limited (429) or the link invalid; an answer after
  the end or for another round is dropped, a failed one keeps the last number. The number rides into the picture as the
  drawn state's `stillGoing` (the state itself stays the server's). The endpoint reads the live board's cache (2 s), so a
  hall of screens costs cache hits. No reload after a deploy while the extra time runs (it is `times_up`, yet still going).
- **Tests.** `display-render-harness` (counting on, the line with and without the number, plurals in Czech and Japanese,
  the end, an own times_up text, shrinking to fit, a round without extra time, a stop inside it), `display-runtime-harness` (the 5 s
  cadence, hidden, a failed ask, the end, a late answer, another round, no ask without extra time, no reload during it).

## Left for later PRs

- **PR 3 left over:** a leave guard (the compete page has none today); practice with a short extra time.
- **PR 5:** solves in advance with the extra time (they keep the hard limit).
