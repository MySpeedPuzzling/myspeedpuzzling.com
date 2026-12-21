# The Event day page - contract (B1)

One page for the host's evening: check-ins, the start, the cameras, the results and Publish, with the stage, the
microphone and the messages always beside them. Jan approved B1 of the February plan on 21 Dec 2026. Mockups:
`h-1-event-day-before.jpg`, `h-2-event-day-running.jpg`, `h-3-event-day-after-round.jpg` (wireframes; grey boxes are
cameras, names are made up).

**Status:** plan, nothing built. **Target:** the CJPA team test on Wed 24 Feb 2027 (10 people), then 150 puzzlers on Sun
28 Feb. The February plan puts B1 between 15 Jan and 5 Feb.

**Why.** Today the evening takes 9 kinds of page in 3 frames: a control room per round, a check-in page, the stage in a
second tab, the review and the results desk. Running one round takes about 29 clicks. Jan, as host on 20 Dec: *"on
every step i was unsure what to click on because it was simply too messy and way too many options"*. The goal is about 12
clicks per round, one host, one tab, and a clear next step at every moment.

**What it builds on** (read these first): `.claude/rules/features/online-competitions.md` (and `online-live.md` once
#1133 is merged: the same live parts, moved unchanged), `docs/features/organizer-pages.md` "The online pages",
[venue.md](venue.md) §2 (one hall per event day) and §3 "As built: A" (check-in), [venue-parts.md](venue-parts.md) §2
(publishing, messages), §3 "As built: E" and "As built: Live" (stage, whose microphone is heard), and the two PRs that merge
on Thu 24 Dec before any slice of this page starts:

- **#1124** (`b3-reveal-tick-test-start`): "Reveal <puzzle> at GO" starts ticked beside "Start in 10 s", a quiet
  "Test start (the puzzle stays secret)" of its own, "(test run)" on the start buttons when unticked. Partials
  `competition_toolkit/_online_control_reveal.html.twig`, `_online_control_test_start.html.twig`,
  `_online_control_test_run_mark.html.twig`; logic in `online_control_controller.js` (`testStart()`,
  `renderTestRunMarks()`).
- **#1125** (`online-ready-step-optional`): "I'm ready" never blocks, `online_round.asks_ready` per round. The hosts' count
  is "Ready: N of M" with the step on and "Here: N of M" with it off (`summaryOf(…, { asksReady })` in
  `control_rows.js`, ready-step.md "The hosts' numbers").

The Event day page takes both as they are, because it reuses the control room's start row and its counts (§3).

Words used here: a **round** is a `competition_round` with online timing. A **group** is the rounds of the day that start
at the same moment (two divisions playing at once). The **phase** is the step of the evening the page shows. A **step** is
where one group stands: Before, Live or After.

---

## 1. Route, access, the evening

| | |
|---|---|
| Route | `online_event_day`: cs `/online-souteze/{competitionId}/den-souteze`, en/es/ja/fr/de `/{locale}/online-competitions/{competitionId}/event-day` (beside `online_stage`'s `/stage`) |
| Query | `?day=<hall scope>` (as the stage page), `?round=<roundId>` (the day of that round, as the stage page's `?round=`). Nothing else; the page never stores the phase in its address |
| Parts | `?part=main` = the main column alone (swapped on a phase change, §5); `?part=main&look=<group key>` = another phase's main column, looked at |
| JSON | `online_event_day_state`, `…/event-day/state.json?day=` (§5) |
| Controller | `src/Controller/OnlineEventDay/OnlineEventDayController.php`, `OnlineEventDayStateController.php` |
| Template | `templates/online_event_day/page.html.twig` + `_phase_bar`, `_main_before`, `_main_round`, `_main_results`, `_side` partials |
| Access | `IS_AUTHENTICATED_REMEMBERED`, then `CompetitionEditVoter::COMPETITION_EDIT` and `OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE` on the event: exactly the control room's and the stage page's hosts (the organisation's team included through `GetCompetitionPermissions`). A referee or another event's organiser gets 403. A draft event works (hosts only), as the stage does |
| Headers | `Cache-Control: private, no-store`, `noindex, nofollow`, `Referrer-Policy: strict-origin-when-cross-origin` (the video SDK calls another company, as on the control room) |
| No online round | the page answers 200 with one empty state: "No round of this event uses online timing yet" and the way to Online timing (`online_links`) |

**The evening = one `LoungeDay`.** `StageDays::pick($competitionId, $scope)` decides it, the same rule as the stage
page: the day asked for, else the first day that is not over yet (`LoungeDay::closesAt()` after now: today's, then the
next one), else the last one. The day's rounds are `LoungeDay::$rounds`: the event's rounds **with online timing**
(`CompetitionRoundRepository::withOnlineTimingOf()`) whose start falls on that date **in the round's own zone**
(`LiveVideoScope::day()` = `startsAt` in `displayTimezone()`, `Y-m-d`). So a round at 00:30 local time belongs to the next
day, and in-person rounds of a mixed event are not part of the evening. Two statements for all days
(`LoungeVenueQueryCountTest`).

**Time zone.** Every moment is said in the zone of the day's rounds (`rounds_zone()`; a round in another zone names its
own) with its name, like the control room's "Starts at 12:11:44 (Central European Time)". The host's device zone is never
used.

**Several days.** An event with more than one day shows "Other days" in ⋯ More, with links to `?day=`. The phase bar is
always one day's.

---

## 2. The phase machine

The phase is **derived, never stored.** One pure rule on the server, `src/Services/OnlineEventDay/EventDayPhases.php`
(result `src/Results/EventDayPhase.php`), and its twin in the browser, `assets/online/event_day_phase.js`. Both are pinned
by one table of cases, `tests/fixtures/event-day-phase-cases.json`, the way `online-finish-cases.json` pins the finish rule.
The browser needs the twin because a time limit ends a round **with no write and no push**: the page must move to "After"
at the moment the clock says, not at the next poll.

### Inputs

For each round of the day: its `RoundClock` (`waiting`, `scheduled`, `running`, `ended`; from the stopwatch columns), its
`startsAt`, `resultsPublishedAt`, `toConfirm` (`GetOnlineRoundsWaiting`), and whether it is **settled** without being
run. Plus the day's `closesAt()` and the time now (the synced server clock in the browser, `clock_sync.js`).

**Settled** = its results are published, or its clock never ran and `OnlineTimingRounds::phaseOf()` already calls it
`Finished` (results typed at the desk, or planned for a past day with nobody in it). A round that ended and is **not**
published is not settled: publishing is still the host's job.

### The rule

Groups G1…Gn = the day's rounds by start, equal starts in one group.

1. **The day is over** (now ≥ `LoungeDay::closesAt()`): phase **Results**.
2. **A group is live** (any of its rounds `scheduled` or `running`): phase = that group, step **Live**. With two live
   groups at once (an older round still running without a time limit), the group with the **latest start moment** wins:
   the older one is draining, the new one needs the host. The other live tab carries the live dot.
3. **Else, the first group that is not settled:**
   - all its rounds `waiting`: step **Before**. For G1 the phase is called **Check-in** (only when the event has a
     venue; without one the bar starts directly with G1's name and has no Check-in tab);
   - any round `ended` and not published: step **After**.
4. **Everything settled**: phase **Results**.

Inside a group of two rounds, each round's block keeps its own step (one division may have ended while the other runs).

The phase bar lists Check-in (with a venue), one tab per group, named by the round (two rounds: "Solo 1 · A + B"),
and Results. A tab before the phase shows ✓; a tab with something waiting shows the `_tabs.html.twig` attention dot with
its text ("Not published", "Running").

### The cases

| Case | What the rule gives |
|---|---|
| **Rounds back to back** | Solo 1 ends: After (results, Publish, "Next: Pairs 1"). Publish, by a host or `PublishOnlineRoundWhenDone` (5 to 30 min after the end): Pairs 1 Before. The page never moves to Pairs 1 by itself while Solo 1 waits to be published |
| **A host starts Pairs 1 before Solo 1 is published** | Pairs 1 goes live and wins (rule 2). Solo 1's tab carries "Not published". After Pairs 1 is published, the first unsettled group is Solo 1 again: the page goes back to Solo 1 After, because publishing it is still to do. With `publishes_itself` on it has published itself by then (at the latest 30 min after its end) |
| **A pause** | My reading: **an online round has no pause.** `stopped` means ended (`RoundClock`: "an online round has no resume - End now ends it"), so the Event day page offers no Pause. "Pause" here means the break **between** rounds: nothing is live, the last group is published, the next is Before. The page shows the next Start, the stage's suggestion is "Break" or "Host", and Talk and Messages work. A host who must stop puzzlers mid-round uses Talk or the preset "Please wait" (`online_rounds.messages.preset.wait`) |
| **A round reset** | Reset stays on the Round Stopwatch (⋯ More) and is refused while official results exist (`results_confirmed`). After a Reset the clock is `waiting` again, so the group is unsettled and Before: the page goes back to that group's Start, the reveal tick pre-ticked again (#1124). A test start (#1124's "Test start") is the usual reason |
| **A round ending early** | "End now" (stop, asked first) makes the clock `ended` at once and the push arrives: After. When everybody has finished while the clock still runs, "End the round" becomes the solid button, labelled "Everyone finished - end the round": nobody is still puzzling, so every row of `online_live` that started is finished or sent its pieces (`control_rows.js` groups: no row in the "fine while running" state). People who never opened the page do not hold it back, so a no-show among 150 does not keep the button an outline |
| **The time limit** | No push. The twin moves the page to After at `endsAtMs` by the synced clock, and the page reads the day state again 1.5 s later (the stage panel does the same with `END_READ_AFTER_MS`) |
| **Two hosts at once** | Every write is an existing one with its own refusal, and every page follows the pushes: a second "Start in 10 s" while a countdown runs moves the countdown, and is refused `StartScheduled` inside the last `ScheduledRoundStart::MINIMUM_LEAD_SECONDS` (8 s). The page disables Start the moment it knows of a countdown. A stage click on an old `version` is refused `outdated`. Publish twice publishes once (notifications only at the first publish). One check-in request answered by two hosts: the first answer wins, the second is refused `VenueAnswerRefusal::NotPending` ("Someone already answered this.", `AnswerVenueCheckInRequestHandler` checks `isPending()` under the event lock), and the list redraws without moving under the finger (`HeldList`, client side). The phase is the same on both devices, because it is derived from the same state |
| **A reload mid-phase** | The phase comes back from the state, the clock from `clock_sync.js`, nothing is lost. What a reload does cost: it leaves the video room, so a host on air is gone for the stage until they press "Start my camera" again (the stage falls back after 30 s, `StageOnAir`). That is why a phase change never reloads or navigates (§5) |
| **Rounds starting together** | One group, one phase, a block per round. The solid button is "Start both in 10 s": one moment, sent as two `schedule_round_start` requests with the same `startsAt` (`ScheduledStartKind::ExactMoment`). If the second is refused, the page says so and offers that round's own Start. **Guess:** CJPA has no parallel rounds, so this path is built but not walked before February |
| **Page opened days before** | `pick()` gives the next day: Check-in with "Sat 27 Feb, first start 19:00". Start works as on the control room |
| **Event without a venue** | No Check-in tab and no check-in block. G1 Before is G1's own tab |

**Looking at another phase.** A tap on a tab only **looks**; it never starts anything. The main column loads that group's
part (`?part=main&look=`) and every button in it is an outline (never solid). One quiet line says "You're looking at Pairs
1 · Back to now". So a host can still start Pairs 1 early from there. The look is kept on the device only, never in the
address. It ends at the next phase change, after any open dialog of the main column has closed.

---

## 3. Per phase

Rules for every phase:
- **One solid button on the whole page, and it is always in the main column.** The right column has outlines only
  (coral outline for its own next step). The solid button is chosen by the main column's block, never by two scripts at
  once.
- Waiting check-ins never take the solid button: the start must not move under the host's finger.
- Everything that is not this minute's job goes behind "⋯ More" (`organizer/_menu.html.twig`).

### The main column reuses the control room's core

The control room's body (the clock bar, the clock card with the start row, staying people, pairs to confirm, the people
or cameras, the End dialog) moves out of `templates/online_rounds/control.html.twig` into
**`templates/online_rounds/_control_core.html.twig`**. The control room includes it as it is; the Event day page
includes it once per round of the phase's group, with `event_day: true` and an `id_prefix` (gap: the template's fixed ids - `online-control-title`, `online-control-start-at`, `online-control-end-title`, the filter radios' name `online-control-filter` - would repeat with two rounds in a group, so the extraction takes a prefix). The controller stays
`assets/controllers/online_control_controller.js` and runs unchanged on both pages. With `event_day: true`:
- the "ways" row (Stopwatch screen, Messages, Personal links, Message on the screens, Stage) is left out: those links
  live in ⋯ More and the right column;
- the messages box is left out (it lives in the right column);
- "Start in 10 s" names the round: "Start Solo 1 in 10 s" (new key `online_event_day.start_in_10`, `%round%`);
- "Start at" becomes a quiet link "Start at a set time…" that opens the same form (`<details>`);
- the ended actions are replaced by the results block (After, below).

The control room's own page gets nothing new except one quiet link to the Event day page (§8). Its harness
(`tests/online-control-room-harness.mjs`) and `OnlineControlRoomScriptTest` stay green.

### Check-in (G1 Before, with a venue)

| Block | Reuses |
|---|---|
| **Who is here**: "12 checked in · 9 ready · 3 not here yet", then each waiting check-in request with its buttons ("Let her play", "No"), the venue's address and passcode with Copy, "See everybody" | Counts: "checked in" and "not here yet" are the attendance list's (`GetVenueAttendance`: arrived, missing - rendered with the list part), "ready" is `online_live`'s (`summaryOf()`). Requests: the waiting section of `templates/online_venue/_attendance_list.html.twig` (a new `section: 'waiting'` variable renders only `#venue-waiting` and the pairs hint), live through `assets/controllers/online_venue_live_controller.js` on `OnlineVenueLiveUpdates::attendanceTopic()` + its 20 s poll, answers through `online_venue_answer` = `AnswerVenueCheckInRequest`. "See everybody" = `online_venue_attendance` |
| **Start**: "Solo 1 · starts 19:00", "Ready: 9 of 12" (or "Here: 9 of 12" with the ready step off), the reveal tick, "Start Solo 1 in 10 s", "Test start (the puzzle stays secret)", "Start at a set time…" | `_control_core.html.twig` in `waiting`: `competition_toolkit/_online_control_reveal.html.twig`, `_online_control_test_start.html.twig`, `_online_control_test_run_mark.html.twig` (#1124); counts `summaryOf()` (#1125); start reach `startReach()` in the countdown |
| **Cameras**: who needs help first, a page of tiles, "Show all 12" | `_control_core.html.twig`'s people section. Without live video: rows (`control_rows.js` `rowState()`, `rowOrder()`). With live video: tiles (§6) |

**Solid button:** "Start Solo 1 in 10 s" (it sends `ScheduleRoundStart` through `schedule_round_start`, with the reveal
when ticked; PR #1124 asks first and names the puzzle). Rounds together: "Start both in 10 s" (§2).

**⋯ More (Check-in):** Check-ins (`online_venue_attendance`), Personal links (`online_links#online-links-title`), Online
timing settings of the round, Round Stopwatch, Participants sheet (`participants_sheet`), plus the page-wide items (§8).

### A round, Before (G2… or G1 without a venue)

As Check-in, without the venue's address line; the check-in requests block shows only while a request waits (late
arrivals, substitutes). Above the Start card: **"7 people are still looking at their Solo 1 result. Their phones come
over by themselves at 19:40. · Bring everyone to Pairs 1"** = `online_rounds/_staying_people.html.twig` +
`assets/online/staying_people.js` (the "Bring everyone" button posts `online_round_bring_everyone`, which writes
`NextRoundTaps`; it is an outline). When people of the last round are not in this one, the line says so (B4 "no silent
gaps" - built in B4, not here; this page shows B4's line once it exists).

**Solid button:** "Start Pairs 1 in 10 s".

### A round, Live (countdown and running)

| Block | Reuses |
|---|---|
| **Clock**: big time, "5 of 12 finished", "17:19 left", "Offline: 2", "Updated 3 s ago"; in the countdown "Starts at 19:00:10" and "146 of 150 phones reporting back have the start", with **Cancel the start** | `_control_core.html.twig`'s bar and clock card (`deriveView()`, `summaryOf()`, `offlineToCome()`, `freshness()`, `startReach()`) |
| **Cameras**: needs help first, then still solving, finished last; "Finished (5)", "Needs a look (1)" | as Check-in; the order is **`control_rows.js` `rowOrder()`** also for tiles (§6 - a change: today tiles are `console_grid.js` `orderTiles()`, finished first) |
| **Review · N** (outline) while finishes wait for a host | `online_review` with `?return=` to the Event day page |

**Solid button:** none while people solve; "Cancel the start" (solid dark, as today) during the countdown;
"Everyone finished - end the round" once nobody is still puzzling (§2). "End the round" otherwise is a red outline that asks first
(`online_rounds.control.end_dialog.*`, `stop_round_stopwatch` = `StopRoundStopwatch`).

**⋯ More (Live):** Review, Round Stopwatch, Stopwatch screen (`round_stopwatch`, new tab), Message on the screens
(`competition_display_control`, toolkit only), Control room of this round (for a second device).

### A round, After

| Block | Reuses |
|---|---|
| **Results** "Solo 1 results · Not public yet": "11 of 12 have a time. All recorded automatically - nothing to check." The first 3 rows (place, name, time, "automatic"), "Show all 12", who has no time | `GetRoundResultEntries` + `official_results_ranking.js` `rankEntries()`, the organiser's names as on the desk; "automatic" by the `OnlineAutomaticResult` rule |
| **Publish results**, with "They publish themselves in about 4 min" when `publishes_itself` is on | `official_results_publish` (JSON) = `PublishRoundResults`. The question before it is the desk's, from `assets/official_results_desk_publish.js` (`missingAtPublish()`, `heldRefs()`). The time = `PublishOnlineRoundWhenDone` (`TIME_UP_QUESTIONS_MS` after the end, at the latest `GIVE_UP_MS`): "once nothing waits, at the latest 19:52" |
| **Next: Pairs 1 · planned 20:00** with the staying line and "Bring everyone to Pairs 1" (outline) | `_staying_people.html.twig` |
| Quiet: "Change a time…" (`results_desk` with `?return`), "Excel" (`results_desk_export`) | existing routes |

**Solid button** = the control room's own rule, `control_rows.js` `endedLeadsTo()`: **Review · N** while finishes wait
for a host (Publish an outline then), else **Publish results**. The mockup's note ("Check 2 results" as an outline before a
solid Publish) is the other way round; this contract keeps `endedLeadsTo()`, decided in the 21 Dec rehearsal (§10 Q8).

**Publishing that needs the desk.** When the round's secret puzzles were never revealed by the stopwatch (a test run:
the desk's "Also reveal the hidden puzzles now", `revealMissed`), or runs solved in advance wait (`online_advance.held_publish`
/ `unchecked_publish`), Publish leads to the Results desk with `?return`, where the full dialog is. Rare on the evening;
everything else publishes in place.

**⋯ More (After):** Results desk, Review, Unpublish is **not** here (desk only).

### Results (everything settled, or the day is over)

| Block | Reuses |
|---|---|
| A line per round: "Solo 1 · published · 12 results · View" | `GetRoundResultsOverview` per round (or one statement for the day - measure in slice 2), public round page links |
| Unofficial times waiting (only when the round allows them) | the desk's section: link `results_desk#…` (Accept / Refuse stay there) |
| Giveaways | `online_giveaways` link |
| The lounge: "Close the lounge" / "Moderate the lounge" | `online_moderation` link |

**Solid button:** none (a quiet "All done. Thank you!" line), or "Publish results" when a round is still unpublished
at the day's end.

### Clicks per round (estimate, to measure in the slice 5 walk)

Before: Start my camera (1), Go live (2), Start Solo 1 in 10 s (3), its question (4). Live: "Show live" suggestion (5),
one reply or "Use this time" (6), Hold to talk once (7). After: "Show the results" suggestion (8), Publish (9), its
question (10). Next round: Host scene (11), Start Pairs 1 (12). Check-in answers are not counted (they depend on the
people).

---

## 4. The right column

Always there: **Stage**, **Talk**, **Messages**, in that order (mockup h-1 shows Stage and Messages, h-2 Talk first while
running: the order stays fixed, so nothing moves under the host's finger). Outlines only (§3).

### Stage

Reuses the stage tab's controls and `stage_layout.js`. The stage page's controls move into
**`templates/online_stage/_controls.html.twig`** (the preview box, the scene buttons, the suggestion, own camera and
microphone, Go live / Off air, Next / Back), included by `templates/online_stage/page.html.twig` as before and by the
Event day page with `compact: true`. The controller stays `assets/controllers/online_stage_controller.js`; with
`compact` it:
- shows no slide management (upload, order, hold back, remove stay on the stage page, reached by ⋯ More "Stage and
  slides"); Next / Back of the slide on air stay;
- draws the suggestion (`StageHostView::suggested()`: "Show the host" before a start, "Show live" while a round runs,
  "Show the results" after one) as a **coral outline**, never `btn-primary`;
- shows "Go live" as a coral outline once the camera runs (it is `btn-primary` on the stage page today when there is no
  video).

Scenes in this order: **Host · Slides · Live · Results · Break** (`StageScene` host, presentation, live, results, break;
"Slides" is `online_stage.scenes.presentation`'s word on this page - new key, the stage page keeps its own). The preview is
drawn by `stageLayout()` with the hosts' cameras, the slide on air, and in Live up to 9 puzzle cameras
(`LoungeWall::forHosts()`, `LIVE_PUZZLES_COMPUTER`) and the results (`stage_results.js` `drawStageResults()`). The
preview line says who sees it: "What every phone shows before the start" / "Finishers see this. People solving see
nothing." (`StageAccess`: `still_solving` gets no picture).

Writes: `online_stage_act` = `SetOnlineStage` (`StageAct`: scene, go_live, off_air, join, leave, next, back), with
`version` (a click on an old one = `outdated`, the page shows the stage as it is now). State: `online_stage_state`.

Not built and not in B1: "Invite a finisher…" (mockup h-2) needs "Ask to the stage" (spotlight writes, `StudioInvite`
with a place - `docs/TODO.md`). The page shows nothing for it (§10 Q7).

### Talk - what exactly hears the host's microphone

The mockup's caption ("Only people who chose 'Hear the talk' hear you while they solve") is **wrong**. From the code
(`assets/online/host_voices.js`, `LiveVideoKeys::moderator(calls:)`, `compete_video_runtime.js` `syncVolume()`):

- A host's microphone is one of two things, told by the identity our server gives with the key:
  - **a call** (`h:{id}call`, only for a key asked with `"call": true` - today only the control room's): **always heard
    by every page in the day's hall, whatever the stage does** - also people still solving who never turned on "Hear the
    talk". Their phones only lower it around the countdown's beeps, GO and the time's-up alarm (`voiceVolume()`,
    `VOICE_DUCKED`);
  - **the stage's** (`h:{id}`): heard only while the stage is on air (`live`), and by somebody solving only with "Hear the
    talk" on (`lounge_talk_panel.js`).
- Who does **not** hear a call: every page that is not in the day's hall. From `compete_video.js` `hallPlan()`: no media
  server or the round's live video off, a page not entered, an organiser's preview, a dead link, a guest who is in the
  studio (the studio takes the phone out of the hall), and a device that is not ready on one of `PUBLISH_SCREENS`
  (`waiting`, `countdown`, `running`, `finished`, `timeup`, `after`) - since #1125 every page gets ready by itself at the
  countdown, so at GO that is everybody with live video. A paired second screen (`room: 'screen'`) is in the hall. Not
  the public watch page either (the round's studio, another meeting). **To confirm in slice 3:** whether a camera-only
  paired device plays the call ("one camera, one sound", `devicePlan().sound`) - the runtime subscribes to the host's
  microphone by `hostVoices()` alone.

So the Talk card says (new keys `online_event_day.talk.*`):
- title **"Talk to everybody"**;
- help **"Everybody in the video room hears you at once - also the people still solving. Their phones lower your voice
  around the beeps and GO."** The stage's microphone is the other one, and it is not "finishers only": it reaches the
  lobby before the start, the finishers, and solvers who turned on "Hear the talk", while the stage is live. The Stage
  card's microphone line says that, not the Talk card;
- buttons as today: "Turn on the microphone", then **Hold to talk** (or Space), "Keep talking" on touch screens
  (`console_talk.js` `talkReducer`, `spaceTalks()`; the latch is the phone's way, since holding a button while reading
  is hard). Hold to talk is a **red outline** on this page at every moment (today `btn-danger` solid until the round
  ends: the rule "one solid button" wins here).
- "Talking to the participants: Eva" when another host talks (`speakingHosts()`).

**How Talk fits "one session"** is §6: the call needs a call identity, which one session cannot have beside the stage's.

### Messages

Reuses `templates/online_rounds/_messages.html.twig`, `_messages_list.html.twig` and
`assets/controllers/online_messages_host_controller.js` (Reply, Handled, "Use this time" = review `?moment=` or desk
`?time=`). Two changes for a page of a whole day:
- **The list is the day's**: every round of the day, newest first, the round's name on each message when the day has
  several. Gap: `GetOnlineHostMessages::ofRound()` gets a sibling `ofRounds(list $roundIds)` (one statement,
  `round_id IN`); the controller subscribes to `OnlineMessageSignal::hostsTopic()` of every round of the day, 20 s poll
  behind them as today.
- **"Message to everybody…"** is one outline button that opens the box (presets "Restart", "Please wait", "Go on" fill
  it, `online_round_message_send` = `SendOnlineHostMessage`, ≤ 300 characters). It goes to **the phase's round** (the
  live one, else the one Before, else the one After). A phone reads its link's round and, while it stays with a round
  that is over, also the next one's messages (`ApiMessagesController` `next`). So a message sent Before Pairs 1 reaches
  the people of Pairs 1 and whoever still looks at Solo 1 and plays Pairs 1 - **not** somebody who played only Solo 1.
  The box says whom it reaches: "Goes to everybody in Pairs 1". A day-wide message is a gap (§10 Q4).

### Lounge (after a round)

One quiet line under the Stage card while the day's lounge is open: "Lounge open · Moderate the lounge"
(`online_moderation`). Counts and "Invite to the stage" from mockup h-3 are not built (no host-side count of lounge
people exists; "Ask to the stage" is in `docs/TODO.md`).

---

## 5. Live updates

**One page, no navigation.** The page is drawn once. The **main column is swapped only when the group changes**
(Solo 1 → Pairs 1, or → Results): the page fetches `?part=main` and replaces that element; Stimulus disconnects the old
`online-control` controllers and connects the new ones. **Steps inside a group are never a swap:** a group's part holds
Before, Live and After, and the running `online-control` controller shows the one that fits, as it does on the control
room today - so the controller holding a countdown is never replaced seconds before GO. The After step's results block
loads its rows into the part when After begins. The right column and the phase bar's element are never replaced, and the
page never reloads itself (a reload leaves the video room, §2).

**Known limit until slice 4:** in slices 1-3 the cameras and Talk belong to the core's `console_video.js`, which closes its
hall link on `disconnect()` (`online_control_controller.js` calls `this.video?.close()`). So a group change rejoins the
hall for the grid (about 2 s) and turns an open Talk microphone off. A group changes at Publish or at the next Start,
rarely while somebody talks. Slice 4 moves the session to the page and ends this.

**The day state** `online_event_day_state` (JSON): the phase (kind, group key, step per round), per round its clock
(`RoundClock::toArray()`), `resultsPublishedAt`, `publishesItself`, `toConfirm`, entered/finished counts, staying count
(Redis, `NextRoundTaps`), the waiting check-in count, `serverNowMs`, and a Mercure subscription for the topics below.

| Source | What | When |
|---|---|---|
| Mercure, public | `/round-stopwatch/{roundId}` of **every round of the day** (`OfficialResultsSubscription::stopwatchTopic()`): clock pushes, `online.board`, `online.stage`, `online.puzzle`, `online.settings` | day state read 700 ms after a push (one read for a burst); `online_live` at once |
| Mercure, private | the official results topic of every round of the day (`OfficialResultsLiveUpdates::topic()`): publishing by a host or by itself, results entered | day state read. Gap: `OfficialResultsSubscription` has `forRound()` and `forRounds()`; the page needs both kinds for a list - a public `forEventDay(list $roundIds)` |
| Mercure, hosts | `OnlineVenueLiveUpdates::attendanceTopic()`, `StageSignal::hostsTopic()`, `LoungeSignal::hostsTopic()`, `OnlineMessageSignal::hostsTopic()` per round | the part that listens reads (check-ins, stage, lounge line, messages) |
| Poll | `online_live` of each round of the phase's group | every 2.5 s, 1 s in a countdown (`online_control_controller.js` `POLL_MS`, `COUNTDOWN_POLL_MS`), none while the page is hidden |
| Poll | day state | every 15 s, and once 1.5 s after a round's `endsAtMs` |
| Poll | stage state | every 5 s (`online_stage_controller.js` `POLL_MS`) |
| Poll | messages, check-ins | every 20 s (their controllers' `POLL_MS`) |

**Streams.** Each part keeps the stream it has today: the control core its `OfficialResultsEvents` (a private token
stream per round), and the messages box, the check-in list and the stage each a `VenueLive` (`online_venue_live.js`,
public topics); the day state adds one `OfficialResultsEvents` for its topics. That is about 5-6 streams on one page
(one more per extra round of a group), each reconnecting by itself (1, 2, 5, 15 s, then every minute, with
`Last-Event-ID`) and reading its own state once it is open again. Over HTTP/2 to one host that is fine; one shared stream
is a later clean-up, not needed for February. **Guess:** the count, to be read in the slice 1 walk.

**Reconnect.** When a stream comes back, or the page is shown again, every part reads once (`assets/refresh_coalesce.js`:
shown again and the stream's return are one read). A failed poll backs off as the control room does (`BACKOFF_MS` 5, 10, 20, 30 s). **The
host's own lost connection never turns everybody "Offline"**: after 10 s without an answer (`freshness()` in
`control_rows.js`) the page draws the last state, greys the clock and the counts and says "Not updated for 45 s - check
your connection". The phase bar does not jump on stale data; only the twin's clock-based moves (a countdown reaching GO, a
time limit) still happen, since they need no answer. Video reconnects by itself (`RoomLink` `RECONNECT_MS`, `REJOIN_NEEDED`
after a lost publish - venue-parts.md §3 "A host back after a lost connection joins anew").

**Statement budget** (pinned in `tests/Controller/OnlineEventDay/EventDayQueryBudgetTest.php`, same count for 2 and 42
participants and for 1 and 3 rounds):

| Request | Budget | Note |
|---|---|---|
| day state | ≤ 5 | `LoungeDays::allOf()` 2, `GetOnlineRoundsWaiting` 1, `GetVenueCheckInsWaiting` 1 (the waiting count for the tab's dot), frame-free. **Guess** until measured in slice 1 |
| check-in list part | as the attendance page's list | `GetVenueAttendance`, existing; on its signal + 20 s |
| `online_live` | 2 | existing, `OnlineLiveQueryBudgetTest` |
| stage state | as today | **not measured yet**; slice 3 pins it in `OnlineStageEndpointsTest` (+1 row read in Live, venue-parts.md §3 "As built: Live") |
| messages of the day | 1 | `ofRounds()` |
| `?part=main` | the control room page's own count per round + the results block's | only on a phase change |

Per host page in a running round, roughly: `online_live` 24 × 2 = 48, stage 12 × (guess 4) = 48, day state 4 × 4 = 16,
messages and check-ins ~6 a minute: **about 120 statements a minute**; five hosts about 10 a second. **Guess** - measure
in slice 2.

---

## 6. Video: one session for the page

### What exists

- The control room joins the day's hall through `RoomLink` (`assets/online/console_room.js`) with **`call: true`**
  (`console_video.js`): its key's identity is `h:{id}call`, its microphone is a call.
- The stage page joins the **same hall** (the key of `online_video_token` of the day's first round, room `hall`) without
  `call`: identity `h:{id}`, camera and stage microphone (`host_publisher.js`).
- A host with both tabs open is two peers of one person today; `hostVoices()` plays the stage's microphone at volume 0
  while the call is open, so the voice is never doubled.
- The hall belongs to the day (`LiveVideoScope::hall()` = `hall:{competitionId}:{Y-m-d}`), so **every round of the
  evening is in one meeting**: a phase change never needs another connection.

### The contract

1. **One receiving session per page**: a page-level `RoomLink` to the hall with the stage's identity (`h:{id}`), owned
   by a new module **`assets/online/event_day_hall.js`**. The camera grid (`console_video.js`) and the stage
   (`online_stage_controller.js` in `compact`) both get this session handed in instead of making their own. Gap: both
   create their own `RoomLink` today - `ConsoleVideo` gets an option `link` (an existing session) and the stage controller
   the same, each keeps its own when not given one, so the control room and the stage page stay as they are.
2. **One subscription book**: `assets/online/hall_subscriptions.js` counts who asks for which peer and kind
   (`video`, `audio`) and at which layer; a peer is unsubscribed only when nobody asks for it, and the largest layer asked
   wins. The grid and the Live preview often show the same puzzle cameras: one subscription, the same track in two
   `<video>` elements. (The compete page already keeps the lounge and the stage from unsubscribing each other's tiles;
   the hosts' side has no such book yet - a gap.)
3. **Talk is a second, send-only peer while it is on.** Pressing "Turn on the microphone" joins a second `RoomLink`
   with `call: true`, audio only, subscribing to nothing (`MANUAL` mode: nothing arrives). It leaves when the host turns
   the microphone off or leaves the page (`sayGoodbye()`). Why: whether 150 solving phones hear a voice is decided by the
   identity our server puts in the key (`LiveVideoIdentity::call()`), never by anything a page says in the room - that
   is the safety property of `host_voices.js`, and one key has one identity. It is the same pair of identities as
   today's two tabs (control room + stage), which are measured. **Two SDK sessions in one document joining the same
   meeting are not measured** (one SDK chunk, two `meeting` objects, two microphone clones of one device): a guess until
   a spike proves it, and that spike is **the first step of slice 3**, where the compact stage and the core's call link
   first stand on one page. The receiving session must not play the page's own call back (its own `hostPerson()`); check
   that in the same spike, with how the stage page filters its own host today. The alternative (one session, a call flag
   our server tells) is §10 Q1.
4. **Without live video** (no `REALTIMEKIT_*`, or no round of the day has video on): no session; rows instead of tiles
   (`control_rows.js`), the stage preview shows slides, results and the logo with the video-down line, Talk is not shown.
   Video is on for the page when `LiveVideoSettings::isAvailable()` and any round of the day has `videoEnabled`.

### Tiles and performance with 150 cameras

- **Order**: needs help first, then still solving, finished last: `control_rows.js` `rowOrder()` over `rowState()` for
  tiles as for rows (offline, late, camera off, not started with time running, never opened - `urgencyOf()`). Nothing
  re-sorts while a tile is open or 3 s after a touch (`HOLD_ORDER_MS`). Today the video console orders by
  `console_grid.js` `orderTiles()` (finished first, newest finish on top), so this is a change for the Event day page only
  (a `order: 'help-first'` option of `ConsoleVideo`; the control room keeps its order).
- **A page of tiles**: **16 on a computer (4 × 4), 6 on a phone (2 × 3)**, with "Show all 150" paging as today
  (`pageOf()`, `config.pageSize` already exists). Today's page is 25. **16 is the number the load test plans** ("5 hosts
  each watching pages of 16", venue.md §2.5, go/no-go by 8 Jan); only 5 small tiles were measured so far. The numbers
  stay **pending the 8 Jan run**: if 16 small tiles do not stay on the small layer there, the page size goes down.
- **Layers**: tiles ask for the small layer (`q`, 320 × 180, about 150 kbit/s, `realtimekit_layers.js`), the
  spotlight for `h`. The stage preview in the right column is about 340 px wide, so it asks for the small layer of the
  hosts' cameras too (a host's camera at full size is 2.5 Mbit/s). Rough download on a computer: 16 × 150 + one
  spotlight 900 + preview ≤ 9 more × 150 = **about 4.6 Mbit/s** (guess, the shared tiles make it less).
- **Nothing is received that is not on screen**: a page turned away unsubscribes at once; on a phone the stage preview
  is subscribed only while its sheet is open; a hidden page keeps the session but lets every camera go (the stage page
  already mutes and lets go off air).
- Joining the tiles is staggered as in the lounge (`LOUNGE_NEW_TILES_PER_STEP` per `LOUNGE_TILE_STEP_MS`), so turning a
  page is not a burst of 16 at once.

---

## 7. Per platform

| | Layout | Why (guideline) |
|---|---|---|
| **Web, computer (from 992 px)** | Two columns: the main column (about two thirds) and the right column (one third, sticky while the main column scrolls). Phase bar under the event's head. Space = Hold to talk (`spaceTalks()`), keys for the spotlight as today | `organizer-pages.md` rule 9: columns from 992 px. A computer is where a host runs the evening; the stage and the microphone must never be a scroll away |
| **Web, phone (below 992 px)** | The main column first, full width. A bar fixed at the bottom with three buttons, **Stage · Talk · Messages** (each with its state: "On air", "1 new"), opens a bottom sheet: a `<dialog>` with a grabber, ✕ and swipe down to close; one sheet at a time, its three parts as tabs inside it. In Talk the hold button is 56 px high, "Keep talking" beside it | Nothing below 44 px (rule 8). A web sheet needs its own visible ✕ and a swipe, because a website has no system Back of its own to rely on (the February plan's platform table) |
| **iOS app** | The same page in the Hotwire Native shell (portrait only). The sheet looks like an iOS sheet (rounded top, grabber, swipe down). The back swipe and ‹ close an open sheet first, through the `leave-guard` bridge component held only while the sheet is open (`native_leave_guard_controller.js`, as the result window does in `result_panel.js`). Camera and microphone prompts come only on the host's tap ("Start my camera", "Turn on the microphone"). No "Share my screen" (no `getDisplayMedia`): the line "Sharing a screen needs a computer" | Human Interface Guidelines: sheets are dismissed by swiping down, Back never leaves the screen while a sheet is up; permission prompts at the moment of use. No native sheet component exists in the shells, so this is a web sheet styled like iOS - **not walked on a real iPhone yet** |
| **Android app** | System Back closes the sheet first (`native_overlay_controller.js` closes `dialog[open]`, bridge `overlay` held only while one is open). Material 3 bottom sheet: solid surface, drag handle, scrim. Solid top bar, no Liquid Glass | Material 3: system Back dismisses the topmost overlay before it navigates. **Not walked on a real device yet** |
| **Both apps** | A `leave-guard` question ("You're on air - leave the event day?") only while the host is on air or Talk is latched open; otherwise Back leaves normally. The page is never cached: it goes into `NativeSnapshotPolicy::NEVER_INSTANT_ROUTES`, stays class C (fetched fresh, never kept for Back) and stays out of `REVISIT_ROUTES` (a refresh in place morphs `<main>`, which must never touch the video session) - `NativeSnapshotPolicyTest` | Never stale data on a cached page, and no surprise question when nothing would be lost (CLAUDE.md "Three platforms") |

No second Back: the page has no "‹ Back to …" link of its own except with `?return` (`web-back`, `NativeBackLinkTest`).

---

## 8. What stays on the old pages, and the links between them

No route is removed, renamed or redirected. Two hosts on two devices may use any mix: everything talks to the same
endpoints and follows the same pushes.

| Page | Stays for | Links |
|---|---|---|
| Control room `online_control_room` | one round in depth; a second host on another device | gets one quiet line at the top "Run the whole evening on one page: Event day" (`online_event_day?round=`); the Event day page's ⋯ More has "Control room of Solo 1" |
| Stage `online_stage` | slides (upload, order, hold back, remove), Share my screen on a big screen, Public broadcast tab, other days | ⋯ More "Stage and slides"; the stage page gets a quiet "Event day" link beside its tabs |
| Check-ins `online_venue_attendance` | the full list: arrived, not on the list, missing, replaced, Take back | "See everybody" in the Check-in block |
| Lounge moderation `online_moderation` | take out, ban, chat reports | the lounge line; ⋯ More |
| Round Stopwatch `manage_round_stopwatch` | **Reset** (the way back after a test start) | ⋯ More, per round |
| Review `online_review` | one person per screen, the photos | "Review · N" with `?return=` back to the Event day page |
| Results desk `results_desk` | corrections, unofficial times, export, Unpublish, publishing that needs the full dialog | "Change a time…", ⋯ More |
| Online timing `online_links` | set-up, personal links, join link | on the day, the row of a due or live round gets "Event day" as its button (§10 Q3 for "Start timer") |
| Event Overview `manage_competition`, More | | on a day with an online round today, the Overview's round card leads to the Event day page; More's "On the day" starts with "Event day" |

**⋯ More of the Event day page** (page-wide, after the phase's own items): Personal links, Online timing, Check-ins,
Stage and slides, Lounge moderation, Public broadcast (`online_studio`), Giveaways, Stopwatch screen, Screens & stream
(`competition_displays`, toolkit only), Timing accuracy (`online_accuracy`), Analytics studio, Participants sheet, Other
days.

**Names.** "Event day" is a new page name; it goes into `OnlineTimingMenusTest::testEachPageHasOneNameWhereverItIsLinked`
with its own title key (`online_event_day.title`). `organizer-pages.md` already has a section called "The event day"
for the hall tools (§10 Q10).

---

## 9. Delivery slices

Each slice is a PR that ships on its own, behind no flag (the old pages stay), with its tests, 6 locales, and a headless
Chrome walk with `--mute-audio` at 390 px and 1440 px. They start after #1124 and #1125 merge on 24 Dec. Dates are
targets inside the plan's 15 Jan - 5 Feb window.

### Slice 1 - the page, the phase bar, Check-in and Start (no video work)

- Route, access, empty state, `?day=` / `?round=`, frame (§1); the event's head with an "Event day" pill instead of the
  tabs (gap: `event_manage/_layout.html.twig` has no way to leave its tabs out; a new `tabs: false` variable, the phase
  bar takes their place).
- `EventDayPhases` + `event_day_phase.js` + `event-day-phase-cases.json`, the day state endpoint, the phase bar, looking
  at a phase (§2).
- `_control_core.html.twig` extracted; the main column includes it for every step. So Before, Live and After **all
  work** from slice 1 with the control room's own blocks (After still links to the desk to publish). With live video
  the core loads `console_video.js` as the control room does today (its own hall link; one extra connection, as with a
  control room tab - fine until slice 4).
- The Check-in block (waiting requests via `_attendance_list.html.twig` `section: 'waiting'`).
- The right column holds only the day's Messages box for now (`ofRounds()`), so the page is usable for a whole round.
- Entry points: More "On the day", the Overview's round card on the day, the control room's and stage page's quiet links.
- Tests: `EventDayPhasesTest` (every row of the fixture), `tests/online-event-day-harness.mjs` (the twin on the same
  fixture, the bar, the look, **at most one visible solid button in every state**), `OnlineEventDayControllerTest`
  (access: host, organisation team, referee 403, other organiser 403, draft, no online round, `?day=`, `?round=`),
  `EventDayQueryBudgetTest`, `OnlineControlRoomControllerTest` + harness unchanged (the extraction changes nothing),
  `OnlineTimingMenusTest`, `PrivateAddressCanaryTest` (`day`, `round`, `part`, `look` are not secrets: its lists),
  `NativeSnapshotPolicyTest` (never instant), `HtmlEscapingCanaryTest` (check-in names and messages on the new page),
  `OnlinePluralMessagesTest`, `NativeBackLinkTest`.
- Walk: a two-round demo event with a venue: check in two phones (one request to answer), start Solo 1 from the page,
  watch it run, End now, see After, publish at the desk, see the phase move to Pairs 1, a Reset moves it back.

### Slice 2 - Live and After done properly, and Results

- Live: "Everyone finished - end the round" as the solid button; tiles in `rowOrder()` (`ConsoleVideo` `order:
  'help-first'`), page size 16 / 6 from `config.pageSize` (pending the 8 Jan run).
- After: the results block with Publish in place (`official_results_publish`, `official_results_desk_publish.js`), "They
  publish themselves …", the desk fallback (`revealMissed`, held runs), Next card with staying people.
- Results phase.
- Tests: harness (solid button = `endedLeadsTo()`, publish question names who has no time, desk fallback),
  `OnlineEventDayPublishTest` (publish from the page = `PublishRoundResults`, a second publish changes nothing, the
  phase moves on), `online-console-harness.mjs` (help-first order, page size), budget for `?part=main` in After.
- Walk: a camera round with a late Done (waits for a host: Review solid), publish in place, publishing by itself.

### Slice 3 - the right column and the phone sheet

- **First step: the spike** of two RealtimeKit sessions in one document in the same meeting (§6 point 3), on the real
  service: both join, the call is heard by a solving phone, the page does not hear its own call. If it fails, Q1's
  alternative comes back to Jan before anything else in this slice.
- Stage: `_controls.html.twig` extracted from the stage page, `compact` mode (§4). Talk moved into the right column with
  the corrected text, still on the control core's call link (only the group's first core loads Talk - `talk: false`
  for a second round's core, so there is one call peer). Messages as in slice 1.
- Phone: the bottom bar and the sheet (web, iOS styling + `leave-guard`, Android `overlay`).
- Tests: `online-stage-harness.mjs` (compact: no slide management, suggestion as outline), `OnlineStageEndpointsTest`
  (pins the stage state's statements), harness (one sheet at a time, ✕, swipe, Escape; one solid button with the
  right column in), the new Talk keys in all 6 locales (`OnlinePluralMessagesTest`, the missing-translations check).
- Walk: a host on a 390 px phone runs a round with the sheet; a second host on a computer switches scenes - the
  `outdated` refusal is seen and the stage is right on both.

### Slice 4 - one hall session

- `event_day_hall.js`, `hall_subscriptions.js`, `ConsoleVideo` and the stage controller take the given link (§6); Talk
  becomes the send-only call peer joined on "Turn on the microphone".
- The receiving session does not play the page's own call (proven by slice 3's spike, now pinned in the harness).
- Tests: `online-event-day-video-harness.mjs` (fake session: one join for grid + preview, refcounted subscriptions, a
  phase change keeps the session, Talk joins a second peer only while on, never subscribes), `online-host-voices-harness.mjs`
  unchanged, `RealtimeKitRequestsCarryNothingOfOursTest` unchanged.
- Walk on the real RealtimeKit service (the `msp-spike-test` app): one host page = 1 connection in Cloudflare's live
  count (2 while talking); a phone still solving hears Talk; a finisher hears the stage microphone only while on air;
  reconnect after a cut (`REJOIN_NEEDED`).

### Slice 5 - the way in, and the apps

- "Start timer" (`OnlineRoundStartPage::ROUTE`) leads to the Event day page for a round of today (§10 Q3); the Round
  Stopwatch keeps Reset and stays reachable from ⋯ More.
- Docs: `online-competitions.md` (or `online-live.md`) rule lines, `organizer-pages.md`, `STATUS.md`, and the CJPA host
  guide's evening part pointing at this page.
- Apps: walk in the iOS and Android shells (simulators; real devices in the plan's 5 - 20 Feb window).
- Tests: `OnlineTimingMenusTest` / the "Start timer" tests for the new target, `NativeNoDeadTapsTest` if a link changes.
- Walk: the whole evening, one host, one tab, counting the clicks (§3's estimate of 12).

---

## 10. Open questions for Jan

| # | Question | Recommendation | Why |
|---|---|---|---|
| Q1 | **Talk on one page:** a second, send-only peer with the call identity while the microphone is on (§6), or one session where our server tells which host is "calling"? | **The second peer**, if slice 3's spike shows two sessions work in one page. | It keeps today's identities (control room + stage tabs, measured) and their safety: the identity in the key decides who 150 solving phones hear, and no page can claim it. Two sessions in one document are not measured yet - the spike comes first. A server-told call flag means a new message, a push on every press (latency on push-to-talk) and a change to every phone's `host_voices.js` six weeks before the event |
| Q2 | When does the page move on from a round: **at Publish** (or publishing by itself), or at the round's end? | **At Publish.** | Publishing is the round's last job, and the phase is where the next step is. With `publishes_itself` on it happens by itself at the latest 30 min after the end, and starting the next round early always wins anyway |
| Q3 | Should **"Start timer"** (Online timing, the event page, the Get ready tip) lead to the Event day page for a round of today, instead of the Round Stopwatch? | **Yes, in slice 5**, after the walk. | One way in on the evening. The Round Stopwatch keeps Reset and stays in ⋯ More. Not earlier, so a February test can still run on today's pages if B1 slips |
| Q4 | **"Message to everybody"** reaches the phase's round only (§4). Do we need a message to the whole day? | **Phase's round for February**; a day-wide message only if the CJPA test shows a need. | It works with today's messages and phones. The case it misses (somebody who played only Solo 1 and stays on its result while Pairs 1 waits) is rare, and the box says whom it reaches |
| Q5 | **Tiles per page:** 16 on a computer and 6 on a phone (today 25)? | **Yes, pending the 8 Jan load test.** | 16 is what the load test measures; 25 small tiles were never measured; a phone on mobile data should not pull 25 cameras |
| Q6 | On the day, should the event's **Overview** lead straight to the Event day page? | **Yes**, the round card's button on a day with an online round today. | Hosts start at the Overview; "every way that means the event goes to its Overview" stays true, and the next step from there is the evening |
| Q7 | **"Invite a finisher to the stage"** (mockup h-2) needs "Ask to the stage", which is not built. In B1? | **No, after February.** | It is a new write path (spotlight, `StudioInvite` with a place) and not needed to run the evening; the lounge and the stage already work without it |
| Q8 | After a round with results that wait for a host: **Review solid and Publish an outline** (today's `endedLeadsTo()`), or the mockup's note (Publish solid, "Check 2 results" an outline)? | **Keep `endedLeadsTo()`.** | Publishing with results still waiting leaves them out of the published list; the 21 Dec rehearsal settled this order for the control room, and one rule for both pages |
| Q9 | In the apps, should **Back ask** while the host is on air or Talk is latched? | **Yes, only then.** | Leaving takes the host off the stage for everybody; otherwise Back must just work |
| Q10 | **The page's name**: "Event day" is also the title of `organizer-pages.md`'s section about the hall tools. | **Keep "Event day"** for this page and rename that section to "Tools in the hall" when slice 1 lands. | It is the word in Jan's approval and the mockups; the section is a doc heading, not a page name |
| Q11 | **Rounds starting together** (divisions): one "Start both in 10 s" sending two starts at the same moment, or two separate Start buttons? | **"Start both"**, with a refusal of the second said and its own Start offered. | One solid button and one moment for everybody; no new message. Not walked before February (guess: CJPA has no parallel rounds) |

---

## Not in B1

Venue door (A1), get ready and lobby (A2, A3), the result sheet and lounge tabs (A4), the word list (A5), the one-page set-up
(B2), names and round gaps (B4 - this page shows B4's "not in Pairs 1" line once B4 builds it). "Ask to the stage", side by
side, winner and the puzzle wall picked by hand stay in `docs/TODO.md`.
