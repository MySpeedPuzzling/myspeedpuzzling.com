# "Your event is live" - the shortcut to today's event

Jan, 2026-12-21: "when an event I am attending or organizing is live, have a strip on the top or some hot click button
taking me to the event (one idea is a floating button at the bottom left, something like we have for comparison)".
After the prototype (same day): no × - it goes by itself after the event day; and show when it starts ("in 6 h").

A floating pill on the **bottom left** of every page with site chrome, on the web and in both apps, on the days an
event of the player's happens. One tap takes them where they need to be that day. It is the comparison launcher's twin
(`docs/features/player-comparison.md`): the same white pill, shadow, heights (44 px, 48 px from 576 px - the whole pill
is the one tap target), offsets, safe-area room, slip-away on scroll and while the keyboard is up. No native code, no app release.

The old one-off WJPC strip in the header is described in `live-event-strip.md` (removed 2026-10-23).

## What it shows

- **One event**: a dot, the event's name cut with an ellipsis, "· in 6 h" (see "When it starts"), and a short word only
  where the tap does not lead to the public page: "Online timing" (an organiser of an online event), "Manage" (an
  organiser), "Compete" (a personal competition link). The whole pill is one link.
- **Several**: "● 2 events · next in 25 min ⌃", "● Live · 2 events" while one is live, else "● 2 events today". The
  pill is one button opening the shared list (`DESIGN.md` "The List Rule"; a Bootstrap drop-up, `data-bs-display="static"`)
  with one row per event: dot, name, the same word under it, its own time on the right. From 576 px it opens above the
  pill, on a phone from the bottom, with "2 events today" and × on top. Esc closes it on the web, system Back in the
  Android app (`native_overlay_controller.js` sees the open dropdown).
- **The dot**: pulsing red while a round is live (`.live-dot`, static under reduced motion), still coral before a start,
  grey for the rest of the day (and when no start time is known).
- **No ×.** Nothing to put away: it goes by itself when the event day is over. (A first version had a × per event day
  in localStorage; Jan dropped it after the prototype.)
- Label for screen readers: "Lakeside Puzzle Day is on today – in 6 h (starts at 18:30) – Manage".

## When it starts

One rule, `src/Value/LiveEventWhen.php`, with its browser twin `assets/live_event_when.js`; both are pinned by one case
table, `tests/fixtures/live-event-when-cases.json` (change all three together).

- **Today's rounds**: rounds whose start falls on today in their own zone, with a known day (`day_known`) and a typed
  start (`start_time_known` - a backfilled round without a time says nothing but "Today") - and a round of an earlier
  day while its window still runs past midnight (23:00 without a limit = Live until 01:00).
- **A round's start**: the stopwatch's (`stopwatch_started_at`) while it counts down or runs - an online round's clock or
  the hall stopwatch, started early or late - else the scheduled `starts_at`. A stopped stopwatch falls back to the
  schedule (in the hall "stopped" can be a pause), so a round stopped early says Live until its scheduled end.
- **Live**: `[start, start + minutes_limit)`; without a limit `[start, start + 2 h)`, cut at the event's next round start
  when that comes earlier.
- Words: before the day's first start "in 6 h" (from 3 h whole hours, rounded), "in 2 h 30 min" (1-3 h), "in 25 min"
  (minutes rounded up), "starting" under a minute; "Live" inside a window; "next in 40 min" between rounds; "Today" when
  today's rounds are over or no time is known. Relative only - the exact time ("starts at 18:30") is in the `title` and
  the screen-reader label. **One time format**: always the server's text, in the zone of the round that starts then;
  its zone is named ("starts at 18:30 (Czechia Time)", `timezone_name()`) when the viewer's clock shows another hour
  and minute - the player's saved zone (`player.timezone`) on the server, the same rule in the browser with the saved
  zone or else the device's. The page carries both texts per start (`data-starts`, Twig `live_event_starts()`); the
  script only picks, it never formats a time.
- Texts `live_event_pill.when.*` + `starts_at` in 6 locales with each language's short units (cs "za 6 h", de "in 6
  Std.", fr "dans 6 h", es "en 6 h", ja "6時間後") - no plurals needed.
- **In the browser**: the server renders its answer (no blip), the windows go along in `data-windows` (Unix seconds),
  and `live_event_pill_controller.js` tells the words again every 30 s, at the second a window starts or ends and when
  the page is shown again (`visibilitychange`) - no request, so it flips to Live at the right second. It takes an event
  away at `data-gone-at` - its day's midnight, or the end of a round still live then - and the pill with the last one
  (several events: the row goes, the count waits for the next page). The cached candidate holds instants only, so a
  stopwatch started meanwhile reaches the pill within the cache's 3 minutes.

## Who sees it

- Signed-in players only, never guests.
- **Taking part**: a participant row linked to the player that is going (`CompetitionParticipantGoing`; pair and team
  members each have their own row), of a publicly visible event (`IsCompetitionPubliclyVisible::SQL_CONDITION`).
  "I'm going" alone counts: no round entry (`competition_participant_round`) is needed.
- **Organising**: whoever may edit the event (`GetCompetitionPermissions`, kind `competition`: creator, maintainers, the
  series' and the organization's team). Their drafts count; a rejected event (or one in a rejected series) never does.
- **Admins are not organisers here**: the voter lets them edit everything, and a pill for every event of the day
  would be noise. They see it for the events they take part in or run themselves.

## When

The whole event day, 00:00-24:00 in the event's zone (`LiveEventDays`):

- With rounds whose day is known: the days its rounds **start**, each in its round's own zone (`RoundTimezone`). A Friday
  and a Sunday round make Friday and Sunday, not the Saturday between. A stopwatch counting down or running on another
  day than `starts_at` makes its own day an event day too.
- Past midnight a round still live keeps the pill on the next day - Live - until its window ends; then it goes.
- Without such rounds: every day from `date_from` to `date_to` in the zone of the event's country (else its series'),
  but not a span longer than 31 days (`OccurrenceDates::LONG_SPAN_DAYS`: the events page calls it ongoing, never live).
- The time is read only through the clock (`ClockInterface`), never `date()`.

## Where a tap leads (the first that applies)

1. Organiser of an online event: `online_links` (Online timing, the organiser's page of the day).
2. Organiser: `manage_competition` (the Overview).
3. A personal competition link (`GetEventAttendance`'s rule: token, connected, confirmed after connecting, online event
   with an online round): `compete_page`.
4. Anyone else: the public page (`event_detail` / `edition_detail`, `CompetitionReference`).

## Where it is hidden

- On every page of that event (`LiveEventShortcuts::isOnItsPage()`, from the route and its parameters, no statement):
  its public pages (`event_*` by slug, `edition_*` by series + edition slug), every page with its `competitionId` or a
  round's `roundId` (organiser pages, control room, stage, watch), the compete page and the join link (`token`), its
  organization's venue (`online_venue*`), "Puzzles people bring" of the event or of its series (`event_collection*` by
  `collectionId`). Other events still show.
- Wherever the comparison launcher is hidden (`hide_comparison_launcher`: forms, the add/edit-result form with its bottom
  bar, chats, clocks, compete pages), on a page with `{% set hide_live_event_pill = true %}`, on the apps' modal routes,
  while a modal or the global search is open, in print.
- Beside no bar at the bottom of the screen: a page that always has one opts out in its template
  (`hide_comparison_launcher`: "Add photos" of a gallery, the scanner, the import, the organisers' pages), a bar that
  comes and goes is in the one list at the end of `_live-event-pill.scss` (collection / listing selection, the
  membership page's bar on a phone). A new bar goes to one of the two.
- Pages without site chrome do not render `base.html.twig`'s body parts, so nothing to do there.

## Beside the comparison launcher

Both pills sit on one line: the live pill's `max-width` leaves the launcher's widest size + a gap
(`.is-beside-comparison`: 144 px below 576 px, 250 px from 576 px). With the × gone the name has its 34 px more.
- One event: name and time share a wrapping line of one line's height (`.live-event-pill-text`); when both do not fit
  with ~8 characters of the name (`min(8ch, the name's length)`, passed by the template), the time wraps onto the cut-off
  second line - the name keeps its room, the dot still tells the state. At 320 px beside the launcher that is the
  case: "● Lakeside Puz…"; at 390 px "● Lakeside Puzzle… · in 6 h". The word ("Manage") gives way below 576 px.
- Several: below 576 px "2 events" without the chevron (`live_event_pill.many_short`), the dot tells live / upcoming,
  the times are in the list (its title keeps "today").
- One room under the footer (`.footer-bar-inner`) and, in the apps, one spacer for both.

## How it is built and what it costs

- `templates/base.html.twig` calls the Twig function `live_event_shortcuts(playerId, route, routeParams)` only for a
  signed-in player on a page that may show it; `templates/live_event_pill/_pill.html.twig` is a direct child of `<body>`
  next to the comparison launcher. For anybody else the page's bytes do not change. `live_event_many_when(shortcuts)`
  gives the several-events words (`LiveEventWhen::ofMany()`).
- `GetLiveEventCandidates` is **one statement** (participant rows + the permissions legs, rounds as JSON with their
  start, limit and stopwatch start, the compete token and the join token, the venue slug, the event's puzzles
  collections) for events with a round starting within 2 days of now, or a declared span covering that window.
  `LiveEventShortcuts` caches the list per player for **3 minutes** (pool `live_event_shortcuts_cache`, Redis, key
  `live-events-v2-<playerId>` - bump the version when `LiveEventCandidate` changes shape). The cached list holds no
  "today": the day, the words and "is this its own page" are decided on every request, so the pill turns on and off
  exactly at the event's midnight. The empty answer is cached too: most players pay one statement every 3 minutes, a
  warm page none.
- **Fail-open**: anything that throws while reading or deciding (Redis down, a round row that cannot be read) shows
  no pill - the page always renders. Logged with the exception as a warning (a Sentry issue) once a minute per worker,
  the rest of that minute as info: a Redis outage would otherwise warn on every signed-in page view and use up
  Sentry's 1,000 events an hour. A throttle in the service (its one field, when this worker last warned - no player
  data, kept across requests on purpose) rather than an excluded channel: the first one still reaches Sentry.
- **Forgotten after the commit**: `LiveEventShortcutChanges` (Doctrine `onFlush`) collects the players of every
  `competition_participant` row inserted, changed or removed (and the player a row was linked to before);
  `ForgetLiveEventShortcutsMiddleware` (command bus, outside `TransactionMiddleware`, next to
  `PublishNotificationCountsMiddleware`) forgets them once the outermost message committed, nothing after a rollback.
  Forgotten earlier, a page view between the forget and the commit would cache the old answer again. One write point,
  so it covers joining and leaving, the waitlist, the organiser's participants sheet, an import, a join-link join
  (`JoinOnlineRound`), the venue's check-in, a confirmed personal link and pairs/teams. All of a message's players go in
  one round trip (the pool's `deleteItems()`); a cache that is down logs one warning naming every player id it could
  not forget, and the write still succeeds.
- Still on the 3-minute TTL (no participant row changes): an event moved, renamed, published, rejected or put into a
  series, rounds added or moved, a stopwatch started, a new maintainer, series or organization team member - and the
  set-based paths that remove participant rows by SQL, not through the entities: an event or series deleted (a tap
  meanwhile finds its 404), converted to a series (`ConvertCompetitionToSeriesHandler`), an account deleted.
- Why inline and not lazy: a lazy frame costs a request on every page view and a visible pop-in in the apps. Why not
  joined to the profile row: measured on the dev database, the statement adds 3-9 ms of planning to every request.
- There from the first paint (server-rendered, nothing to wait for). `live_event_pill_controller.js` (eager) counts the
  words on and lets the pill slip away while scrolling down like the launcher (same step and edge rules), never while
  the list is open or a key has focus.
- `native_page_refresh.js` treats `.live-event-pill` as an outside part (like the launcher): a refreshed page brings
  the current pill. Its words follow the clock, so the refresh compares the pill's `data-refresh-key` (the links, names,
  roles and windows) instead of its HTML: the same pill stays (an open list stays open, `is-away` too), another replaces it.
- Worker mode: the service is `readonly` and keeps nothing between requests (the cache is the pool).

## Tests

- `tests/Value/LiveEventDaysTest.php`: zones, midnights, round days, declared spans, long spans.
- `tests/Value/LiveEventWhenTest.php`: the shared case table (one event, several), today's windows (limit, 2 h, cut by
  the next round, another day, Kiritimati, yesterday's round past midnight: 23:00 no limit and 23:30 + 60 min at 00:05
  and 01:05), dots.
- `tests/Services/LiveEventShortcutsTest.php`: the same past-midnight rounds through the service (Live + `goneAt`, then
  no pill), the zone of the round that starts next, the later midnight of two zones, one warning a minute.
- `tests/Services/LiveEventShortcutChangesTest.php` (real flushes): new row, relink A → B (both), unlink (the old one),
  delete, many rows (once each), across flushes until taken, reset, other entities name nobody.
- `tests/Services/LiveEventShortcutsOwnPagesTest.php`: the event's own pages.
- `tests/Controller/LiveEventPillTest.php`: guest none; participant → public page, "in 4 h" with its title and windows,
  one tap target; round days in Auckland; two events → "2 events · next in 18 h" and the list with each row's time;
  `data-starts` / `data-gone-at`, a saved zone elsewhere → "starts at 18:00 (Czechia Time)"; "I'm going" in no round →
  pill, a running round → Live, a stopwatch counting down → "in 10 min" (planned for yesterday: its day counts), no
  start time → Today; organiser wins → Manage; rejected none; series and organization teams yes, an admin no; a draft for its
  creator (online → Online timing) and nobody else; published + personal link → Compete, and the next player on the same
  kernel never gets that answer or its token; beside the comparison launcher; in the iOS app yes, on a modal route no;
  soft-deleted, waitlisted, and a participant of an unapproved / rejected / draft event or of a rejected / draft series
  none (one render); a pair's non-captain member yes; join → pill and leave → none on the very next page (real
  messages); rounds at 23:30 in Kiritimati (UTC+14) and Pago Pago (UTC−11) through the SQL window, with their times; a
  throwing cache renders the page without the pill and logs the warning.
- `tests/Services/MessengerMiddleware/ForgetLiveEventShortcutsMiddlewareTest.php`: forgotten after the outermost
  message only, nothing after a rollback or inside an open transaction, a nested message that throws and is caught
  (the outer one still forgets, the caught one's players too), all players in one `deleteItems()`, a cache that is
  down never fails the message and the warning names every id.
- `tests/LiveEventPillScriptTest.php` (+ `live-event-pill-harness.mjs`): the browser twin over the shared case table;
  the real controller in jsdom with a fake clock - counting down, the timer set for the start second, Live with the
  pulsing dot at it, told again when shown again, gone at `data-gone-at`, the server's zoned text for a viewer
  elsewhere, the several-events button following the soonest then Live, a gone row.
- `tests/DraftCanaryTest.php` `testTheLiveEventPillNamesADraftOnlyToItsTeam`.
- Statement budgets: in tests the service's cache lives for the kernel's life (`config/services_test.php`), so the
  `*QueryBudgetTest` classes count a warm request, as production's Redis serves it.
