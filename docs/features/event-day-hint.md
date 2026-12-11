# "When was it?" - the event's day offered in the add/edit-time form

Jan, 2026-12-11 (from a tester's report on "At events this week"): when a player picks an event for a result, and that
event used the puzzle on an earlier day than the form's date, the form offers that day. A late entry then keeps its real
date. Left at today's date it reads as today's solve everywhere: the puzzle's leaderboard, the event's results, the
"At events this week" strip (`docs/features/puzzle-overview/popular-puzzles.md` "Events that took place in the window").

## What the player sees

Under the "Competition / event" picker, once an event and an existing puzzle are chosen:

> Others solved this puzzle at Cedar Online Speed Events on 24 Oct 2026. Was yours that day too?
> [Use 24 Oct 2026] [Keep my date]

- **Use** sets the date field (flatpickr `setDate(…, true)`, so the form's other checks - first try, the round hint -
  follow the new day). The line then goes away: the form's day is no longer later.
- **Keep my date** hides it for this event, puzzle and day until the page is reloaded.
- Nothing else happens: the date changes only by the player's tap, a save never depends on the hint.

Three sentences by where the day came from (`event_day_hint.round|event|results`, 6 locales, informal like the rest of
the form).

## The day (`Services\EventDayHint`, `Query\GetEventDayFacts`)

First that answers:

1. **A revealed round of the event holding the puzzle** - a one-time event, an explicitly picked edition, or the edition
   a series pick matches **by its puzzle** (`SeriesEditionResolver::preview()`; a date match would only echo the form's
   own day). Rounds of the result's solo/pair/team first, then the earliest. A round still keeping the puzzle secret is
   left out (`RoundPuzzleReveal::sqlHidden()`, the puzzle's own `hide_until`).
2. **The event's one day** - `date_from` = `date_to`, or only one of them. A multi-day event names no single day.
3. **The day most other players' results there carry** - the event's results of the puzzle (a series: every result of
   the series), finished, not needing verification, an exact day, **never the player's own**: at least 2 on that day and
   at least half of them. For undated listings and series-level picks, where 1 and 2 know nothing.

Offered only for a day **before the form's date** (today when empty) and not in the future.

### Time zone - decided automatically

A round's start is stored in UTC. Its day is the start **in the player's time zone**: their saved zone
(`player.timezone`, `docs/features/player-timezone.md`), else the browser's (`Intl`, sent as `tz`), else the round's own
(`COALESCE(timezone, 'Europe/Prague')`). An evening round in Toronto is that evening's day for a Canadian player, not the
next morning's in Prague. A round whose start time is unknown (`start_time_known = false`, a backfilled event: noon of
its day) is its own local day - no zone moves it. Event dates and results' days are calendar days already (typed by
people in their own day) and are never shifted.

## Safety

- **The add form must never break**: `forPick()` never throws (any failure is logged as a warning and answers null),
  the endpoint answers `{"hint": null}` for anything it cannot read, the controller (`event_day_hint_controller.js`) shows
  nothing on a failed or slow request (10 s), and nothing in it can submit, re-render or navigate the form. The add
  messages, handlers and form type are untouched.
- **Kill switch** `EVENT_DAY_HINT` (default on, `docs/features/feature_flags.md`).
- **Privacy**: only publicly visible events and series (`IsCompetitionPubliclyVisible`, `IsSeriesPubliclyVisible`;
  `DraftCanaryTest` "add-time event day hint"), only revealed round puzzles, a puzzle hidden from the viewer answers
  nothing, the results day is an aggregate (no names, never the player's own results); `private, no-store`.

## Where

Endpoint `solving_time_event_day_hint` (`/{_locale}/solving-time-event-day-hint`, signed in, GET: `competition`,
`puzzle`, `people`, `date`, `tz`) - `SolvingTimeEventDayHintController`. Markup: the competition card of
`templates/_solving_time_form.html.twig` (add form and both edit forms), styles `assets/styles/_series-picker.scss`.
Tests: `EventDayHintTest`, `SolvingTimeEventDayHintControllerTest`, `DraftCanaryTest`.
