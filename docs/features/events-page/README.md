# Events page

The design of record for the redesigned `/en/events` (route `events`, all 6 locales). Approved by Jan on 2026-10-08.
The proposal with the working prototype (real data, guest/player/admin, phone/desktop):
https://claude.ai/artifact/KfoHM99HN7LQGd3D6iQ4aD. The build contract is [implementation-plan.md](implementation-plan.md).

The series, edition and one-time event pages reuse this page's parts (date leaf, agenda row, tags, when label, archive
line, follow bell, ⋯ menu, place - moved to `templates/event_parts/` and `assets/styles/_event-parts.scss`): see
[detail-pages.md](detail-pages.md). A change to a shared part changes those pages too - and the organization page,
which is built from the same parts.

**Organizations and drafts** (PR #252, [../organizations/README.md](../organizations/README.md)) add a level above
series and one-time events and let every item be prepared as a draft. On this page: organization names in the search,
"by …" on series lines, organizations as a third follow target, organizations in "Manage events", Publish / Unpublish
and the restructuring tools in the ⋯ menu, a "Who can enter" tag - and **drafts appear nowhere, admins included**.

## Goal

The old page was 149 full cards in one list (13 upcoming, 136 "Past events"), 448 KB of HTML, with the filters, the
WJPC link and "My competitions" cards above the first event. Visitors said it is hard to understand, bloated and not
compact. The new page is a compact **agenda of dated occurrences**: one-time events and series editions together,
grouped by month, filterable by country in one tap, with your own events on top. Series get a directory, a calendar
is one tap away, and past events move into a year archive.

## Usage baseline (production traces, 7 days up to 2026-10-08, bots excluded by user agent)

- 1,004 page views from 404 IPs. By locale: en 692, de 234, cs 38, fr 22, ja 10, es 8.
- 256 filter changes (country, time period, online) from 115 IPs - about 28 % of visitors filter.
- 48 calendar toggles from 32 IPs (about 8 %), then 64 day picks from 16 IPs and 69 month changes (38 back from 9
  IPs, 31 forward from 10).

After launch we compare `?view=calendar` loads and chip taps with this. Chip taps no longer reach the server (the page
filters in the browser), so they are counted as analytics events (implementation plan, "Measuring"). An IP is not a
person, and a calendar toggle counted opening and closing alike.

Data on 2026-10-07: 134 one-time events, 15 series, 80 editions; 21 upcoming dates (10 one-time, 11 editions) in 8
countries and online; 15 ongoing online events; 1 in-person event without a date; 4 series without editions.

## Decisions (Jan, 2026-10-08 - final)

| Topic | Decision |
|---|---|
| Default scope | **Everywhere, for everyone, always.** No remembered or personal default. Your country is the first chip (from the profile); guests get a country guessed in the browser, offered as a chip and never applied. |
| Favourites | **Yes, in phase 1, series included.** Signed-in players follow a one-time event or a whole series. "Your events" lists events you are going to or on the waitlist of, followed events and the next edition of every followed series, by date, each marked Going, On the waitlist or Following. Where the organiser asks questions of their own a line leads to "Your registration". |
| Calendar on mobile | **Keep it and make it better**: a List \| Calendar switch, a compact month grid with the month's rows below it. |
| Organiser tools | **In phase 1.** One "Manage events" entry point in the page header for anyone who created or maintains something, one ⋯ menu on each row they can manage, the approval status always visible. Admins see unapproved items in the list with Approve and Reject. |
| A map | **Not now** (recommendation). 21 upcoming dates, 11 online: a map shows a few dots and needs a map library and tiles. Reconsider at 40+ upcoming in-person events. |

Decisions taken while planning (2026-10-08, can be revisited): dates are shown in the event's own time zone (see
"Dates"); the ⋯ menu's results item opens the event's results overview (`competition_results_overview`), because the
results desk is per round; the country sheet groups by the regions the site already uses (`sell_swap_list.settings.region.*`)
instead of the prototype's continents; country names are localised (Symfony Intl), falling back to the English name.

## Page anatomy (list view, top to bottom)

1. **Header.** Title "Events", a summary line ("21 upcoming dates in 8 countries and online · 15 series"),
   "+ Add event" and, for anyone who created or maintains an event, series or organization, a labelled **"You
   organize (n)"** button to the `organized_events` page. Only public items are counted in the summary.
2. **Toolbar** (sticky under the sticky site header; on phones it slides away while scrolling down and comes back on
   the first scroll up). One search field; then **List | Calendar**; then chips: Everywhere (count), your country
   (signed in: profile; guest: browser guess), Online (count), up to 6 countries by number of upcoming dates, and
   "All countries ▾" which opens the **country sheet**, and last **"Organizers (N)"** - a plain link to the
   organizations directory, always shown (see "Organizers"). On desktop the countries move to a side column and the
   toolbar keeps Everywhere, your country, Online and Organizers. Below 1280 px the search field stays at 15rem there, so
   the chips keep one line.
3. **Your events** (signed in, scope Everywhere, no search): a horizontal strip of cards, ordered by date (undated
   last), each marked **Going** or **Following**. Going wins when both apply.
4. **Agenda.** **"Live"** (a pulsing red dot, then the word; the dot is `aria-hidden`, static under
   `prefers-reduced-motion` - the shared `.live-dot` of the live event strip) first when something is live, then one
   block per month under a sticky month header
   that carries the year (and the country when one is selected), then **"Date to be announced"** at the end. A
   one-time event's row says **"by {organization}"** (a link) for a publicly visible organization, like the series
   lines - never an edition's row (its series line says it). Past lines (archive, search's Past) do not yet.
5. **Series directory.** All public series: "In person", "Online", then **"Ongoing"**: online one-time events without
   dates, and occurrences without rounds spanning more than a month while they run (place and "Runs until …"). Its
   head links the organizations directory ("Organizations →", route `organizations`). Each
   line: name, "by {organization}" (plain text, publicly visible organizations only), place or Online, edition count
   (sessions of one edition count once), next date ("Next: Tue 12 Nov"),
   "Live" (with the dot), "Ongoing", last date ("Last: 3 Mar") or "No dates yet". Sorted: series with a next date by that date, then by last date
   (newest first), then by name.
6. **Archive.** One chip per year with past occurrences. The newest year is open with its 5 latest lines and
   "Show all 2026 (58)". Other years open in place from the index; their chips are real links to `events_archive`.
   In a country or Online view the archive becomes "Past · Czechia": every year of that scope, under year headers.
7. **Footer card.** "Organising a puzzle event? Add it to the calendar…" with the organiser guide (`for_organizers`).

Desktop (≥ 992 px): two columns. The side column holds a **Countries** card (every country with upcoming dates, with
counts, and "More countries…") and, in the list view, a **mini calendar** whose day highlights that day's rows.

### Agenda row anatomy

`[date tile] [name, edition name / place / by … / when · N going / tags] [☆ · ⋯]` - Jan's pick "The date first",
2026-12-23. The lists are white cards, from edge to edge on a phone (`.ev-rows`, `.ev-lines`, `.ev-series-lines`). From
992 px "In 10 days · 64 going" stands at the right of the name. Below that the place, the days left and "N going" are one line
of facts, and so are a series line's place, number of editions and "Next: …": one that does not fit goes to the next line as a
whole, without its dot (mixin `ev-flow`).

- **Date tile** (`_date_leaf.html.twig`, one on the whole site): grey, weekday (`Sat–Sun`), day (`10–11`), month (`Oct`, `Oct–Nov`
  across months); an outlined "TBA" without a date. No colour for in person or online: the place line says it in words
  ("In person" where no city or country is known yet, `say_in_person`). The year lives in the month header.
  Long-running occurrences (over 14 days) show only the first day in the tile and a "Runs until 7 Dec 2027" tag.
- **Name**: the event name; for an edition the series name, then the edition name after a comma - left out when it
  equals the series name (case-insensitive, as `CompetitionReference::displayName()`). Never cut: it wraps, long words
  break (`ev-whole-name`). The whole row opens its page.
- **The viewer's own event** (Going): a coral tint, a coral edge on the left, a white tile (`ev-row-going`).
- **Place**: `[flag] City, Country`. It wraps like text and is never cut (the city may be a long
  venue); a location that already contains the country name shows the country only. The flag (`fi fi-xx`) is never the
  only sign of the country. Online occurrences say "Online"; one with a country (`location_country_code`, which also
  sets its clock) shows that country's flag before it - `[flag] Online` (Jan 2026-12-12: an organisation's virtual events only
  Canadian residents may enter) - with the country's name visually hidden after the word, flag and word on one line.
  The same everywhere a place shows: rows, lines, series directory, detail pages, "Manage events", the site search, the
  creation wizard's review and "Is it one of these?"; the browser's lines (`placeParts()` in `assets/events_index.js`)
  build the server's markup. `Place` keeps the country of an online occurrence (`EventRowFactory::place()`).
- **Tags**: Waiting for approval (admins only, never a draft) · ✓ Going · Recurring (editions) · Who can enter (the
  organiser's text - an edition's own, else its series' - with a visually hidden "Who can enter:" before it) ·
  registration state · Results (past) · Runs until … "41 going" is not a tag, it follows the when.
- **When**: the label "Live now" (with the pulsing dot, long-running ones too), first among the tags; else in words, "Tomorrow", "This weekend" (a Fri–Sun of the current Monday-first week, so never next week's), "In 16 days"
  (up to 30 days; coral when ≤ 14).
- **The bell** follows the event (an edition's bell follows its series). Guests get "Sign in to follow events and series."
  under the row. No bell on past rows, nor on rows waiting for approval (admins only).
- **⋯** only on rows the viewer can manage (and on every row for admins).

**A past event** (`_archive_line.html.twig`) is the same, only quieter: the date in words in the tile's column, a thin name that
wraps, the place, "48 results" with the cup beside it (under it where both do not fit; at the right end from 768 px).
The number is what the event's own round pages list for this viewer, never more: `ShownRoundResults` counts by the rules of
`GetRoundResults` (one result per person or group and puzzle, a relay team once; no time that needs verification, no
private or blocked player's) or the published official results, whichever list of the round is longer: many people are in
both, and the number is read as how many took part. It adds up the rounds of an event and the editions of a roll-up. All in
the one statement of `GetEventOccurrences` - counted round by round it cost ten times as much. `ShownRoundResultsTest`
compares it with the pages. Not counted: the viewer's own result only they see. Only the word "Results" stands where there is no number to
promise: only a link to the results elsewhere, a round without a page, a round puzzle still secret.

**Month roll-up**: several upcoming editions of one series in the same month are **one row**: the series name,
"3 sessions" and a date chip per edition (each chip opens its edition page; the name opens the series page). The tile
shows the first date. Sessions of one edition (rounds on separate days, see "Dates") roll up the same way, a chip
per session linking `#round-<id>` on the edition page. Live editions are never rolled up (they are under Live). At most
**6 chips** (`EventsPageBuilder::MAX_SESSION_CHIPS`), then **"+N more →"** to the series page - the row still stands
for every session (its `data-ev-ids`, the month's date count, a search hit), and "+N more" carries the ids of the
sessions behind it, so the calendar's day lights it up like a chip
([high-frequency-series.md](high-frequency-series.md#events-page-agenda)).

### Registration and results tags

- Registration managed on MySpeedPuzzling (`registration_managed`): the real state from `RegistrationAvailability`
  (Open, Closed, "Opens 12 Oct") and capacity against spots taken (`CompetitionParticipantGoing`): "Full · waitlist".
- Only an external registration link: "Registration" - it never claims registration is open.
- Results (past only): a results link, published official results (`GetPublishedRoundResults::sqlShowsOfficialResults()`),
  or round results (non-suspicious solving times linked to a round).

### Dates

`OccurrenceDates` is the one rule - the events page, the archive, `GetCompetitionSlugsForSitemap::archiveYears()` and
"Manage events" all date through `OccurrenceDates::sessions()`, fed by one shared rounds join (`OccurrenceRounds`, a
JSON list of every round inside the same single statement).

- A round's day is its start in the **event's own zone** (`RoundTimezone::resolve()`: the round's zone, else the
  event's or the series' country) - an evening round in Toronto is that evening's date, not the next UTC day. The
  guest HTML is the same for everybody, so it cannot use the viewer's zone.
- **Sessions.** Round days at most 2 days apart are one session (a Friday-Sunday championship stays one, even
  without a Saturday round), and so is every round inside a declared span (`date_from`..`date_to`) of at most 7 days.
  Two or more sessions - a monthly online competition inside one edition or one-time event - make **one dated
  occurrence per session**: start = its first round's day, end = its last round's day, its own status;
  `date_from`/`date_to` are not used. The row keeps the series/edition naming and adds the round's name when the
  session has a single round; it links `#round-<first round id>` (edition page: the round blocks; event page: an empty
  anchor per round above its puzzles). Index entries are positional, so every session has its own `id`; `cm` names
  the competition. (Seen in production, 2026-10: an edition with a round a month was one span listed as live for
  months.)
- **One session** (the common case) or no rounds - one-time events and editions alike: dated by the first round's
  day, else `date_from` (else `date_to`); the end is the later of `date_to` and the last round's day.
- **A span over 31 days its rounds do not define is never live** - no rounds, or `date_to` more than 31 days after
  the last round (one opening round of a 14-month event): while it runs it is *ongoing*. It counts as "upcoming" in
  the summary, the chips and the country counts (something is on there), but is not an upcoming *date* in the month
  headers. "Manage events" shows it as Live.
- **The lists that read the declared days only** - the add-time picker, its series option and API v1's `status` - follow
  the same idea for an event of a whole season (`SeasonRoundDays`: declared for more than 31 days, its rounds more than
  31 days apart - a league's event, February to November): live on its rounds' days, between them dated by its last
  round (picker) or its next one (API v1). Before 2026-12-29 it stood there as live for all those months.
- **How long an event may be** (`CompetitionFormData`: event form, event wizard, internal API): 92 days plus the days
  between its first and last round (`EventRoundsSpan`). The limit is there for placeholder dates ("sometime this year")
  and a wrong year; an event whose rounds span a season is as long as they are.

**"Today" is today in the occurrence's own zone** - the zone its days are in (`OccurrenceDates::zone()`: its first
round's zone, else the event's or the series' country zone, else the assumed one - exactly the zone that dates its
rounds). `status()` takes the request's instant, never a pre-computed day: a 7:30 pm Eastern contest (00:30 UTC in
winter) stays live after UTC midnight, an Auckland event is live while the UTC date still says yesterday. The "Tomorrow",
"This weekend", "In 3 days" labels count from the same day (`EventOccurrence::today()`; since 2026-11-22 - they used to
count from the UTC date, so on a Sunday evening in Toronto a Tuesday event there said "Tomorrow"). The calendar's
"Today" cell still counts from the server's UTC date, from the controller's clock.

**Written in the page's language.** Every date on the events pages comes from an ICU skeleton (`yMMMM` month headers,
`MMMd` / `yMMMd` days, `MMMEd` next editions, `E` / `MMM` leaf parts), never a hand-written pattern:
`EventsPageDates` (Twig `|events_date('yMMMd')`, `events_date_range(from, to, 'MMMd')`) on the server,
`formatDate()` / `formatDayRange()` of `assets/events_index.js` in the browser - "October 2026", "Oktober 2026",
"říjen 2026", "2026年10月". English pages use en-GB ("12 Oct 2026"). A range writes what both days share once, on the
side the locale puts it ("10–11 Oct", "10.–11. 10.", "2025年10月10日–11日"). `EventsIndexScriptTest` pins that both
sides write the same text in all 6 locales.

**Date fields** (every `.date-picker`, `assets/datepicker_locale.js`, `DatePickerScriptTest`): the calendar starts on the
*visitor's* first day of the week (browser locale; Czech pages Monday) - a Monday-first grid once made an American
organiser's Monday bar night a Tuesday. The field shows the day with its weekday in the page's language ("Mon, 5 Oct
2026", skeleton `yMMMEd`); the submitted value keeps the form's own format.

| Status | Rule |
|---|---|
| live | start ≤ today ≤ end (end = last day, else start), except a long span its rounds do not define |
| upcoming | start > today |
| past | end < today |
| tba | one-time, in person, no date |
| ongoing | one-time, online, no date; or a long span its rounds do not define, start ≤ today ≤ end |
| date_not_set | edition without date and without rounds |

## Every kind of event

| Kind | Where it shows | Links to |
|---|---|---|
| One-time, in person, dated | Agenda by month, then the archive. Counts under its country. | `event_detail` |
| One-time, in person, no date | "Date to be announced" at the end of the agenda, counted per country (sheet: "date TBA"). | `event_detail` |
| One-time, online, dated | Agenda and archive, counts under Online. | `event_detail` |
| One-time, online, no date | "Ongoing" in the series directory. | `event_detail` |
| Any occurrence over more than 31 days its rounds do not define | Upcoming in the agenda until it starts, then "Ongoing" in the series directory (place, "Runs until …") - never Live, not in a month; a bar in the calendar; Past in the archive. | its own page |
| Rounds on separate days (a round a month) | One dated occurrence per **session**: its own days, status, row ("Season One · October 2026" when the session has one round), month roll-up, archive line, calendar dots and index entry. "Your events" shows only the next session not over. Going count, star and ⋯ belong to the competition. | its page `#round-<first round id>` |
| Series in person | Series directory "In person"; its editions count under the series' country. | `competition_series_detail` |
| Series online | Series directory "Online"; its editions count under Online, even when the series has a country. | `competition_series_detail` |
| Edition, dated | Agenda row: series name, edition name, place, "Recurring". | `edition_detail` |
| Edition, live | "Live". | `edition_detail` |
| Edition, long-running (> 14 days) | "Runs until …" tag; a bar under the calendar grid instead of a dot on every day. | `edition_detail` |
| Edition, date not set | Not in the agenda or calendar (the series page lists it last). Counted in the series' edition count. | series page |
| Several editions in one month | One row with a chip per date. | name: series; chip: edition |
| Past editions | Archive and country views: one line per series and year ("Harbor Jigsaw Nights · 5 editions in 2026" - editions, never sessions); a single edition stays its own line, and so do the sessions of one edition (or one-time event), from its first to its last day. The year chip and "Show all 2026 (N)" count events held (editions and one-time events, sessions once) - like the directory's edition counts; month headers count dates. Search lists matching sessions one by one. | series page (single: its page) |
| Waiting for approval | Only admins see it in the list ("Waiting for approval" tag, Approve/Reject in ⋯) - unless it is a draft too; its creator sees it under "Manage events". Never counted. | its own page |
| Draft (a one-time event, an edition, a series and its editions) | **Nowhere** - not in the agenda, calendar, archive, search index, series directory, "Your events" or counts, also not for admins and not for its own team; the team finds it under "Manage events" (Draft badge). | its own page (404 except for its team) |
| Under an organization | As without one; a series line says "by {organization}" and the search finds its items by the organization's name - both only while the organization is publicly visible. | its own page |
| Rejected | Nobody sees it in the list; its creator sees it under "Manage events" with the reason. | - |
| Series without editions | Series directory, "No dates yet". | series page |

An occurrence without the slugs its route needs (`CompetitionReference::routeName()` is null) is listed without a link.
The full table with organizations, drafts and the organization page is in
[../organizations/README.md](../organizations/README.md#every-kind-of-event).

## Scope: country chips and the sheet

- **Online occurrences count under Online only**, never under a country - an online series whose country is Canada
  is not in the Canada view (its flag shows next to "Online", see "Place", but never moves it into the country's scope).
  This deliberately differs from the old filter, which matched the country column alone.
- Chips show only countries with upcoming dates (live + upcoming + long spans running now, in person, public), by
  count then name. The home
  chip is the one chip that may show 0: tapping it gives the honest empty state with the last past event and
  "+ Add event", plus the callout "Nothing planned in Czechia yet. Know about an event? Add it to the calendar."
- The **country sheet** (the shared window: a tall sheet on phones, so it keeps its height while you search, full screen
  in the Android app, centred on a computer; a tap chooses at once, so it has only its × and no "Done") lists every country with at least one
  in-person event or edition, grouped by region, each with "2 upcoming · 1 date TBA · 14 past", and a search field.
- The guest guess uses `assets/country_guess.js` (as the Players page) and is offered only for a country in the sheet.

## Search

One field searches every event, edition and series, past included: name, series name, city, country (localised and
English), year, "online", the name and short name of its organization (publicly visible organizations only - a
draft or pending organization's name finds nothing) and the names of its **revealed** round puzzles (never one a round
still keeps secret - `RoundPuzzleReveal::sqlHidden()`, `puzzle.hide_until`; they ride in the rounds JSON of the one
occurrences statement). An edition matches when every word is in its own text or its series' (the index ships an
edition's own words only). A publicly visible organization is an entry of its own (kind `o`, see "Organizers") whose
card shows first. **Every typed word must match**; `wjpc` and `ejpc` also match their full names. Text is
folded on the server with `SearchText::fold()` and the typed query in the browser with `foldSearchText()`
(`assets/search_fold.js`) - the same fold (while a page builds, through `SearchTextFolds`: the same texts repeat on every row; the memo is emptied between requests). Results: Upcoming (rows), Past (newest 30 lines, editions one by one, with
the year), Series, Ongoing. Search honours the selected scope.

## Organizers

Asked by an organiser (2026-12): an organizer was hard to find without the direct link, and typing its name into the
search listed only its events. As built (2026-12-05):

- **"Organizers (N)" chip** - the last chip of the toolbar's row, a plain link to `organizations`, no `data-ev-scope`
  (the controller leaves it alone), with a people icon. N = the organizers below. Below 992 px the chip row is **one
  horizontally scrolling row** (it does not wrap), so CSS `order` shows it **second, right after Everywhere** - after
  the countries it would start off-screen; on desktop (markup order) the country chips move to the side column and it
  sits last, next to Online.
- **Organizers** (`EventsPage::$organizers`, `OrganizerCard`): the **publicly visible** organizations
  (`IsOrganizationPubliclyVisible`) of the page's occurrences and series that have at least one public event or series -
  built in `EventsPageBuilder::organizers()` from the organization each occurrence and series row already carries
  (`OrganizationRef` now also has `countryCode`, `region`, `logo`, selected by `GetEventOccurrences` and
  `GetEventSeriesDirectory`). **No statement of its own** - the budget stays guest 3 / signed in 8 / admin 9. Known
  gap: a public organization with nothing public yet is in the directory but not in N (not checked on production).
  Counted: public series, and public events - one-time events **and editions**, the sessions of one once (the
  directory's "events" stay one-time events only - an organizer running only series reads just "1 series"
  there); ordered most events, then most series, then name. Admins (who also get items waiting for approval) see the same organizers as everyone.
- **Index kind `o`** (`EventsIndexFactory::organization()`), appended after the series entries: `n` name, `u` its page,
  `c`/`p` country and place, `sc` '' (an organizer is found in **every scope**), `x` = name, short name, region,
  country localised and English. Nothing new in `DEFAULTS` - the compact index and `expandEventsIndex()` are unchanged.
- **The search shows a matching organizer first**: `events/_search_organizers.html.twig` renders a card per organizer
  (logo tile, "Organizer", name linking `/{locale}/organizations/{slug}`, place, "2 series · 14 events"), all hidden;
  the server's `?q=` path shows the ones in `events_search_ids()`, the browser the ones `matchingOrganizers()` of
  `assets/events_index.js` returns (`events_page_controller.js`, `apply()`). It is first in the list view (DOM and CSS
  `order: -1`). An organizer hit counts as a result in any scope: "Nothing found" stays hidden (`hitInScope()`; the
  Twig `search_nothing` the same).
- Tests: `EventsPageBuilderTest` (organizers, rows' "by"), `EventsIndexScriptTest` (matching, scopes, compact round
  trip, server = browser), `EventsPageOrganizersTest` (chip, card, scope, pending organization, row byline),
  `OrganizersScriptTest` (the real controllers in jsdom over the rendered HTML: typing shows the card, any scope,
  clearing hides it; the directory's filter box), `DraftCanaryTest` (a draft organization's card),
  `HtmlEscapingCanaryTest` (the organization's name in the raw-printed "by …").

## Calendar view (`?view=calendar`)

A month grid (Monday first) with dots - coral in person, blue online, grey past - "Today", ‹ ›. Days with something
are buttons; a day highlights its rows below the grid ("Saturday 10 October is highlighted · Show the whole month").
Multi-day occurrences mark every day; long-running ones get a bar under the grid ("from 3 Oct, until 7 Dec 2027")
instead. Below the grid: the month's rows (agenda rows for live/upcoming, archive lines for past). Desktop shows a
bigger grid with up to 2 names per cell and "+2 more". The calendar honours scope and search, works for every month
with data (past ones from the index), and keeps the month in the URL (`?view=calendar&month=2026-11`). An empty month
is the shared empty place (a calendar icon, `_nothing_here.html.twig` in a `<template>`) and points to the side with matches ("Try the next month" / "Try an earlier month", plus "or Everywhere" in a scope), or
says other months have nothing either.

## Follow

A new table `followed_competition`: player, **exactly one** of competition (a one-time event), series or organization
(`organization_id`, added with organizations), `created_at`; unique per player and target; rows cascade with the
player, the competition, the series and the organization. Messages `FollowCompetition` / `UnfollowCompetition`
(target = a one-time event, a series or an organization - `FollowTarget`, `organization:<uuid>` in the forms). An
edition is never followed on its own - its bell follows the series. Only publicly visible targets can be followed
(drafts never); unfollowing always works. Converting an event into a series (`ConvertCompetitionToSeriesHandler`)
moves its followers to the new series; turning a series into an organization moves them to the organization when it
is public at once, else keeps them and adds an organization follow per follower
([../organizations/README.md](../organizations/README.md#follow)). "I'm going" is unchanged and belongs to each
edition's own competition row.

**"Your events" and organizations**: a followed, publicly visible organization adds the next live-or-upcoming date of
each of its series and each of its one-time events that is not over - marked Following, one row per competition, Going
winning, deduplicated against what is followed directly (a series followed both ways is one row). No statement is
added - the viewer statement carries the organization follows.

The bell (`own_icon('bell')`; a star is a favourite player) is a stateless-CSRF POST form (like the comparison buttons): with JavaScript it is sent with `fetch` and
flips in place (every bell of the same target on the page); without, it redirects back. Guests get the sign-in note.

## "Manage events" (`organized_events`, `/{_locale}/you-organize`)

Every event and series the viewer created or maintains (and an edition they organise directly, when they do not
organise its series): name, kind, status badge - **Rejected** with "Reason: …", **Draft**, **Waiting for approval**,
Live, Upcoming, Past, Date not set - date/place or next edition and edition count, and its actions (the ⋯ items). The
count says "N dates", but "N events" once an edition of the series holds more than one date itself (`editionsHoldSeveralDates`).
Delete and Unpublish are confirmed in place. The header button shows only when the list is not empty; its count and the
page use one rule.

**Organizations first**: the organizations the viewer created or is on the team of, each with its badge (Rejected,
Draft, Waiting for approval), "N series · N one-time events" and its actions, followed by its series and one-time
events (indented, the lines and actions above); then everything else. The count = organizations + the items not under
one of the viewer's own organizations. "+ Add organization" sits next to "+ Add event", with a link to the
organizations directory. Drafts are listed here (and only here, for their team) with Publish first; Unpublish is offered
on every published item without asking whether it would be refused (no statement per item) - a refusal comes back as
a flash naming the reasons. Details: [../organizations/README.md](../organizations/README.md#you-organize).

## The ⋯ menu

A popover from 576 px on, a bottom sheet on phones, loaded on demand (one Turbo Frame per page, route
`event_manage_menu`) so the page carries no forms or CSRF tokens for rows nobody opens. Items exist only for real
routes the viewer may use (voters `COMPETITION_EDIT`, `COMPETITION_DELETE`, `COMPETITION_SERIES_EDIT`,
`COMPETITION_SERIES_DELETE`, `ORGANIZATION_EDIT`, `ORGANIZATION_DELETE`, which read
`GetCompetitionPermissions::forPlayer()` once per request - the team of an organization has the creator's rights on
everything under it):

Its look is the shared list's (DESIGN.md "The List Rule"), its words and questions are those of the organiser pages (`docs/features/organizer-pages.md`): icons, and a dialog that
names what goes before anything is published, taken back or deleted (two steps without JavaScript).

- Every item the viewer can edit: **Publish** first while it is a draft (`publish_competition`,
  `publish_competition_series`, `publish_organization`); **Unpublish** before Delete once published (`unpublish_*`) - when it would be refused (somebody joined, official results or linked solving times;
  `UnpublishBlockers`) the menu says "Can't go back to draft: …" instead. An edition of a draft series also gets
  **Publish series** (for the series' team).
- Event / edition: Manage event (`manage_competition`; not beside the "Manage" button of "Manage events"), Rounds (`manage_competition_rounds`), Participants
  (`participants_sheet`), Results (`competition_results_overview`, when it has rounds), Page content
  (`manage_competition_page`), Photos, Duplicate, **Move to another series** (editions, for the people who can edit its series -
  `move_edition`), Put its rounds into a league (when it has rounds), Delete (`delete_competition` / `delete_competition_edition`, owner only).
- Series: Manage series (`manage_competition_series`), **Add the next dates** (`event_wizard_series_next_dates` - "Add
  edition" / "Add several dates" retired 2026-11-18), Page content (`manage_series_page`), **Turn into an organization** (no organization yet -
  `create_organization_from_series`), Delete series (`delete_competition_series`, owner only).
- Organization ("Manage events" and its own page): Edit organization (`edit_organization`), Add event
  (`event_wizard?organization=<id>` - the classic `add_competition` retired 2026-11-18), Delete organization (`delete_organization`, its creator, only while it is
  empty).
- Waiting for approval, admins: Approve / Reject… (`admin_approve_competition`, `admin_reject_competition`, the
  `_series` and `_organization` routes) - never on a draft, which is submitted by publishing it; Reject asks for the
  reason in place. Every action returns to the events page.

The rounds page (`manage_competition_rounds`) adds **Move to another event or edition** per round
(`move_competition_round`). The three restructuring pages are described in
[../organizations/README.md](../organizations/README.md#restructuring-tools-and-old-urls).

## URL parameters and redirects

| Parameter | Meaning |
|---|---|
| `country=cz` | country scope (lowercase code) |
| `onlineOnly=1` | Online scope (kept from the old page) |
| `view=calendar` | calendar view |
| `month=2026-11` | calendar month (calendar view only) |
| `q=…` | search text |

Old parameters: `?timePeriod=past` → `events_archive` of the newest archive year; `?country=cz&timePeriod=past` →
`?country=cz` (the country view shows that country's past); any other `timePeriod` value is dropped;
`?showCalendar=1` → `?view=calendar`. Redirects are 301 and keep the other parameters, except the one to the newest archive year: 302, because that year changes. The browser keeps the URL in
step with the state (`history.replaceState`), and the server renders the same state on load (no flash).

## SEO

- `events` stays indexable on the bare URL only; any query string → `noindex, follow` (canonical and hreflang from
  `base.html.twig`, which already drop query strings).
- New route **`events_archive`**: `/en/events/archive/{year}` (`\d{4}`) and `/eventy/archiv/{year}`,
  `/es/eventos/archivo/{year}`, `/ja/イベント/アーカイブ/{year}`, `/fr/evenements/archives/{year}`,
  `/de/veranstaltungen/archiv/{year}`. Two segments after the prefix, so it never collides with `event_detail`.
  One indexable page per year with past occurrences, the same roll-up lines, links to every year; any other year 404s.
  Targets searches like "Czech jigsaw championship 2025".
- An **ItemList** JSON-LD (event and edition URLs) on the listing and on each archive page, through `json_ld`. Event
  rich results keep coming from the event pages' own Event JSON-LD.
- `sitemap-events.xml` keeps every event, series, edition and round page and adds the archive years. Event, edition
  and series pages are unchanged.

## What was removed

- The `EventsListing` Live Component (and its calendar Live actions), `_competition_event.html.twig`,
  `_competition_series_card.html.twig`, the `.events-calendar*` styles.
- The WJPC link above the list and `events.wjpc_hub_link` (6 locales) - the WJPC hub stays and the footer links it on
  every page.
- "My competitions" cards with edit/delete buttons - replaced by "Manage events" and the ⋯ menus.
- Three outbound buttons per event (Info, Registration, Results) - they are on the event page.
- Event logos in the list - their sizes and quality vary too much. They stay on event pages and in "Your events".
- The ~250-country dropdown - replaced by chips and the sheet.

## Performance and privacy

A fixed number of statements per page view (occurrences, series, going counts; signed in: one viewer statement, plus
the permissions statement the voters already share), guarded by a query-budget test - the organizers ride on the
occurrences and series statements. The page ships a search and
calendar index of every occurrence and series (~230 entries, roughly 35 KB raw, under 10 KB gzipped) - **compact**
(`EventsIndexFactory::compact()`): keys holding their default are left out, and an edition entry carries only what
differs from its series' entry (name, place, scope and country come from it, the link is the path after the series',
only its own words in the search text). `expandEventsIndex()` of `assets/events_index.js` rebuilds the full entries on
read, so search, calendar, archive and country views read what the server's index holds (`EventsIndexScriptTest`). 200
editions of one series add ~28 KB raw / ~3 KB gzip (`EventsIndexWeightTest`, budget 40 KB). The page shows no player
identity - only counts ("41 going").

## Later (phase 2/3, tracked in docs/TODO.md)

- "3 sellers bringing puzzles" tag from [Marketplace at events](../marketplace/11-events.md); a "Live results" tag for
  events happening now.
- Notifications for followed series (new edition, registration opens); "3 of your favourite puzzlers are going".
- Data clean-up: duplicate and empty series, ongoing online events that are really series (`ConvertCompetitionToSeries`
  exists), undated duplicate editions. A yearly championship entered as one one-time event per year is right as it is.
  Moving editions and rounds, turning a series into an organization and moving a one-time event into a series are
  possible ([../organizations/README.md](../organizations/README.md#restructuring-tools-and-old-urls)).
