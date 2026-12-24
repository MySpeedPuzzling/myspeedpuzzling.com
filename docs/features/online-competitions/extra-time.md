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

## Left for later PRs

- **PR 3 left over:** the live board's "still going" state, its tag and ranking with the mark (`OnlineBoard`); a leave
  guard (the compete page has none today); practice with a short extra time.
- **PR 4, the hosts' pages:** the settings row (until then the internal API), the control room and review ("Extra time"
  badge, both moments on the timeline - the timeline already names the two new events), displays, the studio's live
  results; the lounge's "still solving" during the extra time (`LoungeAccess` still reads the limit).
- **PR 5:** solves in advance with the extra time (they keep the hard limit).
