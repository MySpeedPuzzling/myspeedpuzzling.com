# Event creation wizard (as built, 2026-11-17)

Jan: "rework the event creating for competition type to be UX user friendly wizard with choosing / toggling the
features ... if it is single round not needing to bother the user through multiple clicks ... and especially the
edition/series creation". Design of record: `toolkit/W-creation-wizard-research.md` (screens, click counts, risks);
delivery record: `toolkit/STATUS.md` "Creation wizard". **No feature flag** (Jan 2026-11-17): the wizard is every
signed-in player's "Add event" - and since 2026-11-18 the only way to create an event, series or edition on the web
(see "Classic create retired"; the classic form stays only as the edit form of an existing event).

## Principles
- **The draft is the wizard's state.** The first save creates a real draft (`AddCompetition` / `AddCompetitionSeries`
  with `isDraft: true`); every later step writes through the existing messages. No wizard storage: the step to resume
  is derived from the draft's data (`EventWizardSteps::of()` → `firstNotDone()`; Extras is done once any row it writes
  is on - `GetEventWizardState` `extras_on`, online timing, standings and table names included since the demo
  rehearsal of 2026-12-21, which showed "4 Extras later" after Online timing was switched on), `event_wizard_continue` /
  `event_wizard_series_continue` send a draft there ("Continue setting up" on the edit page, the draft banner, "You
  organize").
- **Ask only what cannot be inferred** (smart forms): the round's start = the event's date + start time in the zone of
  its country (`RoundTimezone`) - **a country keeping more than one clock** (US, Canada, Australia, Mexico, Brazil,
  Russia, Spain, Portugal, New Zealand…: `LeagueWizardTimezones::hasSeveralClocks()`, zones with the same clock all
  year such as Germany's Berlin + Busingen count as one) **is asked "Time zone"** on Basics and on the series' Dates
  step (the league wizard's list and labels, the country's zones first; default = the zone of the event's round / the
  series' last date's round, else the country's default; stored as `competition_round.timezone`, kept when Basics is
  saved again). Basics shows the question while such a country is chosen (organizer-form part over the country field's
  values); a country changed on the page whose zones do not hold the sent zone answers 422 with its default
  preselected and "Check the time zone" (`EventWizardBasicsFormType` PRE_SUBMIT) - never a silent guess. A one-clock
  country ignores the field (a zone set on the round's own page is kept as before). The several-rounds Structure step
  asks it too (2026-12-09, `EventWizardStructureController`), on the start times and on the schedule table: prefilled
  with the zone of the event's rounds (the first round's, when it is one of the country's), else the country's default;
  the start times write every round in it, the table writes new rounds in it and keeps each existing round's own zone
  (one set on the round's page too) - unless the question is changed, then every round keeps its wall time in the
  chosen zone. A one-clock country has no field there. A one-round event's round is named after its category, reveal delay and badge colour
  default. Review shows every inferred value with "edit". **Never a round's start**: the organiser schedules every round
  (Jan 2026-11-17) - the one-round path's start is Basics' date + time, the series' rounds start at the typed time, the
  several-rounds templates ask each generated round's day and time.
- **"24-hour format" + the zone under every round start** (2026-12-12, after an organiser typed 02:00 for 2 PM):
  wherever a round's start is typed - Basics, Structure (start times + schedule table: one help line under the rows,
  the alert per row), series Dates / "Add the next dates" (one help line over "Rounds on each date" and one over the
  list of dates, the alert per round row - template and every date's rows), the round add/edit form - the field says "24-hour format,
  Eastern Time (Toronto)" (`StartTimeZoneLabel`: the events pages' zone name `EventsPageDates::zoneName()` + the zone
  id's city; the name alone for an assumed zone = no country, `RoundTimezone::isAssumed()`), always the zone the start
  is saved in (Basics: `EventWizardBasicsController::startZone()`). A start between 0:00 and 6:59 (`NightStartTime`)
  shows an `alert-info` under it: "Starting at 2:00 in the early hours? Times are in 24-hour format and in Eastern Time
  (Toronto). For 2 PM, enter 14:00." - a nudge, never blocking (night starts are real). On a touch-first device the
  field is the device's own time input with the device's own 12/24-hour clock, so help and alert carry a phone wording
  too ("Time zone: …", "Starting at 2 AM, in the early hours? … For an afternoon start, choose 2 PM."), shown by CSS on
  `isTouchFirst()`'s media query (`_start-time-hint.scss`) - both in the page, nothing swaps. Schedule-table rows of
  existing rounds name their own zone (the zone they keep). One partial
  `templates/competition/_start_time_hint.html.twig` (macros `controller` / `help` / `alert`) + one controller
  `start_time_hint_controller.js` (rules in `assets/start_time_hint.js`, twins of the PHP over
  `tests/fixtures/start-time-hint-cases.json`): a night value already in the field (saved, 422) is server-rendered, so
  `connect()` changes nothing; the alert follows the field's `input`/`change` (flatpickr fires both on the form's input,
  desktop and the phone's own picker); the zone question (`zoneSelect`) or, on Basics, the country chosen
  (`country_zones` from `finishView`, the question while shown) renames the zone. Not on the league wizard's places
  (a text field reading typed times, "A league" below), the stopwatch / online "start at" or reveal times. Tests: `StartTimeHintScriptTest`,
  `NightStartTimeTest`, `StartTimeZoneLabelTest` + the wizard and round page tests.
- **Composites for atomicity, no new domain concepts**: `StartEventWizardDraft`, `SaveEventWizardBasics`,
  `SetUpEventWizardRound`, `SetUpEventWizardStructure`, `SetUpEventWizardPuzzles`, `AddEventWizardEditions`,
  `PublishEventWizardSeries` dispatch the existing messages inside one transaction. `LockUntilCommittedMiddleware` is
  re-entrant per lock key, so a composite holding `CompetitionParticipantsLock` (or the `series-editions-*` key) may
  dispatch messages serialized by the same key.
- Every step: full-page POST → 303 to the next step, 422 with the form on errors (Turbo). Mobile-first; look and
  shared parts: `docs/features/organizer-pages.md` "Wizards".

- **Back after the first step shows what was saved** (2026-12-31): the chooser's cards of an event and a series carry the id
  the draft will have (`?draft=`, `EventWizardEntryController::target()`). Once it is saved, that address shows the draft's first
  step, and its form goes to the draft's own address. Before, the browser's Back and the arrow of the apps opened an empty page,
  and saving it made a second draft. It is shown in place, not by a redirect: in the apps that is a change of screens. An id of
  somebody else's event starts a new one, a published event's leads to its edit page. An old copy of the first step the browser kept
  (same name and day) is saved into the draft like its own address, so another place or time on it is not lost. Two different events
  typed in two tabs of one card (another name or day) are both kept.
  An address typed without an id is an empty page as before.

## Paths (`EventWizardPath`, steps `EventWizardStep`)
| Path | Steps | Writes |
|---|---|---|
| Entry `event_wizard` (`/{_locale}/new-event`) | "What do you want to add?" in two groups: "You were there" - an event you took part in (Backfill); "You organise it, or it is coming up" - one round / several rounds / a regular series / a league / something else (→ calendar path). Each card is a link to its first step (`_way.html.twig`, `EventWizardEntryController::target()`) with one sentence and one example, no Continue; `?kind=` in an old address still leads there. "Compare them" opens "Event, series or league?" (`_compare_window.html.twig`). Above the groups the unfinished work and the player's series; "Copy one of your events" (no drafts) → Duplicate form | - |
| Calendar ("Something else", 2026-11-18) | Basics → Review | Basics (`?path=calendar`) creates the draft alone - no round, no start time; "What kind of event" asked up front and required, never "Competition"; an online event may stay undated (ongoing), in person needs its day. See "Calendar path" |
| One round | Basics → Puzzle & format → Extras → Review | Basics creates the draft **and its round** (hidden `draftId` makes a double submit idempotent); Puzzle: category, limit, puzzle(s) (catalogue or new), secret + reveal (automatic / when I start the stopwatch - with optional "Minutes after the stopwatch start", the round's `stopwatchRevealDelayMinutes` via `EditCompetitionRound`, also on the Puzzles grid for the rounds that get a stopwatch puzzle / manual), pick K of N |
| Several rounds | Basics → Structure → Puzzles → Extras → Review | Basics without a start time. "Do competitors qualify for later rounds?" is asked here only. Structure templates "Qualification" (stages, top N go on) / "Every round counts" (solo/pairs/teams counts, add up per category) - a GET form listing the generated rounds, each with its name, day (prefilled only for a one-day event) and time (empty, required); "Create the rounds" (POST, the template's answer re-read from the query string) writes rounds + starts + steps/standings in one transaction and goes on to Puzzles - a missing start or one outside the event's days is a row error (422), nothing written before (no rounds with made-up starts in between); then the editable table; read-only once any entry, result or stopwatch run exists (re-checked under the lock). Stages → advancement steps, "add up" → one standing per category (`StandingsPerCategory`, never published). Puzzles grid: one row per round, one secret switch, a row error for a puzzle twice in one round; rounds of one category may share a puzzle (S2) - the grid says "Same puzzle as <round>" under a saved one; a row's "The automatic reveal of this round: 22:40" stands only while that round is revealed automatically (its own choice under "Change for this round", else the switch above - server and `event_wizard_puzzles_controller.js` alike, since the demo rehearsal of 2026-12-21) |
| Backfill (WB) | The event → Puzzles → Link my results → Done | see "Backfill" below - submitted at once, never a draft |
| Series | Series Basics → Dates and rounds → Review | rule (weekly / Nth weekday / picked days, `EditionsPreview` shared with "Add several dates"), "Rounds on each date" (one or more rounds, each with who competes, start, limit) then each date's own rounds in the list, or none (see "Each date's rounds"); re-sending creates nothing twice; the rule fills the series' "When it happens" in the creator's language while it is empty ("Third Saturday of the month at 7:00 PM", picked days: "At 7:00 PM on each date" - `SeriesScheduleText`, `CompetitionSeries::scheduleFromDatesRule()`, also on "Add the next dates"; a typed text is never replaced); Publish publishes the series and its draft dates. Series page: "Add the next dates" (prefilled from the last dates) and a quick "Add puzzle" per date |
| League (WIZ, 2026-12) | Name and players → Where and when → How results add up → Puzzles → Teams → Check and publish | its own wizard (`LeagueWizardStep`, `src/Controller/LeagueWizard/`), see "A league" below; `EventWizardPath::League` has no event wizard steps |

## Unfinished first, back to Review, "All set" (2026-12-17)

- **"Continue where you left off"** heads the entry: the three latest drafts of the player - events, series without dates,
  leagues - each with its next step named (`UnfinishedWizards`, the steps of all events in one statement,
  `GetEventWizardState::ofMany()`). A league's own draft series is listed as the league only, and what stands here is not
  offered again under "New dates" or "Copy one of your events".
- **Who runs it** is asked on Basics (organization; "Part of one of your series?" for who runs a series - choosing one
  hides the organization, which is then the series'). An address that names the organization (`?organization=`) is not
  asked again. The series answer has no place in a draft (a date of a series has no wizard steps), so it waits in the
  session (`WizardAnswers`) until Publish or Keep as draft; lost with the session, Review asks it as before. The same
  store keeps "A pool to pick from" chosen without a puzzle (said on the league's review).
- **Edit on Review comes back to Review**: the link carries `?from=review` (`ReviewReturn`), the step's button says "Save
  and back to review". A step keeps the parameter on its form's action.
- **The round's name** is a field of Puzzle & format (empty = named after who competes, and follows it) - no way out to the
  round's own page.
- **A name the wizard made is marked** (`AddCompetitionRound::$generatedName`, `GeneratedRoundName`): players' pages say it in the
  reader's language, a typed one stays (`Services\RoundNames`, decision `rnme`). The handlers drop a mark the name does not match.
- **"All set"** (`event_wizard_done`, `event_wizard_series_done`, `league_wizard_done`, one template `done.html.twig`) ends
  Publish and Keep as draft alike: who sees it now in one sentence, then at most two things (`WizardNextThing`) - the
  puzzles, the judges, the dates or the teams that are missing, and sharing the public page or publishing the draft. All of
  it is read from the data, the address can be opened again. The edit page still opens its checklist once after Publish.
  An online series with rounds has a button to "Online timing for all dates" beside "Manage" (venue-parts.md "As built: season").
  With an online venue's check-in address (2026-12-21) its card stands right under the head, its Copy is the page's solid
  button and the things follow in a card of their own, every one an outline ("Manage" too).
- "Finish later" is offered from the moment there is a draft (not on a new event's Basics), also on Extras.
- A day in the past is said on Basics ("Not the organiser?" with the link to "An event you took part in") and can be saved. "Add
  the next dates" starts today at the earliest, and a list whose answers changed since offers "Update the list of dates"
  instead of "Add N dates" (`stale_preview_controller.js`) - as the league's nights do (`league_places_controller.js`).
  "Update the list" takes along what was changed by hand (`kept[names|ticks|rounds][<day>]` in the address): a typed name, a
  tick that is not the proposed one, a date's own rounds stay for every day of both lists; a generated name follows the pattern.
- **"Continue setting up" of a league's draft page** (its series, or an event holding its nights) goes on in the league wizard
  (`UnfinishedWizards::leagueOfSeries()` / `leagueOfEvent()`) - never at the series' dates step, "Add the next dates" of
  that series included.
- **The next dates get rounds like the latest date that has any** (`EventWizardDatesPrefill`, of the last four; said under
  "Rounds on each date" with that day; never its puzzles or people). "No rounds" is preselected only when none has one.
- **Who sees what:** a draft only the organiser and the team; what waits for approval is in no list, but its link opens for
  everybody - no text calls it private. (A league whose home waits is the exception: its page is a 404 until then.)

## Your series first (2026-12-15)

Organiser feedback: someone who runs a series pressed "Add event", created its dates as 14 one-time events and could not
put them into the series. Now:

- **Entry**: who may edit a series gets "New dates for one of your series?" above the question - each series leads to
  "Add the next dates". The latest date first (`GetManagedSeries`; the organization of `?organization=` on top), five
  shown, the rest behind "Show all"; rejected ones never, drafts and pending ones tagged. The path is called "A new
  regular series" for them. Nothing is guessed from an event's name. Everybody else sees the page as before.
- **Basics**: "Part of one of your series?" (default no), said on Review. Publish = `PublishEventIntoSeries` (move + publish, one
  transaction, no admin e-mail), Keep as draft = `MoveEventToSeries`. A refusal comes back on the page (422).
- **Dates**: each date has its own editable name (`names[<Y-m-d>]`, an empty one takes the pattern's). Saving a date's
  edit form returns to its series (or a valid `?return=`).
- Events that exist already: "Add existing events" on the series page (organizations README "Moving a one-time event").

## The same event twice (2026-12-30)

"Is it one of these?" under the day on Basics (one round, several rounds and the calendar path): up to three events that may
be the one being added, each with its page in a new tab. Only said - nothing is asked, Continue goes on.

- **When**: `same_event_controller.js` asks `event_wizard_same` (`EventWizardSameEventController`, a part of the page, 204 =
  nothing) once name, day and country (or online) are there - when a field is left, never while typing. The newest question
  counts; slow, failed or without JavaScript = nothing is said.
- **Among what** (`GetSameEventCandidates`): events that start within 3 days of the day (or a short one running on it) in the same
  country, or both online; and **series without a single date** of the same country or none - a yearly championship was added
  as one, and a rule by the day never finds it. Public ones and what the person may edit ("Not public yet"); never a rejected
  one, never a draft of somebody else, never the draft being filled in.
- **What fits** (`SameEventRule`, the one list of words that do not count is there): at least half of the name's own words, whole;
  with two places that share no word, two own words; a name of common words only needs the same day and a word of the
  place; what the person may edit only on the same day with the same full name; a series without a date every own word.
  Narrow on purpose: a word or the country alone took nearly every event of a busy weekend for the same one, and a hint
  that is mostly wrong is skipped by everybody. We cannot say how many doubles it misses.
- A series the person may edit leads to "Add a date" (its next dates) instead of its page.
- Not in the series and league wizards (their Basics have no day), not in the APIs. "An event you took part in" keeps
  its own, wider question before it creates anything (Backfill below).
- Tests: `SameEventRuleTest`, `EventWizardSameEventTest`, `SameEventScriptTest`, `DraftCanaryTest`.

## Each date's rounds (series, 2026-12-13)

Organiser feedback (a national association's weekly virtual events, often an individual round in the morning and a pairs
round in the afternoon): every date got the same single round at the same time, and changing one meant opening each
date. Now:

- **"Rounds on each date"** (step 1, GET): the first round is the form's own fields (`category`, `startTime`,
  `minutesLimit`, `teamSize` - the query keys of every older link and bookmark) and **"+ Add another round"** adds
  `moreRounds[n][…]` rows (`EventWizardDateRoundFormType`, at most `DateRoundRow::MAX_PER_DATE` = 6 rounds). One compact
  row per round: Who competes (select) · Start time (the flatpickr time picker) · Time limit · Team size (Teams only) · ×.
- **The list of dates** (step 2) shows every date with the template's rounds, earliest first, as the same rows - change a
  start or solo → pairs in place, × removes a round, **"+ Add a round"** adds one (a copy of the date's last round
  without its time; `round_rows_controller.js`). Posted as `date_rounds[<Y-m-d>][<n>][category|startTime|minutesLimit|teamSize]`
  plus `date_rounds_sent=1`; a date whose rounds were all removed gets none, a POST from an older page (no marker)
  falls back to the template. Team size per date row is a hidden copy of the template's (a row switched to Teams keeps
  it). Only checked dates are validated; a wrong row (time, limit, team size, a time the clock change skips that day)
  marks its field and the whole list comes back as sent with 422 - nothing is created.
- Two rounds of one kind on a date are named "Solo 1", "Solo 2"; otherwise `EventWizardDefaults::roundName()`.
  `AddEventWizardEditions` takes any number of rounds per new edition (each of a new edition, round ids unique).
- "Add the next dates" prefills the template from **every** round of the last date (`EventWizardDatesPrefill` over
  `GetEventWizardSeries::editions()`, which now carries each edition's rounds - `EventWizardSeriesRound`); Review lists
  every round of each date; "When it happens" uses the template's earliest start.
- **Online timing is not switched on here** (as before): an online series' dates are online events (`AddEditions` copies
  `isOnline`), their rounds get online timing on each date's Online timing page, or all at once on the
  series' "Online timing for all dates" (venue-parts.md "As built: season").
- **Series page** (`manage_competition_series`): each date shows **"Rounds & times"** - every round a whole-row link
  (time · name · Solo/Pairs/Teams · limit, pencil) to its edit form with `return` back to the series page, and "Add round"
  (the add form now honours `?return=` too). One tap from the series to change a time or solo → pairs.

## Challenges template, labels, unboxed, standing rules (SPWS 1:1 demo, 2026-11-24)
Design + as built: [spws-wizard.md](spws-wizard.md). A fourth Structure template **"No - challenges added up per
championship"** (`EventWizardStructureTemplate::Challenges`, World Series style): rows of who / challenges back to back
(1-4) / how many such rounds / limit for the whole round → rounds "Pairs – Challenges 1 + 2" (several = one round
solving them in order), challenges numbered per category, one standing per category with the World Series rules
prefilled and editable. The plan rides to the Puzzles step as `?challenges[<roundId>]=1,2` (a prefill only): n slots,
labels "Challenge k", "Solve all n". The Puzzles grid (toolkit) has a label and "Unboxed" per new puzzle
(`ArrangeRoundPuzzles` / `ChangeRoundUnboxed` inside `SetUpEventWizardRound`), Every round counts and Extras' "Overall
standings" show the standing rules (untouched = today's standing), Review shows labels, unboxed, rules.

## Classic create retired (2026-11-18)

Jan: "retire now, keep classic only for single updates, i would like the wizzard to be default and no 'Use classic form'
button - the classic form ever makes sense only for some specific update".

- **Every create entry point is the wizard**: "Add event" on the events page (header, agenda, search results, foot),
  "Manage events", For organizers, an organization's ⋯ menu and its empty "Coming up" (→ `event_wizard` with
  `?organization=`); a series' manage page, its ⋯ menu and its empty upcoming list (→ `event_wizard_series_next_dates`,
  one picked day or many - the classic "Add edition" and "Add several dates" buttons are gone). The entry's "Prefer one
  form? Use the classic form" link is gone (`event_wizard.entry.classic` removed).
- **Old addresses redirect, never 404** (old bookmarks, e-mails): `add_competition` (`/en/add-event`, `?classic=1` too) →
  `event_wizard` (`?organization=` kept), `?recurring=1` → `event_wizard_series_basics`; `add_edition` →
  `event_wizard_series_next_dates`; `add_editions` → the same with its rule's query string (the same fields -
  `EventWizardDatesFormData` extends `AddEditionsFormData`; `return`/`return_title` dropped). A GET answers 302; a POST
  (a classic form left open in a tab) answers 303 to the same place and **creates nothing** - the organiser sets it up
  again in the wizard, nothing is half saved. The controllers (`AddCompetitionController`, `AddEditionController`,
  `AddEditionsController`) are redirect-only.
- **Removed as dead**: `add_competition.html.twig`, `add_edition.html.twig`, `add_editions.html.twig`,
  `approval_note_controller.js`, `EditionFormType` (`EditionFormData` stays - the internal API's edition validation),
  `CompetitionFormType`'s `draft_button` option and the `data-approved-at-once` option attribute, and 23 keys used only
  there (all 6 locales). `AddEditionsFormType`/`AddEditionsFormData`/`EditionsPreview`/`checked_count_controller.js`/
  `_add-editions.scss` stay - the wizard's dates use them.
- **The classic form stays as the edit form** (`edit_competition`, `edit_competition_series`) - nothing changed there.
- What the classic create had and the wizard did not: "Something else" (an event without rounds) → the calendar path
  below; an undated ongoing online event → allowed on the calendar path; several dates at once with their own "Who can
  enter" / kinds / "Save as draft" → the wizard's dates follow the series (draft only while the series is); a single
  edition with its own name, end day, links and description → one picked day in "Add the next dates", the rest on its
  edit page.

### Calendar path ("Something else")
- Why: "A meetup, puzzle swap, workshop or marathon - an event on the calendar, no rounds" was the only entry answer
  still opening the classic form. A several-rounds Basics + Structure would ask about rounds such an event never has.
- `EventWizardPath::Calendar` (`calendar`), steps Basics → Review (no Extras: its switches are a competition's -
  registration and links are on the edit page and its "Get ready" checklist). Basics = `EventWizardBasicsFormType` with
  `calendar: true`: no start time, "What kind of event" (`EventTypesType` without `Competition`) shown first and
  required (`event_wizard.calendar.types_required`), the date optional for an online event
  (`event_wizard.calendar.date_help`). Saved like several rounds' Basics (`saveWithoutRound()`: `AddCompetition`
  draft, no round). Review shows the kinds.
- **No storage - the kinds are the signal**: `GetEventWizardState::$calendarEvent` = `event_types <> '[]' AND NOT
  event_types @> '["competition"]'`; `EventWizardPath::of()` answers Calendar for a non-edition draft with no round and
  that flag. So a classic draft of a workshop resumes on Review, and a several-rounds Basics saved with only
  non-competition kinds goes on as a calendar event: after a no-round Basics the next step is derived from the saved
  draft (`nextAfterBasics()`), never a Structure page that would send it to the edit page. Adding a round later (edit
  page) makes it a one-round / several-rounds draft again.
- **"Get ready" of a calendar event** (FU-V, 2026-11-18): no "Round and puzzle" to-do and no "Add judges" tip -
  `GetReadyFacts::$calendarEvent` (the same kinds signal, no round; `GetEventGetReadyFacts`' first statement, +0
  statements), `RoundsAndPuzzlesItem` / `JudgesItem` answer null. Review's summary line of an undated online event
  starts with "Online event" (no leading separator); an online event's line ends with "Online event" - no country flag
  and no comma after it (2026-12-12); in person = the place, then ", <flag>" only when both exist.

## Puzzle search (G2, 2026-11-17)
Every wizard puzzle picker (`EventWizardPuzzleSlotFormType`, the one-round Puzzle step, the Puzzles grid, Backfill's
Puzzles) starts with **one field, "Find the puzzle"** (name, EAN or brand code - `puzzle_search_picker_controller.js`,
partial `event_wizard/_puzzle_search.html.twig`): `puzzle_search_autocomplete` (`PuzzleSearchAutocompleteController`)
= the site's own search (`SearchPuzzle::byUserInput`, best match, 15 rows, from 2 letters - `PuzzleTextSearch` on the
trigram indexes), each option with its brand (`PuzzleChoicesBuilder::buildWithBrands()`). Never a secret puzzle
(`hide_until`), a secret picture only by name, without picture and codes (as on `/puzzle`); public like the brand
picker - an organiser's own secret puzzles stay on the brand path. A pick hands the option to the brand + puzzle picker
(`time_form_autocomplete#pickFound`): the brand is set silently, the puzzle selected - **the form sends exactly what the
brand path sends** (brand + puzzle id), so no composite changed; the brand's whole list is fetched only when its puzzle
picker is opened. Enter in the field never sends the form (a hardware scanner's digits + Enter pick the only result
once it is in). The brand path (brand → puzzle, a new puzzle by name + pieces) stays below, hidden while the picker is
empty behind "Choose the brand instead, or add a new puzzle", shown by a pick, by a search with no result and whenever
it holds a value or an error.

## Rounds added later (G2)
A round added in the several-rounds schedule table **joins every unpublished standing that adds up every round of its
category** (`StandingsJoiningNewRounds`, decided under the lock in `SetUpEventWizardStructureHandler` on the event as it
was before the save - `EditCompetitionStanding`, name and rules kept). A standing narrowed by hand (a round of its
category left out) or published is never touched; the table says beforehand which standings take new rounds ("new
Solo rounds count in it"). **Advancement steps are never joined** (group, semifinal or final is the organiser's call):
the table says so and links "Set up qualification". The normal "Add round" page is unchanged (the organiser's deep tool;
standings are managed on their page).

Path rule: an edition → series; a draft with no round whose event types are set and are not "Competition" → calendar; any
other draft with no round that is not an edition → several rounds (the one-round path always creates its round with the
draft); one round → one round.

**Extras** (`EventWizardExtras`): registration on MySpeedPuzzling (limit, window, fee), registration/results elsewhere
(links), judges, and the toolkit rows - QR name tags (mode), competitor pages (+ live results, time proposals),
stopwatch display and stream overlay (preset), overall standings. Off by default, details only when switched on, an
existing display/standing is shown as "added - Manage" (never deleted from here). Each row writes through its own
message only when its value changed, **all in one transaction** (`SaveEventWizardExtras`, G2): a row refused while
writing (the display limit, a standing) writes nothing at all - 422 with that row's error (`EventWizardExtraRefused`
names the row), the event re-read from the database (`EntityManager::refresh`: the rolled-back rows stay in the
request's memory otherwise). The composite holds the event's participants lock and the referees' and displays' keys its
nested messages take (`SerializedByLocks` - `LockUntilCommittedMiddleware` takes every key, sorted, until the commit).
No Extras for a series - every feature belongs to a date.
**An online event's Extras** (2026-12-21, host quick wins): Online timing first; Registration on MySpeedPuzzling and
"Registration or results elsewhere" folded under "More options" (`data-event-wizard-more-options`, open while one is on
or the step was refused; a field the browser refuses before sending - capacity 0, a bad link - opens it too, through
`wizard_step_controller.js`'s `invalid` listener, so Continue never does nothing); the referees row stays in the form but is hidden while the event has no referee and it is
off; no note about table numbers, and Review leaves out "Same table for a whole championship". Online timing still
starts off (unchanged default). In person: as before.
An online event with rounds also gets "Online timing" (not a toolkit row): off by default; on = Simple timer (default)
or Camera on the puzzle (beta), "Anyone with the link can join" ticked - `EnableOnlineRound` per round, the camera's
settings, `EnableOnlineJoin` in the same transaction; once a round uses it, "added - Manage" (join-link.md "As built:
Stream W"). The two ways are radios written by hand (one label each, the Beta badge in it): Bootstrap 5's
`form_widget()` of a radio prints its own label, so a widget + a hand-written label showed every way twice (fixed
2026-12-12, `EventWizardOnlineTimingTest`). In an organisation with an online venue the switch is off as well,
but behind it the camera, automatic results and live video are proposed (`OnlineRoundSettingsFormData::proposed()`, the
same as on "Online timing for all dates"), and the row also asks how results are confirmed and - with the camera, while
the server has live video (`LiveVideoSettings`) - "Live video" (on) and "Participants see each other" (on - Jan, 2026-12-20: the lounge's puzzle wall; the organiser can untick it). The switch
does not start on: the wizard stores nothing about a visited step, so somebody who switched it off would get it back on
the next visit (`EventWizardExtrasState::$hasVenue`; venue-parts.md "As built: season").

**Review**: every value incl. the inferred ones, the approval note (`OrganizationApprovalPolicy`), Publish
(`PublishCompetition`) or Keep as draft, both to "All set".

## Backfill: an event that already happened (WB, 2026-11-17)

Jan: "the most common real use is BACKFILLING. Players who did NOT organise an event (that's fine) add a past event -
often creating the organization/series too - because they want to link their existing solving times/results to it.
Today they had to create the event, add a round and add the puzzle, and in 99% they skipped the round/puzzle step."

- **Entry**: "What do you want to add?" - "An event you took part in" is the first card, alone in the group "You were
  there" ("An event that already happened" until 2026-12-30: an organiser whose event is over read it as theirs) → `EventWizardPath::Backfill`
  (`event_wizard_past`, steps `PastEvent` → `PastPuzzles` → `LinkResults` → `PastDone`). **Not a draft**: the event is
  submitted for approval when it is created (the admins' e-mail as the classic form; `OrganizationApprovalPolicy` may
  approve it at once), so the path is never derived from a draft (`EventWizardPath::of()` never answers it) and needs
  no "Continue setting up": every later page works on any event the player may edit (Puzzles, Done) or link to (Link),
  the rail is `EventWizardSteps::forBackfill()` (the steps before the shown one done).
- **The event** (`EventWizardPastEventController`, `PastEventFormType`): name, day (past is normal), in person (place,
  country - the player's preselected) / online; "It belongs to a series or an organization" opens: series = the ones
  the player may add dates to (`GetPastEventSeriesChoices` over `CompetitionPermissions::editableSeriesIds()`) or a
  new one by name; organization = the ones they are on the team of (`OrganizationSelectChoices`, said in the help: no
  other can be picked) or a new one by name. `CreatePastEvent` = `AddOrganization` / `AddCompetitionSeries` (pending,
  e-mail as today) + `AddCompetition` or `AddEdition` (a date of the series), one transaction.
- **"Is it one of these?"** before anything is created: a valid submit first asks `GetPastEventMatches` (folded name
  words - a year/number alone never matches - date ±3 days, country / online; public items + the viewer's own
  pending/draft ones, never a rejected one or somebody else's draft). Matches → the same page, 422, cards above the kept
  form, one action each by the player's rights: an event they may edit → its Puzzles step; one they may not → "Link my
  results"; a series they may add dates to → "Add this date to it" (`into_series`, this submit again); one they may
  not → "Link my results" to the series (`?date=` = the typed day, a series pick); an organization they are on the team
  of → "Add it under this organization" (`into_organization`); any other organization → "you are not on its team" +
  its page. "None of these - add it" (`create_anyway`) creates it.
- **Puzzles** (`EventWizardPastPuzzlesController`): rows of category + W1's picker (`EventWizardPuzzleSlotFormType` -
  brand + puzzle autocomplete, a new puzzle by name and pieces; "+ another puzzle" reveals the next of 6 rows). **One
  round per row** (`SetUpPastEventRounds`, the event's lock, one transaction): `AddCompetitionRound` on the event's day
  at noon in its zone with `start_time_known = false` (pages show no time), no limit, named after the category (+ " -
  puzzle" when the event has more than one round of that category) + `AddPuzzleToCompetitionRound`. A row whose puzzle
  is already in a round of that category is skipped (a resent page creates nothing twice). Nothing filled = no round
  ("I don't know - skip"). Somebody who may not edit the event is sent to Link.
- **Link my results** (`EventWizardLinkResultsController`, routes `event_wizard_link_results` /
  `event_wizard_series_link_results`): the player's own results (`GetLinkableSolvingTimes` - solo + pairs/teams they are
  in, never an imported event result nor an unfinished one) of the event's puzzles visible now
  (`RoundPuzzlesVisibleNow`) or within 7 days of its days, the event's days first. **Pre-ticked**: of the event's day
  (and puzzle, when it has puzzles) and linked to nothing; a result linked elsewhere says so, unticked; one already here
  shows a tick. Submit → **`LinkSolvingTimesToEvent`** (all or nothing: `canBeModifiedBy()` per time - every pair/team
  member, never an imported result; an unfinished result refused). The link is set through the edit's entity path
  (`PuzzleSolvingTime::linkToEvent()` = what `modify()` does to the link) and its edition/round derived like the edit
  (`SolvingTimeEventDerivation`, now shared with `EditPuzzleSolvingTimeHandler`); members' badges recalculated.
- **The rule** (`EventLinkRule`): a public event/series → linked now; not public but the player may edit it (their new
  pending event, their own draft, their organization's) → **the link waits** (`waiting_event_link`, one row per time);
  anybody else's draft/pending event, or a rejected one → refused (404 on the page). **A time is never linked to an
  event that is not public**: every reader of `puzzle_solving_time` names a time's event without checking its
  visibility, so instead of changing ~15 readers the link waits and none of them has anything to show
  (`WaitingEventLinkCanaryTest`: profile, puzzle page, result detail - absent while waiting, present once applied).
  **Applied at the approval, in its transaction** (`WaitingEventLinksApplier`, deciding on the entities in memory):
  `ApproveCompetitionHandler`, `ApproveCompetitionSeriesHandler` (its own and its dates' links),
  `PublishCompetitionHandler` / `PublishCompetitionSeriesHandler` (an approved draft published) and
  `OrganizationApprovalPolicy` (approved at once under a trusted organization; an organization's approval approving
  its pending items). An event public at creation (trusted organization) never gets a waiting row - its links are made
  at once. Safety net: `ApplyWaitingEventLinks` in the 15-minute `myspeedpuzzling:reconcile-round-results` cron, after
  the reconcile. A link is applied only while the time still has the link the player saw when ticking it (none, or
  another event it moves from - `WaitingEventLink::seenLinkIsStillOn()`; a link made meanwhile, e.g. in the edit form, wins) and its linker may still change it; **a rejected event's are dropped** (the times stay unlinked), a
  deleted event's go with it (FK cascade). The player reads "Linked once an admin approves the event (usually within a
  day)" on Link, Done and next to such a result on Link; the edit form of a waiting time is untouched (its link is
  empty until applied).
- **Done** (`EventWizardPastDoneController`): the event (+ "Waiting for an admin's approval" while not public), the
  rounds made, results linked (`CountCompetitionResults`) + waiting; Open the event / Link more / Edit.
- **"Were you there? Link my results" on the event and edition pages** (G1, `LinkMyResultsEntry`,
  `event_parts/_link_my_results.html.twig` under the facts strip): for a signed-in player with results most likely
  from this event - `GetLinkableSolvingTimes::countLikelyFromEvent()`, a strict subset of what Link lists, so the entry
  never leads to an empty page: their own / pair / team results (the same `mine`), linked to nothing and no link
  waiting, not imported, not unfinished, a known day; of one of the event's puzzles visible now (the page's own rounds =
  `RoundPuzzlesVisibleNow`) solved from its first day to **7 days after** its last (logged later is common; a solve
  before the event is practice, so the Link page's symmetric window is not used), or - an event without puzzles - on
  its days (what Link ticks). "2 of your results may be from this event" + "Link my results" →
  `event_wizard_link_results?from=event` (an edition is a competition, so the same route). Shown only where linking is
  allowed (`EventLinkRule`: public, or not public but the viewer may edit it, never rejected). **Cost**: no statement
  for a guest, an event that has not begun (its first day after today) or one without days; one `COUNT` over the
  viewer's own times otherwise (`DetailPagesQueryBudgetTest`: the begun Season One edition 19 → 20 signed in; the
  upcoming Hilltop event unchanged). `from=event` (a closed value, never a URL) keeps itself on the form's action,
  hides the rail, adds "Back to the event" and sends the submit to the event's page (flash) instead of Done - the
  entry is gone then (the times are linked or waiting).
- **The waiting note**: a result whose link waits says "Linked to <event> once an admin approves it (usually within a
  day)" (`event_wizard_backfill.link.waiting_for`) on the result detail (`GetPuzzleResultDetail`: a correlated
  subquery in its attempts statement, the name only when the viewer is the time's tracker or a registered member of
  its pair/team - `PuzzleResultAttempt::$waitingEventName`; the template checks `isEditableBy()` too) and on My data
  (`GetMyDataResults`: the same subquery in its page statement - every row is the player's own; under the puzzle's
  name). +0 statements on both. `WaitingEventLinkCanaryTest`: the owner reads it, a guest / another player never sees
  the name.

Click count "backfill a past one-round event and link 2 of my times" (browser-walked, non-admin): **before** ~14
(Add event → classic form → save → Manage rounds → Add round (form) → save → Puzzles → Add puzzle → save, then per
time: edit → pick the event - impossible while it is pending - → save); **after** 5 (Continue on the entry → Continue
on the event form → Save on the puzzles → Link the ticked results → Done page), +1 when "Is it one of these?" shows
candidates ("None of these - add it").

## A league (WIZ, 2026-12)
The entry's card "A league" ("The same players or teams come back every week, and their results add up to a final standing.",
between "A regular series" and "Something else") opens the league wizard (`league_wizard_basics`, `/{locale}/league-wizard`,
cs `/pruvodce-ligou`; `?organization=` carried over). Design: `docs/features/leagues/README.md` (decisions J4/J5/J15/J16/J18/J20).
Nothing of the wizard is stored: every step reads the league (`GetLeagueWizardState`) and writes through existing
messages in one composite per step, all under the league's lock (`LeagueLock::key`), league before events. **Only events
the player may COMPETITION_EDIT are touched** (as `PublishCompetitionController`): `LeagueWizardPages::state()` masks the
nights of other organisers' events (no puzzles, a draft's name hidden), the puzzles step and Publish skip them, and the
pages say "%event% is managed by someone else".

| Step | Asks (organiser's words) | Writes |
|---|---|---|
| Name and players | name, who plays (on their own / pairs / teams), where it belongs (the player's organizations first, then a page of its own = a new draft series, then the latest series as cards, the rest in a list with search; two homes of one name are two choices). The only organization of a player, or the one of `?organization=`, is chosen; the question's help says that the page's organisers manage the league too, a new page that only you do at first (2026-12-22: a page of its own silently left leagues outside the organizer's club), country | `StartLeagueWizard` = `AddCompetitionSeries` (draft) + `CreateLeague`; hidden ids make a double submit idempotent; `?league=` edits name/category later (`EditLeague`, category fixed once nights exist) |
| Where and when | "Do your places compete against each other?" first (yes/no, a made-up example under it), places (name, weekday, start time, **time zone**, "Plays for" = the side), country, first week, how many weeks, weeks without puzzling, awards night + its date, time limit, separate groups (divisions) | Two moves, as the Structure step: "Show the nights" (GET form) previews every event with each place's first and last night in its local time; "Create the nights" (POST, CSRF) sends the same answers to `SetUpLeagueWizardPlaces` (`LeagueWizardPlacesPlanner`). **Sides on (J16): ONE draft event holding every place's nights**, named as the league, at all the places, nights named by place ("Week 3 - Harbour Hall - Competitive"); **without sides (J5): one draft event per place** ("League - Place", "Week 3 - Competitive"). An edition of a series home (`AddEdition`) or a one-time event of an organization home (`AddCompetition`, admin notice as the normal create). Plus `SetLeagueDivisions`, `SetLeagueGroups`, `SetLeagueWeeks`. Each place has its own IANA zone (prefilled from the country, `LeagueWizardTimezones::defaultOf()`; another country chosen meanwhile puts its default in, and one with several clocks is asked to check it - 422); a start time the clocks skip or repeat on some night is a 422 naming the date. Weeks are 7 days from the first week's day; a place plays on the first day of its weekday inside the week (`LeagueWizardSeason`). The awards night has a date of its own (J17 explained on the review) - see "Season, sides and start times". Every night carries its place and (sides on) the place's side (`league_week_round.place` / `league_group_id`): the roster import enters a team only into its place's nights and gives it the place's side; both are edited on the weeks page. **Once the league has weeks the step is read-only** (link to the league's weeks page) - a POST goes on to the next step, creating nothing |
| How results add up | the way to score and the missed-night rule (every registered strategy with its name + help, `LeagueRuleFamilies`), best N of M (proposed all but one from 4 nights; under the question the N nights by date in one sentence - the first regular night of each counting week, "in the weeks of" when the places play on different weekdays, a week left out named "(no puzzling in the week of 8 Feb)", `LeagueCountingWeekDays` + `league_wizard/_counting_nights.html.twig`; the settings' "Which weeks count" row says the same sentence) + when the slowest are dropped, seconds per missing piece; make-up nights explained; "Other ways to score" = the league's settings page (generic rules form, J20) | `EditLeague` (other rules kept; a strategy's params kept while it stays chosen; best N ≤ weeks checked on the server; another count policy chosen on the settings page is left untouched; rules this deploy cannot read are never overwritten) |
| Puzzles | per group: later / one puzzle each week (all places that week) / a pool to pick from (J15: every night holds the pool as "pick 1"); read back as sets (`LeagueWizardPuzzleGroup`): the pool's puzzles stand ticked, only an unticked one leaves; nights that differ are said to and stay ("Leave the nights as they are"); a puzzle secret on its night stays there. Players see the puzzles once the league is published - a surprise is added as secret on its night's Puzzles page | `SetUpLeagueWizardPuzzles` (league key + each event's participants lock; every night's round and listed puzzle row-locked at once first, `SecretPuzzleHides::lockRoundsForChange`): new puzzles once, under ids the page carries (sent again = the same puzzle) (`AddPuzzleToCompetitionRound`), whole lists (`SetCompetitionRoundPuzzles`, `refuseToReveal`), the round format via `EditCompetitionRound` only when it changes; regular nights only. Coming back: puzzles picked for a saved pool join it, a week's puzzle replaces that week's, an empty picker changes nothing; refusals of the nights' own pages (results in, a secret puzzle…) are a 422 with nothing written |
| Teams (Players / Pairs for solo / pair leagues - their own words) | upload sign-up lists (the league's roster import, J18), add by hand (teams page), or later | nothing - links only, never an import inside a wizard write |
| Check and publish | every answer with "Edit", puzzles set n of m, teams, J17 awards explainer, a draft series home it publishes too / a draft organization it does not | `PublishLeagueWizard` = `PublishCompetitionSeries` (draft home only, never other dates of the series) + `PublishCompetition` per draft event of the league's nights the player may edit + `PublishLeague`; nothing again once published. The message after it tells the truth (`GetLeaguePublicHead`): public, public with events still waiting, waiting for the admins' check, or hidden behind a draft organization. Both buttons end on "All set" |

### Two optional answers of the places step (2026-12)

"Each place has its own ranking" and "All groups share one results list": `docs/features/leagues/side-tables.md`.

### Season, sides and start times of the places step (2026-12-16)
- **"Varies"** (2026-12; short so it fits the Day select at 375 px in all 6 languages, "Wechselt", "Mění se"…): the
  last choice of a place's weekday, appended after Sunday (the guide's words and order stay); the place's days below
  are headed "<place>: the day changes from week to week", an empty one says "Not known yet" (on a phone, whose own date
  field has no placeholder, under it), the preview says the weeks in one line. The season strip then lists the place's played weeks, each with an optional date limited to that week
  (`places[places][n][days][<week's first day>]`, checked on the server too); a week without one is created with its
  day not known yet - the week's first day at the place's time, "Week of …" everywhere (leagues README "A night whose
  day is not known yet"). The season and the event's last day count such a place's weeks whole.
- **Weeks without puzzling:** a strip of the season's weeks under "How many weeks", each a checkbox
  (`places[skippedWeeks][]` = the week's first day, `Y-m-d`); the first week cannot be skipped. A skipped week pushes the end on until the
  asked number of weeks is played, and only played weeks get a number (`LeagueWizardSeason::calendar()` - the one place
  that does this; the strip, the preview and the created nights all read it). It is the turbo-frame
  `league-wizard-season`, read again from the server with the answers as they stand (`league_places_controller.js`),
  so it holds for all places at once and works without JavaScript through "Show the nights".
- **Awards night:** one date for everybody, proposed a week after the last night and following it until the organiser
  picks another; on or before the last night is a 422. Stored without a schema change as the league's last week
  "Awards night" with `counts = false` and no nights; the event's last day is that date. Summaries, "best N of M" and
  the league list count only weeks that count, and a week that neither counts nor has a night is left out of every table
  (`LeagueReader`, so also the JSON, embed and API v1; `LeagueAwardsNightTest`) - the weeks page still shows it.
- **Sides:** "Plays for" is required once the places compete; several places may play for one side (case and spaces do not
  matter), also one place on two weekdays ("Harbour Hall (Monday)" / "(Tuesday)"). With one side so far: "Only North
  Shore has a place so far. Add the place of the other side." beside "Add another place". Groups named as the sides are
  refused with the reason and one button that removes them (`LeagueWizardPlacesController::REMOVE_GROUPS`).
  The summary lists the places under their side.
- **Start time:** "1800", "18:00", "6 pm", "6:00 PM" are all read (`TypedClockTime` in PHP, `assets/typed_clock_time.js`
  in the picker, one table of cases: `tests/fixtures/typed-clock-time-cases.json`) and shown as HH:MM, as everywhere.
- The country answered here is the event's own, also when the league's home is a series of another country.
- **The look (2026-12-30):** Name and players, Where and when, How results add up and Puzzles are the shared form
  (`form/fields.html.twig`, `form/_section.html.twig`, `wz-main--form`): the question above its answer, one star per needed field,
  one line "* Please fill in". `LeagueWizardPlaceFormType` says which fields of a place are needed (`field_mark`), the browser
  still stops none of them. A new step without the shared fields is a red `FormFieldMarkupTest`.
- Tests: `LeagueWizardCompetingPlacesTest` (an organiser's whole league: two sides, three places, two time zones, a
  skipped week, an awards night), `LeagueWizardSeasonTest`, `TypedClockTimeTest`, `DatePickerScriptTest`.

**An event per place says so** (2026-12-18): one place's event looked like the whole league, and an organiser typed the
league's name, another place's address and the logo into it. Its Overview and Details tab say at the top "These are the
Old Mill nights of <league>. The league's other places are their own events: Harbour Hall · Garden Room. The location,
registration link and logo here are for Old Mill only." (`EventLeaguePlacesNotes`, `event_manage/_league_places.html.twig`):
other events are linked only when the viewer may edit them, else counted ("1 more place you don't manage"); "Open the
league" only with `LEAGUE_EDIT`. The Details form says "For Old Mill only" again under Location, Logo and Registration
URL - the note is screens above them on a phone. Read from the league's nights (regular ones, `league_week_round.place`),
nothing stored; nothing for an event holding every place (sides, J16), a league at one event, or nights without a place.

"Continue setting up" on the entry (and on an unpublished league's own page) lists the player's unpublished leagues (`league_wizard_continue`: nights step while
there are none, else the review). Words never shown on these pages: edition, leg, entrant, standing, rival, round
(`LeagueWizardTest`). Tests: `tests/Controller/Leagues/LeagueWizardTest.php`, `tests/Services/Leagues/LeagueWizardSeasonTest.php`.

## "Get ready" checklist (edit page)
`EventGetReadyChecklist` + one `GetReadyItem` class per row (`src/Services/EventWizard/GetReady/`), facts from
`GetEventGetReadyFacts` (exactly 2 statements, pinned). Rows only when meaningful: event details, rounds and puzzles,
judges (tip until added), registration (x of y taken), table numbers (entries + tables), name tags (QR), stopwatch display /
OBS overlay / stopwatch test run tips, and for an online event with its join link on "Do a test run" (join-link.md "As built:
Stream W"). The join link and the way to the control room are in the two cards above it (organizer-pages.md "The host's two cards"). Collapse remembered per event in localStorage; hidden once the event is over.

**The list fits the event** (2026-12-12, organiser-guide screenshots): an online event (`GetReadyFacts::$isOnline` =
`EventIsOnline` - an edition by its series) gets no judges suggestion (judges added anyway still show as done), no name
tags, no table numbers and no stopwatch display tip. **One test run**:
`StopwatchTestRunTip` stays away while `OnlineTestRunTip::applies()`; the online tip's note then says to leave "Reveal"
unticked when a round has a secret puzzle (`online_test_run_note_secret`). Page names as the UI says them: "Stopwatch
screen" (the displays of kind `screen` - the wizard's Extras row, its Review line and the tip), "Reveal" quoted as the
short name of the stopwatch's "Reveal the puzzle(s) when the stopwatch starts" box.

## Duplicate with a new date + moving rounds (W4, for every event)
- `duplicate_competition` GET = the form (new date required, name prefilled - an edition's trailing number +1, date
  prefilled one series gap later), POST copies with the `dateFrom` override (`DuplicateCompetition`): rounds and the
  registration window move by whole days, times of day kept in each round's zone (`EventDateShift` +
  `DuplicateDateShift`). A copy with rounds then opens **its rounds page** (2026-12-13, organiser feedback: a copy mostly
  needs a round's time or who competes changed; flash `event_duplicate.flash_dated_rounds`, back to the series page for
  an edition whose series the organiser edits; the rounds page has "Edit event" for the venue and details); a copy
  without rounds opens its edit page as before.
- Round puzzles are not copied, so a `pick` round's copy is "One result for the round": the form lists each such round
  with its format ("Puzzle formats reset … Round 2 was “Pick 2 of 3”") and a warning flash repeats it after the copy
  (competition toolkit G3, round-formats.md "Known edges").
- Edit event: "Also move the rounds by the same number of days" (ticked, shown when the start date changes, with the
  concrete effect under it - "The start moves from 15.06.2027 to 22.06.2027, so every round moves …"; end date follows in
  the browser) →
  `EditCompetition::$moveRoundsWithDate`; not offered once a round has stopwatch state, an official result or a secret
  puzzle (a moved start would move its reveal).

## An online evening (B2, 2026-12-22)

For an organisation with an online venue a whole online evening is one page (`event_wizard_online_evening`,
`/en/new-event/online-evening?organization=`, `EventWizardOnlineEveningController`):

- **Entry:** "Your online events" → "An online evening", one link per organisation that has an `online_venue`, is not
  rejected and the player created or maintains (`GetOnlineEvenings::organizationsOf()`). Its own section right under
  "Continue where you left off", above "New dates for one of your series?" - not a radio among the kinds, because it
  opens a page of its own with the organisation chosen. Everybody else sees the entry as before.
- **Asked:** name, day, rounds (≤ 6: who competes, start, limit, team size for teams; numbered "Solo 1", "Solo 2" when a
  kind repeats, sorted by start), one puzzle per round ("Find the puzzle" + brand / add as new, `EventWizardPuzzleSlotFormType`),
  and "How people take part" (Camera on the puzzle, preselected / Simple timer). The zone only when the country has several
  clocks or none (preselected from the last evening). "More options" (closed): "Part of one of your series?" (the
  organisation's online series only) and the description. No logo - the organisation's is inherited.
- **Never asked:** under the organisation (approved per `OrganizationApprovalPolicy`), online, one type Competition, every
  round counts, no referees, each puzzle secret (`PuzzleHideMode::Entirely`) until its round's stopwatch starts
  (`RoundPuzzleReveal::Stopwatch` with the `shownAutomaticRevealAt` contract), online timing on every round with the venue's
  proposals (`OnlineRoundSettingsFormData::proposed(true)`: results automatic, live video with the camera while the server
  has it), the join link on.
- **The next evening is prefilled** from the organisation's latest online event (`GetOnlineEvenings::prefillOf()`: its
  rounds' kinds, local starts, limits, team sizes; "The same rounds as at …"). Puzzles never.
- **The online settings are the last event's, too** (2026-12-29): of the organisation's latest event with online timing
  (`GetOnlineEvenings::settingsOf()`, drafts count), put over the venue's proposals in the same transaction
  (`OnlineSettingsLikeEvent`), and said in one line under "How people take part" ("Online timing is set as at …";
  the join link is named only when the door that comes along lets anybody join by it). Per round from
  its round of the same kind and number (`OnlineRound::takeSettingsOf()`, the same method a duplicate uses, so a new column is
  taken by both); for the event the door, when the lounge opens and the stage's switches. "How people take part" is still asked
  and starts as last time; chosen differently, what only a camera round has stays the proposal. What nobody ever chose keeps
  the preset of a new event. Never a link, a stream, slides or a lounge closed by hand. The first evening has the proposals.
- **One message** `SetUpOnlineEvening` (`SerializedByLocks`: the event's participants key + the online timing's keys)
  dispatches `AddCompetition` (a draft), the rounds, `AddPuzzleToCompetitionRound` + `ChangeRoundPuzzleReveal` per round,
  `SaveEventWizardExtras` (online timing + join link) and then at most one ending - `PublishCompetition`, or with a series
  `PublishEventIntoSeries`; Keep as draft = none, or `MoveEventToSeries` with a series. All in one transaction; the message
  checks that every part belongs to this event before anything is written.
- **Draft:** the event is created as a draft inside the same transaction, as every wizard path does (the draft is the
  wizard's state). Publish (the solid button, also Enter) publishes it at once; Keep as draft leaves an ordinary wizard
  draft that "Continue where you left off" resumes at Review (all its steps are done). Nothing is written before the page
  is valid, so there is no half-made evening.
- **A resend creates nothing twice:** the page carries the event's UUIDv7 (`draftId`); an id of an event that exists and
  the player may edit goes to "All set" before anything is checked (its day may have passed meanwhile), and the handler
  does nothing when the event exists.
- **Refusals come back on the page (422):** a day or a start already past (the row's start field), a puzzle twice, a
  changed automatic reveal, a hidden or public-named puzzle, an organisation no longer managed, a series that refuses.
- **"All set"** of every wizard event with online timing now has "Online timing" (`online_links`) beside Manage.
- **After midnight = the next day, by the rows' order** (`laterDays()`, twin in `online_evening_controller.js`): a start
  earlier than the row before it is one day later (19:00, 20:30, 00:30 = the last one after midnight), said beside its
  start ("· next day"); a time the clocks skip that night is the row's mistake. The prefill comes back the same way.
  The event's `date_from` / `date_to` are the local days of its first and last start (the add-result picker reads
  `date_to`, so the evening is still on at 00:30); its pages showed "19–20 Oct" for such an evening already - the
  listings date it by its rounds (`OccurrenceDates::sessions()`).
- **The prefill's times are moments, not numbers:** said in the zone the new evening uses (the last evening's own zone
  when the country has it, else the country's default) - never the old wall clock under another zone.
- **The page's id is only ever a new event's or the player's own:** an id of an existing event the player may not edit is
  replaced by a fresh one (also in the hidden field), and the brand list counts no event's secret puzzles
  (`brandChoices(null)`). Another organiser's secret puzzle sent by id = "Choose a puzzle." on the row (422).

## Click counts (browser-walked, from "Add event" to published)
S1 one round, one puzzle: 5 (was 8-10) · S2 12 monthly dates with a round each: 6 (was ~77) · S3 groups → semis → final:
7 (was ~67) · S4 6 solo + 6 pairs + 6 teams with sums: 7 (was ~132).

## Tests
`tests/Controller/EventWizard/*` (paths, Extras, checklist, series), `tests/Services/EventWizard/*`, handler tests
(`StartEventWizardDraftTwiceTest`, `SetUpEventWizardStructureHandlerTest`, `AddEventWizardEditionsHandlerTest`,
`PublishEventWizardSeriesHandlerTest`, `SetUpOnlineEveningHandlerTest`), `EventWizardOnlineEveningTest`, `EventWizardSeriesDateRoundsTest` (each date's rounds, series page links), `DuplicateCompetitionControllerTest`,
`EditCompetitionMoveRounds*Test`,
`LockUntilCommittedMiddlewareTest`, `PuzzleSearchAutocompleteControllerTest`. Classic create retired:
`AddCompetitionControllerTest` (the old addresses' redirects, POSTs create nothing), `EventWizardCalendarTest`,
`EventWizardNextDatesRuleTest` (the rule/preview tests of the retired "Add several dates", now on "Add the next dates"). Backfill: `EventWizardBackfillTest`, `LinkMyResultsEntryTest`, `LinkSolvingTimesToEventHandlerTest`,
`WaitingEventLinkCanaryTest`.
