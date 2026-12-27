# Series, edition and event pages

The design of record for the redesigned **series page** (`competition_series_detail`), **edition page**
(`edition_detail`) and **one-time event page** (`event_detail`), all 6 locales. Approved by Jan on 2026-10-08 with the
decisions below. They are rebuilt on the parts of the events page ([README.md](README.md), PR #249) and on its sessions
rule (`OccurrenceDates::sessions()`). The build contract is [detail-pages-plan.md](detail-pages-plan.md).

The proposal with a working mock-up (three pages, phone and desktop) was reviewed as an artifact; its examples used
production data. **This repository is public: every name in this document, the code, the fixtures and the tests is
made up** (the fixtures' "Moonlight Sprint League", "Harbor Jigsaw Nights", "Lakeside Clock Marathon" …).

## Goal

The events page speaks one visual language: date leaves, status tags, a bell to follow, one ⋯ menu for organisers.
The three detail pages still use the old cards, Bootstrap badges and a dd.mm. date format. Visitors open them to ask
"when is the next one, and can I join?" and, afterwards, "where are the results?". Today:

- a series page lists every edition as a tall card (a series with 14 past editions is 14 cards with buttons), nothing
  stands out, and an edition that holds a round a month shows as one card "17.06.2026 · 6 rounds" under Past while its
  next round is weeks away;
- an edition page is a header with up to four buttons, then each round as a block of large puzzle cards;
- a one-time event page is a header, a "Results by round" button row, then one grid of puzzle cards.

The redesign puts **the next date first**, shows **sessions, not storage** (six monthly rounds of one edition and six
editions of one series both read as six dates), **folds the past into years** and uses the events page's parts, so a
visitor who learned the events page reads these pages without a second look - and we keep one implementation.

## Jan's decisions (2026-10-08, final)

| Topic | Decision |
|---|---|
| Time zones | Every page shows times in the **competition's own time zone, with the zone named** ("18:45 New York Time"). **Online events only:** when the visitor's zone differs, a second time computed in the browser follows, also naming its zone ("00:45 next day, Central European Time (yours)") - the browser can be wrong (travel, VPN, a misconfigured device), so the zone is always named. **In-person events never get a second time.** The server HTML is the same for everyone. |
| Format chips | **Not now.** A series that runs several formats under one name gets no chips; that waits for an organiser's answer about a possible "Organisation" concept. Nothing of "Organisation" is built. **Since PR #252 the "Organisation" level exists** ([../organizations/README.md](../organizations/README.md)): an organization runs several series, one per format, so format chips are not needed. |
| Scope | **All three pages in one change**: the one-time event page is redesigned together with the edition and series pages; they share the header and the rounds timeline. |

Decisions taken while planning (can be revisited, listed again under "Conflicts and open questions"): sections move
below the agenda/timeline; round puzzles become compact items inside their round; the event page's "Results by round"
row is replaced by a Results link on each round; English times follow the events page's en-GB rule (24 h).

## One family of parts

Everything below is built from the events page's parts, moved to shared names (`templates/event_parts/`,
`assets/styles/_event-parts.scss`; the `ev-` class prefix stays):

| Part | Used on |
|---|---|
| Date tile (weekday, day, month; grey, outlined without a date) | rows, the Next card, every round of the timeline |
| Agenda row (tile · name, edition · place · when · tags · ⋯) | the series page's upcoming list |
| Tags (Registration states, Going, N going, Results, Runs until, Waiting for approval) | rows, the Next card, archive lines |
| When label ("Live" with the pulsing `.live-dot`, "Today", "Tomorrow", "This weekend", "In 13 days") | rows, the Next card, the next round |
| Archive line (date · name · place · Results) | the series page's past, by year |
| Follow bell (stateless CSRF, flips in place) | in a labelled variant in every page header |
| ⋯ button + the lazily loaded menu (`event_manage_menu`) | page headers, series rows |
| Place (`[flag] City, Country` / `[flag] Online` - the flag only when the online event has a country) | header facts, rows, lines |

`OccurrenceDates` stays the one dating rule: the series page lists the occurrences of `GetEventOccurrences` (filtered
to the series), the timeline groups rounds into the same sessions, and the JSON-LD dates come from it.

## The shared header

```
[draft banner, team only]  Draft: only you and your team can see this page.  [Publish]
Events › Riverbend Jigsaw Association › Harbor Jigsaw Nights   (breadcrumb: links only, the H1 is the current page)
[logo]  Session 3                                          (H1 = the organiser's name, unchanged, `.page-title`)
        Organized by Riverbend Jigsaw Association · Who can enter: 18+      (byline, each part only when set)
        [Online] · 5 Dec 2026 · Recurring · 3 rounds       (facts line)
[I'm going] [☆ Follow series] [Registration ↗] [Website ↗] [Share] [⋯]   (phones: a row of its own; from 992 px beside the name)
        The organiser's description, plain text, line breaks kept.
```

- **Look**: the site's page title (DESIGN.md "The Page Title Rule"): sizes from `.page-title`, dots between the facts from
  `.facts-line--auto`, the site's own buttons (`btn btn-outline-secondary`, the main one `btn-primary`). They wrap instead of
  going behind ⋯, which is the team's menu here. The organization page uses the same header.
- **One main button, in the header** ("I'm going!", "Registration", once it is over "Add my time"): "I'm going!" in Taking
  part, the partner card, the marketplace card, "Add puzzles" of the event's collection and "Competition account connection"
  are white. Somebody who is going has no main button in the header.
- **Breadcrumb**: series page "Events"; edition page "Events › {series}"; event page "Events". An item under an
  organization adds it after "Events" (series "Events › {organization}", edition "Events › {organization} › {series}",
  event "Events › {organization}") while the organization is publicly visible - its team also sees it while it is not.
  When the URL carries a valid `?return=` the round Back stands in front of it (`_page_crumbs.html.twig`), never a second
  line "Back to ..." (`OneWayBackTest`).
- **Byline** (under the H1, `{% block byline %}` of `event_parts/_detail_header.html.twig`, each part only when it has
  something): **Organized by {organization}** (`_organized_by.html.twig` - a link to `organization_detail`; publicly
  visible organizations only, its team also sees a non-public one tagged "Not public"; an edition's organization is its
  series'), **Who can enter: …** (`_eligibility.html.twig` - an edition's own text, else its series'), on the series page
  **When it happens: …** (`_schedule.html.twig`). The organiser's words, as typed. No extra statement: the organization
  rides on each page's own statement, the voter is asked only for a non-public organization.
- **Draft banner** (`event_parts/_draft_banner.html.twig`, `role="status"`, above the crumbs): a draft page renders only
  for its team (creator, maintainers, the series' and organization's teams, admins) - everybody else gets 404
  (`DraftNotVisible`) - with "Draft: only you and your team can see this page." and **Publish**; an edition of a draft
  series says "This series is a draft: only you and your team can see this page." with **Publish series** (both lines
  when both apply). A draft page is `noindex, nofollow` and shows nothing that needs a public page (follow bell, I'm
  going, Add my time, Results links, page sections). Design: [../organizations/README.md](../organizations/README.md#drafts).
- **Logo**: the event's own logo, else (edition) the series logo; series page: the series logo. 56 px (64 px from
  992 px), contained, decorative (`alt=""`, the H1 follows). No logo, no tile - nothing is invented.
- **Facts line**: `Online` tag or the place (`event_parts/_place.html.twig`); the dates (one day, a range, "Date not
  set", or "Runs until …" for a long span); event/edition with exactly one round: its start time in the event's zone,
  named ("19:00 Central European Time", online: + the visitor's own time - high-frequency-series.md P30); "Live" with
  the dot while a session runs; editions: "Recurring"; the series page: how often ("about twice a month", derived from
  the dates - see "Series page"); event/edition with 2+ rounds: "N rounds".
- **Actions** (wrap on phones, 44 px targets, in this order):
  1. **I'm going** - not past, registration not managed: "I'm going!" (`join_competition`), or "✓ You're going!"
     linking down to "Taking part". Managed registration: **Registration** links down to the registration card
     (`#registration`). Past: **Add my time** when `can_add_time`.
  2. **Follow** - the labelled bell: an edition follows its series ("Follow series" / "Following series"), a one-time
     event itself ("Follow" / "Following", not when past), a series itself. Only on publicly visible pages. Guests get
     the sign-in note, as on the events page.
  3. **Registration ↗** (external link, registration not managed), **Website ↗**, **Results ↗** (external results link,
     past only) - `utm_source=myspeedpuzzling` like every external link.
     "Website ↗" stays a button here on purpose: without a registration link it may be the only way to sign up. On an
     organization's page it is only one of its places on the web, so there it is a quiet link.
  4. **Share** - publicly visible pages only, always right before the ⋯ and on one line with it
     (`event_parts/_share_and_more.html.twig`), so the ⋯ never stands alone. On a phone Share is a round button with its
     icon as soon as its word does not fit beside the buttons before it; the other buttons keep their words. No script: an
     unseen twin and an empty room share the width that is left (`_event-detail.scss`, as `.page-head-fold`). A browser without
     container queries (Safari 15) keeps the word, and what does not fit goes to the next line.
  5. **⋯** - only for viewers the voters allow (`COMPETITION_EDIT` on the event/edition, `COMPETITION_SERIES_EDIT` on
     the series): the events page's menu (Edit, Rounds & puzzles, Participants, Results, Page content, Delete; series:
     Manage series, Add edition, Page content, Delete series; admins: Approve/Reject while pending). It returns to this
     page; **Delete** returns to the parent (events page, or the series page for an edition).
- **Description** below, as today (`nl2br`, `data-event-description` kept).
- **Facts strip** (phones) / **side column** (from 992 px): the same facts as a strip under the header on phones and as
  a card in a right column on desktop, so the agenda starts right under the header. **The next date is never among them**
  (Jan, 2026-12-27, `ndate`): it stands once, at the round or on the Next card.

## Series page

```
header (Follow series · Website · Share · ⋯ Manage series / Add edition / Page content)
facts strip: 21 editions · since May 2025 · 7 upcoming dates
┌ Next ─────────────────────────────────────────────┐
│ [TUE 13 OCT] Individual 500                        │
│              Online · 20:00 Toronto Time           │
│              (+ 02:00 next day, … (yours))         │
│              In 5 days                             │
│ [I'm going]  [Registration ↗]   tags: Registration │
└────────────────────────────────────────────────────┘
Upcoming · 7          (month headers, sticky; rows like the events page; the Next one is not repeated)
Ongoing               (long spans running now: "Runs until 7 Dec 2027")
Date not set          (editions without a date and without rounds, last - never hidden)
page sections         (the series' own, unchanged)
Past · 14             year chips [2026 · 5] [2025 · 9]; newest year open, 5 lines + "Show 4 more"
```

- **One list of sessions.** Every dated occurrence of the series (`GetEventOccurrences::forSeries()`): editions, and
  every session of an edition whose rounds fall on separate days. A monthly contest stored as six editions and one
  stored as six rounds of one edition look the same. Rows on this page carry no "Recurring" tag (it is the series
  page), no per-row bell (every row would follow the same series - the header bell does), and the ⋯ of the edition
  for organisers.
- **Row text**: the edition's name and the session's round name ("Season One · Sprint 3"), else the edition name;
  under it the place (in person) and the start time in the event's zone - one line of facts; a time that does not fit
  beside a long address goes to the next line as a whole; tags as on the events page.
- **Next card**: the first live session, else the first upcoming one. A white card: leaf, label "Next" (while it runs "Live now" alone), title, place or Online and
  the time, the countdown (none beyond 30 days: the leaf has the day, the year stands after the place when it is not this one), "I'm going" / "✓ You're going" / the registration state
  and "Registration ↗". It links the edition page (a session: `#round-<id>`). Under 992 px the place and the time take the
  full width: the ⋯ stands beside the title only, the logo under the leaf.
- **Ongoing**: spans over 31 days their rounds do not define, while they run (the events page rule) - never "Live",
  never the Next card.
- **Date not set**: editions with neither a date nor a round, listed last with "Date not set", as today.
- **Past by year**: one archive line per past session (never rolled up - this page *is* the roll-up), newest first,
  with the **Results** tag per session. Year chips switch the year in place; the newest year shows 5 lines and
  "Show 9 more", the last line of the card (`_show_rest.html.twig`). Without JavaScript every year is shown under its own heading.
- **Facts**: editions (every edition, the undated ones too - the events page's directory count), since (the first
  dated session), "N upcoming dates" (live + upcoming sessions - dates, not editions), how often - **about every week /
  about twice a month / about once a month** from the median gap of the last 8 session starts (at least 3 sessions;
  otherwise nothing is said).
- **Side column** (from 992 px): "About" (editions, how often, since, website by its host, place or Online) and, for a
  follower, "You get the next date of this series under “Your events” on the events page."
- **Page sections** (organiser-written) stay, below the upcoming agenda and above the past.
- **Rounds on rows and lines** (every series page): the category pills of a session's rounds when the series has two
  or more categories, and the names of its **revealed** round puzzles (never a secret one) - `SeriesRowDetails`,
  `event_parts/_row_rounds.html.twig`.
- **A series with many sessions** (13 dated sessions or more, `SeriesPageBuilder::FILTER_FROM_SESSIONS` - a weekly
  online contest has ~200 a year; [high-frequency-series.md](high-frequency-series.md#series-page-for-200-editions)):
  each past year is split into **month sections** (native `<details>`, the newest month of each year open, no 5-line
  preview) and a **filter bar** sits above Upcoming (`series/_filters.html.twig`, lazy `series_filter_controller.js`,
  hidden without JavaScript - then everything shows): the shared search, then the month select
  and the category pills All / Solo / Pairs / Teams (two or more categories). The search goes over edition names, session labels, revealed round puzzle names and the dates (folded like the
  events page), the select scrolls to (and opens) that month. Rows and lines carry `data-categories`,
  `data-search`, `data-month`; while filtering every year shows and the shared empty place with "Show all" appears
  when nothing is left. The Next card is not filtered.
- **"Add my time"** in the header for signed-in visitors of a publicly visible series unless every dated edition is
  still to come (a series without editions, or with undated ones only, offers it too):
  `puzzle_add?series=<id>` - a series pick, MySpeedPuzzling finds the edition.
- **A series without editions**: header, "No editions yet.", sections. Organisers find "Add edition" in ⋯.
- **An unapproved or rejected series** is reachable at its URL as today (`noindex, nofollow`), without the follow bell.
- **Drafts on the series page**: a draft series answers 404 except for its team (banner + Publish). Its team also sees
  the series' draft editions as rows (and past lines) tagged **Draft** - never anyone else; such a row can be the team's
  Next card.

## Edition page and one-time event page

```
header (crumb with the series; I'm going · Follow series · Registration ↗ · Website ↗ · Share · ⋯)
facts strip: Next round: Sprint 5 · 5 rounds with results      (the way to it: "Results" or past rounds stand above)
Rounds · 6
  [ Show 4 earlier rounds ]                         (<details>; opens itself when a #round-<id> link points inside)
  [WED 16 SEP] Sprint 4  ·Solo· 60 min · 18:45 New York Time (+ 00:45 next day, … (yours))
               [thumb] Puzzle name · 500 pieces · Brand
               Results · Add my time
▶ [WED 21 OCT] Sprint 5  ·Solo· 60 min · 18:45 New York Time       In 13 days     (the next round)
               Puzzles not announced yet
               Registration ↗
  [WED 18 NOV] Sprint 6 …
More puzzles of this event            (puzzles not in any round: tagged extras, or - no rounds - logged ones)
Taking part (#taking-part)            ("I'm going" with Change/Leave, or the registration card #registration; Add my time)
marketplace card                      (unchanged)
page sections                         (the edition's own, then its series'; unchanged content)
participants                          (the CompetitionParticipants component, unchanged)
```

- **The way to the next round** (`RoundsTimeline::nextRoundFurtherDown()`): its name as a link in the facts strip and in the side
  column, only while it is not the first one in sight - earlier rounds or the "Results" block stand above it. Without its
  date, the name underlined in the strip. A running round is named in the strip ("Live now · Final") either way.

### Rounds timeline (both pages, one partial)

- **One row per round**, in schedule order (`GetEditionRounds`: by start, ties by id), each with `id="round-<id>"` -
  the anchor the events page and the series page link sessions to. Today the edition page puts the id on its round
  block and the event page on empty spans; both become the row.
- **Date tile**: the round's start day in its own zone (`RoundTimezone`). In person or online is the whole event's, never a
  round's: the page's head says "Online", the place or "In person", the rounds do not repeat it.
- **Name** as the round badge in its colour (`RoundBadgeColor`, as everywhere a round appears), the category pill
  (Solo / Pair / Team, `data-round-category`), the time limit, and the **start time in the event's zone with the zone
  named** (`data-round-zone`); online events add the visitor's time in the browser (below).
- **Status**: *past* (start + time limit before now), *live* (running: "Live" with the dot), *next* (the first round not
  over, with "Today", "Tomorrow", "This weekend" or "In 13 days"), *later*. A screen reader hears "Next round:" before
  the next one.
- **The viewer's own rounds of today** (`GetOwnRoundsToday`): every round of today they are entered in and that is not over
  says "You're in it", not only the next one - a missing label would read as "you are not in it". The running one is also a
  white card whose head (date, name, facts) is a pale coral band, as on their competitor page. Everybody else sees an
  ordinary row with "Live now" or "Today". One statement, only for somebody who is going while such a round exists; none
  where the event has a single round. Test: `EventPageOwnRoundTest`.
- **Folding**: with a next round and two or more past rounds before it, the past rounds except the latest fold behind
  "Show N earlier rounds" (a native `<details>`). A link to `#round-<id>` of a folded round opens it. An event that is
  over, or not started, folds nothing.
- **Rounds on separate dates read by date** (Jan, 2026-12-19; `RoundsTimeline::byDates()` = the rounds form more than
  one session by `OccurrenceDates::sessions()`, e.g. a monthly championship with 12 dates): **"Coming up"** first -
  a running round, the next one and the later ones, soonest first (`comingUpRounds()`: running first,
  since a round started early by its stopwatch may be scheduled after one still ahead) - then **"Past"** newest first
  (`pastShownRounds()`), the folded ones after the latest past round, newest first too (`pastFoldedRounds()`; the
  "Show N earlier rounds" button sits under that round). The fold keeps its rule, so a finished season simply starts
  with its last date and folds nothing. The two sub-headings (`h3`, round names then `h4`) show only when both groups
  have rounds. Past is reversed round by round, so two rounds of one past date read the later one first. A
  **one-session event** (a competition day, a Fri-Sun weekend) keeps schedule order exactly, byte for byte.
  `RoundsTimeline::$rounds` itself stays in schedule order for every other reader (header facts, side column, results
  resolver); the order is the server's (no CSS `order`, no JavaScript), so the iOS and Android apps get the same markup
  with the native `<details>` and nothing moves after load. `#round-<id>` anchors work as before
  (`fold_controller.js` opens the fold when the anchor is inside). Tests: `RoundsTimelineBuilderTest` (both
  shapes, finished season, early start), `EventPagesUiTest` (Season One by date, Hilltop weekend unchanged).
- **Puzzles inside their round** in the shared compact row (`puzzle/_row_compact.html.twig`): the picture with the
  difficulty on its corner for members and the viewer's tick or heart, the name (linking the puzzle), pieces · brand, the
  viewer's other badges (in collection, lent…). **Secret puzzles keep every rule**:
  the read model already drops a puzzle hidden entirely and nulls a hidden picture (`GetEditionRounds`,
  `RoundPuzzleReveal`, `hide_until` / `hide_image_until`). A hidden picture shows a neutral tile "Picture revealed when
  the round starts", no link and no puzzle id in the page's code; an upcoming round without a visible puzzle says "Puzzles not announced yet" (never
  how many are secret).
- **Links per round**:
  - **Results** (or **Official results** when the organiser published them) - the round results page, only on a
    publicly visible page, for a round with a slug and something to show (`CountCompetitionResults::perRound()`).
  - **Add my time** - signed in, the page is publicly visible and the round has started: `puzzle_add` with
    `?competition=<id>`, and the puzzle pre-selected when the round has exactly one visible puzzle with its picture
    shown.
  - **Organiser tools** (Results desk · Live entry) for organisers, the existing
    `official_results/_organiser_round_links.html.twig`.
  - The external **Registration ↗** on the next round when the event has a registration link.
- **No rounds**: no timeline; the header carries the dates and the puzzles section lists the tagged puzzles, else the
  puzzles people logged times for (most logged first, at most 24 - as today, now on the edition page too).

### The rest of the page (kept, re-laid out)

- **More puzzles of this event**: the full puzzle cards (`_puzzle_item.html.twig`: solved count, your time, badges,
  the add/stopwatch/collection dropdown) for puzzles **not** shown in a round. With no rounds this is the only puzzle
  list ("Competition puzzles", or the "no puzzles yet" text on the event page).
- **Taking part** (`#taking-part`): `_event_attendance.html.twig` (I'm going / You're going + Change + Leave, once it
  is over "You were on the list." + Change + a quiet "Not me", or the registration card with `id="registration"`), plus "Add my time" on the event page as today. "Open my
  competition page" and "Your competitor page" are white; only while the header has no solid button ("✓ You're going!",
  before and during the event) the first one there is stays solid. While an online round of the competitor is open -
  check-in, countdown, running, extra time, the lounge after it (`CompetitorsOpenRound`) - "Open my competition page" is
  also the first button of the header and the page's solid one, all others are white: whoever lost the tab finds the way
  back at once.
- **Marketplace card** (`_event_offers.html.twig`): after Taking part; the shared notice (`_notice.html.twig`), as the partner card.
- **Page sections**: unchanged content and rules (public pages only; an edition shows its own, then its series'), now
  after the marketplace card.
- **Participants** (`<twig:CompetitionParticipants>`): unchanged, last.
- **Side column** (from 992 px): edition - "Part of {series}"; both - the dates, the place or Online, the website by its host (`link_host`), and
  for online events with rounds "Times are in New York Time. Your own time is shown next to each round."; in-person
  events with rounds "Times are in Czechia Time, where the event takes place."

## Times and time zones

- **Server** (`event_time()` Twig function, `EventTime` value): the instant in the event's zone, in the page's
  language (ICU skeleton `jm` via `EventsPageDates` - English pages en-GB, so "18:45"), followed by the zone's name
  (`ZonedDateTimeFormatter::timezoneName()`: "New York Time", "Czechia Time"; an assumed zone - no country anywhere -
  "Central European Time", as today). The zone is resolved once per round (`RoundTimezone::resolve()`), the same zone
  that dates the session.
- **Browser, online events only** (`event_local_time_controller.js`, lazy): for each `<time data-event-time
  datetime="…Z" data-event-zone="America/New_York">`, when the visitor's zone
  (`Intl.DateTimeFormat().resolvedOptions().timeZone`) gives a different wall time, it fills the empty
  `[data-local-time]` next to it: "00:45 next day, Central European Time (yours)" / "…previous day…" / "17:45,
  Central European Time (yours)". The zone name comes from `Intl` (`timeZoneName: 'longGeneric'`, falling back to the
  zone's id) in the page's language. Same wall time, an unknown zone or no `Intl` → nothing is added.
- **In-person events** render no `[data-local-time]` and no controller.
- Registration windows keep `zoned_datetime()` on the registration card (already zone-named).

## What is kept, removed, moved

| | |
|---|---|
| **Kept** | Titles, meta descriptions, robots rules, H1 = the organiser's name; description; Website/Registration/Results/Add my time; "I'm going" and the registration card; the marketplace card; page sections; participants; round badge colours and category pills; secret puzzle rules; `#round-<id>` anchors; the puzzle cards for puzzles outside rounds; legacy `/en/edition/{id}` redirects; the `?return=` back button. |
| **Moved** | Page sections: from right after the description to after the agenda (series) / after the marketplace card (event, edition). Round puzzles: from big cards to compact items in their round. "Date not set" editions: from the upcoming cards to their own group at the end of Upcoming. |
| **Removed** | `_series_edition_card.html.twig` and the series page's card grid; the event page's "Results by round" button row (each round has its Results link); the round pills inside the event page's puzzle cards (`puzzle_rounds` in `_puzzle_item.html.twig`) - the puzzle sits in its round now; `GetCompetitionPuzzles::roundPuzzleOverviews()` if nothing else uses it; the dd.mm. dates of `_event_date_range.html.twig` on these pages (the manage page keeps it); the Bootstrap "Online"/"Recurring" badges here. |
| **Fixed on the way** | The edition page linked round results pages of non-public editions (they answer 404) and of rounds without results - now only public pages and rounds with something to show, like the event page. |

## SEO

- **Titles, meta descriptions, H1, robots: unchanged** (`EventTitle`, `events.meta.*`, `series.meta.*`).
- **Event JSON-LD** (event and edition page): the same `Event` with the same fields. Its dates come from
  `OccurrenceDates` over all rounds: start = the first session's first day, end = the last session's last day - the
  same as today's `date_from`/`date_to` in the common case; an edition dated only by its rounds now gets its `Event`
  too (today it is left out). A competition with **2+ sessions** adds `subEvent`: one `Event` per session (name
  "{event} · {round or date}", start/end of the session, `url` = the page `#round-<first round id>`, the same
  attendance mode and location).
- **EventSeries JSON-LD** (series page): unchanged in meaning; `subEvent` is one item per dated **session** (today one
  per edition), with the edition's logo as `image`; undated editions stay out.
- Every value through `json_ld`. Sitemaps unchanged (the URLs are). No new routes, no redirects.
- **`organizer`** (added with organizations, PR #252): while the item's organization is publicly visible it is that
  organization (`{"@type": "Organization", "name", "url"}` = its page) - on the series page it replaces the `Person`
  who added the series, an edition otherwise names its series (as before), a one-time event otherwise has none. A draft
  page has no JSON-LD (it is not publicly visible). Old addresses of moved editions and rounds answer 301
  (`event_url_redirect`, [../organizations/README.md](../organizations/README.md#restructuring-tools-and-old-urls)).

## Accessibility

- One H1; H2 per section (Next, Upcoming, Past, Rounds, Taking part, …); month and year headers H3.
- The timeline is an ordered list; the next round is announced ("Next round:"), the live one by its "Live" text (the
  dot is `aria-hidden`, static under `prefers-reduced-motion`). The leaf is `aria-hidden`; each row says its date in
  words for screen readers, as the events page rows do.
- The labelled follow button keeps its visible text as its name (`aria-pressed`, no `aria-label` override); icon-only
  buttons (⋯) have `aria-label`.
- Year chips are buttons with `aria-pressed` and `aria-controls`; without JavaScript every year shows. "Show N earlier
  rounds" is a native `<details>`.
- The visitor's time is plain text after the event's time, never instead of it.
- 44 px targets, visible focus (DESIGN.md "The Focus Rule"), contrast of the events page tokens (≥ 4.5:1), checked at 320/360/390
  px in all 6 locales.
- **No theme colour that fails on white** inside `.ev-page` / `.ev-detail` (`_event-parts.scss`, scoped - the site's
  `$primary` stays): links, `btn-primary`, the icon and the filling of `btn-outline-primary` (its words are dark, as on
  the whole site) and `.text-primary` are `$ev-coral-ink` #c9393f
  (5.1:1 on white, 4.6:1 on the coral wash; `$primary` #fe696a is 2.8:1), success / danger / warning texts, pills and
  buttons (the puzzles' "Solved" / "For sale" pills, the registration card) and the participants table get the darker
  `$ev-go` / `$ev-danger-ink` / ink text. Round badges pick black or white by APCA (`RoundBadgeColor`).

## Every kind of event

| Kind | Series page | Edition / event page |
|---|---|---|
| One-time, with rounds | - | Timeline; Event JSON-LD; Results per round |
| One-time, without rounds | - | No timeline; header dates; "Competition puzzles" (tagged, else logged ones) or the "no puzzles yet" text |
| Multi-day championship (Fri–Sun rounds, in person) | - | One session; every round its own leaf; times in the event's zone, **no** second time; no `subEvent` |
| Edition with a round a month (online) | A row per session (Next card, upcoming months, past lines with Results per session) | Timeline: earlier rounds folded, the next highlighted with its countdown, second time per round; `subEvent` per session |
| Editions as separate competitions (one a month) | A row per edition | Each edition its own page (one round or none) |
| Undated edition (no date, no rounds) | "Date not set", last | "Date not set" in the header; no timeline; no Event JSON-LD |
| Long span without rounds (> 31 days) | "Ongoing" with "Runs until …" while it runs; Upcoming before, Past after | Header "Runs until …"; no timeline |
| Series without editions | Header, "No editions yet.", sections | - |
| Online | Times + visitor's time | Times + visitor's time, side note "Times are in …" |
| In person | Place, times in the event's zone | Place, times, side note "…where the event takes place" |
| Managed registration | Next card / rows: Open, Opens 12 Oct, Closed, Full · waitlist | Header "Registration" → the card `#registration` |
| External registration link | "Registration" tag, Next card "Registration ↗" | Header and next round "Registration ↗" |
| Official results published | Past line "Results" | Round link "Official results"; the title says Results (unchanged rule) |
| Secret puzzles | - | Dropped or picture hidden by the read model; "Puzzles not announced yet"; no per-puzzle "Add my time" while hidden |
| Not public (pending/rejected) | `noindex`; no bell; organisers' ⋯ (admins: Approve/Reject) | `noindex`; no bell, no Results links, no Add my time (as today) |
| Draft | 404 except for its team: draft banner + Publish, `noindex` | 404 except for its team: banner + Publish (an edition of a draft series: "This series is a draft" + Publish series), `noindex`, nothing that needs a public page |
| Draft editions of a public series | Team only: rows and past lines tagged Draft | - |
| Under an organization | Byline "Organized by …", crumb "Events › {organization}", JSON-LD `organizer` (public organizations; team: shown, "Not public") | The same ("Events › {organization} › {series}" on an edition) |
| "Who can enter" / "When it happens" set | Byline "Who can enter: …" · "When it happens: …"; rows tagged with "Who can enter" | Byline "Who can enter: …" (an edition's own, else its series') |

## Performance

A fixed number of statements per page, pinned by a query-budget test; adding editions, sessions or rounds adds none.

- **Series page**: the series (`GetCompetitionSeries::bySlug()`, which also says whether sections exist), the series'
  occurrences (`GetEventOccurrences::forSeries()`, one statement - rounds as JSON), the going counts of coming
  sessions (`GetEventGoingCounts`, none without any). Signed in: + the viewer's going/follow rows
  (`GetEventsViewerData`) + the permissions statement the voters share. **Guest 3** (today 4), **signed in 9** (today
  8; the site's signed-in overhead is 4). Sections: +1, only when the series has some.
- **Edition and event pages**: today's statements (event, rounds + their puzzles, visibility, puzzles, difficulty,
  statuses, attendance, offers, participants). The follow state rides on the attendance statement (an `EXISTS` on
  `followed_competition`); signed in + the permissions statement (header ⋯, organiser round links); the edition page
  + `CountCompetitionResults::perRound()` when it has a started round with a slug on a public page (the event page
  runs it already); the event page no longer runs `GetCompetitionPuzzles::roundPuzzleOverviews()` when it has rounds
  (their puzzles are in the timeline). Ceilings in the plan.

## As built (2026-10-08)

Where the build differs from the text above (details in the plan's "Foundation deviations" and "Answers"):

- **Zone names** are ICU's localised generic names on both sides ("22:00 Eastern Time", "Central European Time"), not
  "New York Time" / "Czechia Time"; hours are two-digit ("04:00"), 24 h in every locale.
- **No "how often"** fact on the series page (Answers 3) - facts are editions, since, coming ("Live now" stands in the header and on the Next card).
- **JSON-LD** lives in two partials, `event_parts/_event_json_ld.html.twig` (event and edition page) and
  `event_parts/_series_json_ld.html.twig`. The `Event` is emitted for a publicly visible page whose timeline has a start
  (`RoundsTimeline::$start`/`$end`, date-only); with two or more sessions it adds a `subEvent` per session named
  "{title} · {the session's one round, else its dates}", `url` = the page `#round-<first round id>`, `endDate` only for a
  session of several days, the page's attendance mode and location. A series `subEvent` is a public dated session
  (`SeriesPageBuilder`), named "{edition} · {round}" for a session of several, with `endDate` and the attendance mode -
  at most 50 (`SeriesPageBuilder::MAX_JSON_LD_SUB_EVENTS`): every one not over, then the newest past ones, listed by
  date (high-frequency-series.md P26). Every other field is unchanged. Pinned by `DetailPagesJsonLdTest` (parses, sessions, no `subEvent` for a weekend
  championship, `</script>` in a name, nothing on non-public pages).
- **Page sections** sit between Upcoming and Past (series) and after Taking part and the marketplace card, before the
  participants (event, edition) - pinned by `PageSectionsOnPagesTest`, also documented in
  [public-page.md](../competitions-management/public-page.md).
- **Removed**: `_series_edition_card.html.twig`, the `puzzle_rounds` / `round_results_urls` pills of
  `_puzzle_item.html.twig`, `GetCompetitionPuzzles::roundPuzzleOverviews()` (the secret-puzzle rules of round puzzles are
  tested on `GetEditionRounds`), `.event-round-anchor` (the `.ev-round` row carries the scroll margin), and the keys
  `events.results_by_round`, `competition.online`, `competition.recurring` in all 6 locales. Kept for the manage pages:
  `_event_date_range.html.twig`, `GetCompetitionSeries::upcomingEditions()` / `pastEditions()`,
  `series.upcoming_editions` / `series.past_editions`.

## Results on the event page (as built 2026-12)

An organiser reported that reaching a competition's results took too many clicks: on a one-round event people tapped
the puzzle's picture or name expecting the results and landed on the puzzle page, the real results being a small
"Results" link to another page. Production then: 508 events with exactly one round, 369 with none yet, 79 with two or
more. Jan's rule: **if an event has one thing to show, the event page shows it; with more, the first screen offers one
obvious way to the main result; every picture and name in a round card leads to that round's results (not the puzzle)
once the round has results.** Leagues are unchanged.

- **One round with results** (event and edition page; `EventPageResultsResolver`, `_round_results_inline.html.twig`):
  the one-row timeline is replaced by a "Results" section (`id="event-results"`, the row's `id="round-<id>"` kept on
  the round block): the round's badge, category, limit and time; its puzzle card (80 px picture, name, pieces · brand,
  no link on either, a small "Puzzle page" link - none while the picture is hidden); the round's links (watch live,
  Analytics studio, Add my time, the organiser's own results ↗) and, for organisers, Results desk · Live entry; then
  **the round results page's own table**: `RoundResultsPageBuilder::forLoadedRound()` (the round page's `build()` now
  delegates to it, so both read exactly the same) rendered by the `round_results/` partials - published official
  results (`_official.html.twig`), a relay round (`_relay.html.twig`) or the times per puzzle (`_player_times.html.twig`
  - the organizer's ranking, anonymous teams with "This was my team", private players masked, blocked players left
  out), with the round page's two notes (not the official results / the organizer's results) and its "still secret
  elsewhere" lines. `_puzzle_card.html.twig` takes `inline_results`: the event page's card is on top, so inside the
  table only a puzzle name heading for a round of several puzzles - the round page's own output is byte for byte as
  before (`OfficialRoundResultsGoldenTest`, `RoundResultsStateGoldenTest`). The round results URL keeps working.
  Shown only while the timeline links the round's results (`TimelineRound::$resultsUrl`: a public page - or a draft's
  page for its team, its preview (`draftPreview`, `organizations/README.md` "Drafts") - a slugged round with something
  to show) and the round shows a puzzle - a page waiting for approval, a round without results or a round whose puzzle
  is still secret (dropped by `GetEditionRounds`) show the page as before.
- **Round cards** (`_round.html.twig`, `_round_puzzle.html.twig`): a round with results is a card that leads to them as
  a whole (its name is a link stretched over the row, `data-round-card-link`; the other links sit above it), its puzzles'
  thumbnail and name lead to the results too, and "Puzzle page" is a small link of its own. Before results they keep
  linking the puzzle page. A hidden picture keeps today's rules (no link, the neutral tile).
- **Two or more rounds**: a "Results" block before the rounds (`data-event-results-first`, `id="event-results"`):
  **"Final standings"** when the event has published standings (`_standings_links.html.twig` with `final`; a white
  button, because the page's one solid button is the header's - solid only on a past event for somebody without "Add
  my time" there, so for a guest, and only when there is one standing; then not repeated under the Rounds heading -
  "Final standings: {name}" when there are several), and the **top 3 of the latest finished round with results** with
  "Show all" (`RoundResultsPageBuilder::preview()`, `_results_preview.html.twig`): its published official entries
  with their places when the organiser published them, else the round page's first rows - relay teams, or the first
  puzzle's list - drawn by `_player_times.html.twig` (places only where the organizer's results rank them; times
  players logged have none, as on the round page). The timeline folding stays.
- **Series page** (`SeriesPodiumResolver`): the latest finished edition's top 3 on top (above the Next card), named by
  the edition and its round in plain words ("Season One · Sprint 3", as in the Next card and the lines), "Show all" leading to the round's results page - only on a public series, only a
  public edition (never a draft or one waiting for approval, which its team sees there too), picked from the
  occurrences' per-round `hasResults` so a series without results reads nothing. Its past lines' "Results" tag is a
  link (`_archive_line.html.twig` `results_link`, also on the organization page's past lines): to the line's page
  `#event-results` (a single round: its inline results; several: the Results block), a session's `#round-<id>` as it is
  (its card leads to its round's results). The events page's lines and the template its script fills keep the plain tag.
- **Statements** (`DetailPagesQueryBudgetTest`): one round with results +2 (`GetRoundPuzzlesHeldElsewhere`,
  `GetRoundResults`; + its group members' statement when a team has linked players, + the published results' when
  published, + the difficulty tiers for a member); the top 3 of several rounds +1 (`GetRoundResults`, or the published
  results' own - Season One 12 → 13 guest, 20 → 21 signed in); the series podium +3 (the edition's rounds and their
  puzzles, `GetRoundResults`). Nothing is read before results exist.
- **Guards**: `EventPageResultsTest` (inline = the round page's rows, secret puzzle before/after its reveal, Final
  standings, series podium + lines), `BlocklistCanaryTest` / `PrivateProfileCanaryTest` (inline and top 3),
  `TrackerlessTimeCanaryTest` (anonymous teams and claim buttons inline), `DraftCanaryTest` (a draft's inline
  results), `SeriesPickCanaryTest` (a time the series pick linked, on the edition and series pages).
- New texts (6 locales): `event_results.title`, `puzzle_page`, `latest`, `all_results`, `final_standings`,
  `final_standings_named`.

## Not in this change

- Format chips / an "Organisation" level for series running several formats - **the "Organisation" level is built**
  (PR #252, [../organizations/README.md](../organizations/README.md)): the byline, the organization crumb and the draft
  banner above; format chips are not needed (one series per format).
- An organiser-only hint on long spans without rounds ("add a round per night"); BreadcrumbList JSON-LD on these pages;
  a live leaderboard link for spectators - tracked in `docs/TODO.md`.

## Conflicts and open questions

Resolved here (flag to Jan in the PR):

1. **Page sections move.** `public-page.md` puts them right after the description and `PageSectionsOnPagesTest`
   asserts that order. The proposal says "below the agenda" (series) and lists them after the marketplace card (edition,
   event). Decision: series - after Upcoming, before Past; edition/event - after the marketplace card, before the
   participants (the participants list is long and live; it stays last as today). The "zero statements without
   sections" rule is unchanged; `public-page.md` and the test are updated.
2. **"Keep everything" vs compact round puzzles.** A puzzle inside its round loses the big card's solved count and its
   dropdown (stopwatch, collection, wishlist) - one tap away on the puzzle page; "Add my time" is per round. Puzzles
   outside rounds keep the full card. If Jan wants the dropdown back on round puzzles, it is one include.
3. **The event page's "Results by round" row** duplicates the per-round Results links of the timeline - removed.
4. **Edition page round results links** pointed to 404 pages on non-public editions - fixed (public only, rounds with
   results only), costing the edition page the one `perRound()` statement the event page already pays.
5. **Results per session.** `EventOccurrence::hasResults` is per competition: every past session of a multi-session
   edition would show "Results" once one round has results. The shared rounds join (`OccurrenceRounds::SQL_JOIN`)
   gets a per-round `has_results` (an `EXISTS` on the `puzzle_solving_time.competition_round_id` index + the official
   results rule), so a session's Results tag is its own - the events page's session lines benefit too. Measured with
   `EXPLAIN ANALYZE` before merging; fallback: the per-round flag only in `forSeries()`.
6. **JSON-LD dating** moves from `date_from` to `OccurrenceDates` (equal in the common case) and editions dated only
   by rounds gain an `Event`. `subEvent` URLs carry `#round-<id>`.
7. **Breadcrumb vs the back button**: both - the breadcrumb always, with a `?return=` the round Back in front of it.
8. **Series page rows have no bell** (they would all follow the same series); the header bell does it.
9. **Signed-in series page +1 statement** (viewer rows + permissions vs today's none); guests save one.

Open questions for Jan:

1. **English time format.** The events page writes English dates in en-GB, so times read "18:45 New York Time"; Jan's
   example was "6:45 pm New York time". Keep en-GB (consistent, plan default), or switch English pages to 12-hour times?
2. **The visitor's zone name.** Browsers cannot name a zone by its place the way the server does ("New York Time");
   `Intl` gives "Central European Time" / "Eastern Time". Plan: that generic name in the page's language. Alternative:
   the city of the zone id ("Prague"), English only.
3. **"How often" on the series page** is derived (median gap of the last 8 dates). Keep, or drop it until organisers
   can state it themselves?
4. **Round puzzles' dropdown actions** (question 2 above): fine to drop?
