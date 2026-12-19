# Every phone starts at the same instant

Built 2026-12-16. Jan's ask: phones must start together however late the message reaches them; "especially the precision
is critical".

## The idea

The organiser's press becomes **one moment in server time** (`startedAtMs`). Every phone, the control room, the stopwatch
page, hall displays and competitor pages compute `countdown = startedAtMs − serverNow()` and
`elapsed = serverNow() − startedAtMs` on a clock synced with the server (`clock_sync.js`: `performance.now()` plus an
offset from the fastest of 8 samples, corrected slowly; the phone's own wall clock is never used). A message that comes
late makes the countdown shorter, never the start later. That part existed and was confirmed by the measurements below.

What could still go wrong was a phone that heard of the start only **after** GO. This page is about closing that.

## What was decided

### a. Every waiting phone hears of the start before GO

- **The phone beats every 3 s while a start may come** (`round_state.js` `waitsForStart()`, `HEARTBEAT_BEFORE_START_MS`):
  its round has not started, it is not entered in the round shown, or its round is over and the event has another one.
  It does so whatever the live stream looks like: a half-open connection looks fine for up to ~100 s and delivers nothing.
  Once its round runs: 15 s, or 5 s without a live stream, as before.
- **The heartbeat's answer carries the round's clock** (`clock`, the fields of the stopwatch push) and the page adopts it
  at once, no second request. Only a clock read later than the one held is taken (`asOfMs`, stamped before the row is read).
- **The cache never hides a start.** The heartbeat stays off Postgres (`OnlineAccessLight`). After the commit of every
  start, cancel, stop and reset, `RoundStopwatchLiveUpdates` drops the round's cached clock and starts a new cache
  generation for the event's links, so a page showing another round of the event is told of its own too.
- **The shortest lead is 8 s** (`ScheduledRoundStart::MINIMUM_LEAD_SECONDS`). Worst case with a dead stream **and** one
  lost beat: 3 s + 0.25 s (the page's tick) until the beat that is lost, 3 s until it is no longer waited for, the next one
  at once: under 7 s. A beat that is only slow still counts when its answer comes. `ScheduledRoundStartTest` keeps the three numbers in step.
- **Does the hub replay?** Not relied on: every (re)connect fetches the state, so whatever was published meanwhile is in it.

Other ways considered: repeating the push during the countdown does nothing for a dead stream; a longer lead only moves
the problem and makes the organiser wait.

**Load.** 150 waiting phones = 50 requests a second, spread out (each page starts its rhythm at its own moment), each two
or three cache reads. The app's limit per IP went from 1,200 to 6,000 a minute, because 150 phones in one hall share an
address and send 3,000. The edge (Traefik) allows 100 requests a second per address with a burst of 200: the beats fit. At
GO every phone also takes 8 clock samples and fetches its state twice within ~3 s (the 4 samples after a start was
learned are spread over 4 s); from **one** address with more than
about 30 phones that can exceed the burst, as it could before this change. A refused request there costs nothing but a fresher clock sample - the start is
known by then.

### b. An online round starts with a countdown only

| Way to start | Online round | In person |
|---|---|---|
| Control room | "Start in 10 s", "Start at" | - |
| Round Stopwatch page | "Start in 10 s", "Start at" - **no plain Start** | all three, as before |
| Full-screen stopwatch page | its button is "Start in 10 s" | "Start" |
| A plain "Start" from a page opened earlier | turned into the 10 s countdown (`StartRoundStopwatchController`) | starts now |
| API v1 `…/stopwatch/schedule` | `countdown_seconds`: at least 8 s ahead; `starts_at`: exactly that moment | unchanged |
| API v1 `…/stopwatch/start` | **starts now, as its contract says** - phones hear of it after GO | unchanged |

The internal API has no stopwatch start. The API's `start` was left alone on purpose: clients rely on "started". For an
online round they should call `schedule` (docs/features/api/README.md).

### c. The click

- The page sends `clicked_at`: the press on its synced server clock, in milliseconds. The server believes it only when it
  lies in the last 5 s and not in the future (`ClickMoment`), otherwise it uses its own time.
- **"Start in N s"** = the whole second nearest to the press + N: at most 0.5 s off (it was rounded up after the request
  arrived: up to 1 s late plus the request's time).
- **A slow request never eats the countdown.** Under the round's lock, the handler moves GO to the first whole second at
  least 8 s ahead (`ScheduleRoundStartHandler::startsAt()`). Everybody sharing one GO matters more than matching the press.
  "Start at" moves the same way when pressed moments before its time, and is refused once the time has passed.
- **In its last 8 s a countdown is not moved any more** (`start_scheduled`): a phone that missed the move would show GO and
  jump back. Cancel still works until GO.
- **"Start" in person** = the whole second nearest to the press, never one still ahead. It was cut down to the second of
  the request's arrival. Resuming after a Stop counts from the press as well.
- **Millisecond columns are not needed.** Results are whole seconds, everybody shares the same GO, and the half second left
  is between the organiser's finger and that GO - nobody can be ahead of anybody by it. No migration.

### d. Pushes about another round

They make a phone fetch its state within a random second, so a hall does not ask at once. Fine: the next beat brings the
clock anyway, well inside the lead.

### e. The finish

The recorded time is the tap's own moment: taken from the event's monotonic timestamp and converted to server time on the
phone, never the moment the upload arrived. New are the flags for a clock that cannot be right:

| Flag in the review | When |
|---|---|
| Saw the start N s late (`start_late`) | the phone showed GO 2 s late or more - the earliest of its devices, this run only |
| Finished tap is N s later than its arrival (`clock_ahead`) | the tap is 1 s or more after the server received it. **Never confirmed automatically** |
| The phone's clock may be off (`clock_unsure`) | the fastest round trip was 1 s or more, so the clock may be off by half a second or more |

### f. What the organiser sees before GO

The heartbeat says which start the phone holds (`startedAtMs`). During a countdown the control room shows
"12 of 14 phones reporting back have the start", and from 3 s after the start was set "Not yet: " with up to five names. It asks
every second during the last 10 s.

### g. The same start on every screen

All of them do the same arithmetic with the same `startedAtMs`, so a start they know looks the same. The stopwatch page was
the only one that could wait forever behind a half-open stream: an organiser's one (the projector is) now asks every 5 s while
nothing runs. Visitors' pages do not, because a hall on one Wi-Fi shares the website's requests per minute. Hall displays ask
every 60 s and competitor pages every 5 min while their stream looks alive; only a half-open stream makes them late, and
nobody's time depends on them. Left as they are.

## Measured

On the sandbox with five headless phones at a time (Chromium, real pages, a network proxy per phone that delays or holds
bytes), one organiser in another browser, "Start in 10 s" from the control room. Times in ms, in server time. "Flip" is
when the phone showed GO, in relation to GO; about 20 ms of it is the rig itself (it looks once per frame). "Finish" is the
recorded tap against the true one.

| Condition | Before: countdown seen | Before: flip | Before: finish | After: countdown seen | After: flip | After: finish |
|---|---|---|---|---|---|---|
| Normal | 10.0 s before GO | +18…+30 (once +82) | −2…+4 | 9.5-10.0 s before GO | +22…+32 (+72…+216 in three busy runs) | −6…+7 |
| Push 4 s late | 6.0-6.6 s | +18…+29 | −1…0 | **8.0-10.0 s** (by the heartbeat) | +22…+67 | 0…+5 |
| Stream open but silent | 0-5.4 s, by luck | up to **+3,469**, first shows 00:03 | −2…+1 | **8.0-8.9 s** | +22…+84 | −1…+6 |
| No network from before the press to 3 s before GO | 2.8 s | +30…+90 | −1…0 | 2.6-2.9 s | +22…+50 | −9…+2 |
| No network through GO, back 10 s later | none | back with the true time, 00:10 | 0…+1 | none | back with the true time, 00:10 | −7…+2 |
| Phone's wall clock 7 min wrong | 10.0 s | +18…+29 | −1…+1 | 9.5-10.0 s | +22…+52 | 0…+5 |
| +600 ms round trip, both ways alike | 9.7-10.0 s | +18…+29 | −1…+2 | 9.2-10.0 s | +22…+124 | −1…+4 |
| +600 ms, all on the way up | 8.8-10.0 s | −36…+72 | **+300** | 9.8-9.9 s | +22…+134 | **−7…−1** |
| +600 ms, all on the way down | 9.1-9.6 s | −4…+73 | **−300** | 9.2-9.5 s | +23…+124 | **−2…+1** |
| **"Start" (no countdown)**, normal | none | **+414…+423**; GO was ~300 before the press | −20…−2 | gone | | |
| "Start", push 4 s late | none | **+4,423** | −20 | gone | | |
| "Start", stream silent | none | **+11,790** | −19 | gone | | |

The larger "after" flips (over +50) come from three runs in which the measuring machine itself was busy: all five phones drew
late at once, also the one on a good network.

**The uneven rows found a mistake of this change.** The clock kept its newest 16 samples: 4 minutes of beats every 15 s, but
only 48 s of beats every 3 s, so a network that turned bad a minute before GO pushed the last good sample out. Since the
follow-up the window covers the full 15 minutes a sample may live (`clock_sync.js` `WINDOW_SIZE`; its age is part of its
error bound). The finishes were 300 ms off before this change as well: 16 samples also ran out
during a round. The rows above are the final code, with a good connection until about 25 s before the press; with the old
window GO was 244-392 ms off and the finish 295-318 ms.

Pressed with the real buttons afterwards: control room GO 9.8 and 10.1 s after the press, full-screen stopwatch page 9.5 s,
its own clock at GO within 1 ms. With one of three phones cut off before the press the control room said "2 of 3 phones
online have the start · Not yet: …" with that phone's name.

The rig holds bytes and then releases them all at once; a real dead zone also needs the connection to recover, so a real
phone may come back a little later than in these rows. The time it then shows is right either way.

## What physics leaves

- **An uneven connection.** A phone can measure the round trip, not how it splits. With an extra 600 ms all on one way its
  clock is 300 ms off: it shows GO that much early or late, and its finish is 300 ms off. The error is never more than half
  of the round trip of the sample it stands on, plus up to 45 ms for that sample's age - a few to tens of milliseconds on
  ordinary Wi-Fi and mobile data. A phone that had one good moment on a better network keeps that precision for 15 minutes;
  if the network then stays lopsided, the 300 ms come back. Results are whole seconds.
- **A phone whose own clock chip runs wrong** by more than 0.005 % or stalls for a moment on a slow network can be up to
  about 0.1 s (rarely half a second) off until the old sample expires.
- **A phone without any network from before the press until GO** cannot know. It shows the true elapsed time the moment it
  is back, the control room names it before GO (as long as it still counts as online), and the review marks it.
- A browser in the background runs no countdown; the page catches up when it is shown again.

## Known limits

- **Two rounds at the same time.** While a round the person is *not* entered in runs, the page stays on it and they cannot
  get ready for their own yet. They do hear of their own start in time now (the 3 s beat).
- **Pairs and teams** are one row in the control room: it shows what the phone that beat last holds.
- The API's immediate `start` (see b).
- A page left open after its round keeps beating every 3 s while the event has another online round, even when that one is
  over too (20 small requests a minute, no database).
- A heartbeat that read the clock just before the commit and stored it just after can leave the old clock in the cache for
  2 s; the next beat brings the new one - inside the lead.

## Tests

`ScheduledRoundStartTest`, `ClickMomentTest`, `ScheduleRoundStartHandlerTest`, `StartRoundStopwatchHandlerTest`,
`RoundStopwatchActionsTest::testAnOnlineRoundStartsWithACountdownOnly`, `ApiHeartbeatControllerTest`
(`testTheNextBeatAfterAStartCarriesIt`, no statement once the link is known), `OnlineAccessLightTest`,
`OnlineReviewAssessmentTest`, `AutoConfirmOnlineFinishHandlerTest`, and the harnesses `online-round-state` and
`online-review`.
