# Phase 2 - Home feed v1 on a `feed_event` log

Part of the Home feed + Community project ([README](README.md), proposal https://claude.ai/artifact/VeHj5ddMbZZmbNs61JK3kp,
Part 1). Worktree `.claude/worktrees/home-feed-p2`, branch `home-feed-p2-feed`, test databases `sp_hf2_test*`, preview
on port 18094.

Status: **plan, 2026-12-09 - waiting for review** (business, design) and for the answers to the
[open questions](#open-questions). Nothing is built yet.

## Goal

Home (`hub` route, `/en/hub`, `/hub`, `/es/centro`, `/de/zentrale`, `/fr/hub`, `/ja/ハブ`; labelled "Home" - phase 1b,
PR #688, renames the remaining "Hub" words, this phase adds none) stops being two Recent activity tabs and becomes an
**endless catch-up feed**: the last 24 hours newest first, a "You're all caught up" marker, then earlier days in
highlights. Every card says something beyond a time; weaker finishes are grouped. The reader decides the mix (chips,
Customize feed, "Show fewer like this"). Underneath, an append-only `feed_event` log written by Messenger handlers that
listen to the existing domain events - the add-result form is not touched.

Done when:
1. Every result, achievement, listing and published round of results that is worth telling becomes a `feed_event` row
   within seconds, asynchronously, with its facts worked out at that moment; a 30-day backfill fills the log for the
   launch; a daily prune keeps it small.
2. Home renders the feed (first page server-side, no spinner, no blip) on iOS, Android, phone web and desktop web
   (3 columns), with infinite scroll, the six chips, Customize feed saved per account, the card ⋯ menu, "Since you
   were here", the caught-up marker and the "↑ N new" button.
3. Every read-side rule holds on every card (blocked, private, needs verification, tracker-less, drafts, secret
   puzzles, copy photos, members-only achievements), each new surface is in its canary test, the statement budget is
   pinned.
4. It ships dark behind `HOME_FEED` (admins see it first); with the flag off Home is byte-for-byte today's Home.

Out of scope (README phases 3-5 and later): reactions (👏, ♡ Want it), the share card, comments, puzzle Q&A,
community posts, challenges, country / piece-count record cards, new-puzzler cards, the "Someone beat your time"
**notification** and push, level-up and anniversary moments, statuses or any free posting. The global Recent activity
page (`recent_activity`) and the web homepage stay as they are.

## What changes against the master plan

The master plan's Phase 2 lists the card kinds "finish, grouped finishes, busy player, achievement and milestone, new
puzzles, events this weekend and live standings, day in numbers" and puts "wishlist-for-sale" and "Someone beat your
time" in Phase 3. Phase 2 also carries the chips **Records** and **Market** and the Customize switches "Market:
wishlist matches" and "Someone beat my time" - chips and switches with nothing behind them would be dead controls. This
plan therefore **pulls two things forward** (open question 1):

- **Market**: a `listing` row per new marketplace listing - every listing under the Market chip, wishlist matches in
  All (Jan's decision of 2026-12-08).
- **"Someone beat your time" in the player's own feed** (Jan's decision), with its dismiss → "Stop showing these?" →
  the Customize switch. The **notification** stays in Phase 3 with the other notifications and push.

The Records chip in v1 shows finishes with a record-type fact (puzzle record, top-3 on the puzzle, personal bests) and
published round results; the separate country and piece-count record cards stay in Phase 3.

## What Home looks like, top to bottom

| # | Part | Today | Phase 2 (flag on) |
|---|------|-------|-------------------|
| 1 | Hidden greeting `<h1>` | screen readers only | unchanged |
| 2 | Review banner, achievements reveal invite, Getting started | top of Home | unchanged, above the feed |
| 3 | Chips | - | **All · Following · Photos · Records · Market · Events** + ⚙ (Customize feed) at the end |
| 4 | "Since you were here" line | - | one line: "Since last night: 8 finishes from people you follow · 2 personal bests · 1 puzzle from your wishlist is for sale" (signed in, All chip, only when something counts) |
| 5 | Feed | two `RecentActivity` tabs (Everyone / Favorites) | the card list; a "You were here" divider; the caught-up marker after 24 h; earlier days as highlights; infinite scroll |
| 6 | "↑ N new" | rows appear by themselves every 60 s | new items wait behind a floating button; the list never moves |
| 7 | Desktop rails (≥ 1200 px) | - | left: the chips as a filter list + Customize; right: Community snapshot (today's numbers, this weekend's events, trending puzzles) |

## Per platform

One set of Twig templates for all three; markup branches server-side with `is_ios()` / `is_android()` / `is_web()`
(never the JS `html.native-app` class - it flashes). The guideline behind each choice is in brackets. Hit areas:
**≥ 44 pt on iOS and the web, 48 dp on Android** (M3 chips stay 32 dp visually, padded to 48).

### iOS (Hotwire Native, `top-bar` shells)

- **Title**: the shell's large title "Home" (`native_app.titles.home`), unchanged; no web header [HIG: large title on a
  tab root].
- **Chips**: one row under the title, scrolls sideways with the next chip peeking, ⚙ as the last item; the selected
  chip filled. A chip switch is **not a navigation** (no history entry, no new screen): the list swaps in place and the
  URL is not pushed [HIG: segmented filters change the content of the same view]. The last chip is remembered per
  account (open question 6), so the next launch opens where the player left - rendered by the server, no flash.
- **Customize feed** = a native modal route `hub_feed_settings` with `context: modal`, `modal_style: medium` (half
  height with grabber, swipe down to close, drag to full) - the `players_scope` / `native_menu` precedent, server-served
  path configuration, **no app build** [HIG: sheets for a short, focused task]. Cancel / Done in the sheet's own top
  row as in the proposal's mockup; Done saves and goes to `/refresh_historical_location` (the modal closes, Home
  refreshes in place).
- **Card ⋯ menu**: a small web menu styled like the `_time_actions_menu.html.twig` menu in the apps; the long press
  (`link-menu` bridge, Open / Copy / Share) keeps working on the card's links [HIG: context menus for secondary
  actions].
- **"Stop showing these?"**: `data-turbo-confirm`, which the shell shows as a native alert (UIAlertController)
  [HIG: alerts for a confirmation that changes a setting].
- **Pull to refresh**: the shell's own; it reloads Home (first page, top) - expected on iOS.
- **"↑ N new"**: a capsule under the top bar, centred, floating over the list (does not push it); a tap scrolls to the
  top and lets the new cards in; disappears after use [the proposal's mockup; Instagram's "New posts" pill].
- **Liquid Glass tab bar** floats over the feed: the list has bottom padding of the safe area + bar height, so the
  last card and the infinite-scroll sentinel are never hidden.
- **Page cache**: Home is a class B route (below, "Apps: page cache").

### Android (Material 3 shell, solid bars, system Back closes overlays first)

- **Title**: the shell's solid top app bar "Home", unchanged.
- **Chips**: M3 filter chips (single select, check mark on the selected one), one row, scroll sideways, ⚙ as an
  assist chip at the end [M3 chips].
- **System Back**: while a chip other than All is selected, the page registers an open overlay through the `overlay`
  bridge component (already in the shells, Android only): Back first returns to **All**, a second Back leaves the tab
  [the proposal: "the system Back button closes a chip filter before it leaves the tab"; Android predictive back stays
  on whenever nothing is open]. The ⋯ menu registers the same way (Back closes it).
- **Customize feed**: the same `hub_feed_settings` modal route. The shell shows it as its modal screen; a real M3 modal
  bottom sheet needs shell code (open question 12) - batched into the one app build at the end of the project
  (README "App builds"), never a reason for a build in this phase.
- **"Stop showing these?"**: `data-turbo-confirm` → the shell's native AlertDialog.
- **Swipe to refresh**: the shell's own (reloads Home).
- **"↑ N new"**: an M3 extended FAB-style pill under the top bar (tonal), same behaviour as iOS.
- **Press states**: from `_native-app.scss` on link rows only - no ripple on non-link cards.

### Web, phone (< 992 px)

- The apps' layout (README: "the phone web gets the apps' layout"): chips on top (Bootstrap buttons styled as chips,
  `role="group"` + `aria-pressed`), sideways scroll inside their own box (never the page), ⚙ at the end; no rails.
- Phase 1b's bottom tab bar Home · Puzzles · Add · Community · Me is there - the list keeps bottom padding for it.
- **Customize feed**: a Bootstrap **offcanvas from the bottom** (a sheet), not the desktop popover - a popover is
  cramped on a 390 px screen and a bottom sheet is what phone web users know [Material/iOS sheet convention on
  touch]. The same form partial as the sheet and the popover.
- Chip switch: in place, `history.replaceState` adds `?chip=photos` so a reload keeps it; Back leaves the page (a web
  page's filter is not a history entry - the Events page's filters precedent).
- **"↑ N new"**: sticky pill under the site header.

### Web, desktop (≥ 992 px)

- **992-1199 px**: left column = the chips as a vertical filter list ("All, Following, Photos, Records and PBs,
  Market, Events" + "Customize feed…"), the feed at a readable width (max 640 px) beside it.
- **≥ 1200 px**: adds the **right rail** - Community snapshot: today's numbers ("864 puzzles · 412 puzzlers",
  Community →), this weekend's events (count + the next 3, Events →), trending puzzles (the Puzzles tab's popular-now
  top 3) [the proposal's desktop mockup at 1280 px]. The rails are `position: sticky` under the header; each rail block
  is cached (below), so it costs no statement in steady state.
- **Customize feed**: a popover (Bootstrap dropdown panel) anchored to "Customize feed…" in the left list (the
  proposal: "on the web a popover").
- Keyboard: chips are a toolbar (arrow keys move, Enter selects); the feed is `role="feed"` with `<article>` cards
  (`aria-posinset`, `aria-setsize="-1"`), so screen readers announce loading of further pages.

### Breakpoints

`lg` (992 px): phone layout below, left list above. `xl` (1200 px): the right rail. The rail markup is rendered on
every web page view (the server cannot know the width) but is cached, and `d-none d-xl-block` keeps it off phones.
The apps never get the rails.

## The cards

Every card is an `<article class="feed-card" id="feed-card-…">` with a header (avatar(s), name, context line,
relative time `<time datetime data-relative-time>`), a body, and an empty `<footer class="feed-card-footer">` row that
holds the ⋯ menu today and is where Phase 3 puts 👏 / ♡ Want it (markup ready, no reactions). Card ids are the
`feed_event` id or a group key built from the puzzle id and the page slice - **never a player id** (masked rows,
`RefreshedPageRowIdsTest`).

| Card | Made from | Shows | Shown to |
|------|-----------|-------|----------|
| **Finish** | a `finish` row with something to say (weight ≥ 1) | photo first when there is a public finish photo (up to 5, swipeable strip on phones, a grid on desktop - the result detail's photo rules); time, pieces, brand + puzzle, pair/team avatars, **the fact line** ("Personal best by 4:12", "First try", "3rd of 214 on this puzzle", "Puzzle record", "Her 100th Ravensburger", "500th puzzle"), the result's comment as a 2-line caption, the event chip when it was at an event. A tap opens the result detail | everyone (finishes-from setting) |
| **Grouped finishes** | `finish` rows of one puzzle in the page's slice with weight 0, from people the viewer does not follow | "18 puzzlers finished Air Balloon Valley · since yesterday · fastest 31:05", avatar stack (public, not blocked, at most 5) + "+13"; expands in place to the rows | everyone |
| **Busy player** | ≥ 3 `finish` rows of one actor in 6 hours, none worth its own card | "Petr finished 3 puzzles this evening" + three thumbnails; expands in place | everyone |
| **Milestone** | a `finish` row whose facts carry a milestone (50th … 5000th puzzle, 100k … 10M pieces) | the milestone big, the finish under it | everyone |
| **Achievement** | a `badge` row | the badge art (`_achievement_medallion`), "Jana earned Marathoner · Gold"; followed players one card each, everyone else's grouped per page ("31 puzzlers earned achievements today", medallion stack) | only badges of **members** (badges.md rule) |
| **Listing** | a `listing` row | cover, puzzle, sell/swap/lend, condition, price, the seller's city/country, "On your wishlist" label when it matches | **All**: only wishlist matches of the viewer; **Market**: every listing |
| **Round results** | a `round_results` row (OfficialRoundResultsPublished) | event + round, the podium (public names; masked "#" for private, blocked left out), "312 results" (tracker-less counted), Results → | everyone, Events and Records chips |
| **Beat your time** | read time: a `finish` row (solo, last 7 days, not the viewer's) faster than the viewer's best solo time on that puzzle | "Anna beat your time on London Postcard · 38:41 vs your 41:12"; dismiss → "Stop showing these?" | the viewer only, setting "Someone beat my time" |
| **New puzzles** | the day's `new_puzzles` row | "11 new puzzles in the catalogue · today", a strip of covers (approved only, never secret), Browse → | setting "New puzzles" |
| **Events this weekend** | the week's `events_weekend` row | "This weekend: 4 events · 1 online", the next 3 by date, Events →; while an event of today has public live standings, a "Live now · <event> · Standings →" line on top (open question 10) | setting "Events" |
| **Day in numbers** | the day's `day_numbers` row | "Yesterday: 1,222 puzzles · 648 puzzlers", a 14-day bar chart as inline SVG (weekends highlighted), Community → | setting "Day in numbers" |
| **Since you were here** (line, not a card) | read time | counts since the stored "seen until" | signed in, All |
| **You were here** divider | read time | a hairline "You were here" before the first card older than "seen until" | signed in |
| **Caught up** marker | read time | "✓ You're all caught up - you've seen everything from the last 24 hours" | everyone, once, where the feed crosses 24 h |
| **Earlier day** header | read time | "Earlier · Sunday - 3 records, 312 photos" (the day's counts, cached) | past 24 h, one per day |

### What makes a finish worth a card (`weight`, written with the row)

| Weight | When | Treatment |
|--------|------|-----------|
| 3 rare | puzzle record (solo/pair/team), milestone, first result of a piece count ever ("first 1000 ever") | always its own card, always in "earlier days" highlights |
| 2 big | personal best (piece count), top 3 on the puzzle, beat own time on the puzzle by ≥ 10 % | own card, big photo |
| 1 card | first try, top 10 % on the puzzle, nth of a brand (10, 25, 50, 100, 250, 500), at an event, has a public photo | own card |
| 0 plain | nothing to say | grouped; own card only for people the viewer follows |

Weights are stored so the feed query can order and the earlier-days query can pick highlights with an index; the
photo part of weight 1 is decided at read time (photos can be made public or hidden later).

### Ordering and grouping (`FeedAssembler`)

- Raw rows newest first. A page is a slice of whole hours: up to 150 rows; when the limit cuts an hour, the partial
  oldest hour is dropped and the next page starts at that hour (unless the page would be empty - then the hour is cut
  by `(occurred_at, id)`).
- Within each hour: people the viewer follows first, then cards with photos, then the rest by time [README "Ordering"].
- Weight 0 finishes of non-followed players are grouped per puzzle within the page's slice; a group of one stays a
  compact single-line card. Busy player beats grouping when ≥ 3 rows of one actor.
- Rare moments (weight 3) are never grouped and never dropped by "Show fewer".
- Past 24 h ("earlier days"), one page per day: the header with the day's counts, then only weight ≥ 2, followed
  players' cards and the viewer's own, at most 20 cards a day. The viewer's local day (`player.timezone`, then the
  country's zone, then UTC; guests UTC).

## Chips and settings

| Chip | Rows |
|------|------|
| **All** (default) | everything the settings allow; listings only as wishlist matches; people the viewer follows first within each hour |
| **Following** | rows whose actor or a registered pair/team member is followed (`player.favorite_players`); no group cards (each its own) |
| **Photos** | finishes whose photos are shown to the viewer (`ResultPhotosVisibility::sqlShownToOthers()`), photo first, no groups |
| **Records** | finishes with a record-type fact (puzzle record, top 3, PB, beat own time) + round results |
| **Market** | every listing (published, not reserved, not own, not secret, seller not blocked either way), wishlist matches first in each hour |
| **Events** | round results, events this weekend, finishes at events |

Guests: All, Photos, Records, Market, Events; Following and ⚙ open the sign-in (with `return`).

**Customize feed** (`FeedSettings`, per account; the proposal's sheet):

| Setting | Values | Default |
|---------|--------|---------|
| Finishes from | Everyone · My country · Following | **Everyone** (Jan) |
| Finish photos | on/off - off = no big photos, photo finishes count as plain | on |
| Records and personal bests | on/off | on |
| Milestones and achievements | on/off | on |
| New puzzles in the catalogue | on/off | **off** (the proposal's sheet; open question 22) |
| Market: wishlist matches | on/off | on |
| Events this weekend | on/off | on |
| Day in numbers | on/off | **off** (the proposal's sheet; open question 22) |
| Someone beat my time | on/off | on |
| Piece counts | Under 500 · 500-999 · 1000-1499 · 1500+ (multi) | all |
| Hidden players | list with "Show again" | empty |

"Show fewer like this" (⋯ menu on every card) is a per-kind level stored in the same row (open question 7):
first time = half as many of that kind from people the viewer does not follow (deterministic: a hash of the row id,
so the page is stable across reloads), second time = only followed people's, third = the kind off (the Customize switch
flips). A toast says "You'll see fewer cards like this" with **Undo** and "Customize feed". Rare moments stay.
"Hide this player's posts" (⋯) mutes that player in the feed only (not a block; open question 8). The ⋯ menu also
has "Open the puzzle" and "Share" (the share bridge in the apps, the Web Share API / copy link on the web).

## Data

### New table `feed_event` (entity `FeedEvent`, migration by `doctrine:migrations:diff` against a scratch DB)

| Column | Type | Meaning |
|--------|------|---------|
| `id` | uuid (v7) | primary key; with `occurred_at` the keyset |
| `kind` | varchar(30), enum `FeedEventKind` | `finish`, `badge`, `listing`, `round_results`, `new_puzzles`, `events_weekend`, `day_numbers` |
| `dedupe_key` | varchar(80), **unique** | `finish:<time id>`, `badge:<badge id>`, `listing:<listing id>`, `round:<round id>`, `new_puzzles:<Y-m-d>`, `events_weekend:<o-\WW>`, `day_numbers:<Y-m-d>` - every writer and the backfill are idempotent by it |
| `occurred_at` | timestamp | finish: `tracked_at`; badge: `earned_at`; listing: `added_at`; round: when published; system cards: their day/week start |
| `actor_id` | uuid null, FK `player` **ON DELETE CASCADE** | who did it (the tracker of a pair/team result) |
| `solving_time_id` | uuid null, FK `puzzle_solving_time` **ON DELETE CASCADE** | a deleted result takes its row with it |
| `badge_id` | uuid null, FK `badge` **ON DELETE CASCADE** | a tier the records no longer meet goes with its row |
| `listing_id` | uuid null, FK `sell_swap_list_item` **ON DELETE CASCADE** | a sold / removed listing goes |
| `competition_round_id` | uuid null, FK `competition_round` **ON DELETE CASCADE** | round results |
| `pieces_count` | int null | for the piece-count setting without a join |
| `weight` | smallint | 0-3 (above) |
| `facts` | jsonb | small, written once (below); never player names, never another player's id |
| `created_at`, `updated_at` | timestamp | `updated_at` when an edit recomputed the facts |

Indexes: `(occurred_at, id)` (the keyset; Postgres scans it backwards), `(actor_id, occurred_at)` (Following, own
rows), `(kind, occurred_at)` (Market, Events, system cards), `(weight, occurred_at)` partial `WHERE weight >= 2`
(earlier-days highlights; a `custom_*` index if Doctrine cannot express the partial - `.claude/rules/database.md`),
plus the FK indexes. No FK to `puzzle` - the puzzle is read through the result, listing or round, so a puzzle merge
moves nothing here (no line in `PuzzleMergeForeignKeyCoverageTest`).

Size: ~1,700 rows a day before pruning (1,238 results, 172 badges, 14 listings, rounds, 3 system rows) → ~150k rows at
90 days, a few tens of MB.

**Facts** (`Value\FeedFacts`, typed reader of the JSON), computed by `FeedFactsCalculator` when the row is written:
`rank` / `of` (the time's place among the puzzle's players' best times of the same kind - solo / pair / team - not
needing verification, opted-out players left out, the leaderboard's own rule), `puzzle_record` (rank 1 with ≥ 2
solvers), `pb_pieces` + `pb_previous` (personal best on the piece count - **the same definition as
`PlayerMomentDetector::personalBests()`**, shared through one SQL builder, a test pins both agree), `own_best_previous`
(beat their own time on the puzzle), `first_try`, `unboxed`, `nth_result` (milestones `PlayerMomentType::PUZZLE_MILESTONES`),
`pieces_milestone`, `nth_of_brand` (10, 25, 50, 100, 250, 500), `first_of_pieces` (their first 1000, 1500, 2000…),
`competition_id` (event chip). "True at that moment": a later faster time does not rewrite "3rd of 214" - the card
says "3rd of 214" with the date. `player_moment` (updated every 15 min) stays Community's; the feed computes the same
facts at once instead of waiting for the cron (the master plan's "input" is honoured by sharing the rule, not the
table - a 15-minute delay on a PB card would be visible).

### New table `feed_settings` (entity `FeedSettings`, one row per player, created on first save; the `PushSettings` precedent)

`player_id` (PK, FK cascade), `finishes_from` (enum), `kinds` (jsonb map kind → bool, missing = default),
`piece_buckets` (jsonb list), `fewer` (jsonb map kind → level 0-3), `hidden_player_ids` (jsonb list, ≤ 500),
`last_chip` (enum), `seen_until_at` + `seen_until_id` (the newest card the player saw on Home, per account), `updated_at`.
Changed only through named methods (`change()`, `showFewer()`, `undoFewer()`, `hidePlayer()`, `showPlayer()`,
`rememberChip()`, `sawUntil()` - only ever forward). In the player's data download; deleted with the account (cascade).

### Domain events added (the only change to existing write paths)

- `BadgeEarned(badgeId, playerId)` - recorded by `Badge::earn()` (Badge becomes `EntityWithEvents` + `HasEvents`), async
  by the `Events\*` rule. `BadgeEvaluator` is not changed.
- `PuzzleListedForSale(listingId)` - recorded by `SellSwapListItem` when created published and when it is published
  again; async. The marketplace handlers are not changed.

Everything else listens to events that exist: `PuzzleSolved`, `PuzzleSolvingTimeModified`,
`PuzzleSolvingTimeMovedToOtherPuzzle` (sync, see below), `OfficialRoundResultsPublished` (async). Deletions need no
handler (FK cascade); a time marked as needing verification needs none (read-time filter).

### Write path - the add-result flow stays untouched

`PuzzleSolved` and `PuzzleSolvingTimeModified` are routed **sync** (`config/packages/messenger.php`: statistics) and
cannot move. So the feed's handler on them does exactly one thing: dispatch a small message routed **async**
(precedent: `AwardXpForSolvingTime`, `PushFollowedPlayerTime`). In the add request that is one `INSERT` into
`messenger_messages`, inside the same transaction (a rolled-back save queues nothing). No read, no facts, no
`feed_event` write in the request. The add-result handlers, form, templates and controller are not edited
(`feedback_add_form_never_break`).

| Handler (new) | On | Does |
|---------------|----|------|
| `QueueFeedEventWhenPuzzleSolved` | `PuzzleSolved` (sync) | dispatches `RecordResultInFeed(timeId)` (async) |
| `QueueFeedRefreshWhenSolvingTimeChanged` | `PuzzleSolvingTimeModified`, `PuzzleSolvingTimeMovedToOtherPuzzle` (sync) | dispatches `RefreshResultInFeed(timeId)` (async) |
| `RecordResultInFeedHandler` | `RecordResultInFeed` (async) | loads the result; **skips** (no row): needs verification at that moment is fine (read-time filter), but skips `created_via` `event_import` / `spreadsheet_import`, a tracker-less result, an unfinished result (not a solve), a relay leg, a result whose solve day lies more than 7 days before `tracked_at` (a history entry typed in by hand - open question 3), a secret puzzle (read time anyway); else facts + weight + `persist` (idempotent: the dedupe key is looked up first, a unique violation from a race is caught and ignored) |
| `RefreshResultInFeedHandler` | `RefreshResultInFeed` (async) | updates facts, weight, pieces of an **existing** row (an edit changed the time, the puzzle, the members); never creates a row (a claimed imported result stays out) |
| `RecordBadgeInFeedWhenEarned` | `BadgeEarned` (async) | a row only when `earned_at` is within the last 24 h and the evaluation was not a flood (≤ 3 new tiers for the player that hour - an import, a membership start or a backfill earns many at once; risk 4) |
| `RecordListingInFeedWhenListed` | `PuzzleListedForSale` (async) | one row per listing ever (dedupe key); never a row for a listing re-published within 7 days of its last row |
| `RecordRoundResultsInFeedWhenPublished` | `OfficialRoundResultsPublished` (async) | one row per round, facts: results count; visibility of the event at read time |
| `RefreshFeedSystemCardsHandler` | `RefreshFeedSystemCards` (cron, every 15 min) | upserts today's `new_puzzles` (approved today, ids in facts, ≤ 12), the week's `events_weekend` (from Thursday 00:00 UTC; competition ids in facts), yesterday's `day_numbers` (after 00:30 UTC: puzzles, puzzlers, the 14-day series - the Community definitions: `CountsAsSolve`, each result once, no verification-needing times) |
| `BackfillFeedEventsHandler` | `BackfillFeedEvents(day)` | one day per message: finishes (same skips and facts **as of** their time), badges of members earned that day (only those not stamped by the 2026-10 launch backfill), listings, rounds, the day's system rows; bulk insert `ON CONFLICT (dedupe_key) DO NOTHING` (a genuine bulk operation - commented as the exception) |
| `PruneFeedEventsHandler` | `PruneFeedEvents` (cron, daily) | deletes weight-0/1 finishes older than 90 days, everything else older than 400 days (open question 5); bulk `DELETE` (commented exception) |

Routing: the new feed messages go to `async` (light: one row each). The backfill messages go to `imports` (its own
consumer, so 30 days of backfill never delays a sign-in e-mail on `async`).

Console commands (they only parse input and dispatch - CLAUDE.md):
- `myspeedpuzzling:feed:backfill [--days=30]` → one `BackfillFeedEvents` per day, newest first.
- `myspeedpuzzling:feed:refresh-system-cards` → `RefreshFeedSystemCards` (cron `*/15 * * * *`).
- `myspeedpuzzling:feed:prune` → `PruneFeedEvents` (cron `47 3 * * *`, after the notifications prune at 03:31).
The two crontab lines for lily.srv go into the PR description; Claude applies them on lily after the deploy
(`feedback_handle_lily_crons_myself`), and runs the backfill once.

### Read model

All SQL lives in `src/Query`, every statement with the read-side fragments (below). Per page view:

1. **`GetHomeFeedRows::page(FeedQuery)`** - one keyset statement over `feed_event` joined by key to the source
   (`puzzle_solving_time`, `puzzle`, `player` of the actor, the photo/media row, `badge`, `sell_swap_list_item`,
   `competition_round` + competition), returning the rows of one slice with everything a card shows. The chip, the
   "finishes from" setting, piece buckets, kinds off and hidden players are `WHERE` conditions, so a filtered feed
   still fills its pages.
2. **Everyone layer, cached**: the statement's text and parameters depend on the viewer only through the settings and
   through `HiddenPlayers` / `PrivateProfileAccess`, which are empty strings for nearly every viewer. When both
   fragments are empty and the settings are the defaults, the rows are read through a 30-second cache keyed by the
   SQL text hash + parameters (guests and most players share it). Anything personal in the text bypasses the cache -
   a viewer's blocks can never be served from someone else's entry.
3. **Personal layer, on top** (one statement, signed-in only): the viewer's own rows when the viewer is private, rows of
   private players who reveal themselves to the viewer, the viewer's wishlist matches among the slice's listings
   (`wish_list_item`), the viewer's best solo times on the slice's puzzles (`GetPlayerBestSoloTimes::forPuzzles()`,
   already used by Recent activity's "My time") for "Beat your time", and the followed ids (from the profile, no
   query).
4. `FeedAssembler` (PHP, no SQL): merges both layers, applies "show fewer", orders within hours, groups, places the
   dividers and markers, and returns `FeedPage` (cards + `nextCursor` + `topCursor`).
5. **"Since you were here"** (`GetHomeFeedSinceSummary`, one statement, signed-in, All chip, first page only): counts
   since `seen_until` - finishes of followed players, PBs, wishlist matches.

Cursor: `FeedCursor` = base64url of `occurred_at|id|mode` (`recent` / `day:<Y-m-d>`), validated on decode (bad cursor
= first page, never an error).

Endpoints (single-action controllers; localized paths beside the `hub` ones; all `noindex`, 404 while the flag hides
the feed from the viewer):

| Route | Method | Answer |
|-------|--------|--------|
| `hub` (changed) | GET | flag visible → the feed template with the first page; else today's template unchanged |
| `hub_feed_page` | GET `?chip=&cursor=` | the next page's cards (HTML fragment) + next cursor (header) - infinite scroll and chip switch |
| `hub_feed_new_count` | GET `?after=<topCursor>&chip=` | `{"count": N}` - the "↑ N new" poll |
| `hub_feed_new_items` | GET `?after=&chip=` | the new cards to put on top |
| `hub_feed_settings` | GET + POST | the Customize sheet page (apps: native modal; web: the same form in the popover / offcanvas via a frame); POST → 303 (`/refresh_historical_location` in the apps, Home on the web), 422 on an invalid form |
| `hub_feed_show_fewer`, `hub_feed_undo_fewer` | POST | Turbo Stream (card out / back + toast) when asked for, else 303 to Home |
| `hub_feed_hide_player`, `hub_feed_show_player` | POST | the same |
| `hub_feed_stop_beaten` | POST | switches "Someone beat my time" off (after the confirm), Turbo Stream / 303 |
| `hub_feed_seen` | POST (beacon) | 204; moves `seen_until` forward only; throttled client-side to once per 5 min |
| `hub_feed_chip` | POST (beacon) | 204; remembers the last chip |

Every POST dispatches a message (`SaveFeedSettings`, `ShowFewerFeedCards`, `UndoShowFewerFeedCards`,
`HideFeedPlayer`, `ShowFeedPlayer`, `StopShowingBeatenTimes`, `MarkFeedSeen`, `RememberFeedChip`) handled by its
handler (CLAUDE.md: state changes through Messenger); CSRF as the site's other small POSTs (stateless token, the
no-referrer gotcha - memory `project_no_referrer_breaks_stateless_csrf`).

### Live: "↑ N new" without jumps

- `home_feed_controller.js` keeps the top cursor. Every 60 s, while the page is visible and somebody interacted in the
  last 30 min, it asks `hub_feed_new_count` - the same scheduling rules as `live_refresh_controller.js`
  (`page_ticker.js`, visibility, idle stop; `docs/features/live-activity-feed.md` §11) - one tiny statement, no
  render. N > 0 shows the pill; a tap fetches `hub_feed_new_items`, inserts them above, scrolls to the top. Nothing is
  inserted without the tap: **the list never moves** (Jan's rule; it replaces decision 3 of 2026-10-02 "new rows appear
  by themselves", which was for the old table).
- No Mercure: today's feed polls (live-activity-feed.md, "Mercure is not needed here") and every viewer's feed differs;
  that reasoning holds.
- The "… ago" labels tick with the existing `relative_time_controller.js`.

### Apps: page cache (Home is a class B route)

- The feed list sits in a container with a stable id and `data-live-ignore`, and carries the hold mark
  `data-msp-refresh-hold` while pages are appended (the puzzle list precedent, `puzzle_load_more_controller.js`): the
  background morph after Back / "shown again" keeps the list exactly as the copy had it (scroll position, appended
  pages) and updates only the parts around it (banners, Getting started).
- After the morph (`msp:page-refreshed`) and on "shown again", the controller asks `hub_feed_new_count` - fresh data
  arrives as "↑ N new", never as a jump and never stale (F17).
- `NativeSnapshotPolicy::REFRESH_ROUTES['hub']` gets a new reason; `NativeSnapshotPolicyTest` audits the controller.
  `hub_feed_settings` is a typed form page: `NativePathConfiguration::NO_PULL_TO_REFRESH_EXACT_ROUTES`, never kept
  (`NEVER_KEPT_ROUTES` audit), modal (`ALL_MODAL_ROUTES`).
- No loading state on a background fetch; the infinite-scroll spinner shows only after 300 ms of waiting (no 100 ms
  blips), as a skeleton card of the final height (no layout shift).
- Images: puzzle covers and photos through imgproxy with width/height (or aspect-ratio boxes) set - no CLS; photos
  `loading="lazy"` except the first two cards.
- Memory on old phones: after 12 pages (~ 3 days of highlights) the controller stops loading and shows "See more on
  the Recent activity page" - open question in risks if Jan wants truly endless.

## Read-side rules and canary tests

| Rule | How the feed keeps it | Canary / guard |
|------|----------------------|----------------|
| Blocked players never show | `HiddenPlayers::sqlExclude()` on the actor and `sqlExcludeTeam()` on the result's team in `GetHomeFeedRows` and the personal statement; avatar stacks and group counts are built from the filtered rows; a listing's seller either way (the wishlist availability rule); round podiums filter the entries | `BlocklistCanaryTest`: Home (flag on), the next-page fragment, a group card's avatar stack, the Market chip, a round results card; `BlocklistQueryCoverageTest` picks up the new statements |
| Private players masked | private actors' rows are not in the everyone layer; revealed ones come in the personal layer through `PrivateProfileAccess`; a private member of a public tracker's pair shows as "#" with no id anywhere (card id, data-*, links) | `PrivateProfileCanaryTest` (Home + fragment, grep for the id - memory `project_masked_rows_leak_ids`); `PrivateProfileQueryCoverageTest` |
| Times that need verification | joined `puzzle_solving_time.suspicious = false` at read time (a time marked later disappears at once); facts never count them | `SuspiciousTimeQueryCoverageTest`; a test marks a time and asserts its card and its place in a group count are gone |
| Tracker-less imported results | never a finish row (writer skip + read-time `player_id IS NOT NULL`); they count in the round results card | `TrackerlessTimeCanaryTest`, `TrackerlessTimeQueryCoverageTest` |
| Unfinished results | not a finish (writer skip); `SolvingTimeReadersAreClassifiedTest` lists the new readers | `UnfinishedResultsAreInvisibleTest` |
| Drafts and unapproved events | round results, event chips and the weekend card through `IsCompetitionPubliclyVisible::SQL_CONDITION` (series picks: `COALESCE(c.series_id, pst.competition_series_id)`) | `DraftCanaryTest`, `DraftVisibilityCoverageTest`, `SeriesPickCanaryTest`, `SeriesPickQueryCoverageTest` |
| Secret puzzles | `PuzzleSecrecy::sqlNotSecret()` on every row's puzzle (finish, listing, new puzzles); covers never shown while `hide_image_until` | `SecretPuzzleRouteCanaryTest` gets the new routes |
| Photos | only `ResultPhotosVisibility::sqlShownToOthers()` for others' results (owner switch, not imported, puzzle not hidden, nobody masked); never `copy_photo` / `private/copies/`; a listing shows only its published listing photos | `CopyPhotosPrivacyCanaryTest`, `ListingPhotosCanaryTest` add Home |
| Custom field values | never selected | `CustomValuesCoverageTest` (nothing to add; the new statements must pass) |
| Members-only achievements | a badge row shows only while its owner has an active membership (the showcase's rule, read time); the owner's own unrevealed tiers are not shown to the owner (the reveal invite above the feed stays); off entirely while `xp-launch` is off for non-admins | new `HomeFeedAchievementsTest` |
| Opted out of rankings | `rank` / `of` facts leave opted-out players out (the leaderboard's rule) and an opted-out actor's card shows no rank | `FeedFactsCalculatorTest` |
| User text | the result's comment (caption), listing comment: auto-escaped; no `|raw` | `HtmlEscapingCanaryTest` gets the finish caption |

## Statement budget (`HomeFeedQueryBudgetTest`)

Measured on the first build and pinned; the targets:
- **Guest `/en/hub`, flag on**: today's guest Home + 1 (rows; system cards are rows; rails cached) - and 0 extra on a
  warm everyone-layer cache.
- **Signed in, first page**: today's signed-in Home (profile, review counts, Getting started, reveal invite) + settings
  (1) + rows (1, cache-bypassed when personal) + personal layer (1) + since-summary (1) = **today + 4**.
- **`hub_feed_page`**: profile + settings + rows + personal = **≤ 4**. **`hub_feed_new_count`**: profile + settings +
  1 count = **≤ 3**. **`hub_feed_settings` GET**: ≤ 3.
- Flag off: **exactly today's count** (the template and controller path are unchanged).
- The rails: today's numbers (`GetCommunityPulse::lastDay()`), weekend events, trending (`GetPopularPuzzles` - the
  10-minute precomputed chart) - each behind a 5-minute cache (`cache.app`), so 0 statements warm; the test warms them
  first, like `PlayersPageQueryBudgetTest` runs the community cron first.

Index use is checked with `EXPLAIN` on a copy of production's sizes during the build (the 30-day backfill on the
sandbox gives realistic row counts).

## Caching

- Everyone layer: 30 s, `cache.app` (Redis), key = hash of SQL text + parameters + cursor; only when the viewer's
  fragments are empty and settings default (above). Guests' Home HTML is not shared-cached (the page has the session's
  header); only the rows are.
- Rails: 5 min each. System cards: rows (no cache needed).
- `hub_feed_new_count`: `Cache-Control: private, no-store`. Fragments: `private, no-store` for signed-in viewers.
- Settings: read once per request (`GetFeedSettings`, memoized in a `ResetInterface` service - FrankenPHP worker mode).

## Feature flag (`HOME_FEED`, docs/features/feature_flags.md)

- Env var `HOME_FEED` → parameter `homeFeed` (`config/services.php`, default `0` as an `env(...)` parameter - **no
  `.env` line**, the `PUZZLED_2026` precedent) → `Services\HomeFeed\HomeFeedFeature::isVisibleTo(?PlayerProfile)` =
  `ADMIN_ACCESS`, or the flag on (guests included when on) - the single decision point; Twig function
  `home_feed_visible()` for the few template branches.
- **Off**: `hub` renders today's `hub.html.twig` with the two `RecentActivity` tabs, byte-identical (a golden test);
  every `hub_feed_*` route answers 404 to non-admins.
- **Not gated**: the writers, the backfill, the system-cards cron and the prune run whatever the flag says, so the log
  is full the day the flag goes on.
- Tests: `HomeFeedGateTest` reads every `hub_feed_*` route from the router and asks each as a guest, a player and an
  admin with the flag off and on (`overrideFeatureFlagEnv('HOME_FEED', …)`) - a new route fails it until it is listed.
- Switch on: Jan, after looking at it on production as admin. Remove when: a few weeks after it is on for everybody -
  then the flag, `RecentActivity` on Home (the component stays for the Recent activity page and the profile), the
  old Home template and the `hub.recent_*` keys go; this section moves to "Retired".

## Code: add, change

### Add

- `src/Entity/FeedEvent.php`, `src/Entity/FeedSettings.php`; repositories `FeedEventRepository`,
  `FeedSettingsRepository` (plain `readonly`, persist only).
- `src/Value/`: `FeedEventKind`, `FeedChip`, `FeedFinishesFrom`, `FeedCardKind` (the settings' switches),
  `FeedPieceBucket`, `FeedCursor`, `FeedFacts`, `FeedWeight`.
- `src/Events/BadgeEarned.php`, `src/Events/PuzzleListedForSale.php`.
- `src/Message/`: `RecordResultInFeed`, `RefreshResultInFeed`, `RefreshFeedSystemCards`, `BackfillFeedEvents`,
  `PruneFeedEvents`, `SaveFeedSettings`, `ShowFewerFeedCards`, `UndoShowFewerFeedCards`, `HideFeedPlayer`,
  `ShowFeedPlayer`, `StopShowingBeatenTimes`, `MarkFeedSeen`, `RememberFeedChip`.
- `src/MessageHandler/`: the handlers in the write-path table + one per settings message.
- `src/Services/HomeFeed/`: `HomeFeedFeature`, `FeedFactsCalculator`, `FeedAssembler`, `FeedSettingsProvider`
  (memoized, `ResetInterface`), `FeedEveryoneLayerCache`.
- `src/Query/`: `GetHomeFeedRows`, `GetHomeFeedPersonalRows`, `GetHomeFeedSinceSummary`, `GetHomeFeedNewCount`,
  `GetHomeFeedDayCounts`, `GetFeedSettings`, `GetHomeFeedRail` (the three cached rail blocks, reusing
  `GetCommunityPulse`, `GetPopularPuzzles`, the Events page's upcoming query). A shared `PersonalBestSql` builder used
  by `PlayerMomentDetector` and `FeedFactsCalculator`.
- `src/Results/HomeFeed/`: `FeedRow`, `FeedPage`, card classes (`FinishCard`, `GroupedFinishesCard`,
  `BusyPlayerCard`, `AchievementCard`, `AchievementGroupCard`, `ListingCard`, `RoundResultsCard`, `BeatYourTimeCard`,
  `NewPuzzlesCard`, `EventsWeekendCard`, `DayNumbersCard`, `CaughtUpMarker`, `EarlierDayHeader`, `SeenDivider`).
- `src/Controller/HomeFeed/`: one controller per route in the endpoints table. `src/Form/FeedSettingsFormType.php`.
- `src/ConsoleCommands/`: `FeedBackfillConsoleCommand`, `FeedRefreshSystemCardsConsoleCommand`,
  `FeedPruneConsoleCommand`.
- `src/Twig/HomeFeedTwigExtension.php` (`home_feed_visible()`).
- `templates/home_feed/`: `feed.html.twig` (Home with the feed), `_chips.html.twig`, `_since.html.twig`,
  `_cards.html.twig` (dispatch by card class), `cards/_finish.html.twig`, `cards/_grouped.html.twig`,
  `cards/_busy.html.twig`, `cards/_achievement.html.twig`, `cards/_achievement_group.html.twig`,
  `cards/_listing.html.twig`, `cards/_round_results.html.twig`, `cards/_beat_your_time.html.twig`,
  `cards/_new_puzzles.html.twig`, `cards/_events_weekend.html.twig`, `cards/_day_numbers.html.twig`,
  `_card_menu.html.twig`, `_caught_up.html.twig`, `_rail_left.html.twig`, `_rail_right.html.twig`,
  `settings.html.twig` (the sheet page), `_settings_form.html.twig` (sheet, offcanvas and popover share it),
  `_new_pill.html.twig`, `_toast.html.twig`.
- `assets/controllers/home_feed_controller.js` (infinite scroll with an IntersectionObserver sentinel 1.5 screens
  ahead, chip switch, the hold mark, "↑ N new", the seen and chip beacons, Android overlay registration),
  `assets/styles/_home-feed.scss` (imported from `app.scss`; theme `--cz-*` variables in the apps).
- `migrations/VersionXXXX.php` - generated (`doctrine:migrations:diff` against `sp_hf2_test_preview`, never the dev DB).

### Change

- `src/Controller/HubController.php` - branch on `HomeFeedFeature`; the feed path adds `GetHomeFeedRows` /
  `FeedAssembler` / settings; the old path untouched.
- `src/Entity/Badge.php` - `EntityWithEvents` + `BadgeEarned` in `earn()`; `src/Entity/SellSwapListItem.php` -
  `PuzzleListedForSale` on create (published) and re-publish.
- `src/Services/Community/PlayerMomentDetector.php` - its personal-best SQL moves into the shared builder (same
  result; its tests unchanged).
- `config/packages/messenger.php` - routing of the new messages (`async`; backfill → `imports`).
- `config/services.php` - `homeFeed` parameter.
- `src/Services/Native/NativeSnapshotPolicy.php` - the `hub` reason; `src/Services/Native/NativePathConfiguration.php`
  - `hub_feed_settings` modal (medium on iOS) and no pull-to-refresh.
- `.claude/rules/features/players.md` (or a new `.claude/rules/features/home-feed.md` with `paths:` for
  `src/**/HomeFeed/**`, `src/**/*Feed*`, `templates/home_feed/**`, `assets/**/home_feed*`, `docs/features/home-feed/**` -
  preferred: the feed is its own area) - the as-built summary; `CLAUDE.md`'s table gets one row; `.claude/rules/queries.md`
  gets the feed in the canary rows where a rule needs a word.
- `docs/features/feature_flags.md` - the `HOME_FEED` section. `docs/features/live-activity-feed.md` - a line that
  Home's feed now uses "↑ N new" (decision 3 superseded for Home). `docs/TODO.md` - the follow-ups.
- Tests listed below.

## Translations (all 6: en, cs, de, es, fr, ja - none may fall back to English)

New keys under `home_feed.*` (English drafts; Czech, German, Spanish, French and Japanese written with them, the
words fixed in `.claude/rules/translations.md` respected - never "rival", never "suspicious"):

- `chips.all` All · `chips.following` Following · `chips.photos` Photos · `chips.records` Records (desktop list:
  `chips.records_long` Records and PBs) · `chips.market` Market · `chips.events` Events · `chips.customize` Customize
  feed · `chips.label` Filter the feed
- `since.line` Since %when%: · `since.followed_finishes` {1}1 finish from people you follow|]1,Inf[%count% finishes from
  people you follow · `since.pbs` personal bests (plural) · `since.wishlist` puzzles from your wishlist for sale (plural)
  · `since.when.*` last night / this morning / yesterday / %days% days ago
- `divider.seen` You were here · `caught_up.title` You're all caught up · `caught_up.text` You've seen everything from
  the last 24 hours · `earlier.title` Earlier · %day% · `earlier.summary` records / photos (plural)
- `new_pill` {1}↑ 1 new|]1,Inf[↑ %count% new · `loading` Loading more… · `end` See everything on the Recent activity page
- Facts: `fact.pb` Personal best by %delta% · `fact.pb_first` First personal best on %pieces% · `fact.first_try` First
  try · `fact.rank` %rank% of %of% on this puzzle (ordinals per locale) · `fact.puzzle_record` Puzzle record ·
  `fact.own_best` Beat own time by %delta% · `fact.nth_result` %n%th puzzle · `fact.pieces_milestone` %n% pieces placed ·
  `fact.nth_of_brand` %n%th %brand% · `fact.first_of_pieces` First %pieces% ever · `fact.unboxed` Unboxed
- Cards: `card.grouped` {n} puzzlers finished %puzzle% · `card.grouped_meta` since %when% · fastest %time% ·
  `card.busy` %name% finished %count% puzzles %when% · `card.milestone` %name% reached %n% puzzles ·
  `card.achievement` %name% earned %badge% · `card.achievement_group` %count% puzzlers earned achievements %when% ·
  `card.listing.*` For sale / For swap / To lend · On your wishlist · `card.round_results` Results of %round% at
  %event% · %count% results · `card.beat_your_time` %name% beat your time on %puzzle% · `card.beat_your_time_meta`
  %time% vs your %yours% · `card.new_puzzles` %count% new puzzles in the catalogue · `card.events_weekend` This
  weekend: %count% events · `card.events_live` Live now · `card.day_numbers` %day%: %puzzles% puzzles · %puzzlers%
  puzzlers · `card.day_numbers_caption` last 14 days
- Menu: `menu.label` More actions · `menu.show_fewer` Show fewer like this · `menu.hide_player` Hide %name%'s posts ·
  `menu.open_puzzle` Open the puzzle · `menu.share` Share · `toast.fewer` You'll see fewer cards like this ·
  `toast.hidden` You won't see %name% in your feed · `toast.undo` Undo · `toast.customize` Customize feed ·
  `beaten.dismiss` Dismiss · `beaten.confirm` Stop showing these? You can turn them on again in Customize feed.
- Settings: `settings.title` Customize feed (≤ 22 columns, `NativeTitlesTest`) · `settings.reset` Reset ·
  `settings.done` Done · `settings.finishes_from` Finishes from · `settings.everyone` Everyone · `settings.my_country` My
  country · `settings.following` Following · `settings.show_in_all` Show in All · `settings.kind.*` (8 switches, the
  table above) · `settings.pieces` Piece counts · `settings.pieces.*` Under 500 / 500-999 / 1000-1499 / 1500+ ·
  `settings.hidden_players` Hidden players · `settings.show_again` Show again · `settings.no_country` Add your country
  to use this (link to the profile)
- Rails: `rail.today` Today in the community · `rail.today_numbers` %puzzles% puzzles · %puzzlers% puzzlers ·
  `rail.community` Community → · `rail.weekend` This weekend · `rail.trending` Trending puzzles
- Guests: `guest.following` Sign in to see the people you follow · `guest.customize` Sign in to customize your feed

The existing `hub.*` keys stay (flag off); `hub.recent_activity`, `hub.recent_favorites_activity`, `hub.no_favorites`,
`hub.not_logged` go at the flag's removal.

## Tests to add

- **Unit**: `FeedFactsCalculatorTest` (rank/of with verification-needing and opted-out times, pairs vs solo, puzzle
  record, PB = `PlayerMomentDetector`'s PB on the same data, own best, milestones, nth of brand, first of pieces,
  weights), `FeedAssemblerTest` (hour slices, following first, photos first, grouping, busy player, show-fewer
  sampling is stable, caught-up placement, earlier-day highlights cap, beat-your-time), `FeedCursorTest` (round trip,
  garbage → first page), `FeedSettingsTest` (defaults, forward-only seen, bounds), `HomeFeedFeatureTest`.
- **Handlers**: `RecordResultInFeedHandlerTest` (one row, idempotent on a second message, the skips: imports,
  tracker-less, unfinished, relay, history entry, …), `RefreshResultInFeedHandlerTest` (an edit recomputes, never
  creates), `RecordBadgeInFeedWhenEarnedTest` (flood guard), `RecordListingInFeedWhenListedTest`,
  `RecordRoundResultsInFeedWhenPublishedTest`, `RefreshFeedSystemCardsHandlerTest` (upsert, approved only, not
  secret), `BackfillFeedEventsHandlerTest` (a day twice = same rows; facts as of the time), `PruneFeedEventsHandlerTest`,
  cascade tests (delete a result / badge / listing → the row goes).
- **The add flow**: a test that saving a time through the add form's message queues `RecordResultInFeed` on the async
  transport (in-memory) and writes no `feed_event` row in the request; the existing add-form tests pass unchanged.
- **Controllers**: `HomeFeedControllerTest` (first page per chip, cursor pages, settings save 303/422, apps modal
  answer, show fewer / undo, hide / show player, stop beaten, seen beacon forward-only, chip remembered),
  `HomeFeedGateTest`, `HubControllerTest` (flag off: unchanged; a golden copy of today's Home markup for the flag-off
  path), `HomeFeedAchievementsTest`.
- **Guards**: the canary rows above; `HomeFeedQueryBudgetTest`; `NativeSnapshotPolicyTest`, `NativeTitlesTest`,
  `RefreshedPageRowIdsTest` (stable card ids), `NativeNoDeadTapsTest`, `SecretPuzzleRouteCanaryTest`,
  `SolvingTimeReadersAreClassifiedTest`.
- **JS (node)**: the controller's pure parts (cursor handling, pill counting, throttling of the beacons) in the
  existing node test setup.
- **Browser walk before merge** (Selenium of the dev stack / headless Chrome at 390 px through the iframe wrapper, with
  the iOS and Android user agents): first render without blip, infinite scroll, chips, sheet, ⋯ menu, "↑ N new"
  against a time added meanwhile, Back from a result detail (copy kept, no jump), desktop 992 and 1280 px, all six
  locales at 320-1440 px.
- Locally only `bin/worktree phpunit <files>` and `bin/worktree phpstan`; the full suite runs in CI.

## Build order (inside the phase)

1. `feed_event` + `feed_settings` entities, migration, values; `FeedFactsCalculator` with the shared PB builder.
2. Writers (events, handlers, routing), the add-flow test; backfill, system cards, prune + commands.
3. Read model: queries, cache, assembler, cursor; the gate (`HOME_FEED`).
4. Templates + controller for the first page (web phone first), then the endpoints and `home_feed_controller.js`.
5. Settings sheet (apps modal, phone offcanvas, desktop popover), ⋯ menu actions, beat your time.
6. Desktop rails; apps polish (overlay on Android, page cache hold, pill).
7. Canaries, budget, translations ×6, docs (`phase-2-feed.md` "As built", rule file, flag doc, TODO).
8. Backfill on the preview DB, browser walk, draft PR (crontab lines + the backfill command in its description).

## Rollout

1. Draft PR, web-visible → **waits for Jan's OK** (nobody merges for him). No Swift/Kotlin change → no app build.
2. After the merge and deploy: Claude adds the two crontab lines on lily.srv and runs
   `myspeedpuzzling:feed:backfill --days=30` once (one message per day on `imports`); checks row counts and the
   query plans on production.
3. Flag off for everyone but admins; Jan looks at Home as admin (web, iOS, Android).
4. Jan sets `HOME_FEED=1` on the box → everybody. Kill switch = `0` (the log keeps being written).
5. Flag removal a few weeks later (above).

## Risks

1. **The add flow.** The only new code in the add request is one async dispatch from a new `PuzzleSolved` handler; a
   failure there would fail the save. Mitigation: the handler has no reads and no branches; a test pins that it only
   dispatches; the async handler's failures retry on the transport and never touch the result.
2. **Privacy through the cache.** A cached everyone layer could serve one viewer's personal view to another.
   Mitigation: the cache is used only when the statement text carries no viewer-specific fragment and the settings are
   default; the key is the statement text + parameters; canaries run with the cache on (warm it as a bystander, then
   read as the blocker - the `TimesBoardSnapshotSwitch` pattern).
3. **Facts that disagree with the leaderboard** ("3rd of 214" while the puzzle page says 4th). Mitigation: the same
   rules (verification, opted-out, kinds), tests against `PuzzleTimes`; the card says the rank "at the time" with the
   date for older cards.
4. **Floods**: a membership start or an import earning many achievements at once, a seller listing 50 puzzles, a
   backfilled history. Mitigation: the badge flood guard, the history skip, listings grouped per seller per page
   ("Kate listed 12 puzzles"), group cards everywhere else.
5. **Beat-your-time noise**: a fast puzzler beats hundreds of people on a popular puzzle. Mitigation: read-time only,
   last 7 days, at most 3 a day per viewer (the rest grouped: "4 people beat your times this week"), the switch, and
   the confirm on dismiss (open question 2 for the exact rule).
6. **Class B interplay** (Back copy, morph, appended pages). Mitigation: the puzzle list's proven pattern (hold mark,
   `data-live-ignore`), `NativePageRefreshScriptTest`-style checks, the browser walk on both user agents.
7. **Query cost of grouping in PHP** with 150 rows per page. Mitigation: one statement, rows narrow, the cap; measured
   with production-sized data after the backfill on the preview DB.
8. **Merge conflicts with phase 1b (#688)**: it changes `templates/base.html.twig`, `HubControllerTest`, the
   translations and this project's README. Mitigation: the feed lives in new files; `hub.html.twig` and
   `HubControllerTest` get only additions; rebase on main after #688 merges.
9. **Two Homes while the flag exists** (maintenance). Mitigation: the old path is untouched and golden-tested; the flag
   goes within weeks.
10. **Async backlog**: 1,238 extra messages a day on `async` (1 a minute on average) - negligible; the backfill on
    `imports` at night.

## Open questions

1. **Scope**: Phase 2 pulls the Market listings (wishlist matches in All, all listings under Market) and the in-feed
   "Someone beat your time" card forward from Phase 3 (the master plan's Phase 3 listed them), because the Phase 2
   chips and Customize switches need them; the beat-your-time **notification** stays in Phase 3. Agreed?
2. **"Someone beat your time" - whose times count?** Proposed: any solo finish of the last 7 days faster than the
   viewer's best solo time on that puzzle, at most 3 cards a day (the rest in one "N people beat your times this week"
   card). Alternative: only when they overtook you (their previous best was slower than yours), or only people you
   follow.
3. **Late-logged results**: a result whose solve day is more than 7 days before it was logged gets no feed row (a
   history entry typed in by hand). 7 days, or another window (48 h, 30 days)?
4. **Achievements are members-only on profiles** (badges.md): the feed shows an achievement card only while its owner
   is a member, so free players' tiers never appear (they "accumulate silently"). Keep that rule in the feed? And the
   owner's own unrevealed tiers: hidden from the owner (the reveal invite stays) but shown to others at once?
5. **Retention**: plain and card-worthy finishes (weight 0-1) 90 days, PBs, records, milestones, achievements,
   listings, rounds and system cards 400 days?
6. **Last chip**: remembered per account (server-side, no flash, same on web and apps) - or per device?
7. **"Show fewer like this"** semantics: three levels per card kind (half → only people I follow → off), rare moments
   never hidden, Undo in a toast. Fine, or simply "off" on the first tap?
8. **"Hide this player's posts"** = mute in the feed only (Following chip included), not a block; undone in Customize
   feed. Agreed?
9. **Days**: the earlier-day pages and "this evening" follow the viewer's time zone; the global cards ("Yesterday:
   1,222 puzzles", "This weekend") use UTC days. OK?
10. **Live standings** in v1: a "Live now · <event> · Standings →" line on the weekend card while an event of today has
    public standings - or an embedded live standings card (bigger work, toolkit-v2 snapshot)?
11. **Level-ups and "a year on MSP"** moments: left out of v1 (no data in the log yet; Phase 3 moments)?
12. **Android Customize sheet**: the server's modal route now (shown as the shell's modal screen), a real M3 modal
    bottom sheet in the batched app build later?
13. **Captions**: the result's comment shown as a 2-line caption on finish cards (Recent activity shows it today) -
    yes?
14. **Guests on `/hub`** with the flag on get the Everyone feed (Following and Customize ask to sign in). Web guests
    land on the homepage anyway and the apps' guests on the welcome page - fine?
15. **Recent activity page** (`recent_activity`): unchanged in this phase; at the flag's removal keep it, or point it
    to Home?
16. **Who sees it first**: admins only (`ADMIN_ACCESS`), or moderators too?
17. **Backfill**: Claude runs the 30-day backfill on production after the deploy (one command, ~37k finish rows on the
    `imports` queue at night). OK?
18. **Piece buckets**: Under 500 · 500-999 · 1000-1499 · 1500+ (the mockup's "500, 1000, Under 500, 1500+" read as
    ranges, so a 750 or a 1200 belongs somewhere). OK?
19. **Endless or capped**: stop after ~12 pages with "See everything on the Recent activity page" (memory on old
    phones), or truly endless with older cards removed from the DOM?
20. **"Since you were here"** is written when Home has been visible for 2 s, at most every 5 minutes (one row update
    per account). OK?
21. **Pairs and teams** count in group cards ("18 puzzlers" counts people, a pair = 2) and get their rank among pairs
    / teams. OK?
22. **Defaults off**: the proposal's sheet shows "New puzzles in the catalogue" and "Day in numbers" **off** by default
    - so most players would never see those two cards. Keep them off, or on (the master plan lists both as v1
    cards)?
