# "Your event is live" - the shortcut to today's event

Jan, 2026-12-21: "when an event I am attending or organizing is live, have a strip on the top or some hot click button
taking me to the event (one idea is a floating button at the bottom left, something like we have for comparison)".

A floating pill on the **bottom left** of every page with site chrome, on the web and in both apps, on the days an
event of the player's happens. One tap takes them where they need to be that day. It is the comparison launcher's twin
(`docs/features/player-comparison.md`): the same white pill, shadow, heights (44 px, 48 px from 576 px), offsets,
safe-area room and slip-away on scroll. No native code, no app release.

The old one-off WJPC strip in the header is described in `live-event-strip.md` (removed 2026-10-23).

## What it shows

- **One event**: a red pulsing `.live-dot` (static under reduced motion, the shared rule in `app.scss`), the event's
  name cut with an ellipsis, and a short word only where the tap does not lead to the public page: "Online timing"
  (an organiser of an online event), "Manage" (an organiser), "Compete" (a personal competition link). Then a quiet ×.
- **Several**: "● 2 events today ⌃" opens a small list above the pill (a Bootstrap drop-up, `data-bs-display="static"`)
  with one row per event: dot, name, the same word under it, ›. Esc closes it on the web. In the apps on a phone
  the list is a sheet over the bottom of the screen: rounded like an iOS sheet with list rows on iOS, a Material 3
  sheet on Android, where system Back closes it first (`native_overlay_controller.js` sees the open dropdown).
- Label for screen readers: "Lakeside Puzzle Day is on today – Manage"; the × says "Hide until the next event day".

## Who sees it

- Signed-in players only, never guests.
- **Taking part**: a participant row linked to the player that is going (`CompetitionParticipantGoing`; pair and team
  members each have their own row), of a publicly visible event (`IsCompetitionPubliclyVisible::SQL_CONDITION`).
- **Organising**: whoever may edit the event (`GetCompetitionPermissions`, kind `competition`: creator, maintainers, the
  series' and the organization's team). Their drafts count; a rejected event (or one in a rejected series) never does.
- **Admins are not organisers here**: the voter lets them edit everything, and a pill for every event of the day
  would be noise. They see it for the events they take part in or run themselves.

## When

The whole event day, 00:00-24:00 in the event's zone (`LiveEventDays`):

- With rounds whose day is known: the days its rounds **start**, each in its round's own zone (`RoundTimezone`). A Friday
  and a Sunday round make Friday and Sunday, not the Saturday between.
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
  organization's venue (`online_venue*`). Other events still show.
- Wherever the comparison launcher is hidden (`hide_comparison_launcher`: forms, the add/edit-result form with its bottom
  bar, chats, clocks, compete pages), on a page with `{% set hide_live_event_pill = true %}`, on the apps' modal routes,
  while a modal or the global search is open, while collection / listing selection is on (its bottom bar), in print.
- Pages without site chrome do not render `base.html.twig`'s body parts, so nothing to do there.

## Beside the comparison launcher

Both pills sit on one line: the live pill's `max-width` leaves the launcher's widest size + a gap
(`.is-beside-comparison`: 144 px below 576 px, 250 px from 576 px). Below 576 px the word gives way, the name truncates,
and "2 events today" becomes "2 events" without the chevron (`live_event_pill.many_short`; the list's title keeps "today").
One room under the footer (`.footer-bar-inner`) and, in the apps, one spacer for both.

## Put away

The × hides it at once, no confirmation, for **that event and that event day**: localStorage
`msp-live-event-pill-dismissed` keeps `"<competitionId>:<Y-m-d>"` keys (pruned after 14 days). The next event day has a
new key, so the pill is back. With several events, × puts all of today's away. Without storage it hides for the page.

## How it is built and what it costs

- `templates/base.html.twig` calls the Twig function `live_event_shortcuts(playerId, route, routeParams)` only for a
  signed-in player on a page that may show it; `templates/live_event_pill/_pill.html.twig` is a direct child of `<body>`
  next to the comparison launcher. For anybody else the page's bytes do not change.
- `GetLiveEventCandidates` is **one statement** (participant rows + the permissions legs, rounds as JSON, the compete
  token and the join token, the venue slug) for events with a round starting within 2 days of now, or a declared span
  covering that window. `LiveEventShortcuts` caches the list per player for **3 minutes** (pool
  `live_event_shortcuts_cache`, Redis). The cached list holds no "today": the day and "is this its own page" are
  decided on every request, so the pill turns on and off exactly at the event's midnight. The empty answer is cached
  too: most players pay one statement every 3 minutes, a warm page none.
- `JoinCompetitionHandler` / `LeaveCompetitionHandler` forget the player's entry: joining shows the pill on the next page.
  Everything else (an event moved, renamed, published or rejected, a new organiser, a personal link confirmed) reaches
  the pill within 3 minutes.
- Why inline and not lazy: a lazy frame costs a request on every page view and a visible pop-in in the apps. Why not
  joined to the profile row: measured on the dev database, the statement adds 3-9 ms of planning to every request.
- Shown by its script: `live_event_pill_controller.js` (eager, not lazy) adds `is-ready` unless every key is put away,
  so a put-away pill never flashes. A Turbo visit shows it before the first paint; a full load fades it in. Without
  JavaScript it stays hidden. It slips away while scrolling down like the launcher (same step and edge rules), never
  while the list is open or a key has focus.
- `native_page_refresh.js` treats `.live-event-pill` as an outside part (like the launcher): a refreshed page brings
  the current pill; `is-ready` / `is-away` are not page data.
- Worker mode: the service is `readonly` and keeps nothing between requests (the cache is the pool).

## Tests

- `tests/Value/LiveEventDaysTest.php`: zones, midnights, round days, declared spans, long spans.
- `tests/Services/LiveEventShortcutsOwnPagesTest.php`: the event's own pages.
- `tests/Controller/LiveEventPillTest.php`: guest none; participant → public page; round days in Auckland; two events →
  the list; organiser wins → Manage; rejected none; series and organization teams yes, an admin no; a draft for its
  creator (online → Online timing) and nobody else; published + personal link → Compete; beside the comparison launcher.
- `tests/LiveEventPillScriptTest.php` (+ `live-event-pill-harness.mjs`): the real controller in jsdom - shown, ×, the
  next event day, pruning, broken storage.
- `tests/DraftCanaryTest.php` `testTheLiveEventPillNamesADraftOnlyToItsTeam`.
- Statement budgets: in tests the service's cache lives for the kernel's life (`config/services_test.php`), so the
  `*QueryBudgetTest` classes count a warm request, as production's Redis serves it.
