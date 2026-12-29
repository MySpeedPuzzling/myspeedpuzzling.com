# The "I'm ready" step - informative, optional, never blocking

As built 2026-12-21 (branch `online-ready-step-optional`, PR #1125 - it merges after the live demo of 23 Dec).

Jan, 2026-12-21: *"regards the ready - it should not be blocking and is only informative and should be optional +
configurable -> to skip at all asking participants to be ready - i do not want to remove it but if organizer chooses to
make the process easier we can skip it completely"*. Confirmed the same day: a camera round whose camera is off at GO
goes to the running screen with a one-tap "turn it on" bar, Done works, the result waits for a host's check and never
confirms by itself; the switch starts on for every round and is turned off per round (round settings, the wizard's
"More options").

## The setting

- `online_round.asks_ready` (boolean, default `true`; migration `Version20261221081309`). Changed by
  `OnlineRound::changeReadyStep()` - never locked, also while a round runs.
- Edited where camera mode and automatic results are: the round's Online timing settings (a line of its own,
  `#setting-ready-step`, `online_rounds.settings.ready_step.*`), the season page (`series_online_timing`, in "More"), the
  wizard's Extras step (`onlineAsksReady`, under "More options" of an online event, after the online timing row of an
  in-person one; shown while Online timing is switched on). `UpdateOnlineRoundSettings::$asksReady`,
  `SetUpOnlineTimingForRounds::$asksReady`, `SaveEventWizardExtras::$onlineAsksReady`.
- Copied by "Duplicate" (`OnlineRound::copyTo()`, `DuplicatedOnlineRoundTest`, venue-parts.md "As built: season").
- The phone reads it as `round.settings.asksReady` - **sent only when it is off** (`OnlineParticipantSettings::toArray()`),
  so every round of before keeps its settings hash and no open phone refetches its state on the deploy; a missing key =
  on (`compete_flow.js asksReadyOf()`). Turning it off pushes the phones to refetch (the settings hash changes).

## The page (`compete_flow.js autoReadyStep()`, `compete_controller.js autoReady()`)

Asked on every frame, before the screen is chosen. The page gets ready **by itself** - the same `device.ready` as the
tap's, marked `auto: true`, and `progress.ready` - when:

- **With the step** (on): the Get ready screen stays as it was (checks, "I'm ready"), it only informs. A page that never
  tapped gets ready by itself once the round **counts down or runs** - with the synced clock and the camera on at once,
  else after `AUTO_READY_CLOCK_WAIT_MS` (4 s) of waiting without them. So GO comes to everybody.
- **Without the step** (off): from the welcome straight to the lobby (`screenFor()` never answers `checklist`), ready by
  itself there once the clock is synced and - in a camera round - the camera is on (the lobby starts it, as it always
  did: `cameraWanted()` includes `waiting`). A start that came before the page was ready shows GO, never a Finished
  button of a page that is not ready; at the start it goes on after the 4 s like above.
- Never by itself: no welcome yet, no entry, a preview, a dead link, a second screen, a round that is over, or
  **another device holds the entry** (below). No heartbeat answered yet (`holderKnown`): it waits before the start;
  once the round counts down or runs it goes on after the same 4 s as for the clock - heartbeats failing or slow
  around GO never keep a puzzler from starting (the server keeps such a ready from a held entry, and the next answer
  that names another device still sends the page to "taken over").
- Asked from `render()`, which runs on `requestAnimationFrame`: a page that is not shown (phone locked, another app or
  tab in front) is asked only when it is shown again - then it goes on at once, or after up to 4 s more without the
  clock and the camera. Seen in a headless walk with a hidden tab: its start came 32 s late, as the GO itself does for a
  hidden page. On purpose - a page that is not shown films nothing and hears nothing anyway.
- The 4 s wait counts from the first frame of the countdown: in a walk (camera refused) the countdown showed, the page
  got ready with 3.3 s of it left, GO 13 ms late.

What the person sees when it went on without something:

- Clock not synced: the running screen with the bar "Your clock is not synced with ours yet…"
  (`compete.screen.clock_alert`, `data-compete-show="clockAlert"`, while competing and the round is live). The sync
  keeps going; the review's `clock_unsure` / `clock_ahead` flags and the 15 s late rule (`OnlineLateReport`) stay the
  guards. A Finished tap with no clock measure at all (`rtt_ms` null - no answer of the sync ever) of a device whose
  automatic ready said its clock was not synced (`auto` + `clock.rttMs` null) gets `clock_unsure` **without seconds**
  ("The phone's clock was never synced - check the time", `…flag.clock_unsure_none`), and `OnlineAutoConfirmation`
  never confirms it (`OnlineReviewAssessment::tapOnClockNeverSynced()`). Only such devices: a page of before, or one
  that tapped "I'm ready", whose tap lacks a measure stays as it was. Known gap: the puzzler's page and the board say
  "saved" / "just now" for it until a host decides (`OnlineWaitsForHost` reads only finish events - the same gap as
  for `clock_ahead`, docs/TODO.md); publishing by itself still waits for it (a "just now" row holds it, up to 30 min).
- Camera not on (camera round): the existing red bar "The camera is off - tap here to turn it back on"
  (`cameraAlert`, `compete#restartCamera` - one tap). Finished works. The result **waits for a host**: the review's
  `no_camera` flag (`OnlineReviewAssessment::filmedByNobody()` counts any ready with `camera.ok` false as one that does
  not film - `readyWithoutCamera()`: the automatic one, the same page telling its roles again later without the camera
  ("Use as the Done button", the sound, a mode change), "Use this device instead" whose camera did not open; read for
  `no_camera` only, never for a pairing's camera holders), and `OnlineAutoConfirmation` never confirms a `no_camera`
  entry. The signal is **advisory**: the page itself says `camera.ok` - a host's check, never a proof of anything. Strict
  on purpose (Jan): a camera turned on later during the run does not take the flag away - the host looks; only a later
  ready of a device that says its camera is on counts as filming (as it always did).
- Sound and the screen lock: the welcome's tap ("I understand - continue", "Continue") now also unlocks the beeps and
  the host's voice (`unlockFromWelcome()`); a page ready by itself without an unlocked sound shows "Tap here once"
  (`touched = false`), as after a reload.

The lobby without the step shows the useful part of the Get ready screen as information
(`templates/compete/_lobby_setup.html.twig`, the rows from `_check_row.html.twig` and `_todo_row.html.twig` shared with
`_screen_checklist`): the short things (venue-parts.md §2 "As built: four short things"), clock, connection, uploads - a row that is fine hides (`compete.scss`), the part goes with the last one;
the camera's preview with its frame is the page's own. Not a panel (venue-parts.md §0) on purpose: the rows are the
controller's `paintChecklist()` rows (`this.checks` = name → every copy), a panel would need a second checklist.

## Pairs, teams and a person's other device - only one competes

A ready by itself **never takes the entry from another device that holds it** - two layers:

1. The page: it waits for the first heartbeat answer (`takenOverBy`; once the round starts at most 4 s, see above) and
   does nothing while another device is named.
   With the step it keeps its Get ready screen ("in use on another device", "I'm ready" takes over as before); without
   it shows the "taken over" screen, whose "Use this device instead" is the person's choice (`filmHere('claim')` →
   `takeOver()`: the camera first, then a ready with `takeover`, not `auto` - a camera that did not open is said with
   it, `no_camera`).
2. The server: `RecordOnlineEntryEventsHandler` decides an `auto` ready without `takeover` by `OnlineAutoReadyRule`:
   an entry nobody holds (or its own) it takes; another device's it never takes (no `ready_at`, no clock, no
   `activeDeviceId` change) - except **before the start, a ready with its camera on against a holder whose own last
   ready came by itself without the camera** (`OnlineEntryEventRepository::lastReadyOf()`): of two phones ready at once
   the one that films competes. "Before the start" by both clocks - the phone's moment **and** the server's arrival: a
   clock never synced can be seconds behind, and its ready arriving after GO must not take the entry from the one
   solving. A batch with a `device.ready` locks the online entry's row first
   (`OnlineEntryRepository::lockForUpdate()` = `SELECT … FOR UPDATE`), so two batches are decided one after the other:
   the first recorded holds, the second follows (a brand-new entry is created by one of them - the other's insert fails
   on the unique entry and is sent again, then it is the second). Such a batch takes its `received_at_ms` once the lock
   is held, so the stamps follow the order the batches were decided in. The review replays the readies before the
   start in that order (`received_at_ms`, then the phone's clock) with the same rule
   (`OnlineReviewAssessment::replayReadies()`), so a kept ready is no `takeover` - nor is a late phone's kept ready
   sent after the start: `devicesOfTheRun()` leaves out every ready the replay kept - and `no_camera` (`filmedByNobody()`)
   leaves out every ready the replay says the server kept: a camera-on ready of a phone that only followed never hides
   that the one competing had no camera. Left open: two batches stamped in the same millisecond are replayed by the
   phone's clock, which may name the other one - at worst a `takeover` flag for a host to look at, never another
   result. Pinned by `TwoDevicesTest::…TwoPagesReadyByThemselvesAtOnce…`, `…ReadyByItselfWithTheCameraTakesTheEntryOnly
   BeforeTheStart…` and `…ReadyWaitsForTheEntryLockedByAnotherBatch` (that one proves only that the lock query is
   issued: a second connection holds the row and the batch's `FOR UPDATE` times out). The lock also holds up, for that
   transaction's milliseconds, the other batches of the entry (their event's foreign key takes `FOR KEY SHARE`).

A phone of a pair/team that is not ready yet films where it gets ready (`compete_flow.js filmsBeforeReady()`): on the Get
ready screen (with the step an unready page is always on it, also while the round runs), and without the step in the
lobby and the countdown - once a heartbeat said nobody else holds the entry; a phone that knows another one holds it
films nothing (it follows). Without this, the camera would never open before the ready of a round without the step, and
every pair's ready would come without it after the 4 s (`no_camera`). A ready device telling its roles again (the
sound, a mode change, stale roles - `announceReady()`) opens its wanted camera first too, so the ready says it films;
while "Switch camera" in the round is turning to the other camera (`cameraSwitched`) it waits for the switch and tells
once, never opening a camera over it.

Two phones ready by themselves at the same moment: neither made a claim, so the one the server did not keep believes the
first heartbeat naming the other at once (`takeoverVerdict()` without a claim, no grace window) and gives way. Each page
beats once right after its automatic ready left the outbox (`noteAutoReady()` → `beatAgain()`), so the one that lost
hears it within about a second, not with the next beat. Which phone of a team holds the entry = the first ready the
server stored (or the one that films); the captain row (`ClaimOnlineTeamCaptain`) is still the first events POST, which
without the step is simply the phone opened first - it decides whose entry row it is, not who competes.

A paired Done-button device (`controls`) never takes the entry anyway; it goes on by itself while the filming device
holds it, waits for one to film before the start (`cameraMissing()`) and goes on at the start (`no_camera` holds what
nobody filmed).

## The hosts' numbers

- With the step: "Ready" as before; a page ready by itself counts like a tap (its `device.ready` sets `ready_at`).
- Without it "ready" means nothing (every page is ready as it comes in), so what is true is said:
  - Round Stopwatch: "%ready% of %entered% have the page open" (`competition.stopwatch.online_present`,
    `online_ready_controller.js` value `count: present` = `countsOf()`'s `online`).
  - Control room: "Here: N of M" (`online_rounds.control.summary.present`, `summaryOf(…, { asksReady })`).
  - The puzzlers' lobby: "3 of 5 people have joined" / "Joined: 2 of 6 pairs" (`compete.lobby.joined*`, the board's
    `counts.joined` - ready, or the live page wrote an event of its own (`GetOnlineBoardRows` `contacted`: the
    consent, a ready…), also one still waiting for its camera. Never the online entry alone: a run solved in advance
    has one too, and nobody but the hosts may notice it (`AdvanceRunSecrecyTest`);
    `lobby_panel.js readyCount()` falls back to `ready` for an answer of before). It counts contact ever (from Postgres,
    the shared board answer), not who has the page open now - a phone closed after its first event still counts; the
    hosts' numbers above are the presence. The page in the lobby counts itself (`shownCount(…, selfHere)`): a read
    from before its first contact never says "Joined: 0 of 1 pair" to the person standing in it (seen in the walk).

## Tests

`online-compete-harness.mjs` (three scenarios: with the step + never tapped + GO, camera/clock waits; without the step;
another device holds it / two phones / Done button), `online-compete-page-harness.mjs` (the real controller: running
screen after GO, Get ready without a start, the lobby without the step, a pair's other phone), `online-ready-harness.mjs`
(`present`), `online-review-harness.mjs` (`summaryOf` present), `online-round-screens-harness.mjs` (lobby joined texts in
6 locales; `joined`), `TwoDevicesTest` (kept from a held entry, takes a free one, `no_camera` held also after a
re-announce without the camera, simple timer confirmed, the race + the row lock, a Done on a clock never synced held),
`OnlineReviewAssessmentTest` (`clock_unsure` without seconds), the page harness's pair case (a fake camera: the camera
before the automatic ready, the follower films nothing, "Use this device instead" and a re-announce camera first),
`OnlineParticipantSettingsTest`, `OnlineRoundSettingsControllerTest`, `SeriesOnlineTimingControllerTest`,
`EventWizardOnlineTimingTest`, `DuplicatedOnlineRoundTest`.

Walked 2026-12-21 in headless Chrome (fake camera, solo camera round, review mode): with the step and never tapped →
running at GO, Finished recorded; without the step on a fresh phone → welcome, lobby, countdown, running, finished (never
the Get ready screen), the automatic ready 1.2 s after the consent, "1 of 2 have the page open", "Here: 1 of 2"; with
the step and the camera refused → the red camera bar on the running screen, Finished recorded, the review says "Nobody
filmed this round". Not walked: real phones, two phones of a pair.
