# Phase 2 - Home feed v1 on a `feed_event` log

Part of the Home feed + Community project ([README](README.md), proposal https://claude.ai/artifact/VeHj5ddMbZZmbNs61JK3kp,
Part 1). Worktree `.claude/worktrees/home-feed-p2`, branch `home-feed-p2-feed`, test databases `sp_hf2_test*`, preview
on port 18094.

Status: **v1 built 2026-12-09 and on for everybody the same day; the `HOME_FEED` flag was removed on 2026-12-09.** The plan and its
[Decisions](#decisions) are below; what was built, what deviates and what is left is in [As built](#as-built). Four
calls are listed for Jan ([For Jan](#for-jan)).

## Goal

Home (`hub` route, `/en/hub`, `/hub`, `/es/centro`, `/de/zentrale`, `/fr/hub`, `/ja/ハブ`) is labelled "Home". Phase 1b,
PR #688, renames the remaining "Hub" words, and this phase adds none. Home stops being two Recent activity tabs and
becomes an **endless catch-up feed**:
- the last 24 hours, newest first;
- a "You're all caught up" marker;
- then earlier days as highlights (since 2026-12-09: complete, newest first, grouped as the 24 hours - "As built").

Every card says something beyond a time, and weaker finishes are grouped. The reader decides the mix with the chips,
Customize feed and "Show fewer like this". Underneath is an append-only `feed_event` log, written by Messenger handlers
that listen to the existing domain events. The add-result form is not touched.

Done when:
1. Every result, achievement, listing and published round of results worth telling becomes a `feed_event` row within
   seconds.
   - The rows are written asynchronously, with their facts worked out at that moment.
   - A 30-day backfill fills the log for the launch, and a daily prune keeps it at 90 days.
2. Home renders the feed on iOS, Android, phone web and desktop web (3 columns). The first page is rendered on the
   server, with no spinner and no blip. Home has:
   - infinite scroll;
   - the six chips;
   - Customize feed, saved per account;
   - the card ⋯ menu;
   - "Since you were here", the caught-up marker and the "↑ N new" button.
3. A default viewer's All feed holds **60-120 cards per 24 h**, so "You're all caught up" can be reached
   (["Card budget"](#card-budget-what-a-24-h-feed-holds)).
4. Every read-side rule holds on every card: blocked, private, needs verification, tracker-less, relax, drafts, secret
   puzzles, copy photos and members-only achievements. Each new surface is in its canary test, and the statement budget
   is pinned.
5. It ships dark behind `HOME_FEED`, with admins seeing it first. With the flag off, Home is byte-for-byte today's Home.
   *(Done: on for everybody since 2026-12-09, the flag and the old Home removed the same day - [As built](#as-built).)*

Out of scope (README phases 3-5 and later):
- reactions (👏, ♡ Want it), the share card, comments, puzzle Q&A, community posts and challenges;
- country and piece-count record cards, new-puzzler cards, and a "new achievement released" card;
- the "Someone beat your time" **notification** and push;
- level-up and anniversary moments;
- statuses or any free posting.

The global Recent activity page (`recent_activity`) and the web homepage stay as they are.

SEO: Home (`hub`) is already `noindex, follow`, and every new endpoint is `noindex`. `?chip=` gets no canonical
variant: the canonical stays `hub`.

Dark mode does not apply. The apps are light only (native-chrome.md, iOS `UIUserInterfaceStyle = Light`, Android
`Theme.Material3.Light`) and the site has no dark theme.

## What changes against the master plan and the proposal

- **Pulled forward from Phase 3 (decided, D1):**
  - Market listings: every listing under the Market chip, wishlist matches in All.
  - The in-feed "Someone beat your time" card, with its dismiss → "Stop showing these?" → the Customize switch.

  Both are Jan's decisions of 2026-12-08. Without them the Phase 2 chips and switches would be dead controls. The
  **notification** stays in Phase 3. README Phase 3 is updated to match.
- **Records chip in v1:** finishes with a record-type fact (puzzle record, top 3, PB, beat own time) and published round
  results. The separate country and piece-count record cards stay in Phase 3.
- **Deviations from the proposal, on purpose:**
  - The last chip is remembered per account and Home opens on it (D6, reversed by Jan on 2026-12-09).
  - Customize on desktop is the site's modal, not a popover (D-design 6): the form is about 700 px tall with a list.
  - The desktop filter list has no "New puzzles" entry. New puzzles is a Customize switch, not a filter.
  - One label, "Records", everywhere: there is no separate "Records and PBs" on desktop.
  - The ⋯ item is "Hide %name% from my feed", not "Hide this player's posts": there are no posts.
  - The Customize sheet has no web Cancel (D-design 2).

## Card budget: what a 24 h feed holds

The raw material, as daily production averages (README): 1,238 results, 629 first tries, 185 finish photos, 172 badges,
133 pair/team results, 14 listings and 11 new puzzles. Weights alone cannot reach the target: 185 photo finishes a day
already exceed 120. So **the assembler enforces a budget per hour** and lets the overflow fall into group cards.

For a default viewer (Everyone, all default switches) the cards of one hour are:

| Part | Cards per hour | Rule |
|------|----------------|------|
| Followed players' and own finishes | as many as there are (median 3 follows, about 3-5 a day) | always their own card, outside the cap |
| Rare moments (weight 3) | about 1 (measured in step 0) | always their own card, subject only to their kind switch; outside the cap |
| **Everything else, capped at 4 an hour** | ≤ 4 | ≤ 2 best of everyone (weight 1-2, not followed: by weight, then public photo, then newest) · ≤ 1 puzzle group (≥ 3 finishers) **or** busy player · exactly 1 "N more finishes" when anything is left (every other leftover, the uncarded puzzle groups and busy players included) |
| Achievements of others | **one group card per page** (about 5 a day), not per hour | "31 puzzlers earned achievements", medallion stack |
| Listings (wishlist matches), system cards, beat-your-time, discovery | about 5-8 a day | their own rules below (system ≤ 3 a day, beat ≤ 3 a day + 1) |

Sum over 24 h:

| Count | Cards |
|-------|-------|
| Worst case (every hour busy) | 24 × (1 rare + 4) + 5 achievement groups + about 8 others ≈ **133** |
| Expected | **about 80-110**: night hours (about a third of the day) carry a handful of finishes and fill 1-2 cards |

The target is **60-120**. The hour cap (4) and the weight thresholds are the two knobs.

**Build step 0 measures it before anything is pinned.** It runs a read-only SQL approximation of the weights on
production over the 7 days before the build, and replays three days through `FeedAssembler`.

Pass criterion:
- weight ≥ 2 is at most 15 % of finishes;
- weight ≥ 1 is at most 40 %;
- the replayed default All feed lands in 60-120 cards per 24 h.

If it misses, the thresholds below move (top 10 %, ≥ 10 solvers, ≥ 10 % faster) and the hour cap moves (4), but the
structure does not. The measured numbers go into "As built".

## What Home looks like, top to bottom

| # | Part | Today | Phase 2 (flag on) |
|---|------|-------|-------------------|
| 1 | Hidden greeting `<h1>` | screen readers only | unchanged. **No visible title** on any platform (D-design 1). |
| 2 | Review banner, achievements reveal invite, Getting started | top of Home | one of them at a time, above the feed ("One notice, and in its season one card under it") |
| 3 | Chips | - | **All · Following · Photos · Records · Market · Events**, with ⚙ (Customize feed) pinned to the row's right edge. The row is sticky (D-design 7). |
| 4 | "Since you were here" line | - | one line, e.g. "Since last night: 8 finishes from people you follow · 2 personal bests · 1 puzzle from your wishlist is for sale". Each part is a shortcut to its chip (Following, Records, Market). Signed in, All chip, first page only, only when something counts. Frozen for the visit (D20). |
| 5 | Feed | two `RecentActivity` tabs (Everyone / Favorites) | the card list. One marker where the player left off or at 24 h (D-merge). Earlier days as highlights (complete since 2026-12-09). Infinite scroll (D19). |
| 6 | "↑ N new" | rows appear by themselves every 60 s | new items wait behind a floating pill under the sticky chips; the list never moves |
| 7 | Desktop rails (≥ 1200 px) | - | left: the chips as a vertical filter list + "Customize feed…". Right: the Community snapshot (today's numbers, this weekend's events, trending puzzles). |

### One notice, and in its season one card under it

Since 2026-12-24 (DESIGN.md "The One Notice Rule"). `WhatStandsAboveTheContent` picks both.

The notice (`PlayerNotice`), the first that is true; the next one comes when it is done or closed:

1. E-mails don't reach the player, or the one to confirm the address was refused (base.html.twig's banner, with the reason)
2. Results to check
3. Getting started, open: before the first puzzle
4. "Confirm your e-mail" (base.html.twig's banner; the page says `page_notice_first` when 2 or 3 stands there)
5. Achievements to reveal (members)

The season's card (`SeasonCard`) is no notice, it is a present: the month's card (ten days), else Puzzled. It stands
under the notice or alone. A newcomer before the first puzzle gets none: no year to look back at yet.

With neither of them: getting started folded to one line ("all set" is used up only when it was shown), else "We removed an
extra copy" (nothing to answer, also on the own profile).

What waits is never lost: 1, 2 and 4 are lines on top of Settings too. In the apps the region `#msp-account-notices` is
left out while 2 or 3 stands there, so the notices-only refresh cannot bring a second notice.

**The own profile** has the notice alone (the season's card stands only on Home since 2026-12-26) in the same order
(`onOwnProfile()`, `OneNoticeOnOwnProfileTest`), with two differences: after 4 come
"Add your country" and "Add your time zone" (not while getting started is left, it asks for both) instead of the
achievements, which have their own place there; and getting started's rest and "We removed an extra copy" stand there also in
a season, when Home leaves them out. Getting started is folded there and stands under the latest results. "Hidden for now" is a part of the page, under the latest results. Somebody else's
profile has no notice.

## Per platform

One set of Twig templates serves all three platforms. Markup branches on the server with `is_ios()`, `is_android()` and
`is_web()`, never with the JS `html.native-app` class, which flashes. The guideline behind each choice is in brackets.

Hit areas are at least **44 pt on iOS and the web, and 48 dp on Android**. M3 chips stay 32 dp visually, padded to 48.
The apps keep the phone layout at every width, tablets included: no left list and no rails.

### iOS (Hotwire Native, `top-bar` shells)

- **Title**: none visible. The v5 bar (logo, search, messages, bell, ☰) already says where you are, and the first screen
  goes to the chips and the first cards. That is Instagram's Home and Jan's 2026-10-02 call that moved the greeting off
  the first screen [native-chrome.md "Top bar" v4/v5: the page's `<h1>` is the title; here it stays visually hidden]. The
  mockup's pre-v5 bar with a large "Home" is not copied.
- **Chips**:
  - One sticky row (`top: 0` under the shell's bar) that scrolls sideways with the next chip peeking. ⚙ sits outside the
    scrolling part, at the right edge.
  - The selected chip: the primary tint (`rgba($primary, .12)`) with a primary edge and icon, the text dark
    (`$gray-900`). Coral text would be 2.8:1. Superseded 2026-12-09 (Jan: "stick to primary"); before, a darkened red.
  - A chip switch is **not a navigation**: no history entry, no new screen, no URL change in the apps. The list swaps
    in place [HIG: segmented filters change the content of the same view].
  - Home opens on the chip the player last picked (D6, 2026-12-09).
- **Customize feed** is a native modal route, `hub_feed_settings`, with `context: modal` and the **default (large)
  detent** (drag to dismiss on). The form has 11 groups and a list, and a medium detent is for short tasks. It is
  served through path configuration, so **no app build** [HIG: a large sheet for a longer form].
  - The page has an `<h1>` "Customize feed", one primary **Done**, always in view, and **Reset** as a white button after the last setting. There is no web
    Cancel: the shell's own ✕ is the close (native-chrome.md v5).
  - **Every switch saves on change** (D-design 3), so ✕, swipe-down and Done never lose anything [iOS Settings].
  - Done answers 303 to `/refresh_historical_location` (the modal closes). The `players/scope.html.twig` precedent.
  - Walked on the simulator at iPhone SE height: the WebView scroll and the sheet's drag must not fight.
- **Card ⋯ menu**: a bottom action sheet (offcanvas-bottom, the `PuzzleSearch.html.twig:96` precedent), never a
  dropdown under the floating tab bar [HIG: action sheets for a card's secondary actions]. The long press (`link-menu`
  bridge, Open / Copy / Share) keeps working on the card's links.
- **Beat your time, dismiss**: in the card's ⋯ ("Hide this card", "Stop showing these cards"), then inline in the
  card's place, the same on every platform (D-beat, 2026-12-09).
- **Pull to refresh**: the shell's own. It reloads Home at the top, on All [Instagram: refresh = a fresh start].
- **"↑ N new"**: a capsule floating 8 pt under the sticky chips, centred, over the list without pushing it.
  - A tap loads the new cards on top and scrolls to the top of the list.
  - **While the pill shows, it carries `data-native-tab-retap`**, so a Home tab re-tap does what the pill does. Without
    the pill a re-tap scrolls up as today [native-chrome.md "Tab re-tap"; Instagram/X/Mastodon]. This is server side
    only and needs no app build.
- **Liquid Glass tab bar**: it floats over the feed. The list has bottom padding of the safe area plus the bar height, so
  the last card, the sentinel and the toast are never hidden.
- **Page cache**: Home is a class B route ("Apps: page cache" below).

### Android (Material 3 shell, solid bars, system Back closes overlays first)

- **Title**: none, as on iOS. The solid top app bar keeps the v5 contents.
- **Chips**: M3 filter chips, single select, with a check mark on the selected one. Colours: the primary tint with a primary edge
  and check, dark text (D-design 10, 2026-12-09). Sticky, scrolling sideways, with ⚙ as an
  icon button pinned right [M3 chips].
- **System Back**: when the player picks a chip other than All **during this visit**, the page registers an open overlay
  through the `overlay` bridge component. The first Back returns to All, and the next leaves the tab.
  - A cold start is always on All with nothing registered, so predictive back stays on.
  - The ⋯ sheet and the Customize sheet register the same way (Back closes them first).
- **Customize feed**: the same `hub_feed_settings` modal route, saving each switch on change. The shell shows it as its
  modal screen (D12).
- **Beat your time, dismiss**: in ⋯, then inline (D-beat).
- **Swipe to refresh**: the shell's own (Home at the top, All).
- **"↑ N new"**: a tonal M3 pill under the sticky chips, the same behaviour as iOS, including the re-tap.
- **Press states**: tappable cards get the M3 state layer (`_native-app.scss` press colour on the card's stretched
  link). Non-tappable system cards get none.

### Web, phone (< 992 px; 768-991 px too, with the feed capped at 640 px and centred)

- The apps' layout: chips on top (sticky under `--header-height`), sideways scroll inside their own box (never the
  page), ⚙ pinned right, no rails. Chip colours follow the web precedent: `btn-outline-primary`, with the selected chip
  filled at AA contrast.
- Phase 1b's bottom tab bar is there, and the list keeps bottom padding for it.
- **Customize feed**: a Bootstrap **offcanvas from the bottom** holding the same form in a Turbo Frame.
  - Each switch saves on change.
  - Done closes the offcanvas and reloads the list.
  - A full-page fallback POST (no JS) answers 303 to Home with `data-turbo-frame="_top"`, so Home never renders inside
    the frame [the sheet convention on touch].
- **Chip switch**: in place. `history.replaceState` adds `?chip=photos`, so a reload keeps it. Back leaves the page (the
  Events page's filters precedent).
- **"↑ N new"**: floating under the sticky chips.
- **Infinite scroll through the first 24 h, then "Show more"** buttons for earlier days, so the site footer (Discover /
  Track / Learn, legal, newsletter) can be reached. A "Skip the feed" skip link sits before the list (D19 - replaced
  2026-12-09: endless through a week of earlier days, see D19).

### Web, desktop (≥ 992 px)

- **992-1199 px**: a left column with the chips as a vertical filter list ("All, Following, Photos, Records, Market,
  Events" + "Customize feed…"), and the feed beside it at a readable width (max 640 px).
- **≥ 1200 px**: adds the **right rail**, the Community snapshot:
  - today's numbers ("864 puzzles · 412 puzzlers", Community →);
  - this weekend's events (count + the next 3, Events →);
  - trending puzzles (the Puzzles tab's popular-now top 3).

  Rails are `position: sticky` only while they fit. The right rail has `max-height: calc(100vh - var(--header-height))`
  with `overflow: auto`, so its bottom is always reachable. Each rail block is cached.
- **Customize feed**: the site modal (`modal-frame`, with an **explicit `action:` on `form_start`**, CLAUDE.md Turbo
  gotcha 1), not a dropdown popover. A dropdown closes on any outside click, has no focus trap and scrolls badly with a
  700 px form. This deviates from the proposal on purpose.
- **⋯ menu**: a dropdown with a Popper boundary (viewport, padding 16 px).
- Infinite scroll and "Show more" as on phone web. Desktop also carries the footer's key links at the bottom of the left
  rail.

### Accessibility (all platforms)

- **Chips are one tablist** everywhere: `role="tablist"` with `role="tab"`, `aria-selected`, a roving `tabindex` and
  arrow keys. The desktop list adds `aria-orientation="vertical"`. The feed is the `tabpanel`.
- **Feed**: `role="feed"` with `aria-busy="true"` while a page loads. Each `<article>` has `tabindex="0"`,
  `aria-labelledby` pointing at its header line, `aria-posinset` and `aria-setsize="-1"`. Page Up / Page Down move
  between articles.
- **Pill**: in a `role="status"` region that announces **once** when the pill appears or its number changes. A 60 s poll
  with the same number says nothing.
- **Toasts** ("You'll see fewer…", Undo): `role="status"`, reachable by keyboard, at least 10 s and kept while hovered or
  focused [WCAG 2.2.1]. They sit above the tab bar (bottom = safe area + bar + 8 px).
- **Colour never carries meaning alone**. Fact tags use the `.popular-chip-event` / `-trending` look plus text, and the
  Day in numbers SVG has `<title>` and a visually hidden table of the 14 days, with weekends named.

### Stacking and sticky (z-order, bottom to top)

feed cards → sticky chips (1010) → "↑ N new" pill (1015) → site header / #688 bottom tab bar (1030, Bootstrap's
fixed/sticky) → ⋯ and Customize offcanvas sheets (1045) → the site's floating message (`$zindex-floating-message`).

### Chip switch and loading (all platforms)

1. The chip is selected at once.
2. The old list stays. It is dimmed only after **300 ms** of waiting (no spinner, no blip).
3. Then the list is swapped without animation, and its top is scrolled to just under the sticky chips.
4. A list that does not come (no connection, a 5xx, no answer in 15 seconds): the chip stays chosen and "This did not load. Try again" stands in place of the
   rows - rows of one chip never stand under another. A copy of the page kept for Back in that moment asks again. Where the rows on the
   page are right (the "↑ N new" pill, Undo, the same chip again) they stay and a floating message says it. Neither goes to Sentry; an
   error of the script or a 4xx does. `data-hf-rows-of` on `#home-feed` says which chip the rows belong to.
   Undo and a card's menu say "The connection dropped. Check if it worked."

Infinite scroll follows the same 300 ms rule. After 300 ms, a **fixed-height skeleton below the fold** appears (the
height of a cardless finish card). It is below the viewport, so it cannot shift what is seen. A page that fails, or has no answer after
15 seconds, gives its place to "Show more": a tap asks again. The place
keeps its height, so nothing moves. After a tap (also on the "Show more" past a week) the button has the ring of every "Show
more"; after ten seconds, or when the tap fails, the shared words and "Try again" stand under it
(`docs/design-system/buttons.md` "While it works").

## The cards

Every card is an `<article class="feed-card" id="feed-card-…">` with:
- a header: avatar(s), name, context line, and relative time `<time datetime data-relative-time>`;
- a body;
- an empty `<footer class="feed-card-footer">` row that holds the ⋯ button today. Phase 3 puts 👏 / ♡ Want it there:
  the markup is ready, with no reactions.

Card ids are the `feed_event` id, or a group key built from the puzzle id and the hour. **Never a player id** (masked
rows, `RefreshedPageRowIdsTest`).

**Tap areas.**
- One stretched primary link (`.stretched-link`) per card: the result detail, the listing, or the round.
- The name and puzzle links, ⋯, the expanders and the photo strip sit above it in the z-order.
- Group, busy and "more" expanders are `<details>`, because the native morph keeps their open state.
- The photo strip is a horizontal `scroll-snap` box. A swipe on it never starts the card link (pointer moves over 10 px
  cancel the click).
- Every control is at least 44 pt / 48 dp. `NativeNoDeadTapsTest` lists the new controls. ⋯ and the expanders are
  `.btn` and stay out of the long-press `link-menu`.

**Text and overflow (6 locales, 320 px):**
- Names: one line with an ellipsis.
- Puzzle names: two lines.
- **Large letters:** a name breaks inside a word only when the word is longer than its line. Where the time beside it would take that
  room, it stands under the name: on the cards the time, the own time and "2 h ⋯" on one line, as under 360 px; in the rows of an opened
  group (and of the grey rows before them), on photo cards and on offers the time or the price. Known by the list's width in letters
  (`$hf-few-words` in `_home-feed.scss`), never by the phone's. Normal letters look as before.
  The hands and the signs under a card grow with the letters, up to 28 px.
- **The fact line wraps and is never cut**: it is the card's point.
- The "Since" line's parts are separate inline segments that wrap between parts.
- Chips never wrap. The row scrolls.
- Ranks use ICU `selectordinal` (Japanese "214人中3位"). Counts use `plain_number` (1222, from 100000 on "100 000"): never a comma or a point
  between the thousands (`Value\PlainNumber`).

| Card | Made from | Shows | Shown to |
|------|-----------|-------|----------|
| **Finish** | a `finish` row picked by the hour's budget, a followed or own row, or a rare row | Photo first when there is a public finish photo: up to 5, a swipeable strip on phones and a grid on desktop, under the result detail's photo rules. Time, or **"☕ Relax · no time"** for a relax solve. Pieces, brand and puzzle, pair/team avatars. **The fact line** ("Personal best by 4:12", "First try · 3rd of 214 on this puzzle", "Puzzle record", "Her 100th Ravensburger", "500th puzzle"). The result's comment as a 2-line caption (D13). The event chip when it was at an event. **"Finished Tuesday"** when the finish day differs from the logged day. A tap opens the result detail. | everyone (Finishes from) |
| **Puzzle group** | leftover finishes of one puzzle in the hour, ≥ 3 finishers (people: a pair counts 2) | "5 puzzlers finished Air Balloon Valley · fastest 31:05", with the time span of the hour ("18:00-19:00") and never "since yesterday". Avatar stack (public, not blocked, at most 5) + "+N". Expands in place. | everyone |
| **"N more finishes"** | every other leftover finish of the hour | "23 more finishes · 18:00-19:00", avatar stack + "+N", fastest timed. Expands in place to compact rows (name, puzzle, time or relax). Never a single-row card: one leftover is shown as one compact row inside it. | everyone |
| **Busy player** | ≥ 3 finishes of one actor in 6 hours, none picked for its own card | "Petr finished 3 puzzles this evening" (the viewer's time zone) + three thumbnails. Expands in place. | everyone |
| **Milestone** | a `finish` row whose facts carry a milestone (50th … 5000th puzzle, 100k … 10M pieces) | the milestone big, the finish under it | everyone |
| **Achievement** | a `badge` row | the badge art as a **static image** (no `holo_medal` controller, no masks). "Jana earned Marathoner · Gold". Followed players get one card each. Everyone else's are grouped per page ("31 puzzlers earned achievements", medallion stack). | only badges of **members** (badges.md rule); never drop or recalculation earns (D-badge) |
| **Listing** | a `listing` row | cover, puzzle, sell/swap/lend, condition, price. **The seller as the marketplace shows them: name and country flag, never a city.** "On your wishlist" when it matches. | **All**: only the viewer's wishlist matches. **Market**: every listing the marketplace shows the viewer, **minus** sellers private to the viewer and marketplace-banned sellers (D-listing). |
| **Seller group** | ≥ 3 `listing` rows of one seller in an hour | "Kate listed 12 puzzles", a strip of covers, expands in place to the listings | Market chip (in All only the wishlist matches among them, each its own card) |
| **Round results** | a `round_results` row (OfficialRoundResultsPublished) | event + round, and the podium (public names; masked "#" for private; blocked left out). "312 results" (tracker-less counted). Results →. | everyone; Events and Records chips |
| **Beat your time** | read time, by the overtake rule (D2) | "Anna was faster than you on London Postcard · 38:41 vs your 41:12". Dismiss, then the inline "Stop showing these?" (D-beat). At most 3 a day, then one "2 more people were faster than you this week" card. | the viewer only; setting "Someone beat my time" |
| **New puzzles** | the day's `new_puzzles` row | "11 new puzzles in the catalogue · today", a strip of covers (approved only, never secret), Browse → | setting "New puzzles"; once as a discovery card (D22) |
| **Events this weekend** | the week's `events_weekend` row | "This weekend: 4 events · 1 online", the next 3 by date, Events →. While an event of today has public live standings, a "Live now · <event> · Standings →" line on top (D10). | setting "Events" |
| **Day in numbers** | the day's `day_numbers` row | "Tuesday 8 December: 1222 puzzles · 648 puzzlers", labelled with the UTC date and never "Yesterday" (D9). A 14-day bar chart as inline SVG with a text alternative. Community →. | setting "Day in numbers"; once as a discovery card (D22) |
| **Discovery** | read time | "New: Day in numbers - yesterday's total with a 14-day chart" + **Turn on** / **No thanks**, both written as an explicit setting, so it is never asked again | signed in, once per switch |
| **Following, guest** | read time | "Sign in to see the people you follow" + Sign in (in the list, not a navigation) | guests on the Following chip |
| **Since you were here** (a line, not a card) | read time | counts since the stored `seen_until`; each part links to its chip | signed in, All |
| **Caught up / You were here** (one marker) | read time | **One marker.** When `seen_until` is within the last 24 h: "✓ You're all caught up - you saw everything after this" at that point, and no second marker. Otherwise, or for guests, "✓ You're all caught up - you've seen everything from the last 24 hours" where the feed crosses 24 h. | everyone, once |
| **Earlier day** header | read time | "Earlier · Sunday - 3 records, 312 photos" (the day's counts, cached) | past 24 h, one per day |
| **End** | read time | "That's everything from the last 90 days" (or, for Following / My country, "Nothing older from the people you follow") | the end of the log or of the 30-day scan bound |

### What makes a finish worth a card (`weight`, written with the row; provisional until step 0)

| Weight | When | Treatment |
|--------|------|-----------|
| 3 rare | Puzzle record (solo/pair/team) with **≥ 10 ranked solvers of that kind**. Milestone (nth puzzle, pieces). Their first finish of a piece count ≥ 1000 they never did before ("First 2000 ever"). | always its own card (only its kind switch can hide it); always in earlier-day highlights |
| 2 big | Personal best on the piece count. Top 3 on a puzzle with ≥ 10 solvers. Beat own time on the puzzle by ≥ 10 %. nth of a brand at 50, 100, 250, 500. | a candidate for the hour's 2 best of everyone, with a big photo; in earlier-day highlights |
| 1 card | Top 10 % on a puzzle with ≥ 20 solvers. nth of a brand at 10 or 25. At an event. Has a public photo (decided at read time: photos can be made public or hidden later). | a candidate for the hour's 2, behind weight 2 |
| 0 plain | Nothing else. **A first try alone is weight 0**: it only adds "First try" to the fact line of a card that has another reason, and to followed and own cards. A relax solve without a photo, milestone or brand count is weight 0. | groups / "more" (own card only for followed and own) |

**Relax solves** (docs/features/relax-solves.md; `seconds_to_solve` NULL, not unfinished, not relay):
- They get a row and count as finishes.
- Rank, PB, own best and "beat own time" are **not computed**.
- They earn a card through a photo, a milestone, nth of a brand or a first piece count. That matters to puzzlers who do
  not race the clock (Track + community tone).
- They are counted in group sizes and never in "fastest".
- They are never on either side of "Beat your time".

### Ordering and grouping (`FeedAssembler`)

> **Superseded for the All chip's 24 hours (2026-12-09): `ranking.md`** - first by the "Balanced" ranking, then the
> same evening by **most recent first** (every finish, only sessions and one puzzle's finishes grouped, pages a keyset
> over the cards, "↑ N new" on top). What follows is the hour budget as first built; earlier days and the other chips
> still work as described here.

**Pages.** A page is a slice of **whole hours**.
- The read fetches up to **400 rows**. The busiest hour of the measured week is about 150, so splits are practically
  never needed.
- When the limit cuts an hour, that partial hour moves to the next page.
- Only when one hour alone exceeds 400 is it cut by `(occurred_at, id)`. Its puzzle group may then show twice
  ("12 so far" / "6 more"). This is accepted and documented, and `FeedAssemblerTest` pins it.
- A page renders **at most ~25 cards**, so the first 24 h are about 4-5 pages.

**Within each hour:**
1. Followed and own cards.
2. Rare cards.
3. The hour's capped cards (≤ 4): the best of everyone (≤ 2), one puzzle group or busy player, one "N more finishes".

The achievement group card closes the page.

Followed players' weight-0 finishes still get their own card.

For the one group slot, a busy player (one actor with ≥ 3 leftover rows in 6 hours) wins over a puzzle group. The
other goes into "N more".

**Earlier days** (past 24 h) - *replaced 2026-12-09: every day complete, newest first, grouped and paged like the 24
hours ("As built", `ranking.md` "Earlier days complete"); the highlights below are history.* One page per day, in the
viewer's local day (`player.timezone`, then the country's zone, then UTC; guests UTC). A day shows:
- the header with the day's counts;
- then at most 12 cards: weight 3, then weight 2, then **the day's best 3 public photo finishes** (a small extra
  statement, below), then followed players' and the viewer's own.

The scan ends at the log's end (90 days) or, for Following / My country, at the 30-day scan bound.

**Own finishes** appear in All like followed ones: own card, top of the hour. They are left out of the "Since" counts.

## Chips and settings

| Chip | Rows |
|------|------|
| **All** (default, every launch) | Everything the settings allow. Listings only as wishlist matches (guests: none). People the viewer follows first within each hour. |
| **Following** | Rows whose `participant_ids` overlap the followed ids (`player.favorite_players`): actor or a registered pair/team member. No group cards (each its own). Scan bound 30 days. Guests: the sign-in card. |
| **Photos** | Finishes whose photos are shown to the viewer (`ResultPhotosVisibility::sqlShownToOthers()`), photo first, no groups. |
| **Records** | Finishes with a record-type fact (puzzle record, top 3, PB, beat own time) + round results. |
| **Market** | Every listing the marketplace shows the viewer (the same visibility fragment as `GetMarketplaceListings`: published, not reserved, not own, not secret, seller not blocked either way), **minus** sellers private to the viewer and sellers with `player.marketplace_banned = true`. A ban today only stops new listings (`AddPuzzleToSellSwapListHandler`), and the marketplace keeps the old ones; the feed does not promote them. Wishlist matches first in each hour. ≥ 3 of one seller in an hour form a seller group. |
| **Events** | Round results, events this weekend, finishes at events (`competition_id IS NOT NULL`). |

Guests get all six chips. ⚙ is **hidden** for guests. Following shows the sign-in card in the list.

**Customize feed** (`FeedSettings`, per account; the proposal's sheet). It is reached from ⚙ on the chips, from the
desktop left list, and from **Me → Settings**: one "Customize feed" row in the You page's settings group, from the
shared list #688 introduces, gated by the flag (added on the rebase onto #688).

| Setting | Values | Default |
|---------|--------|---------|
| Finishes from | Everyone · My country · Following | **Everyone** (Jan). My country is disabled with "Add your country" when the viewer has none. |
| Finish photos | on/off; off = no big photos, photo finishes count as plain | on |
| Records and personal bests | on/off | on |
| Milestones and achievements | on/off | on |
| New puzzles in the catalogue | on/off | **off**, with a discovery card (D22) |
| Market: wishlist matches | on/off | on |
| Events and results | on/off (weekend card, live line, round results) | on |
| Day in numbers | on/off | **off**, with a discovery card (D22) |
| Someone beat my time | on/off | on; **default off for players opted out of rankings** (they can turn it on; D2) |
| Piece counts | Under 500 · 500-999 · 1000-1499 · 1500+ (multi) | all |
| Hidden players | list with "Show again" | empty |

**Rules for the "Hidden players" list:**
- A player who became private to the viewer shows as "Hidden Puzzler", with no code, like the blocklist page.
- A player blocked either way is left out of the list. The block already hides them, and the mute stays stored.
- `PrivateProfileCanaryTest` and `BlocklistCanaryTest` cover the list.

### The card ⋯ menu and "Show fewer like this" (D7)

"Show fewer like this" moves **one visible setting one step**. Nothing is hidden that Customize does not show, so a
player can always see and undo it. The site's floating message says what changed ("You'll now see finishes from your country"), with
**Undo** (one action at most, DESIGN.md "The Message Rule"; "Customize feed" stays in the feed's own ⚙).

| Card | ⋯ items | "Show fewer like this" changes |
|------|---------|-------------------------------|
| Finish, puzzle group, "N more", busy player (someone not followed) | Show fewer like this · Hide %name% from my feed (single-actor cards only; on a pair/team card, the tracker) · Open the puzzle · Share | **Finishes from** one step down: Everyone → My country → Following (no country: straight to Following) |
| Finish with a record-type fact | the same | **Records and personal bests** off |
| Milestone, achievement, achievement group | the same (Hide only on single-actor cards) | **Milestones and achievements** off |
| Followed player's finish | Hide %name% from my feed · Open the puzzle · Share | nothing to make fewer; Hide is the lever (following stays) |
| Own finish | Open the puzzle · Share | - |
| Listing in All (wishlist match) | Show fewer like this · Hide %name% from my feed · Open the listing | **Market: wishlist matches** off |
| Listing under Market | Hide %name% from my feed · Open the listing | - (the chip asked for listings) |
| Round results, events this weekend | Show fewer like this · Open the event | **Events and results** off |
| New puzzles, Day in numbers | Show fewer like this | its switch off |
| Beat your time | Hide this card · Stop showing these cards · Open the puzzle | (its own flow, D-beat) |

Rare moments (weight 3) obey their own kind switch (Records, Milestones) and never "Finishes from". A puzzle record from
anyone still shows to a "Following" reader unless Records is off. That is the "best of everyone" the README promises.

**"Hide %name% from my feed"** (D8):
- It mutes the player in the feed only, Following chip included, and is not a block.
- A muted player's cards go wherever they are a participant (`participant_ids && hidden`).
- It is undone in Customize → Hidden players, or with the toast's Undo.

## Data

### New table `feed_event` (entity `FeedEvent`, migration by `doctrine:migrations:diff` against a scratch DB)

| Column | Type | Meaning |
|--------|------|---------|
| `id` | uuid (v7) | primary key; with `occurred_at` the keyset |
| `kind` | varchar(30), enum `FeedEventKind` | `finish`, `badge`, `listing`, `round_results`, `new_puzzles`, `events_weekend`, `day_numbers` |
| `dedupe_key` | varchar(80), **unique** | `finish:<time id>`, `badge:<badge id>`, `listing:<listing id>`, `round:<round id>`, `new_puzzles:<Y-m-d>`, `events_weekend:<o-\WW>`, `day_numbers:<Y-m-d>`. Every writer and the backfill are idempotent by it. |
| `occurred_at` | timestamp | finish: `tracked_at`; badge: `earned_at` at the moment of writing; listing: `added_at`; round: when published; system cards: their day/week start |
| `actor_id` | uuid null, FK `player` **ON DELETE CASCADE** | who did it (the tracker of a pair/team result) |
| `participant_ids` | uuid[] (GIN) | actor + registered pair/team members; refreshed on edit. Following and Hide without a jsonb scan. |
| `actor_country` | varchar(2) null | the actor's country when written or refreshed; "My country" without a join |
| `competition_id` | uuid null (no FK, read-time visibility) | finishes at events, round results; the Events chip and the event chip |
| `solving_time_id` | uuid null, FK `puzzle_solving_time` **ON DELETE CASCADE** | a deleted result takes its row with it |
| `badge_id` | uuid null, FK `badge` **ON DELETE CASCADE** | a tier the records no longer meet goes with its row |
| `listing_id` | uuid null, FK `sell_swap_list_item` **ON DELETE CASCADE** | a sold or removed listing goes |
| `competition_round_id` | uuid null, FK `competition_round` **ON DELETE CASCADE** | round results |
| `pieces_count` | int null | for the piece-count setting without a join |
| `weight` | smallint | 0-3 (above) |
| `facts` | jsonb | small, written once (below); never player names, never another player's id |
| `created_at`, `updated_at` | timestamp | `updated_at` when an edit recomputed the facts |

**Indexes:**
- `(occurred_at, id)`: the keyset (Postgres scans it backwards).
- `(actor_id, occurred_at)`: own rows.
- GIN `participant_ids`: Following, Hide.
- `(actor_country, occurred_at)`: My country.
- `(kind, occurred_at)`: Market, Events, system cards.
- `(competition_id, occurred_at)` partial `WHERE competition_id IS NOT NULL`.
- `(weight, occurred_at)` partial `WHERE weight >= 2`: earlier-day highlights. Use a `custom_*` index where Doctrine
  cannot express the partial (`.claude/rules/database.md`). Unused since 2026-12-09 (earlier days are read whole) -
  docs/TODO.md.
- The FK indexes.

**Bounded scans:**
- Filtered chips (Following, My country) and the beat query scan at most 30 days back (a lower bound on `occurred_at`).
- Following with no follows renders the "follow people" empty state without a query.

**No FK to `puzzle`.** The puzzle is read through the result, listing or round. A puzzle merge moves results in bulk
without the per-result event, so a merged result's row keeps the facts computed on the old puzzle ("3rd of 40" stays).
The card's puzzle link follows the result, so it shows the surviving puzzle. This is accepted and written down, and
there is no line in `PuzzleMergeForeignKeyCoverageTest`.

Size: about 1,700 rows a day before pruning → about 150k rows at 90 days, a few tens of MB.

**Facts** (`Value\FeedFacts`, typed reader of the JSON) are computed by `FeedFactsCalculator` "as of" the result's
`tracked_at`:
- `rank` / `of`: the time's place among the puzzle's players' best times of the same kind (solo / pair / team). Times
  that need verification are left out. Timed results only. **Who counts = the puzzle page as a guest sees it**
  (2026-12-21, a player saw "5th of 17" on the card and 4th of 16 on the page): other private players are left out by
  their own setting (a pair/team only when every member is private) and players opted out of rankings count - the page
  always listed them, the opt-out only hides their own rank and rating. An opted-out actor's card still has no place.
  One stored fact for every reader: a viewer on a private player's allow list, or with a block, may see one more or one
  fewer on the page. `HomeFeedWritersTest::testThePlaceIsThePuzzlePagesOne`. Rows written before were recomputed with
  `myspeedpuzzling:feed:recalculate-places [--days=91] [--sync]` → one `RecalculateFeedPlaces` per UTC day on `imports`
  (`rank`, `of`, `puzzle_record`, `record_previous` and the weight only, still as of `tracked_at`; idempotent).
- `puzzle_record`: rank 1 with ≥ 10 ranked solvers, strictly faster than everybody before - since 2026-12-23 also than
  the solver's own earlier time (the record holder's slower repeat was called a record). Below that the rank is shown,
  with no "record".
- `record_previous` (since 2026-12-23, only with `puzzle_record`): the best time before it, the solver's own included -
  "1:40 faster than the old record". Rows written before have none and leave the words out, until
  `feed:recalculate-places` runs over them.
- `pb_pieces` + `pb_previous`: personal best on the piece count, with **the same definition as
  `PlayerMomentDetector::personalBests()`**, shared through one SQL builder. A test pins that both agree.
- `own_best_previous`: beat their own time on the puzzle.
- `prev_best_seconds`: the actor's previous solo best on the puzzle, for the overtake rule.
- `first_try`, `unboxed`, `relax` (true for a relax solve).
- `nth_result` (`PlayerMomentType::PUZZLE_MILESTONES`), `pieces_milestone`, `nth_of_brand` (10, 25, 50, 100, 250, 500),
  `first_of_pieces`.

"True at that moment": a later faster time does not rewrite "3rd of 214". Older cards show the date. `player_moment`
(updated every 15 min) stays Community's. The feed computes the same facts at once and shares the rule, not the table:
a 15-minute delay on a PB card would be visible.

### New table `feed_settings` (entity `FeedSettings`, one row per player, created on first save; the `PushSettings` precedent)

| Column | Holds |
|--------|-------|
| `player_id` | PK, FK cascade |
| `finishes_from` | enum |
| `kinds` | jsonb map kind → bool. **Missing = default and not yet asked**; an explicit `false` = the player decided (D22). |
| `piece_buckets` | jsonb list |
| `hidden_player_ids` | jsonb list, ≤ 500 |
| `dismissed_beaten` | jsonb list of `feed_event` ids, ≤ 200; entries older than 8 days dropped on write |
| `seen_until_at` + `seen_until_id` | the newest card the player saw on Home, per account |
| `settings_version` | an int bumped **only** by `change()`, `reset()`, `stepFinishesDown()`, `undoStep()`, `hidePlayer()` and `showPlayer()`, never by `sawUntil()` or `dismissBeaten()`. Home compares it after a sheet closes. (`updated_at` moves on every write, so a seen beacon on leaving would otherwise reload the list on every Back.) |
| `updated_at` | timestamp |

It changes only through named methods: `change()`, `stepFinishesDown()`, `undoStep()`, `hidePlayer()`, `showPlayer()`,
`dismissBeaten()`, `sawUntil()` (only ever forward) and `reset()`. It is in the player's data download and is deleted
with the account (cascade). `last_chip` (D6, since 2026-12-09) - the chip Home opens on, null = All.

### Domain events added (the only change to existing write paths)

- `BadgeEarned(badgeId, playerId)`, recorded by `Badge::earn()` (Badge becomes `EntityWithEvents` + `HasEvents`) **only
  when the evaluation announces** (D-badge).
  - `RecalculateBadgesForPlayer` gets `bool $announce = true`, which the handler passes through `BadgeEvaluator` to
    `Badge::earn()`.
  - The bulk callers pass `false`: at least the `recalculate-badges` command (drops, `--sync`), `XpBackfillConsoleCommand`,
    `RevertPuzzleMergeRequestHandler`, `ApprovePuzzleMergeRequestHandler` and `ApplyEventResultsTabHandler` (imports).
    The full list is enumerated at build from every dispatcher of `RecalculateBadgesForPlayer`, and each is classed
    organic or bulk in a test comment.
  - The add-result handlers keep dispatching the message unchanged, so the default `true` applies to them.
  - Async by the `Events\*` rule.
- `PuzzleListedForSale(listingId)`, recorded by `SellSwapListItem` when created published and when it is published
  again. Async. The marketplace handlers are not changed.

Everything else listens to events that exist: `PuzzleSolved`, `PuzzleSolvingTimeModified`,
`PuzzleSolvingTimeMovedToOtherPuzzle` (sync, see below) and `OfficialRoundResultsPublished` (async). Deletions need no
handler (FK cascade). A time marked as needing verification needs none (read-time filter).

### Write path - the add-result flow stays untouched

`PuzzleSolved` and `PuzzleSolvingTimeModified` are routed **sync** (`config/packages/messenger.php`: statistics) and
cannot move. So the feed's handler on them does exactly one thing: dispatch a small message routed **async** (precedent:
`AwardXpForSolvingTime`, `PushFollowedPlayerTime`).
- In the add request that is one `INSERT` into `messenger_messages`, inside the same transaction: a rolled-back save
  queues nothing.
- There is no read, no facts and no `feed_event` write in the request.
- The add-result handlers, form, templates and controller are not edited (`feedback_add_form_never_break`).

| Handler (new) | On | Does |
|---------------|----|------|
| `QueueFeedEventWhenPuzzleSolved` | `PuzzleSolved` (sync) | dispatches `RecordResultInFeed(timeId)` (async) |
| `QueueFeedRefreshWhenSolvingTimeChanged` | `PuzzleSolvingTimeModified`, `PuzzleSolvingTimeMovedToOtherPuzzle` (sync) | dispatches `RefreshResultInFeed(timeId)` (async) |
| `RecordResultInFeedHandler` | `RecordResultInFeed` (async) | Loads the result and computes facts + weight + participants + country, then `persist`. Idempotent: the dedupe key is looked up first, and a unique violation from a race is caught and ignored. **Skips**, with no row: `created_via` `event_import` / `spreadsheet_import`; a tracker-less result; an unfinished result; a relay leg; a result whose solve day lies more than **7 days** before `tracked_at` (D3); a secret puzzle (also filtered at read time). Relax solves get a row. A time needing verification gets a row; it is filtered at read time. |
| `RefreshResultInFeedHandler` | `RefreshResultInFeed` (async) | Updates facts, weight, pieces, participants and country of an **existing** row, **as of the result's original `tracked_at`** (the same as the backfill, so an edit never swaps "3rd of 214" for today's rank). Never creates a row: a claimed imported result stays out. |
| `RecordBadgeInFeedWhenEarned` | `BadgeEarned` (async) | A row only when `earned_at` is within the last 24 h and the evaluation was not a flood (≤ 3 new tiers for the player that hour). The read side also hides a badge row whose `badge.earned_at` is now more than 1 h before the row's `occurred_at` (moved into the past by `date-achievements-from-history`). |
| `RecordListingInFeedWhenListed` | `PuzzleListedForSale` (async) | One row per listing ever (dedupe key). Never a row for a listing published again within 7 days of its last row. |
| `RecordRoundResultsInFeedWhenPublished` | `OfficialRoundResultsPublished` (async) | One row per round. Facts: the results count. The event's visibility is checked at read time. |
| `RefreshFeedSystemCardsHandler` | `RefreshFeedSystemCards` (cron, every 15 min) | Upserts today's `new_puzzles` (approved today, ids in facts, ≤ 12), the week's `events_weekend` (from Thursday 00:00 UTC; competition ids in facts) and yesterday's `day_numbers` (after 00:30 UTC: puzzles, puzzlers, the 14-day series - the Community definitions: `CountsAsSolve`, each result once, no verification-needing times). |
| `BackfillFeedEventsHandler` | `BackfillFeedEvents(day)` | One UTC day per message: finishes (same skips; facts **as of** their time **through the same `FeedFactsCalculator` per row**, so live and backfilled facts can never disagree), listings, rounds and the day's system rows. **No badges**: a backfilled day would only repeat the launch and drop stamps. Rows are inserted in chunks of 200 with `ON CONFLICT (dedupe_key) DO NOTHING`, a genuine bulk operation commented as the exception. |
| `PruneFeedEventsHandler` | `PruneFeedEvents` (cron, daily) | Deletes **every row older than 90 days** (D5), a bulk `DELETE` in 10k batches (commented exception). |

**Backfill cost:** about 1,238 finishes a day, each with about 5 small indexed statements through the calculator, so
about 6k statements per day message.
- The runtime per day is measured on the preview DB and written into "As built".
- On production it runs at night: `--days=1` first, timed, then the remaining 29.

Routing: the new feed messages go to `async` (light, one row each). The backfill messages go to `imports` (its own
consumer), so 30 days of backfill never delays a sign-in e-mail on `async`.

Console commands only parse input and dispatch (CLAUDE.md):
- `myspeedpuzzling:feed:backfill [--days=30]` → one `BackfillFeedEvents` per day, newest first.
- `myspeedpuzzling:feed:refresh-system-cards` → `RefreshFeedSystemCards` (cron `*/15 * * * *`).
- `myspeedpuzzling:feed:prune` → `PruneFeedEvents` (cron `47 3 * * *`, after the notifications prune at 03:31).

The two crontab lines for lily.srv go into the PR description. Claude applies them on lily after the deploy
(`feedback_handle_lily_crons_myself`) and runs the backfill (D17).

### Read model

All SQL lives in `src/Query`, and every statement carries the read-side fragments (below). Per page view:

1. **`GetHomeFeedRows::page(FeedQuery)`**: one keyset statement over `feed_event`, joined by key to the source tables
   (`puzzle_solving_time`, `puzzle`, `player` of the actor, the photo/media row, `badge`, `sell_swap_list_item`,
   `competition_round` + competition). It returns the rows of one slice (≤ 400) with everything a card shows. The chip,
   Finishes from, piece buckets, kinds off and hidden players are `WHERE` conditions on the denormalized columns, so a
   filtered feed still fills its pages.
2. **Everyone layer, cached.** The statement's text and parameters depend on the viewer only through the settings and
   through `HiddenPlayers` / `PrivateProfileAccess`. Those are empty strings for nearly every viewer.
   - When both fragments are empty and the settings are the defaults, page rows are read through a **30-second cache**
     keyed by the SQL text hash + parameters + cursor. Guests and most players share it.
   - Anything personal in the text bypasses the cache, so a viewer's blocks can never be served from someone else's
     entry.
3. **Personal layer, on top** (signed in, **one statement**): the viewer's own rows when the viewer is private, rows of
   private players who reveal themselves to the viewer, and the viewer's wishlist matches among the slice's listings
   (`wish_list_item`). Followed ids come from the profile, with no query.
4. **Beat your time** (`GetBeatYourTime`, signed in, the beat switch on, first page and the 24 h pages only; **one
   statement over 7 days**, cached 5 min per viewer):
   - It takes the viewer's timed solo bests (not needing verification) and the other solo timed finishes of the last
     7 days on those puzzles (`puzzle_solving_time` by `puzzle_id`, its existing index) that pass the overtake rule
     (D2).
   - It joins `feed_event` for the `prev_best_seconds` fact and leaves out `dismissed_beaten`.
5. **Earlier-day photos** (`GetHomeFeedDayPhotos`, one statement on an earlier-day page): the day's best 3 public photo
   finishes (`sqlShownToOthers()`, weight descending, then newest).
6. `FeedAssembler` (PHP, no SQL) merges the layers, applies the hour budget, groups, orders, places the single marker,
   and returns `FeedPage` (cards + `nextCursor` + `topCursor`).
7. **"Since you were here"** (`GetHomeFeedSinceSummary`, one statement, signed in, All chip, first page only): counts
   since `seen_until` of followed players' finishes, PBs and wishlist matches.

Cursor: `FeedCursor` = base64url of `occurred_at|id|mode` (`recent` / `day:<Y-m-d>`), validated on decode. A bad cursor
gives the first page, never an error.

Endpoints (single-action controllers; localized paths beside the `hub` ones; all `noindex`; 404 while the flag hides the
feed from the viewer):

| Route | Method | Answer |
|-------|--------|--------|
| `hub` (changed) | GET | flag visible → the feed template with the first page; else today's template unchanged |
| `hub_feed_page` | GET `?chip=&cursor=` | the next page's cards (HTML fragment) + next cursor (header) - infinite scroll, "Show more" and chip switch |
| `hub_feed_new_count` | GET `?after=<topCursor>&chip=` | `{"count": N}` - the "↑ N new" poll, **live, never cached** |
| `hub_feed_new_items` | GET `?after=&chip=` | the new cards to put on top, **live, never through the everyone cache** (so the pill's N and the inserted cards come from the same table state; a test pins count = cards) |
| `hub_feed_settings` | GET | the Customize page (apps: native modal; phone web: offcanvas frame; desktop: modal-frame with explicit `action:`) |
| `hub_feed_settings_change` | POST (one field) | autosave of one switch or selector; 204 / Turbo Stream; 422 on an invalid value |
| `hub_feed_settings_done` | POST | 303 to `/refresh_historical_location` in the apps, Home on the web |
| `hub_feed_settings_reset` | POST | defaults; Turbo Stream re-renders the form |
| `hub_feed_show_fewer`, `hub_feed_undo_fewer` | POST | Turbo Stream (card out / back + toast) when asked for, else 303 to Home |
| `hub_feed_hide_player`, `hub_feed_show_player` | POST | the same |
| `hub_feed_dismiss_beaten` | POST | card → the inline "Stop showing these? [Stop showing] [Keep]" row (Turbo Stream) |
| `hub_feed_stop_beaten` | POST | switches "Someone beat my time" off; the row says "Turned off · Customize feed" with Undo |
| `hub_feed_seen` | POST (beacon) | 204; moves `seen_until` forward only |

Every POST dispatches a message, handled by its handler (CLAUDE.md: state changes go through Messenger):
`ChangeFeedSetting`, `ResetFeedSettings`, `ShowFewerFeedCards`, `UndoShowFewerFeedCards`, `HideFeedPlayer`,
`ShowFeedPlayer`, `DismissBeatenTime`, `StopShowingBeatenTimes`, `MarkFeedSeen`. CSRF works as on the site's other small
POSTs (stateless token; the no-referrer gotcha, memory `project_no_referrer_breaks_stateless_csrf`).

### "Since you were here" and the seen mark (D20)

- **When the beacon fires** (changed 2026-12-09). `hub_feed_seen` is sent once the top of the list has been in view for
  2 s, and again when the player leaves (`turbo:before-visit`, `pagehide`, `visibilitychange` → hidden) if the top moved
  since (a "↑ N new" tap). It carries the newest card. `sendBeacon` where possible; forward only, no throttle. Sending it
  only on leaving raced the reload's own request, so a refresh did not reliably see the new mark.
- **The line is frozen for the visit.** It is computed once, at the visit's first render. In the apps it sits in the
  held block, so the morph cannot remove it. A reload is a new visit: it reads the moved mark.
- **"Nothing new since your last visit"** (Jan, 2026-12-09). When the first All page has no row after the seen mark (the
  viewer's own rows aside), the "Since" line's place shows a small green check and this line instead, never both. That
  page has no caught-up marker, and the controller's `seen` is `done`, so a reload from the top (the "↑ N new" tap, a chip
  back to All) places none either: the marker never lands right under cards that just arrived. The line hides as soon as
  the pill shows (it would no longer be true). The "Since" counts are not read then (one statement less).
- **The marker's rule, in one sentence.** "You're all caught up" marks where the part seen before this visit starts. It
  is placed at the first render (or at 24 h) and only moves with that mark: the pill tap keeps it where it was (under
  both the visit's new cards and the pill's), and a visit that opened with nothing new has none.

### Live: "↑ N new" without jumps

- `home_feed_controller.js` keeps the top cursor.
- Every 60 s, while the page is visible and somebody interacted in the last 30 min, it asks `hub_feed_new_count`. It
  follows the same scheduling rules as `live_refresh_controller.js` (`page_ticker.js`, visibility, idle stop;
  `docs/features/live-activity-feed.md` §11): one tiny statement, no render.
- N > 0 shows the pill. A tap (or the Home tab re-tap) fetches `hub_feed_new_items`, inserts the cards above, and scrolls
  to the top.
- Nothing is inserted without that action: **the list never moves**. This is Jan's rule, and it replaces decision 3 of
  2026-10-02 ("new rows appear by themselves", which was for the old table).
- No Mercure: today's feed polls (live-activity-feed.md, "Mercure is not needed here"), and every viewer's feed differs.
  That reasoning holds.
- The "… ago" labels tick with the existing `relative_time_controller.js`.

### Apps: page cache (Home is a class B route)

- **The held block.** One container holds the chips, the "Since" line and the list. It has a stable id,
  `data-live-ignore`, and **always** the hold mark `data-msp-refresh-hold`, appended pages or not (the puzzle list
  precedent, `puzzle_load_more_controller.js`).
  - The background morph after Back / "shown again" updates only the parts around it (banners, Getting started).
  - The chip, the list, the scroll position and the "Since" line stay exactly as the copy had them.
  - The refresh GET's own chip state is therefore irrelevant, and no stored state is needed (D6).
- **After a sheet closes.** A `data-feed-settings-version` element (`feed_settings.settings_version`, never `updated_at`)
  sits **outside** the hold. When the morph or "shown
  again" brings a different version (Customize changed), the controller reloads the held list once from the top on the
  current chip. The player asked for that change, so it is not an unasked jump.
- **Fresh data.** After the morph (`msp:page-refreshed`) and on "shown again", the controller asks `hub_feed_new_count`.
  Fresh data arrives only as "↑ N new", never as a jump and never stale (F17).
- **Configuration.**
  - `NativeSnapshotPolicy::REFRESH_ROUTES['hub']` gets a new reason, and `NativeSnapshotPolicyTest` audits the
    controller.
  - `hub_feed_settings` is a typed form page: `NativePathConfiguration::NO_PULL_TO_REFRESH_EXACT_ROUTES`, never kept
    (`NEVER_KEPT_ROUTES` audit), modal (`ALL_MODAL_ROUTES`), default detent.
- **Images.** Puzzle covers and photos go through imgproxy, with width and height or aspect-ratio boxes set, so there is
  no CLS. Photos are `loading="lazy"` except in the first two cards.
- **Memory on old phones (D19).** The apps stay endless. After about 8 pages the oldest page above the viewport is
  replaced by an empty placeholder of its measured height, so nothing jumps. Scrolling back up refetches it by its
  cursor.

### First-page weight

- At most ~25 cards on the first page.
- Target on production, warm: server time ≤ 250 ms p50 (Tempo).
- The feed's HTML is ≤ 150 KB uncompressed, measured in the browser walk and recorded in "As built".

## Read-side rules and canary tests

| Rule | How the feed keeps it | Canary / guard |
|------|----------------------|----------------|
| Blocked players never show | `HiddenPlayers::sqlExclude()` on the actor and `sqlExcludeTeam()` on the result's team, in `GetHomeFeedRows`, the personal statement, the beat query and the day photos. Avatar stacks and group counts are built from the filtered rows. A listing's seller is filtered either way (the marketplace rule). Round podiums filter the entries. The Hidden players list drops players blocked either way. | `BlocklistCanaryTest`: Home (flag on), the next-page fragment, a group card's avatar stack, the "more" card, the Market chip, a round results card, the beat card, the Hidden players list. `BlocklistQueryCoverageTest` picks up the new statements. |
| Private players masked | Private actors' rows are not in the everyone layer. Revealed ones come in the personal layer through `PrivateProfileAccess`. A private member of a public tracker's pair shows as "#" with no id anywhere (card id, data-*, links). Private actors are never in the beat card unless revealed. Listing sellers private to the viewer are left out of the feed (D-listing). Hidden players list: "Hidden Puzzler", no code. | `PrivateProfileCanaryTest` (Home + fragment + Hidden players list; grep for the id - memory `project_masked_rows_leak_ids`); `PrivateProfileQueryCoverageTest` |
| Times that need verification | `puzzle_solving_time.suspicious = false` is joined at read time, so a time marked later disappears at once. Facts never count such times. | `SuspiciousTimeQueryCoverageTest`; a test marks a time and asserts that its card and its place in a group count are gone |
| Tracker-less imported results | never a finish row (writer skip + read-time `player_id IS NOT NULL`); they count in the round results card | `TrackerlessTimeCanaryTest`, `TrackerlessTimeQueryCoverageTest` |
| Relax solves | rows without rank/PB/own-best facts; never "fastest", never in the beat query | `FeedFactsCalculatorTest`, `FeedAssemblerTest`, `GetBeatYourTimeTest` |
| Unfinished results | not a finish (writer skip); `SolvingTimeReadersAreClassifiedTest` lists the new readers | `UnfinishedResultsAreInvisibleTest` |
| Drafts and unapproved events | round results, event chips and the weekend card go through `IsCompetitionPubliclyVisible::SQL_CONDITION` (series picks: `COALESCE(c.series_id, pst.competition_series_id)`) | `DraftCanaryTest`, `DraftVisibilityCoverageTest`, `SeriesPickCanaryTest`, `SeriesPickQueryCoverageTest` |
| Secret puzzles | `PuzzleSecrecy::sqlNotSecret()` on every row's puzzle (finish, listing, new puzzles); covers never shown while `hide_image_until` | `SecretPuzzleRouteCanaryTest` gets the new routes |
| Photos | Only `ResultPhotosVisibility::sqlShownToOthers()` for others' results (owner switch, not imported, puzzle not hidden, nobody masked). Never `copy_photo` / `private/copies/`. A listing shows only its published listing photos. | `CopyPhotosPrivacyCanaryTest`, `ListingPhotosCanaryTest` add Home |
| Listings | The marketplace's own visibility fragment, plus two feed-only exclusions: sellers private to the viewer and marketplace-banned sellers. A test pins that a listing missing from `GetMarketplaceListings` for a viewer is missing from that viewer's feed (reserved, blocked, secret), and that the two exclusions hold. | `FeedListingParityTest` |
| Custom field values | never selected | `CustomValuesCoverageTest` (nothing to add; the new statements must pass) |
| Members-only achievements | A badge row shows only while its owner has an active membership (the showcase's rule, read time). The owner's own unrevealed tiers are hidden from the owner (the reveal invite above the feed stays), and others see them at once (D4). Off entirely while `xp-launch` is off for non-admins. Drop and recalculation earns never become rows, and a re-dated badge is hidden (D-badge). | new `HomeFeedAchievementsTest` (incl. a `recalculate-badges --sync` run and a `date-achievements-from-history` run produce no visible card) |
| Opted out of rankings | `rank` / `of` count opted-out players like the puzzle page does (2026-12-21), and an opted-out actor's card shows no rank. Opted-out players are on neither side of "Beat your time". | `FeedFactsCalculatorTest`, `GetBeatYourTimeTest` |
| User text | the result's comment (caption) and the listing comment are auto-escaped, with no `\|raw` | `HtmlEscapingCanaryTest` gets the finish caption |

## Statement budget (`HomeFeedQueryBudgetTest`)

The counts are measured on the first build and pinned. Every statement is counted honestly.

**Guest `/en/hub`, flag on:**
- today's guest Home + 1 (rows; system cards are rows; rails cached);
- 0 extra on a warm everyone-layer cache.

**Signed in, first page:** today's signed-in Home (profile, review counts, Getting started, reveal invite), plus:
- settings (1);
- rows (1, cache-bypassed when personal);
- personal layer (1);
- beat (1, 0 when warm or switched off);
- since-summary (1).

That is **today + 5 cold, today + 4 warm**.

**Other endpoints:**

| Endpoint | Statements | Budget |
|----------|------------|--------|
| `hub_feed_page` (recent) | profile + settings + rows + personal | **≤ 4** |
| `hub_feed_page` (earlier day) | profile + settings + the day's rows + viewer sets + the page's rows (+ a probe per empty day) | ≤ 6 (not pinned by a test) |
| `hub_feed_new_count` | profile + settings + 1 count | **≤ 3** |
| `hub_feed_new_items` | the same as a recent page | **≤ 4** |
| `hub_feed_settings` GET | (hidden players' names: 1) | **≤ 3** |
| each POST | | **≤ 3** |

**Flag off: exactly today's count.** The template and controller path are unchanged.

**The rails:** today's numbers (`GetCommunityPulse::lastDay()`), weekend events, and trending (`GetPopularPuzzles`, the
10-minute precomputed chart). Each sits behind a 5-minute cache (`cache.app`), so they cost 0 statements when warm. The
test warms them first, as `PlayersPageQueryBudgetTest` runs the community cron first.

**Query plans are checked against production sizes, not the sandbox** (its data is made up):
- **Before merge:** the preview DB with a synthetic `feed_event` log generated at production's daily volumes (150k rows,
  the README's daily mix), and `EXPLAIN (ANALYZE, BUFFERS)` for each statement. Check All, Following with 3 follows,
  My country, Events and Market.
- **After the deploy, before the flag goes on:** the writers and the backfill have filled the real log, and the same
  `EXPLAIN` runs read-only on production.

## Caching

- **Everyone layer**: 30 s, `cache.app` (Redis), key = hash of SQL text + parameters + cursor. Used only when the
  viewer's fragments are empty and the settings are the defaults (above). Guests' Home HTML is not shared-cached (the
  page has the session's header); only the rows are. `hub_feed_new_count` and `hub_feed_new_items` never use it.
- **Beat**: 5 min per viewer (key includes the viewer id). Invalidated by a dismiss or stop.
- **Rails**: 5 min each. System cards are rows and need no cache.
- **Headers**: `hub_feed_new_count` sends `Cache-Control: private, no-store`. Fragments are `private, no-store` for
  signed-in viewers.
- **Settings**: read once per request (`GetFeedSettings`, memoized in a `ResetInterface` service for FrankenPHP worker
  mode).

## Feature flag (`HOME_FEED`) - removed 2026-12-09

The feed shipped dark behind `HOME_FEED` (admins first, every `hub_feed_*` route a 404 for everybody else) and went on
for everybody on 2026-12-09. Jan the same day: "you can remove the switch since it is online for everyone already
now". The flag, `HomeFeedFeature`, the Twig function `home_feed_visible()`, the old Home (`hub.html.twig` with the two
`RecentActivity` tabs) and its `hub.recent_*` / `hub.no_favorites` / `hub.not_logged` keys are gone; the component
stays for the Recent activity page (D15) and the profile. docs/features/feature_flags.md "Retired: `HOME_FEED`".

## Code: add, change

### Add

- **Entities and repositories:** `src/Entity/FeedEvent.php`, `src/Entity/FeedSettings.php`; repositories
  `FeedEventRepository`, `FeedSettingsRepository` (plain `readonly`, persist only).
- **`src/Value/`:** `FeedEventKind`, `FeedChip`, `FeedFinishesFrom`, `FeedCardKind` (the settings' switches),
  `FeedPieceBucket`, `FeedCursor`, `FeedFacts`, `FeedWeight`.
- **Events:** `src/Events/BadgeEarned.php`, `src/Events/PuzzleListedForSale.php`.
- **`src/Message/`:** `RecordResultInFeed`, `RefreshResultInFeed`, `RefreshFeedSystemCards`, `BackfillFeedEvents`,
  `PruneFeedEvents`, `ChangeFeedSetting`, `ResetFeedSettings`, `ShowFewerFeedCards`, `UndoShowFewerFeedCards`,
  `HideFeedPlayer`, `ShowFeedPlayer`, `DismissBeatenTime`, `StopShowingBeatenTimes`, `MarkFeedSeen`.
- **`src/MessageHandler/`:** the handlers in the write-path table + one per settings message.
- **`src/Services/HomeFeed/`:** `FeedFactsCalculator`, `FeedAssembler`, `FeedSettingsProvider`
  (memoized, `ResetInterface`), `FeedEveryoneLayerCache`.
- **`src/Query/`:**
  - `GetHomeFeedRows`, `GetHomeFeedPersonalRows`, `GetBeatYourTime`, `GetHomeFeedDayPhotos`,
    `GetHomeFeedSinceSummary`, `GetHomeFeedNewCount`, `GetHomeFeedDayCounts`, `GetFeedSettings`;
  - `GetHomeFeedRail`: the three cached rail blocks, reusing `GetCommunityPulse`, `GetPopularPuzzles` and the Events
    page's upcoming query;
  - a shared `PersonalBestSql` builder used by `PlayerMomentDetector` and `FeedFactsCalculator`.
- **`src/Results/HomeFeed/`:** `FeedRow`, `FeedPage`, and the card classes: `FinishCard`, `PuzzleGroupCard`,
  `MoreFinishesCard`, `BusyPlayerCard`, `AchievementCard`, `AchievementGroupCard`, `ListingCard`, `RoundResultsCard`,
  `BeatYourTimeCard`, `BeatYourTimeGroupCard`, `NewPuzzlesCard`, `EventsWeekendCard`, `DayNumbersCard`,
  `DiscoveryCard`, `GuestFollowingCard`, `SellerListingsCard`, `CaughtUpMarker`, `EarlierDayHeader`, `EndMarker`.
- **Controllers and form:** `src/Controller/HomeFeed/`, one controller per route in the endpoints table.
  `src/Form/FeedSettingsFormType.php`.
- **`src/ConsoleCommands/`:** `FeedBackfillConsoleCommand`, `FeedRefreshSystemCardsConsoleCommand`,
  `FeedPruneConsoleCommand`.
- **Twig extension:** `src/Twig/HomeFeedTwigExtension.php` (the `home_feed_*` helpers).
- **`templates/home_feed/`:**
  - pages and parts: `feed.html.twig` (Home with the feed), `_chips.html.twig`, `_since.html.twig`, `_cards.html.twig`
    (dispatch by card class);
  - one template per card under `cards/`;
  - `_card_menu.html.twig` (sheet on phones, dropdown on desktop), `_caught_up.html.twig`;
  - `_rail_left.html.twig`, `_rail_right.html.twig`;
  - `settings.html.twig` (the sheet page), `_settings_form.html.twig` (shared by the sheet, the offcanvas and the
    modal);
  - `_new_pill.html.twig`, `_toast.html.twig`.
- **`assets/controllers/home_feed_controller.js`:**
  - infinite scroll with an IntersectionObserver sentinel 1.5 screens ahead; on the web, "Show more" after 24 h;
  - in the apps, page recycling into placeholders;
  - the chip switch with the 300 ms rule, the tablist keys;
  - the settings-version check, "↑ N new" + the re-tap attribute, the seen beacon on leave;
  - Android overlay registration.
- **Styles:** `assets/styles/_home-feed.scss` (imported from `app.scss`; the theme `--cz-*` variables in the apps).
- **Migration:** `migrations/VersionXXXX.php`, generated with `doctrine:migrations:diff` against `sp_hf2_test_preview`,
  never the dev DB.

### Change

- **`src/Controller/HubController.php`:** renders the feed (`HomeFeedView::firstPage()`: `GetHomeFeedRows`,
  `FeedAssembler` and settings). The old Recent activity Home went with the flag (2026-12-09).
- **Badges:**
  - `src/Entity/Badge.php`: `EntityWithEvents` + `BadgeEarned` in `earn()` when announced.
  - `src/Message/RecalculateBadgesForPlayer.php` + its handler + `BadgeEvaluator`: the `announce` flag, passed through.
  - The bulk callers pass `false` (D-badge; enumerated at build).
- **`src/Entity/SellSwapListItem.php`:** `PuzzleListedForSale` on create (published) and on publishing again.
- **`src/Services/Community/PlayerMomentDetector.php`:** its personal-best SQL moves into the shared builder. The result
  is the same, and its tests are unchanged.
- **Config:** `config/packages/messenger.php` gets the routing of the new messages (`async`; backfill → `imports`).
  `config/services.php` gets the `homeFeed` parameter.
- **Native:**
  - `src/Services/Native/NativeSnapshotPolicy.php`: the `hub` reason.
  - `src/Services/Native/NativePathConfiguration.php`: `hub_feed_settings` as a modal with the default detent and no
    pull-to-refresh.
- **The You page's settings group (after #688):** the "Customize feed" row, gated.
- **Rule files:**
  - A new `.claude/rules/features/home-feed.md` with `paths:` for `src/**/HomeFeed/**`, `src/**/*Feed*`,
    `templates/home_feed/**`, `assets/**/home_feed*` and `docs/features/home-feed/**`, holding the as-built summary.
  - `CLAUDE.md`'s table gets one row.
  - `.claude/rules/queries.md` gets the feed in the canary rows where a rule needs a word.
  - `.claude/rules/translations.md` gets the neutral "faster than you" note.
- **Docs:** `docs/features/feature_flags.md` gets the `HOME_FEED` section (retired 2026-12-09). `docs/features/live-activity-feed.md` gets a
  line that Home's feed now uses "↑ N new" (decision 3 superseded for Home). `docs/TODO.md` gets the follow-ups: the
  "new achievement released" card, the M3 bottom sheet if the walk asks for it, and the re-tap check on both shells.
- **Tests:** listed below.

## Translations (all 6: en, cs, de, es, fr, ja - none may fall back to English)

New keys go under `home_feed.*`, drafted in English with Czech, German, Spanish, French and Japanese written alongside.
The words fixed in `.claude/rules/translations.md` are respected: never "rival", never "suspicious". **"Beat your time"
is rendered neutrally, as "was faster than you on …"**, never a word like "defeated" (Czech never "porazil"; "byl/a
rychlejší než ty"). This keeps the Track + community tone, and the note goes into translations.md.

| Group | Keys (English) |
|-------|----------------|
| Chips | `chips.all` All · `chips.following` Following · `chips.photos` Photos · `chips.records` Records (one label everywhere) · `chips.market` Market · `chips.events` Events · `chips.customize` Customize feed · `chips.label` Filter the feed · `skip` Skip the feed |
| Since | `since.line` Since %when%: · `since.followed_finishes` {1}1 finish from people you follow\|]1,Inf[%count% finishes from people you follow · `since.pbs` personal bests (plural) · `since.wishlist` puzzles from your wishlist for sale (plural) · `since.when.*` last night / this morning / yesterday / %days% days ago (the viewer's time zone) |
| Markers | `caught_up.title` You're all caught up · `caught_up.since_seen` You saw everything after this · `caught_up.day` You've seen everything from the last 24 hours · `earlier.title` Earlier · %day% · `earlier.summary` records / photos (plural) · `end.log` That's everything from the last 90 days · `end.following` Nothing older from the people you follow |
| Loading | `new_pill` {1}↑ 1 new\|]1,Inf[↑ %count% new · `loading` Loading more… · `show_more` Show more |
| Facts | `fact.pb` Personal best by %delta% · `fact.pb_first` First personal best on %pieces% · `fact.first_try` First try · `fact.rank` ICU `selectordinal` "%rank% of %of% on this puzzle" · `fact.puzzle_record` Puzzle record · `fact.own_best` Beat own time by %delta% · `fact.nth_result` ICU ordinal "%n%th puzzle" · `fact.pieces_milestone` %n% pieces placed · `fact.nth_of_brand` ordinal "%n%th %brand%" · `fact.first_of_pieces` First %pieces% ever · `fact.unboxed` Unboxed · `fact.relax` Relax · no time · `fact.finished_on` Finished %day% |
| Cards | `card.puzzle_group` {n} puzzlers finished %puzzle% · `card.puzzle_group_meta` %span% · fastest %time% · `card.more` %count% more finishes · `card.busy` %name% finished %count% puzzles %when% · `card.milestone` %name% reached %n% puzzles · `card.achievement` %name% earned %badge% · `card.achievement_group` %count% puzzlers earned achievements · `card.listing.*` For sale / For swap / To lend · On your wishlist · `card.round_results` Results of %round% at %event% · %count% results · `card.beat_your_time` %name% was faster than you on %puzzle% · `card.beat_your_time_meta` %time% vs your %yours% · `card.beat_your_time_more` %count% more people were faster than you this week · `card.new_puzzles` %count% new puzzles in the catalogue · `card.events_weekend` This weekend: %count% events · `card.events_live` Live now · `card.day_numbers` %date%: %puzzles% puzzles · %puzzlers% puzzlers · `card.day_numbers_caption` last 14 days · `discovery.*` (title, text, Turn on, No thanks per switch) |
| Menu | `menu.label` More actions · `menu.show_fewer` Show fewer like this · `menu.hide_player` Hide %name% from my feed · `menu.open_puzzle` Open the puzzle · `menu.open_listing` Open the listing · `menu.open_event` Open the event · `menu.share` Share · `menu.stop_beaten` Stop showing these · `toast.fewer.*` one per setting step ("You'll now see finishes from your country", …) · `toast.hidden` You won't see %name% in your feed · `toast.undo` Undo · `toast.customize` Customize feed · `beaten.dismiss` Dismiss · `beaten.ask` Stop showing these? · `beaten.stop` Stop showing · `beaten.keep` Keep · `beaten.off` Turned off |
| Settings | `settings.title` Customize feed (≤ 22 columns, `NativeTitlesTest`) · `settings.reset` Reset · `settings.done` Done · `settings.finishes_from` Finishes from · `settings.everyone` Everyone · `settings.my_country` My country · `settings.following` Following · `settings.show_in_all` Show in All · `settings.kind.*` (8 switches, the table above) · `settings.pieces` Piece counts · `settings.pieces.*` Under 500 / 500-999 / 1000-1499 / 1500+ · `settings.hidden_players` Hidden players · `settings.show_again` Show again · `settings.hidden_masked` Hidden Puzzler · `settings.no_country` Add your country to use this (link to the profile) |
| Rails | `rail.today` Today in the community · `rail.today_numbers` %puzzles% puzzles · %puzzlers% puzzlers · `rail.community` Community → · `rail.weekend` This weekend · `rail.trending` Trending puzzles |
| Guests | `guest.following` Sign in to see the people you follow · `guest.sign_in` Sign in |

The existing `hub.*` keys stay while the flag is off. `hub.recent_activity`, `hub.recent_favorites_activity`,
`hub.no_favorites` and `hub.not_logged` go when the flag is removed.

## Tests to add

- **Unit:**
  - `FeedFactsCalculatorTest`: rank/of with verification-needing and opted-out times, pairs vs solo, puzzle record with
    and without 10 solvers, PB = `PlayerMomentDetector`'s PB on the same data, own best, prev best, milestones, nth of
    brand, first of pieces, **relax**, weights.
  - `FeedAssemblerTest`: hour slices; the **hour budget** (≤ 2 best + ≤ 1 group or busy + exactly one "more" card; a singleton
    never gets a card of its own); following and own first; photos; busy player; earlier-day highlights cap with the
    photo pick; the split peak hour; the single marker (seen within 24 h vs not); relax never "fastest"; the **24 h card
    count of a replayed production-shaped day lands in 60-120**.
  - `FeedCursorTest` (round trip, garbage → first page), `FeedSettingsTest` (defaults, explicit-false vs missing,
    forward-only seen, the step down/undo, the dismissed list bound).
- **Queries:**
  - `GetBeatYourTimeTest`: the overtake rule; solo only; relax on either side never; opted-out on either side never;
    private actor; dismissed; the 3-a-day cap + the week card.
  - `FeedListingParityTest`.
  - `HomeFeedNewItemsTest`: count = cards with a warm everyone cache.
- **Handlers:**
  - `RecordResultInFeedHandlerTest`: one row; idempotent on a second message; the skips (imports, tracker-less,
    unfinished, relay, history entry > 7 days); a relax row.
  - `RefreshResultInFeedHandlerTest`: an edit recomputes **as of** the original time and never creates a row.
  - `RecordBadgeInFeedWhenEarnedTest`: the flood guard; **an unannounced earn writes nothing**; a re-dated badge is
    hidden at read time.
  - `RecordListingInFeedWhenListedTest`, `RecordRoundResultsInFeedWhenPublishedTest`.
  - `RefreshFeedSystemCardsHandlerTest`: upsert, approved only, not secret.
  - `BackfillFeedEventsHandlerTest`: a day twice = the same rows; facts as of the time equal the live path's; no badges.
  - `PruneFeedEventsHandlerTest`: 90 days for every kind.
  - Cascade tests: delete a result, badge or listing → the row goes.
- **The add flow:** saving a time through the add form's message queues `RecordResultInFeed` on the async transport
  (in-memory) and writes no `feed_event` row in the request. The existing add-form tests pass unchanged. The add
  handler's `RecalculateBadgesForPlayer` keeps `announce = true`.
- **Controllers:**
  - `HomeFeedControllerTest`: first page per chip, cursor pages, settings autosave 204/422, done 303 (apps / web),
    reset, show fewer / undo per card kind, hide / show player, dismiss + stop beaten, seen beacon forward-only.
  - `HomeFeedGateTest`.
  - `HubControllerTest`: flag off is unchanged, with a golden copy of today's Home markup.
  - `HomeFeedAchievementsTest`.
- **Guards:**
  - the canary rows above and `HomeFeedQueryBudgetTest`;
  - `NativeSnapshotPolicyTest`, `NativeTitlesTest`, `RefreshedPageRowIdsTest` (stable card ids), `NativeNoDeadTapsTest`;
  - `SecretPuzzleRouteCanaryTest`, `SolvingTimeReadersAreClassifiedTest`.
- **JS (node):** the controller's pure parts (cursor handling, pill counting and announcing once, beacon throttling, the
  300 ms rule, page recycling bookkeeping) in the existing node test setup.
- **Browser walk before merge.** Selenium of the dev stack or headless Chrome at 390 px through the iframe wrapper, with
  the iOS and Android user agents. Check:
  - first render without blip, infinite scroll, chips and sticky row, the sheet at iPhone SE height, the ⋯ sheet;
  - "↑ N new" against a time added meanwhile, Back from a result detail (copy kept, no jump), a settings change → list
    reloads;
  - desktop at 992 and 1280 px, 768 px;
  - all six locales at 320-1440 px;
  - first-page HTML size and server time.
- Locally only `bin/worktree phpunit <files>` and `bin/worktree phpstan`. The full suite runs in CI.

## Build order (inside the phase)

0. **Measure on production (read-only SQL):** the weight distribution over 7 days and the busiest hour. Replay 3 days
   through a prototype assembler. Pass: the criteria under "Card budget". Adjust the thresholds and record them.
1. `feed_event` + `feed_settings` entities, migration, values; `FeedFactsCalculator` with the shared PB builder.
2. Writers (events, the badge `announce` flag, handlers, routing) and the add-flow test; backfill, system cards and prune
   + commands.
3. Read model: queries, cache, assembler, cursor, the beat query; the gate (`HOME_FEED`); EXPLAIN on the synthetic
   150k log.
4. Templates + controller for the first page (web phone first), then the endpoints and `home_feed_controller.js`.
5. Settings sheet (apps modal, phone offcanvas, desktop modal) with autosave, the ⋯ menu actions, beat your time.
6. Desktop rails; apps polish (overlay on Android, the held block, the pill re-tap, page recycling).
7. Canaries, budget, translations ×6, docs (`phase-2-feed.md` "As built", rule file, flag doc, TODO).
8. Backfill on the preview DB (runtime per day recorded), browser walk, draft PR (crontab lines + the backfill command in
   its description).

## Rollout

1. Draft PR. It is web-visible, so it **waits for Jan's OK**; nobody merges for him. There is no Swift/Kotlin change, so
   no app build.
2. After the merge and deploy, Claude:
   - adds the two crontab lines on lily.srv;
   - runs `myspeedpuzzling:feed:backfill --days=1` at night and times it, then `--days=30` (idempotent; one message per
     day on `imports`);
   - checks the row counts and runs the read-only `EXPLAIN` on production.
3. The flag stays off for everyone but admins. Jan looks at Home as admin (web, iOS, Android).
4. Jan sets `HOME_FEED=1` on the box → everybody. The kill switch is `0` (the log keeps being written).
5. The flag is removed a few weeks later (above). *(Done: on 2026-12-09 and removed the same day - Jan's call.)*

## Risks

1. **The add flow.** The only new code in the add request is one async dispatch from a new `PuzzleSolved` handler, and a
   failure there would fail the save.
   - The handler has no reads and no branches, and a test pins that it only dispatches.
   - The async handler's failures retry on the transport and never touch the result.
   - The badge `announce` flag defaults to `true`, so the add handlers are not edited.
2. **Privacy through the cache.** A cached everyone layer could serve one viewer's personal view to another.
   - The cache is used only when the statement text carries no viewer-specific fragment and the settings are default.
   - The key is the statement text + parameters.
   - Canaries run with the cache on: warm it as a bystander, then read as the blocker (the `TimesBoardSnapshotSwitch`
     pattern).
3. **Facts that disagree with the leaderboard** ("3rd of 214" while the puzzle page says 4th).
   - The facts use the same rules (verification, opted-out, kinds), with tests against `PuzzleTimes`.
   - The card gives the rank "at the time", with the date on older cards.
4. **Floods:**
   - a drop or recalculation earning many achievements at once is handled by the `announce` flag, the read-time
     `earned_at` check and the ≤ 3/hour guard;
   - a seller listing 50 puzzles: the seller group card ("Kate listed 12 puzzles");
   - a backfilled history is handled by the 7-day skip;
   - everything else is held by the hour budget.
5. **Beat-your-time noise.**
   - Only overtakes count, only solo and timed, only in the last 7 days.
   - At most 3 a day, with the rest in one card.
   - Default off for players opted out of rankings, plus the switch and the dismiss.
6. **Class B interplay** (Back copy, morph, appended pages).
   - The held block is always held, and the settings version is outside it.
   - `NativePageRefreshScriptTest`-style checks and the browser walk on both user agents.
7. **Query cost.** One statement per layer, narrow rows, the denormalized filter columns and the 30-day scan bound.
   Plans are checked on the synthetic production-sized log and then read-only on production.
8. **Merge conflicts with phase 1b (#688).** It changes `templates/base.html.twig`, `HubControllerTest`, the
   translations, the You page and this project's README.
   - The feed lives in new files.
   - `hub.html.twig` and `HubControllerTest` get only additions.
   - Rebase on main after #688 merges; the Me → Settings row is added then.
9. **Two Homes while the flag exists** (maintenance). The old path is untouched and golden-tested, and the flag goes
   within weeks.
10. **Async backlog.** 1,238 extra messages a day on `async` (about 1 a minute) is negligible. The backfill runs on
    `imports` at night.

## Decisions

Decided 2026-12-09 by the product lead from Jan's decisions of 2026-12-08, CLAUDE.md, memory and the reviews. The rule
was to pick the platform-native, simpler and reversible option. **D** = the planner's open questions; the other labels
are review items.

**Scope and content**
- **D1 Scope.** Market listings and the in-feed beat card come into Phase 2, and the notification stays in Phase 3.
  *Why:* the phase brief puts both here, and the chips and switches need them (no dead controls). README Phase 3 is
  updated.
- **D2 "Someone beat your time".**
  - **Only overtakes.** The actor's new solo timed finish (last 7 days) is faster than the viewer's timed solo best, and
    the actor's previous solo best (`prev_best_seconds`) was none or slower. The viewer's best must also have been
    logged before that finish.
  - Solo only on both sides; **pairs and teams are left out in v1**.
  - Relax times on either side never count. Neither do opted-out players, on either side.
  - **The switch defaults to off for viewers opted out of rankings.** It stays listed, so they can turn it on.
  - At most 3 a day, then one "N more people were faster than you this week" card.
  - Computed by its own 7-day statement, counted in the budget.

  *Why:* "any faster time" floods slower puzzlers on popular puzzles. An overtake is the news, and comparisons should
  not reach people who opted out of them.
- **D3 Late-logged results.** 7 days. A card whose finish day differs from the logged day says "Finished Tuesday".
  *Why:* a week covers a weekend logged on Monday, and it matches the beat window. Older entries are history typed in,
  not news.
- **D4 Achievements.** Members only (the badges.md rule). The owner's own unrevealed tiers are hidden from the owner
  until revealed; others see them at once. *Why:* an existing rule, so no new policy; the reveal stays the owner's
  moment.
- **D-badge (blocker).**
  - `RecalculateBadgesForPlayer(announce)` is passed `false` by the bulk callers (drops, xp-backfill, merges, imports).
  - The read side hides a badge row whose `earned_at` has moved more than 1 h before `occurred_at`.
  - The backfill writes no badges.
  - No "new achievement released" card in v1 (TODO).

  *Why:* the add handlers cannot be edited, so the marker is an opt-out on the bulk paths. The read-time check covers
  any caller the opt-out misses.
- **D5 Retention.** Every kind is kept 90 days. *Why:* Jan said "pruning after about 90 days". Nothing in v1 reads older
  rows (comments and reactions live on the result, not on the feed row), and the backfill can recreate rows if a later
  phase needs more.
- **D11 Level-ups and "a year on MSP".** Out of v1. *Why:* there is no source event yet; they are Phase 3 moments.
- **D13 Captions.** Yes, the result's comment as a 2-line caption. *Why:* "the result is the post (gets a caption)"
  (Jan), and Recent activity shows it today.
- **D21 Pairs and teams.** They count as people in group cards (a pair = 2) and are ranked among pairs/teams. *Why:*
  like with like, the leaderboard's rule.
- **D22 New puzzles / Day in numbers.** Off by default, as in the mockup. Each appears **once** as a discovery card with
  Turn on / No thanks; either answer is stored as an explicit setting. *Why:* this keeps Jan's sheet and still lets
  players find the cards.
- **D-volume (blocker).**
  - The target is **60-120 cards per 24 h** for a default viewer.
  - It is enforced by the assembler's hour cap: at most 4 non-followed, non-rare cards an hour (≤ 2 best of everyone,
    ≤ 1 puzzle group or busy player, one "N more finishes"), and one achievement group per page. The worst case is
    about 133 and the expected is 80-110.
  - A first try alone is weight 0. Weights stay provisional until the build step 0 measurement on production
    (read-only) passes.

  *Why:* first tries are half of all results, so weights alone cannot reach the caught-up marker.
- **D-singletons (blocker).** Singletons never get a card. Every leftover of the hour goes into one "N more finishes"
  card (avatar stack, expands), and puzzle groups need ≥ 3. *Why:* this is Jan's rule that weak finishes get no card of
  their own.
- **D-relax.** Relax solves get rows and cards (photo, milestone, brand count). They get no rank, PB, own best or
  "fastest", and are never in "beat". *Why:* relax solves count as solves (relax-solves.md); Track + community, not
  speed-first.
- **D-earlier-photos.** Earlier days include the day's best 3 public photo finishes. *Why:* the proposal's earlier-day
  mock shows them, and photos are the best content from puzzlers who don't race the clock.
- **D-own.** The viewer's own finishes appear in All as their own cards, at the top of their hour, and are left out of
  the "Since" counts. *Why:* people look for their own post; counting yourself as news is noise.
- **D-guest-listings.** A guest's All shows no listings (no wishlist). Market shows all. *Why:* Jan's rule that only
  wishlist matches are in All.

**Controls**
- **D6 Last chip - reversed 2026-12-09.** Jan: "the filter should be saved per account so when I filter on feed just my
  favorites to remember it any time I come back". A chip tap saves `feed_settings.last_chip` (`ChangeFeedSetting`
  `chip`, 600 ms after the last tap, the stateless `home_feed` CSRF; not a Customize change - `settings_version`
  stays, so the apps' held list is not reloaded for it). Opening Home renders that chip on the server (no All first,
  no switch after load); an explicit `?chip=` wins for the visit (a tapped widget's only until the next pick: mobile-apps/widget.md "The
  tap's chip"); the chip links carry `?chip=` (All too). Guests:
  always All. In the apps the held block keeps the visit's chip through the morph; no overlay is registered for a
  chip, so Android Back on the tab root leaves as before. "↑ N new" and the markers work per chip as on a switch ("Since"
  and "Nothing new" are the All chip's). Before: not remembered, every launch on All (Jan's earlier "opens on All").
- **D7 "Show fewer like this".** It moves one **visible** Customize setting one step (the card → setting table),
  with Undo in the toast. It is on every card except own and followed finishes, where only Hide changes anything, Market
  listings and the beat card. There is no hidden 50 % sampling level. *Why:* the player can always see and undo what
  changed; simpler than three invisible levels. → **For Jan** ("on every card").
- **D8 Hide a player.** A mute in the feed only (all chips), not a block, undone in Customize. The label is "Hide %name%
  from my feed". On pair/team cards it applies to the tracker; group cards have no Hide. *Why:* a block is a safety
  tool with site-wide effects, and the feed needs a light lever. There are no "posts".
- **D9 Days.** Earlier days, "this evening" and the "Since" words use the viewer's time zone. Global cards use UTC days
  and are labelled with the date ("Tuesday 8 December"), never "Yesterday". *Why:* a date can't be wrong in any zone.
- **D10 Live standings.** A "Live now · <event> · Standings →" line on the weekend card. *Why:* small, and it reuses the
  public standings page. An embedded card is toolkit-v2 work.
- **D12 Android Customize sheet.** The server's modal route now. An M3 bottom sheet only if the walk shows the
  full-screen modal feels heavy, and then only in the batched app build (TODO). *Why:* no app build for a web phase.
- **D14 Guests.** The Everyone feed. ⚙ is hidden. Following shows a sign-in card in the list (not a navigation). No
  "Since", seen mark or beat card. *Why:* a guest never meets a dead control.
- **D15 Recent activity page.** Unchanged now, and kept when the flag is removed. *Why:* it is the full results table,
  a different job from Home's highlights.
- **D16 Who sees it first.** Admins only. *Why:* Jan looks first, as with `PUZZLED_2026`, and it is reversible.
- **D18 Piece buckets.** Under 500 · 500-999 · 1000-1499 · 1500+. *Why:* every count belongs to exactly one bucket.
- **D19 Endless** - *replaced 2026-12-09 (Jan: an "endless feed like Instagram/Facebook"; "going to the end does not
  load more"): the web scrolls by itself through the 24 hours and a week of earlier days
  (`HomeFeedReader::ENDLESS_EARLIER_DAYS` = 7), then each next page waits for "Show more" so the footer can be reached;
  "Show more" is otherwise only the retry of a page that failed and the no-JS link. The apps stay endless to the log's
  end.* As first decided: the apps are endless, with old pages recycled into same-height placeholders. The web scrolls
  infinitely through the first 24 h, then shows "Show more" buttons per earlier day so the footer can be reached, plus
  a "Skip the feed" link and the footer's key links in the desktop left rail. There is no cap and no "see the Recent
  activity page" end. *Why:* "endless" (Jan). Infinite scroll that hides the footer is a known web accessibility trap,
  and a results table is a weak end. → **For Jan** (the web deviates from the brief's "infinite scroll for web" after
  24 h).
- **D20 Seen mark.** Sent after the top was 2 s in view (and on leaving when the top moved), forward only. The "Since"
  line is frozen for the visit (the apps' held block keeps it through Back and the morph); a reload - and on the web a
  Back, which reloads - is a new visit ("Nothing new since your last visit", 2026-12-09). *Why:* the apps' kept copy must
  not lose the line or shift the held list; a refresh with nothing new says so (Jan).
- **D-merge.** "You were here" and "You're all caught up" become one marker. When `seen_until` is within 24 h, it sits
  there; otherwise it sits at 24 h. *Why:* two markers a few cards apart repeat each other (Instagram shows one). → **For
  Jan** ("caught up after 24 h").
- **D-since-links.** Each part of the "Since" line links to its chip. *Why:* cheap, and it answers "show me those".
- **D-customize-entry.** Customize is reachable from ⚙, the desktop left list, and Me → Settings (one gated row on the
  You page, added on the rebase onto #688). *Why:* the proposal says so, and settings are where people look.
- **D-beat (dismiss).** Since 2026-12-09 the actions sit in the card's ⋯ like every card's (Jan: no card carries its own
  button): "Hide this card" is the dismiss below, "Stop showing these cards" switches them off at once (with Undo).
  - Dismiss always removes the card (`dismissed_beaten`).
  - Its place then asks inline: "Stop showing these? [Stop showing] [Keep]". Keep = only this one. Stop showing = the
    Customize switch off, with Undo.
  - The same on every platform, with no `confirm()` and no native alert.

  *Why:* Cancel/OK cannot say "hide this one" vs "stop all". Browser confirm shows "myspeedpuzzling.com says…". An
  inline row is the feed convention (Instagram's "Post hidden"), and one code path needs no unproven
  `data-native-confirm-button`.

**Design**
- **D-design 1 Title.** No visible title on Home in the apps or on the web. The hidden `<h1>` stays, and the v5 bar
  (logo, search, messages, bell, ☰) is kept. *Why:* the logo already says where you are; Jan moved the greeting off the
  first screen (2026-10-02); the chips and first cards get the space (Instagram). The plan no longer claims a shell
  large title.
- **D-design 2 Customize controls.** An `<h1>` "Customize feed", Reset as a text button, and one primary Done. There is
  no web Cancel: iOS ✕ and Android Back are the shell's. Done → 303 `/refresh_historical_location`. *Why:* the
  `players/scope` precedent and native-chrome.md v5; a third close button is confusing.
- **D-design 3 Saving.** Each switch saves on change. Closing (✕, swipe, Back, Done) never loses anything. Home compares
  a settings version outside the held block and reloads the list once when it changed. *Why:* iOS Settings and M3
  sheets save on change, and it removes the "discard on swipe" trap.
- **D-design 4 Chip state on the class B morph.** The chips, the "Since" line and the list form one block, always
  held. New rows come only through the pill. *Why:* the chips and the list can never disagree, and nothing appears by
  itself.
- **D-design 5 iOS sheet height.** The default large detent, not medium. *Why:* a long form with a list; medium is for
  short tasks (HIG).
- **D-design 6 Desktop Customize.** The site modal (`modal-frame` with an explicit `action:`), not a dropdown popover.
  Phone web uses a bottom offcanvas with the frame, breaking out to `_top` on a full POST. *Why:* a dropdown loses edits
  on an outside click and has no focus trap.
- **D-design 7 Sticky.** The chips are sticky (apps `top: 0`, web under `--header-height`). The pill floats under them.
  The z-order is listed above. *Why:* changing the chip deep in an endless feed must not need a scroll to the top.
- **D-design 8 Chip switch.** Selected at once; the old list stays and dims only after 300 ms; then swapped without
  animation and scrolled to under the chips. *Why:* no blips, the same 300 ms rule as infinite scroll.
- **D-design 9 Tab re-tap.** While the pill shows, it carries `data-native-tab-retap`, so a re-tap loads the new cards
  and scrolls up. Otherwise a re-tap scrolls up. *Why:* the feed-app convention, and the existing F11 hook makes it
  server-only.
- **D-design 10 Contrast.** Superseded 2026-12-09 (Jan: "stick to primary"): the site's primary coral and its tint
  only, no darkened reds. Selected states = the tint + a primary edge/icon with dark text; links coral (the site's link
  colour); "↑ N new" is the site's `btn btn-primary btn-sm rounded-pill btn-shadow`. Meaning is never carried by colour
  alone. *Why:* one palette across the site; WCAG AA for text.
- **D-design 11 ARIA.** One tablist pattern for the chips everywhere; `role=feed` with focusable articles, `aria-busy`
  and Page Up/Down; the pill announces once; toasts are `role=status`, last ≥ 10 s and are keyboard-reachable.
- **D-design 12 Tap areas.** One stretched link, with secondary controls above it; `<details>` expanders; a scroll-snap
  photo strip that never triggers the card; 44 pt / 48 dp; `NativeNoDeadTapsTest`.
- **D-design 13 ⋯ menu.** A bottom sheet on phones (apps + phone web), a dropdown on desktop, with items per card kind
  (the table). Since 2026-12-24 the site's list behind ⋯ (DESIGN.md "The List Rule"), from 576 px beside its button. *Why:* a dropdown in the last card opens under the floating tab bar.
- **D-design 14 Overflow.** Names on one line, puzzle names on two, the fact line never cut, "Since" parts wrap as
  segments, chips never wrap; ICU `selectordinal` and `plain_number`.
- **D-design 15 Rails and widths.** The right rail is sticky only when it fits, with max-height + overflow. 768-991 px
  uses the phone layout with the feed capped at 640 px and centred. The apps use the phone layout at every width.
- **D-design 16 Small items.**
  - A fixed-height skeleton below the fold.
  - The M3 state layer on tappable Android cards.
  - Static medallion images.
  - One "Records" label.
  - No "New puzzles" filter entry (it is a switch).
  - Dark mode does not apply.

**Data and performance**
- **D-filters.** Denormalize `participant_ids uuid[]` (GIN), `actor_country` and `competition_id`. Filtered chips and
  the beat query scan at most 30 days back. *Why:* the Following chip with 3 follows would otherwise walk weeks of rows.
- **D-cache.** `hub_feed_new_count` and `hub_feed_new_items` are both live, never through the 30 s everyone cache, and a
  test pins count = cards. *Why:* the pill must never promise cards the tap does not bring.
- **D-pages.** Pages are whole hours with up to 400 rows, rendering ≤ 25 cards. The first 24 h is about 4-5 pages, then
  one page per earlier day. *Why:* this fixes the old "150 rows × 12 pages = 3 days" arithmetic.
- **D-explain.** Plans are checked on a synthetic production-sized log on the preview DB before merge, and read-only on
  production after the deploy, before the flag goes on. Never the sandbox. *Why:* sandbox data is made up.
- **D17 Backfill.** Claude runs it on production after the deploy, at night: `--days=1` timed first, then 30. It is
  per-row through the same calculator (about 6k statements per day message) on `imports`. *Why:* it only adds rows to a
  new table, is idempotent, and is what Jan asked for ("a 30-day backfill at launch"). Using the same calculator means
  live and backfilled facts can never disagree.
- **D-budget.** Counted honestly: the personal layer is 1 statement (reveals + wishlist), beat 1, day photos 1, since 1.
  `RefreshResultInFeed` recomputes facts as of the original `tracked_at`. Puzzle merges keep the old facts (written
  down). *Why:* the reviews.
- **D-ttfb.** First page ≤ 25 cards, ≤ 250 ms server time p50 warm, ≤ 150 KB of feed HTML, measured and recorded.
- **D-listing.** Listing cards show the seller exactly as the marketplace does (name + country flag, **never a city**),
  through the marketplace's own visibility fragment (a parity test). Two exclusions apply in the feed only:
  - **Sellers who are private to the viewer are left out**, while the marketplace keeps listing them as it does today.
  - **Marketplace-banned sellers are left out.** A ban only stops new listings (`AddPuzzleToSellSwapListHandler`), and
    the feed should not promote the old ones. This is moderation, not a privacy call. → **For Jan** (privacy: the safest
  default; showing them like the marketplace does would add no new exposure, but pushes them into other people's Home).

### For Jan

Each is built with the default named here, and each is a one-line change if Jan wants it the other way.

1. **D19, web after 24 h:** "Show more" buttons instead of automatic loading, so the footer can be reached. The apps
   stay fully endless. This deviates from the brief's "infinite scroll for web". *Answered 2026-12-09: endless through
   a week of earlier days, then "Show more" (D19).*
2. **D-listing, private sellers:** left out of other people's feeds. The marketplace keeps showing them, unchanged.
   Turning them on would follow the marketplace exactly.
3. **D7, "Show fewer like this":** Jan said "on every card". It is left out where it can change nothing:
   - own finishes;
   - followed players' finishes, where Hide is the lever;
   - listings under the Market chip;
   - the beat card, which has its own Stop.

   Adding it there means choosing what it does (for example, on a followed finish = Hide).
4. **D-merge, one marker:** Jan said a "caught up" marker "after 24 h". For a player who was here within the last 24 h,
   the single marker sits where they left off ("You saw everything after this"), not at the 24 h line. Two markers is
   the alternative.

Worth a glance, though decided:
- **D2:** "beat your time" counts only overtakes, and it defaults to off for players who opted out of rankings.
- **D5:** every kind is pruned at 90 days. Jan's words were "pruning after about 90 days"; the README's "records kept
  longer" is dropped.

## Big moments

*(2026-12-23.)* A finish that is **the fastest time on a puzzle** (at least 10 solvers) or **a personal best** is a card
of its own shape, `home_feed/cards/_moment.html.twig`; every other finish is a [row](#rows) or, with photos, the compact
card.

- **Which:** `FeedAssembler::momentOf()` → `FeedCard::$moment` (`FeedMoment`). Never for a relax solve, a result with
  photos (its photo is the picture), a result inside a group, or a viewer who turned Records off. A record that is a
  personal best too is a record; the personal best becomes a fact. Order and grouping do not change.
- **The picture beside the words** *(reworked 2026-12-24 after Jan's review: the card with the picture on top took too
  much space and its light lay under the text)*: from 576 px up the picture fits 216 × 168 px and every word stands
  beside it, the times on the right. On a phone the headline goes first, then the picture (a wide one fits 148 × 140,
  others 116 × 140, below 360 px 96 × 128) with the puzzle, the people and the times beside it, and the facts, comment,
  event and footer under both. The place is kept in the picture's own shape (`--hf-moment-ratio`), nothing moves when it
  arrives.
- **Without a picture** (the puzzle has none, or it is still a secret): the same words on a low card.
- **Its own light:** the same file once more behind the picture, blurred. Both `<img>` carry the same `src`, `srcset`,
  `sizes` and `loading`, so the browser asks once. The light has a layer of its own that ends at the card's edge and
  fades out before the words beside and under the picture (`picture-light-inside` in `_mixins.scss`), never under one;
  the card does not clip, its ⋯ dropdown opens over the next one. The puzzle page's box has the same light
  (`picture-light` in `_mixins.scss`).
- **Words:** the headline says what it is, the facts say the numbers behind it ("#1 of 2,000", "1:40 faster than the old
  record" from `record_previous`; a row written before that fact exists just leaves it out). Nothing is said twice and
  nothing is lost: a milestone is one more fact here. The puzzle's brand stands behind them (2026-12-28: the card has the
  room, and people find puzzles here), unless a fact has named it ("Ravensburger #50").
- **"You 00:40:00"** (`_own_time.html.twig`): the viewer's own best as a pill by the time. Never for a guest, never on
  an own finish.
- **Loading:** on Home's first page a big card among the first two loads its picture at once, the first big one with
  `fetchpriority="high"`; everything else is lazy.

## Rows

*(2026-12-23, replaces the compact card for a finish without photos.)* `home_feed/cards/_row.html.twig`, class
`hf-card-row`.

- **A quiet row on the white page:** no card, a hairline between two rows. Left the puzzle's picture in its own shape
  within 64 px (a grey box with a piece when there is none); in the middle **the puzzle's name first**, then who and the
  pieces, a milestone, the pills and facts; right the time, the viewer's own, "15 min ⋯". Under it, from the text's
  edge, what every finish has: comment, event, footer.
- **Left out:** the brand, and on others' finishes an ordinary place ("#90 of 2,000") - the puzzle page says both. A place among
  the first three of at least ten stays. **On the viewer's own finish, a pair's or team's too, the place stands** (from three
  people on, as on a card with photos; not on a row with several times of one puzzle, it has no facts): 2026-12-28, it is what
  one looks for on one's own result.
- **Below 360 px** the time, the own time and "15 min ⋯" go under the text.
- **Other kinds** (photos, groups, listings, "faster than you", questions, round results) keep their card from 460 px.
  Below it the page is white from edge to edge (the grey band is gone) and they are blocks between two hairlines.
- **"Today"** stands above the list on the All chip, with the community's numbers (`home_feed_rail_today()`, one entry
  cached for everybody). Not inside the list: "↑ N new" puts cards at its very top. The chip is on `#home-feed`
  (`data-hf-chip`, kept by the script); from 1200 px the right rail has the numbers, so only the word stands there.

## As built

**Flag removed (2026-12-09).** The feed is on for everybody; `HOME_FEED`, `HomeFeedFeature` and
`home_feed_visible()` are gone and `hub` always renders `home_feed/feed.html.twig`. The old Home (`hub.html.twig`,
the Recent activity + Favorites tabs, `RecentActivity`'s `favoritesOnly` mode) and the keys `hub.recent_activity`,
`hub.recent_favorites_activity`, `hub.no_favorites`, `hub.not_logged` went with it. Every `hub_feed_*` route keeps only
its own rules - a guest gets the reads (`hub_feed_page`, `_new_count`, `_new_items`, `_group`) and the seen beacon (a
no-op without a viewer), the sign-in page for Customize, a 404 for every personal action; `HomeFeedGateTest` pins it per
route. `HOME_FEED_GUEST_CACHE` stays. The Recent activity page stays (D15).

**Ordering (2026-12-09):** the All chip's 24 hours were planned ("Balanced"), then the same evening shown most recent
first with sessions and one puzzle's finishes grouped - `ranking.md`. The weight re-tune ("beat own time by ≥ 10 %" = weight 1) and the
`first_result` fact are part of it.

Built 2026-12-09 on branch `home-feed-p2-feed` (commits "Home feed: …"). The rule file
`.claude/rules/features/home-feed.md` is the short as-built summary.

**Data and writers.**
- `feed_event` + `feed_settings` (`Version20261209012738`, generated by `doctrine:migrations:diff` against a scratch
  database) with three hand-added indexes: `custom_feed_event_participants` (GIN on the jsonb `participant_ids`),
  `custom_feed_event_competition`, `custom_feed_event_big` (docs/database-indexes.md, mirrored in tests/bootstrap.php).
- `participant_ids` is **jsonb, not `uuid[]`**: Doctrine has no `uuid[]` type in this app. Overlap is one
  `participant_ids @> '["<uuid>"]'` per id (a BitmapOr over the GIN index) - `?|` cannot be used because DBAL reads `?`
  as a positional parameter.
- Writers as planned for results (live, edit refresh, backfill through one `FeedFactsCalculator`), listings
  (`PuzzleListedForSale`, recorded by `SellSwapListItem` on create and on publishing again; one row per listing ever)
  and round results (`OfficialRoundResultsPublished`, facts: the number of finished results of the round).
- **Not built:** achievement rows (`BadgeEarned` + the `announce` flag on `RecalculateBadgesForPlayer`), the system
  cards (new puzzles, events this weekend, day in numbers) and their cron, discovery cards. Their Customize switches are
  not shown (no dead controls). All in docs/TODO.md "Home feed".
- Deviations: a result of a **secret puzzle gets a row** and is filtered when read (`PuzzleSecrecy`), so it appears once
  the puzzle is revealed; **"first of a piece count"** needs 10 earlier results (a newcomer's first puzzles are each the
  first of something); the badge flood guard does not exist yet (no badge rows).

**Read side.**
- `GetHomeFeedRows` is one keyset statement for every chip and both layers (the "personal layer" - own rows of a private
  viewer, revealed private players, wishlist matches - lives in the same statement through `PrivateProfileAccess` and an
  `EXISTS` on `wish_list_item`). Earlier days read with `highlightsOnly` (weight ≥ 2, a photo, a listing or round, own or
  followed) instead of a separate day-photos statement - removed 2026-12-09: an earlier day is read whole through
  `candidates()` like the 24 hours. `GetBeatYourTime`, `GetFeedSettings`, `GetFeedHiddenPlayers` and
  `sinceSummary()` (one statement with three `FILTER` counts) complete it.
- **The everyone layer, partly cached:** a guest's rows (no viewer, default settings) are kept 30 s by
  `HomeFeedGuestCache` (`HOME_FEED_GUEST_CACHE`, off in tests), keyed by the statement, its parameters and the
  30-second window, together with their read mark. A signed-in viewer's rows are read live (blocks, allow lists, own
  rows and follows are in the statement). **Not built:** the beat query's 5-minute cache.
- `FeedAssembler`: the hour budget as planned; the busy player is grouped **within the hour** (not 6 hours); hours are
  UTC hours, labelled in the viewer's zone; earlier days in the viewer's zone (`HomeFeedReader::zoneOf()`).
- The "Since" line says "Since your last visit:" (no "last night / this morning" words yet). The seen beacon moves the
  mark forward on every leave (no 5-minute throttle yet).

**"↑ N new" (review 2026-12-09):** counted by insertion, not by moment: the top cursor carries a uuid7 read mark made
just before the rows were read (`GetHomeFeedRows::pageRead()`), and the count is `fe.id > mark` over the last 24 hours,
at most 100 ("99+"). A row the async worker writes late with an older moment still counts. The seen beacon keeps the
cursor's moment (the newest row).

**The caught-up marker (review 2026-12-09):** placed once - `FeedPage::$markerSettled` turns the next pages' `seen` into
`done`; a next page whose first card is at or under the mark gets it on top; when every row of the day was newer than
the mark it closes the day. Never a second one.

**Statement budget (`HomeFeedActionsTest`, upper bounds):** guest Home ≤ 2 when the rail's numbers are cached; signed-in
Home ≤ 14 (today's signed-in Home + settings, rows, beat, since); a next page ≤ 4; the "↑ N new" poll ≤ 4 (profile,
remember-me check, settings, count).

**Per platform.**
- Apps: `#home-feed` is the held block (`data-live-ignore`, `data-msp-refresh-hold`); `NativeSnapshotPolicy` says so for
  `hub`. Customize is `NativePathConfiguration::FEED_SETTINGS_ROUTES` (modal at the default detent, no pull-to-refresh;
  bundled configurations regenerated - no app build needed). Done answers `/refresh_historical_location`.
  **Not built:** Android Back to All (overlay bridge), page recycling, the pill as the Home tab's re-tap target
  (`NativeContractTest` keeps `data-native-tab-retap` on the You page alone), the settings-version check after a
  swiped-away sheet.
- Web: Customize opens in the site modal on phones too (not a bottom offcanvas); no-JS saves only Reset, Done and Show again.

**Tests:** `HomeFeedGateTest`, `HomeFeedCanaryTest` (blocked, private incl. a private viewer's own cards unmasked,
needs verification, the Hidden players list, photos shown only while the result shows them and never with "Finish
photos" off, listings reserved / banned / private seller / own, a draft event's round), `HomeFeedActionsTest`
(+ budget), `HomeFeedWritersTest` (the add flow only queues, idempotence, backfill = live facts, prune),
`FeedAssemblerTest`, `FeedCursorTest`; the coverage guards list the new readers with reasons. Not written: JS (node)
tests of the controller, a parity test against `GetMarketplaceListings`, a `PlayerMomentDetector` parity test for the
personal best.

**Fixed in review (2026-12-09):** the Photos chip asked "may the viewer see photos" without asking for a photo; a
private viewer's own cards were masked for her; "↑ N new" put a second "N more finishes" of the same hour on top (it
now reloads the list from the top on the chip); the desktop rail's chips were outside the controller (full page loads);
the desktop ⋯ dropdown did not close on an outside click; plural messages crashed on a count of 0 (`[0,Inf[`); the
earlier-day header counted the highlights slice as "finishes" (now records and photos only).

**Fixed in the second review (2026-12-09):** bulk "Mark as solved" backlogs and imports queue no feed message
(`PuzzleSolved::$newsworthy`) and get no row (live and backfill); an edit that makes a result unfinished or a relay leg
removes its row, and the read filter checks both; event tags and round cards link editions with their series
(`edition_detail`, `edition_round_results`), series picks to the series, and never without a slug; no round row
without a finished result; a tie with the record is no puzzle record; the beat card's 500 (missing `ratio`), its feed
mutes and relay legs; the "Since" counts cut to listings and followed people before the joins; the feed settings row is
created race-free; the JS keeps top, chip and seen in fields mirrored onto the held `#home-feed` (the apps' morph never
resets them), and only the latest chip reload writes the list. UI: the ⋯ sheet above its backdrop (offcanvas layer), the
desktop dropdown clickable (the site's `header` backdrop-filter made a stacking context that put the stretched link over
⋯ - `.hf-card-head` turns it off), compact times ("12 min", `FeedTimeWords`), compact deltas ("15 s", "1:28"), a
context line on finish cards (You / Following / Pair / country), the time under the puzzle below 400 px, tonal pill and
piece-bucket chips, entry cards in the feed's column, Customize at the default modal width (a sheet on phones). The
Records chip no longer takes "beat own time" alone.

**Not built (second review):** the right rail's "This weekend" and "Trending puzzles" (the "Discover" card was removed),
the round card's podium, a visual check of the finish photo strip (the preview has no photo files). In docs/TODO.md.

**Not measured yet:** build step 0 on production (weights, the 60-120 cards a day), `EXPLAIN` on a synthetic 150k-row
log (the production `EXPLAIN` at 32.7k rows is in "Follow-ups 2026-12-09"), the backfill's runtime per day on production (on the preview's fixture-sized log a day takes well under a second).

**Follow-ups 2026-12-09 (Jan on production, straight to main).**
- **Sideways scrollbar under "Recent activity":** the desktop left list. `.hf-chips-scroll`'s focus-ring room
  (`margin: -2px; padding: 2px`) carried into the vertical list made it 202 px in the 200 px rail, whose `overflow: auto`
  then showed a horizontal bar with "always show scroll bars". The vertical list drops the room (inset focus ring), the
  rail scrolls up and down only (`overflow: hidden auto`). "Recent activity" is the rail's link to the old page, not a
  heading. No other sideways overflow at 320/390/1280/1440 (the chip row scrolls in its own box, bar hidden).
- **"Nothing new since your last visit"** and the caught-up rule: see "Since you were here" above.
- **Colours:** primary + its tint only (D-design 10). The fact pills keep their colours until the site-wide badge rework
  replaces them (`$hf-fact-strong-*`).
- **Standard components:** the pill is `btn btn-primary btn-sm rounded-pill btn-shadow` (a 44/48 hit area around it); the
  piece buckets are the site's `btn-check` + `btn-outline-secondary` toggles (chosen: tint + primary check).
- **Links:** to another page ("Results ›") the shared `_show_all.html.twig`; what opens in place is `.hf-link-more` (primary,
  semi-bold, a chevron that turns, underline on hover/focus, 44 px, 48 in the apps).
- **Cards:** the site's white card (card border + `$box-shadow-sm`, as the Community and player cards).
- **Group cards:** a busy player's "Finished 3 puzzles" is a secondary line (regular, muted) under the name; covers are
  52 px squares with a gap, rounded, a hairline edge, a "+N" on the 4th when there are more (it opens the list). Expanded
  rows carry the puzzle's 44 px picture, its name, a muted "who · pieces" line and the time; a player's several finishes
  in "N more" are one block (`FeedCard::byPlayer()`, the latest player first; a pair/team or a masked finish is its own
  row), and the header says "12 puzzlers · 08:00-09:00 · fastest …". The beat card's "Was faster than you on …" and a
  milestone line are no longer stronger than the name.
- **Customize feed modal:** Reset / Done in the site modal's fixed `.modal-footer` (only the body scrolls; nothing below
  the footer); the page form (apps, no script) keeps them last.
- **Production EXPLAIN (ANALYZE, BUFFERS), read-only, warm, 2026-12-09** (32.7k finish rows), two signed-in viewers (32
  and 103 follows), seen mark 12 h and ~7 days, read mark fresh and 24 h stale: All first page 5.5-17.6 ms, Following
  8.1-28.5 ms, Market 0.5-1.9 ms, "↑ N new" 0.1-2.7 ms, "Since" 1.4-7.1 ms, beat cards 16-44 ms (the slowest: a viewer of
  50 popular puzzles hashes their 27.5k times; the heaviest solvers, 1-2k puzzles, take ~20 ms). Planning 2-14 ms. All
  under the 50 ms line - no index added.

**Follow-ups 2026-12-09, round 2 (production bugs).**
- **Home panned sideways on Jan's iPhone** (a vertical swipe moved the page in both axes). Neither Chromium nor WebKit
  (iPhone 15 emulation) shows any page overflow at 375/390/393 px; the only boxes past the viewport are the Puzzled entry
  card's animated blobs (clipped by its `overflow: hidden`, but animated with `will-change: transform` - the kind iOS can
  still count) and the chip row's own chips. The fixes: the entry card's wrapper gets `contain: paint`, the photo strip
  `overscroll-behavior-x: contain` (the chip row had it), and Home's page wrapper `.hf-page` clips sideways
  (`overflow-x: clip` over the container's padding: no scroll container, so the sticky chips and rails still stick, and
  the chips bar keeps its full-bleed edges). Needs a check on a real iPhone.
- **"Nothing new since your last visit"** is a status box now (success tint, 1.25 rem check, body text, "Last visit
  13:02" beside it on a wide feed and under it on a phone; 47 px on desktop, 61 px on a phone), the full feed width.

**Follow-ups 2026-12-09, round 3 ("it should be compact").** Jan: the old Recent activity list was loved because the
fresh data showed at once; the feed had "too much whitespace everywhere".
- **One rhythm:** 8 px between cards, 12 px inside, 2-6 px between a card's lines; markers and the earlier-day header
  half as tall; the web's list ends like other pages (the 5 rem tab-bar room only in the apps: the page end is now the
  Community page's 81 px, it was ~170-300 px).
- **Finish, listing and beat cards are compact rows** (`.hf-row-card`): the puzzle's 64 px picture on the left, then the
  name line (22 px avatar, why, when, ⋯ hanging into the padding), the puzzle with the time (or price) right-aligned on
  the same line - .9375 rem semi-bold tabular figures, never a big centred number -, the pieces/brand line, the pills and
  facts. Big photos only when the result has them, under the row. A country alone in the name line hides on phones.
  The narrow-phone rule that put the time on its own row is gone.
- **Beat card:** both times in normal weight, the difference the one stronger bit ("3:20 faster"); its actions moved
  into ⋯ (D-beat).
- **Same puzzle several times** (`FeedCard::byPuzzle()`, one player's rows): one cover with "×4" in the strip, one row
  with every time (best first and stronger, each linking to its result). `FeedCard::peopleIn()` counts a solo player
  once, so one player's repeats never read "4 puzzlers".
- **Group headers:** "🕐 12:00–13:00" and "⏱ fastest 4:39" (compact time) are separate parts that never break inside.
- **Desktop:** the selected chip in the left column has no edge bar (tint + primary icon); "Today in the community" is
  two stat tiles (puzzles finished, puzzlers) and the pieces placed, all from the one cached pulse statement.
- **Cards in the first 844 px at 390 px** (a typical All feed, measured from the chips): **2-3 before, 5 after** (from
  the page top with the header and the Puzzled card: 2 → 3; 320 px: 2 → 4). Finish card 227 → 126 px at 390, 194 →
  137 px at 1280; beat 252 → 118; listing 276 → 141.

**Follow-ups 2026-12-09, round 4 (iPhone Safari).**
- **The chip row could be dragged up, down and diagonally:** it scrolled on both axes (`overflow-x: auto` makes Y
  `auto` too) and the chips' 44/48 px hit areas (`::after`, 7-8 px above and below) made it 42 px of content in a 38 px
  box - iOS let it scroll vertically. The row now holds those hit areas in its own padding (no vertical overflow:
  50 = 50 px), closes Y (`overflow-y: hidden`), keeps overscroll to itself on both axes and passes page scroll through
  (`touch-action: pan-x pan-y`). The photo strip the same.
- **The chips bar "jumped":** it was already plain CSS sticky (no script moves it) at `--header-height`, as the puzzle
  page's compact bar; in Chromium and WebKit emulation it held still frame by frame before and after. What moved on the
  iPhone was the row inside it (above) and the bar's backdrop blur (re-composited on every scroll frame); the bar is now a
  solid white sticky bar tucked 1 px under the header (no hairline gap from a rounded `--header-height`). Measured
  frame by frame while scrolling: bar top − header bottom = −1 px in every frame (web 390, WebKit iPhone), 0 in the apps.
- **Sharper images:** the 64 px row thumbnails get `srcset` with `puzzle_medium` for 2x/3x (`lazy_puzzle_image(…,
  hiDpiFilter:)`; 27 KB instead of 10 KB on a phone); finish photos `srcset` `puzzle_medium` 400w / `puzzle_large`
  1200w with `sizes` (a full-width photo on a 3x phone needs ~1080 px; the 400 px preset alone was blurry). No new
  preset. 40/48 px thumbnails stay `puzzle_small` (≤ 144 device px).

**Follow-ups 2026-12-09, round 5 (the Puzzled card under the chips bar).**
- **Cause:** 78d489f00 fixed the phone-web chips bar under the header from the first paint, while its slot sits below the
  entry cards (the Puzzled card, Getting started). At rest the fixed bar covered the card above its slot (43 px of it at
  390 px) and the slot's reserved 68 px stood empty under the card (the first card 133 px below the bar). In the apps the
  new slot wrapper was the sticky bar's parent, so the bar scrolled away with it.
- **Fix:** the puzzle page's compact-bar approach in full - the bar sits in its slot in the flow at rest and only turns
  `position: fixed` (`is-stuck`, an IntersectionObserver in `home_feed_controller.js`, the compact bar's rule) once the
  slot reaches the header; the slot keeps its room, so nothing moves at the switch, and the fixed bar keeps the feed
  column's left edge. The apps' slot is `display: contents` (the bar sticks over the whole feed again). The Puzzled
  wrapper lost `contain: paint` (it cut the card's shadow into a hard white band). Measured: card under the bar 43 → 0
  px, bar to the first card 133 → 4 px, bar top − header bottom −1 px in every stuck frame, nothing paints over it.
- **Chip row fades:** a 28 px fade to white on the right while more chips wait there and on the left once scrolled
  (`can-left` / `can-right`, a passive scroll listener); the chip cut by the edge sits under the fade - no auto-scroll.

**Follow-ups 2026-12-09, round 6 (members' tiers back).** Jan: the old Recent activity showed the puzzle's difficulty and
the player's rank. For members only, with the same partials and rules: the difficulty corner
(`_difficulty_corner.html.twig`, "unknown" for a puzzle not rated yet) on every puzzle picture of the feed (64 px row
cards, the group's cover, the busy covers and the compact rows - `sm` there), and the skill tier icon (`skill_icon`,
500 pieces) between a person's avatar and name - none for a player who opted out of rankings, never for a masked
(private) person (no id). `HomeFeedTiers` reads them once per page (`home_feed_tiers()` in `_cards.html.twig`): one
`GetPuzzleDifficulty::tiersOf()` and one `GetFeedSkillTiers` statement; non-members read nothing. The "×N" of a busy
cover moved to the top-left (the corner is the difficulty's).

**Follow-ups 2026-12-09, round 7.** The last chip is remembered per account (D6 reversed, see there).

**Follow-ups 2026-12-09, round 8 (Jan: names always visible, no " · ").**
- **Nothing is cut:** player names, puzzle names, brands and piece counts wrap instead of ending in "…" (the earlier
  one-line rule is reversed). The name line wraps between people (a person moves to the next line whole; only a name
  wider than the line wraps inside itself), "2 min ⋯" stays pinned top-right, the puzzle name wraps with the time on
  its first line, group rows and every other card the same; a single over-long word breaks only as the last resort.
- **No middle dots:** the meta is icon items with a gap (`_meta.html.twig`: puzzle piece + pieces, tag + brand,
  calendar + "finished Tue", a listing's shop + type and box + condition), the reasons (Pair, Following) are separate
  words, the same puzzle's times are spaced, the "faster than you" line is two icon items, the earlier day shows its
  date and only the highlights it has (trophy + records, picture + photos). The Relax pill is the site's "Relax"
  (its title says "Relax, no time").
- Measured on the preview (long pair names, long puzzle and brand names): no truncated text and no " · " at
  320/390/1280 px, the Safari engine and both app user agents (before: 219 dots and cut names/puzzles).

**Follow-ups 2026-12-09, round 9 (earlier days complete, group rows on open) - `ranking.md`.**
- *Earlier days* (Jan: complete and newest first, the same grouping as today): an earlier day is the viewer's local day
  read whole under the reading's page mark (`candidates()`), grouped by `FeedPlanner` (a session of 3+ = busy card, one
  puzzle by 3+ people = puzzle group) and paged by the same keyset over its cards (25 cards / 150 rows), its header on
  the day's first page. The cursor carries the mark through every page (`FeedCursor`: a day's start = the edge with
  `LAST_ID`, a card = its moment + first row id); the first earlier day ends exactly where the window starts (whole
  seconds), so no row is in both. A day with nothing to show costs one probe (the newest row under it), never a run of
  empty pages. Gone: `FeedAssembler::earlierDay()` and its 12-card highlights, `FeedQuery::$highlightsOnly`.
- *Endless web* (D19 replaced): a week of earlier days loads by itself, then "Show more" (`FeedPage::$showMore`).
- *Group rows load on open* (built in 980429701, reverted with the "~10-card first page" in 19b27677b, back without
  the latter): a busy card or puzzle group of 4+ finishes holds a lazy `turbo-frame` (`_group_body.html.twig`) inside
  its closed `<details>`, loaded from `hub_feed_group` when opened, with placeholder rows built like the real ones (no
  jump). The rows' feed_event ids in the URL (`FeedRowIds`) are read again through every condition of the All chip.
  Members' difficulty corners and skill tiers come with the rows (`home_feed_tiers([card])`).

**Follow-ups 2026-12-09, round 10 (edge to edge on small phones).** Below 460 px (phone web and the apps) the posts are
rows, not cards: no border, radius, shadow or side margin, a full-width hairline between them, the content 1 rem from
the screen edge (the safe area in landscape); "Nothing new" is a full-width tinted band. From 460 px the cards stay.
Measured at 375 px: the text column 241 → 267 px (+26), posts in the first 844 px 5 → 6. The hairline was picked over
an 8 px grey gap band: the band costs one post a screen (5 at 375 px) and adds a second colour, while the rich posts
already separate by their pictures and name lines - the old Recent activity table was hairline rows too.

**Follow-ups 2026-12-09, round 11 (followed players).** The "Following" word is gone: a followed player has the site's
favourite star before their name (`ci-star-filled text-warning`, as on the leaderboards and the old Recent activity;
"Following" for screen readers), wherever their name is in the feed - never on a masked (private) person. A followed
player's post adds one quiet cue: a 3 px primary edge on its left (an inset shadow - nothing moves), on the cards and
along the screen's edge on the small phones' rows. Picked over a faint primary tint (b - reads as a selected or
highlighted state and lowers the pills' contrast) and the name in primary ink (c - reads as a link and is lost on a
pair line). "You" keeps its word.

**Follow-ups 2026-12-09, round 12 (pairs and teams).** No "Pair" / "Team" in the name line any more: every member is
on the post (avatar, tier, star, name - all of them, no "+N"), and a quiet "Pair" / "Team" sits under the 64 px
picture, never "Solo". The longest word of the six locales ("Dvojice") measures 41-46 px at 320-1280 px (the label is
.75 rem, the root grows to 112.5 % on desktop) - it fits 64 px everywhere, so the label stays. The name line flows
around "12 min ⋯" (pinned top-right, a float keeps its room on the first line only): people wrap between them onto
the card's full width, a person moves to the next line whole, a name wraps inside only when it alone is wider.

**Follow-ups 2026-12-09, round 13 (Jan's picks from the variants page).**
- *Post separation, "A4 + shadow":* below 460 px the posts are white edge-to-edge blocks on an 8 px band of the site's
  light grey (`$gray-200`) with a soft shadow under each (`0 1px 2px rgba(0,0,0,.06)`, `$hf-post-shadow`) - the
  hairline is gone; markers, earlier-day headers and the loader are white blocks too; "Nothing new" stays a green band;
  a followed post keeps its coral left edge (with the shadow). From 460 px: the cards with the site's card shadow on
  the white page, no grey (the switch at 459/460 px: grey band + square blocks → white page + rounded cards).
- *"Show all", "B4 with smaller text":* every busy and puzzle-group card ends in a full-width footer row under a
  hairline - "Show all 42 puzzles ⌄" (a player's session) / "Show all 5 finishes ⌄" (a puzzle group, with its faces),
  centred, 13 px, medium weight, primary ink, 44 px to tap; the count is the card's results (the line above says the
  same). Open, the row stays above the rows with a hairline under it and says "Show less". 6 locales with plurals
  (`home_feed.card.show_all_puzzles` / `show_all_finishes`).

**Follow-ups 2026-12-24 (the chips row trembled in the iOS app).** "The sticky panel in the feed is jumping by 1 pixel
during scrolling", with a thin line of the card behind above it.
- **Cause:** two boxes that clip sideways, one inside the other: `<main>` (`overflow-x: clip` below 576 px, `app.scss`) and
  `.hf-page` in it (since 2026-12-09, against Home panning sideways). A sticky row inside both is placed up to 2 px off in
  most frames while the page scrolls. Measured in the real shell (simulator, iPhone 17 Pro, iOS 27.2, a red page behind the
  row), the same walk: with both, the row moves there and back between frames 515 times and a line stands above it in
  1,178 of 1,677 docked frames; with one, 9 times and 82 of 1,821 (only while the row arrives at the top or leaves). The
  sticky bars of other pages have one clip around them and stand still (leaderboards, events, comparison).
- **Fix:** `<main>` does not clip on Home (`main:has(.hf-page)`); Home's own clip stays at every width. That one and not
  `<main>`'s, because the iPhone panned sideways on 2026-12-09, three days after `<main>`'s clip was merged. In the simulator
  either clip alone holds an animated element wider than the page (without any the page pans), so it cannot tell which
  one the phone needs. Guard: `HomeFeedOneClipTest`.

**One puzzle again and again (2026-12-27).** A session (busy card) of one puzzle only is `cards/_same_puzzle.html.twig`: the quiet
row (`_row.html.twig` with `times`) with "×N" after the name and the times under each other, each opening its own result.
- **Data:** `FeedCard::isOnePuzzleAgain()`; still the type `busy` with its `feed-busy-` id ("↑ N new" merges sessions by it), but
  never a lazy frame. `result()` is its fastest result: the row opens it and shows its applause and comments, read in the
  page's two statements for finishes, never summed.
- **Names:** the pair or team only when the same people did every one, else the player alone (`sessionPeople()`).
- **"You 00:22:30"** as on a finish of somebody else (`FeedAssembler::viewerSecondsOfSession()`).
- **Tests:** `FeedAssemblerTest`, `HomeFeedCanaryTest` (a private or blocked partner), `HomeFeedGroupSocialTest::testOnePuzzleFinishedAgainAndAgainIsOneRowWithItsTimes`.

**Rollout commands (after the merge and deploy):**
- lily crontab: `47 3 * * * docker exec <web> php bin/console myspeedpuzzling:feed:prune` (the system-cards cron comes
  with the system cards);
- at night: `php bin/console myspeedpuzzling:feed:backfill --days=1` (timed), then `--days=30` (queued on `imports`).

