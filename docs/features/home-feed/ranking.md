# Home feed ranking: "Balanced"

The All chip of Home's feed (`HOME_FEED`, still dark: admins only) picks and orders its cards with a score, and keeps
the order tied to time. Jan chose variant **B · Balanced** on 2026-12-09 from the proposal "A smarter Home feed that
stays in time order" (measurements on 30 days of production, a replay of 5-8 December through three variants, the
cost of every statement). Following, Photos, Records, Market and Events stay in plain time order: a chip is a filter,
and filters do not reorder.

## Most recent first (Jan, 2026-12-09 evening - the "Balanced" ranking reverted)

After the first afternoon with "Balanced" on production, Jan as a user: "previously it was changing very frequently and
saw what is new, now it seems like there was nothing new for the 35 minutes". His screen read, top to bottom: "2 more
finishes · 15:00-17:00 · fastest 57:39", Jasmine "43 min", Emma "48 min", YouYu "19 min" - the order jumped in time
and the 2-hour "N more" block hid fresh finishes. His decision: "the most recent first … (appreciated the grouping for
same people or same puzzle etc)". Also: "the infinite scrolling does not work, going to the end does not load more".

**As built now:**
- **Strict most recent first** on All's 24 hours: no lift (own and followed included), no selection, no "N more"
  leftovers - every finish is visible in time order. `FeedPlanner` is a grouping pass only:
  1. one player's session - 3+ finishes with gaps under 45 minutes - is one busy card (public players);
  2. of the rest, one puzzle with 3+ results (solving times - a pair's or team's result is one) with gaps under 45
     minutes is one puzzle group: "4 finishes of …", the pieces and brand on the icon meta line, the avatars plus "+N"
     = its results, one row each when expanded. A group left with fewer than 3 results at read time (a block, a private
     profile) shows them as cards of their own. (Fixed 2026-12-09: one team result of 4 people made "4 puzzlers
     finished … +3" over one row - the rule counted people, the stack counted distinct members, the rows were results);
  3. every other row its own card.
  A group sits at the moment of its newest row. Facts (record, personal best, "You: 41:12", "New puzzler") only decorate
  cards (`FeedCard::$reason` is own / followed / new_puzzler / rare / chip - the menu and the context line read it).
- **Pages:** a keyset over the cards - the last card's moment and first row id, plus the page mark (`FeedCursor`), 25
  cards or 150 rows a page. The window is still read whole and anchored at the mark, so every page groups the same rows:
  no card twice, none skipped, whatever group a row falls in.
- The caught-up marker goes before the first card at or under the seen mark (`placeSeenMarker()`); cards are no longer
  cut at the mark. "Nothing new" unchanged. "↑ N new" as below (on top, tinted, a grown session of any public player
  merged with `X-Feed-Replaces`).
- **Removed:** `FeedScore` and its test, `FeedCountryBaseline` and its cache pool, lifts, slots, the diversity pass,
  2-hour blocks, "N more" leftovers. `GetFeedViewerSets` reads only the viewer's best solo time per puzzle. The weight
  re-tune and the stored `first_result` fact stay (the weight now only names a finish "rare" for its menu; earlier
  days are complete since the section below).
- **Infinite scroll:** `home_feed_controller.js` called `this.fetchText()`, which had never existed (phase 2, #691): every
  next-page load threw, the `catch` turned the sentinel manual, and the list never grew by scrolling (the access log
  showed the same page-2 URL fetched again and again by the hidden "Show more" link). Now `fetchText()` exists, and a
  page that fails shows its "Show more" as a button for a retry. `HomeFeedNewItemsScriptTest` (jsdom, the real
  controller) scrolls two pages and fails one.

## Earlier days complete (Jan, 2026-12-09, later the same evening)

Jan: earlier days "COMPLETE and newest-first, with the SAME grouping as today's part"; infinite scroll continues through
them, stable, with the day headers; the weight-picked highlights go.

**As built:**
- **A day** is the viewer's local day (`HomeFeedReader::zoneOf()`; guests UTC) - the first earlier day only its part
  before the window. It is read whole (`GetHomeFeedRows::candidates()`, the same `conditions()` as every read, narrow
  columns) under the reading's page mark (`fe.id <= mark`), grouped by `FeedPlanner` exactly as the 24 hours (a
  session of 3+ = busy card, one puzzle by 3+ people = puzzle group, each at its newest row), paged by
  `FeedPlan::page()` (25 cards or 150 rows), then the page's rows read in full (`hydrate()`). The day's first page opens
  with its header ("Earlier · Monday 7 December - N records, N photos", counted over the whole day). A page never runs
  into the next day: the next day is the next page.
- **Cursors** (`FeedCursor`, the mark carried through every page, never a page number): a day's start is the edge where
  the page above ended + `LAST_ID` (the window's start, then each day's start); a card of a day is its moment + first
  row id - the day is the local day of that moment, the rest of the day under it is planned again from the same rows.
  `windowEdge()` is the window's start in whole seconds (what the statement compares): the window reads `>= edge`, an
  earlier day `< edge` - every row in exactly one part. A cursor without a mark (a tab from before) gets a fresh one.
- **Quiet days:** a day with nothing to show (a narrow "Finishes from", a quiet sandbox) costs one probe - the newest row
  under it over the rest of the log, `LIMIT 1` - and the read goes on with that row's day, so there is never a run of
  empty pages (at most 3 days a request). The log's end gives the end marker.
- **Endless** (D19 replaced, Jan: an "endless feed like Instagram/Facebook"): the web loads a week of earlier days by
  itself (`HomeFeedReader::ENDLESS_EARLIER_DAYS` = 7, counted from the window's edge), then each next page waits for
  "Show more" (`FeedPage::$showMore`) so the footer can be reached; "Show more" is otherwise only the retry of a page
  that failed and the no-JS link. The apps are endless to the 90-day end.
- **Removed:** `FeedAssembler::earlierDay()` and `EARLIER_DAY_CARDS` (12 highlights by weight, photos, own and
  followed), `FeedQuery::$highlightsOnly`. The partial index `custom_feed_event_big` (`weight >= 2`) served only them
  (docs/TODO.md).
- **Tests:** `HomeFeedRankingTest::testEarlierDaysAreCompleteMostRecentFirstGroupedAndPagedOnce` (three earlier days:
  every finish once across the pages, a row written after the reading on no page, most recent first across pages and
  days, each card under its day's header, a session = one busy card and a puzzle of three = one group, the web's
  "Show more" only past the week, the end marker). The canaries read an earlier day as before.
- **Seen in the preview** (2026-12-09, synthetic 4 days of ~87 finishes): 231 cards over three earlier days by scrolling
  alone on phone web, desktop web, iOS and Android user agents - no card twice, most recent first throughout.

## Group rows load on open (2026-12-09, again)

Built in 980429701 (+ the canary fix e6dac14ae), reverted in 19b27677b together with a "first page ~10 cards" change
(176536a70) that stays out; back now for the busy cards and puzzle groups of most recent first.

- A group of **4-300 finishes** (`FeedCard::LAZY_MIN_ROWS` / `LAZY_MAX_ROWS`: a busy card, a puzzle group, the rare
  "N more" of a player turned private since the plan; above 300 the ids would make the URL longer than the 8 KB a proxy
  may allow, so such a group - a whole event's puzzle - stays inline) holds a `loading="lazy"` turbo-frame (target `_top`) inside its closed `<details>`
  (`_group_body.html.twig`) - out of view until opened, so its rows never come with the page. Smaller groups stay
  inline.
- **Reserved height:** until the rows come, placeholder rows built like the real ones (a busy player's puzzle: 40 px
  picture, name line, sub line; a puzzle's person: one line) - the same height at every font size, so nothing jumps.
  Measured in the preview: 0 px between placeholder and rows on phone web, desktop web (where `rem` is 18 px), iOS and
  Android user agents; the rows came ~50 ms after opening. Since names and puzzles wrap instead of being cut (round 8),
  a row whose name runs onto a second line is taller than its placeholder - it grows below, never moves what is above.
- `hub_feed_group` (`HomeFeedGroupController`, gated like every `hub_feed_*` route): the rows' feed_event ids in the
  URL (`FeedRowIds`, 22 base64url characters each, at most 500), read again through every condition of the All chip
  (`FeedQuery::$ids`, `fe.id = ANY(:ids)`) - a made-up list shows nothing the viewer may not see; personal,
  `private, no-store`; 4 statements (+2 for a member's difficulty corners and skill tiers, `home_feed_tiers([card])`).
- **Apps:** Home is a class B refresh route; `#home-feed` is its held block (`data-live-ignore`) and a loaded
  `turbo-frame[src]` is never morphed (`native_page_refresh.js` `LOADED_PARTS`), so an opened group survives the
  refresh.
- **Tests:** `HomeFeedActionsTest::testAGroupsRowsLoadWhenItIsOpened` (a busy card of 6: lazy, no rows in the page,
  the frame's rows within 4 statements, a made-up list brings nothing, a wrong type 404s), `HomeFeedGateTest` (the
  route), `HomeFeedCanaryTest` (every page read with its frames; the frame itself a surface, "N more" and puzzle group).
- **Size and speed.** Most recent first has no "N more" bodies any more (they were the 200 KB of 372 that the first
  build saved), so the saving is now only the rows of busy cards and puzzle groups. Local preview (capped container,
  guest, synthetic data, lazy rows on / off): a first page holding a session of 8 and a puzzle of 6 people 209 / 216 KB;
  every page from the window to the log's end 846 / 866 KB; TTFB within noise (31-40 ms p50 either way). Production:
  "Measured on production (2026-12-09, guest)" below. No signed-in measurement on production this time.

## Measured on production (2026-12-09, guest)

25 sequential guest GETs of `/en/hub` from inside the production web container (`curl` against the app's own port with
a browser user agent - the app's time, no network, the bot protection not involved), the first one warming the 30 s
guest layer:
- **Before this change** (most recent first, `HOME_FEED` already 1, earlier days as highlights, group rows inline):
  161 KB, TTFB p50 35 ms, p90 38 ms (the first request 98 ms). The guest's first page held 25 single finish cards and no
  group, so lazy rows could not change it.
- **After** (2e24dba5a): 184 KB, TTFB p50 47 ms, p90 61 ms (the first request 101 ms). The page held one lazy group,
  whose rows (7.3 KB) now come on open in 8 ms. Not one change's effect: 40dbefcd8 (names never cut, icon meta) went
  live between the two runs and the 24 hours held other cards, so the 12 ms and 23 KB are not this change's cost.
- **Pages:** the 24 hours were 29 pages (~720 cards) that evening, a next page 100-113 KB; over 30 pages no card twice
  and every card most recent first; page 30 opened the first earlier day (Tuesday 8 December).
- A signed-in measurement from Jan's browser is still open (docs/TODO.md).

The sections below describe "Balanced" as it was built and measured on 2026-12-09; they are history now.

## Jan's decisions (2026-12-09)

1. **Variant B · Balanced.**
2. **Lifts:** up to 2 h for the viewer's own finishes and people they follow, 1 h for records and milestones, 20 min for
   everything else. A fixed number of minutes, never a score that decays with the clock: reloads and pages never
   reshuffle.
3. **The viewer's own time** on cards of puzzles they solved: "You: 41:12" - the compact time, the fact style
   (`result-fact`), no faster/slower words. Not on their own cards.
4. **A card for a new puzzler's first result:** public profiles only, at most one per 2 hours.
5. **Weight re-tune:** "beat own time by ≥ 10 %" moves from weight 2 to 1; the stored rows re-weighed once
   (`myspeedpuzzling:feed:reweigh`).
6. **Leftovers per 2-hour block:** 12 "N more" cards a day instead of 24.
7. **No feed cache for signed-in players**, as long as a fresh first page renders fast; infinite scroll asks for the
   next page early and never jumps. The "Someone beat your time" statement rewritten (its cost was most of the page's).
8. **`feed_daily_stats`:** aggregate counters, no player ids.

## The score (`FeedScore`)

Worked out when the feed is read, from the facts stored on the row and the viewer's own lists. No score is stored, so
a weight is a code change, never a backfill.

    S = N notable + P photo + min(R you, 60) + V novelty      a card of its own needs S ≥ 25 (after the penalties)

| N - notable (facts) | points | R - you | points |
|---|---|---|---|
| Puzzle record (≥ 10 solvers) | 60 | Puzzled with you (a pair/team partner, not hidden) | 30 |
| Milestone (50th… puzzle, 100k… pieces) | 50 | You solved this puzzle | 15 |
| First 1000+ ever | 40 | On your wishlist / in your collection | 15 / 8 |
| Personal best on the piece count | 25 + gain % (≤ 15) | Your country (a country with ≥ 10 % of all finishes) | 8 (3) |
| Top 3 with ≥ 10 solvers | 25 / 20 / 15 | Within your usual piece counts (p10-p90) | 4 |
| Top 10 % with ≥ 20 solvers | 12 | **V - novelty** | |
| Brand count 50+ / 10, 25 | 20 / 8 | A rarely seen country (< 1 finish a day, 30 days) | 10 |
| Beat own time by ≥ 10 % | 10 | A new puzzler's first result (choosing among them) | 25 |
| At an event | 8 | **P** - a finish photo shown to the viewer | 15 |
| 2000+ / 1000+ pieces | 8 / 4 | | |
| First try | +3, only next to another fact | | |

- R is capped at 60 and is 0 for a masked actor (no "Puzzled with you" can name anybody). Follower counts and
  reactions are never inputs.
- A switched-off kind (Records, Milestones, Finish photos) earns nothing, as `FeedScore::effectiveWeight()` (the old
  `FeedAssembler::effectiveWeight()`, which now delegates to it).
- The country baseline (`FeedCountryBaseline`): `community_scope_stats.solves30d` per country (the 15-minute community
  cron; it counts imports too, close enough for a flag), an hour in `home_feed_baseline_cache`.

## The plan (`FeedPlanner`, `FeedPlan`)

PHP only, no SQL and no clock: the same rows and context always give the same plan.

- **Units.** Every row belongs to one absolute 2-hour UTC block and one part: new since the seen mark, or seen before
  (no seen mark = one part). Every multi-row card is cut at both edges.
- **In this order, newest hour first:**
  1. own and followed finishes - always a card; a session of 3+ (gaps under 45 min) in one unit is one busy card;
     lift 120;
  2. rare moments (stored weight 3 after the switches: a record of ≥ 10, a milestone, a first 1000+) - always a card;
     one player's rare rows in one unit are one streak (rendered by the busy card); lift 60;
  3. one new puzzler's first result per block (the best by score), taking one of its hour's slots; lift 20;
  4. the best of everyone per UTC hour: 1 slot (< 40 rows in the hour), 2 (< 90), 3 (90+), greedy by S minus the
     penalties - −30 per earlier card of the player in the window, at most 2 such cards a player, −15 when the puzzle
     already has a card in the block, −40 when the player's session (3+) already has one; S ≥ 25; lift 20;
  5. per unit the leftovers: one busy player (3+ rows, public) or else one puzzle group (3+ people, a pair counts 2),
     then one "N more" with the rest. Lift 0.
  Wishlist listings and round results in All are cards of their own (lift 0).
- **Order** (`FeedPlan::order()`): split first - the new part, then the seen part; each by moment + lift (ties: newer,
  a finish before a group, the row id); then the diversity pass - never three cards of one player in a row, never two
  of one puzzle side by side: swap with the next card that fits, at most 3 places down, never across the part.
- **Pages** (`FeedPlan::page()`): whole blocks until the page holds 25 cards or 150 rows (a group card inlines its
  rows: 400 made a 614 KB first page on production; at least one block). The page ends at a block edge.

## Reading it (`HomeFeedReader`)

- **The page mark.** The first All page makes a uuid7 just before reading; the window is the 24 hours up to its moment
  (or the clock's, if earlier - tests freeze the clock) with `fe.id <= mark`. The next page's cursor
  (`FeedCursor`, "moment|id|mark") carries the block edge where the page ended and the mark, so every page plans exactly
  the same rows and takes the blocks under its edge: **no row twice, none skipped**. A row written after the mark is
  only ever in "↑ N new". A cursor without a mark is an earlier day (or a tab from before the ranking: planned again
  from a fresh mark, under its moment). A mark older than a week or no uuid7 → a fresh one.
- **Statements on the first signed-in page:** settings, the window's rows (`GetHomeFeedRows::candidates()` - the same
  `conditions()` as every feed read, narrow columns, ≤ 5,000 rows), the viewer's lists (`GetFeedViewerSets`, one
  `UNION ALL`, live), the page's rows in full (`pageRead()` over the page's time range, live - privacy is checked again
  there, a row gone since drops out of its card), "Since your last visit", beat your time. `HomeFeedActionsTest` pins
  11 for the whole signed-in Home. A guest's window rows share the 30-second everyone layer (with the mark they were
  read with); the page's rows are read live. Nothing else is cached for a signed-in viewer (decision 7).
- **The caught-up marker** sits between the two parts (`placeSeenMarker()` finds the first card of the seen part);
  "Nothing new since your last visit" is decided on the window's rows, as before.
- **"↑ N new"** (`newerPage()`; Jan 2026-12-09: "I clicked and nothing displayed because the algorithm put it under the
  post that was on 1st position"): the rows written after the top mark, planned on their own (one part, every block)
  and put **on the very top** by `home_feed_controller.js` (`putOnTop()`: prepend, above everything on screen whatever
  their score or lift), each tinted 1.5 s (`.hf-card-new`, the primary tint fading to white; still under reduced
  motion), then a scroll to the top (instant under reduced motion). The list below never reorders; a reload ranks
  everything again. Every counted row is in the block exactly once: a card, its block's group or its own "N more".
  **A session that grew:** when the new finishes of a followed player (or the viewer) continue a session already on
  screen (gaps under 45 min) and make it 3+, the block holds one busy card of the whole session, and the cards it
  replaces leave the list (`FeedPage::$replaces` → header `X-Feed-Replaces`: `feed-card-<id>` / `feed-busy-<id>` of the
  old rows) - never the same finish twice (`mergeGrownSessions()`, one statement more on a tap). A leftover busy player
  in "N more" is not merged. Card ids are the first row's feed_event id
  (`feed-card-` / `feed-busy-` / `feed-group-` / `feed-more-`), unique because every row is in one card.
  Pinned by `HomeFeedNewItemsScriptTest` (jsdom, the real controller) and `HomeFeedRankingTest`.
- **Cards:** `FeedCard::$extra['viewer_seconds']` on a finish card of somebody else on a puzzle the viewer has a solo
  time on → "You: 41:12" (`home_feed.fact.your_time`, `home_feed_delta()`); `FeedFacts::$firstResult` on a public
  actor → "New puzzler · first puzzle logged" (`home_feed.fact.first_result`); a group's time span is its 2-hour block
  (`extra.span`). Own and followed busy cards have no "Show fewer" / "Hide".
- **Infinite scroll:** the next page is asked for 1.5 screens ahead (the observer's `rootMargin`); its place
  (`.hf-next`, 112 px) is held from the start and the skeleton fades in after 300 ms - no pop, no jump.

## Write side

- `FeedFacts::$firstResult` (`first_result`): the actor's first result ever (`FeedFactsCalculator`, nth = 1). Rows
  written before 2026-12-09 never carry it: the 24 h window fills itself within a day.
- `FeedWeight`: "beat own time by ≥ 10 %" alone is weight 1. `myspeedpuzzling:feed:reweigh [--days=90]` dispatches
  `ReweighFeedEvents` (not routed): the stored weights recomputed with `FeedWeight::of()` a UTC day at a time, only
  changed rows written (a documented bulk UPDATE), idempotent.

## "Someone beat your time" (`GetBeatYourTime`)

Driven from the window: the results tracked in the last 7 days (the `tracked_at` index) on puzzles the viewer has a
solo time on, each with its feed row, then the viewer's earlier times by a hash join. Every fragment as before
(public actor, not secret, not hidden, not muted, not dismissed, not opted out, solo / timed / not needing
verification / finished / no relay). `GetBeatYourTimeTest` pins it to the statement before (kept in the test) for
every fixture viewer, with blocks, mutes and dismissals.

## How we'll know (`feed_daily_stats`)

- Table `feed_daily_stats` (`FeedDailyStat`): `day`, `platform` (web / ios / android), `chip` (or `any`), `metric`,
  `count`; unique (day, platform, chip, metric). **No player id, no per-person row**; kept forever.
- Metrics: `page_1` … `page_7`, `page_8_plus` (pages read by number - the `?page=` of the next-page URL, never in the
  cursor), `caught_up` (the marker reached), `chip_view`, `card_<type>` and `card_finish_<reason>` (cards shown),
  `visit_guest` / `visit_first` / `visit_back_1h` / `_1d` / `_7d` / `_later` (first All page by the seen mark's
  age), `new_pill_tap`, `show_fewer`, `hide_player`.
- Counted per request into `FeedStatsRecorder` (ResetInterface), written after the response by `FeedStatsSubscriber`:
  one Redis pipeline on `redis-state` (`RedisFeedStatsCounter`, hash `feed_stats:{Ymd}`, kept 3 days). Copied daily by
  `myspeedpuzzling:feed:snapshot-stats [--days=2]` (`SnapshotFeedStats`, not routed) - a GREATEST upsert, idempotent.
  Cron on lily: `57 2 * * *`.
- Return visits over weeks stay in `player_activity_day` (D1/D7 before and after the flag).

## Replay and timing (`myspeedpuzzling:feed:replay`)

Read-only, no message. `--days=7`: the plan of each of the last full UTC days for a guest with the default settings -
cards per 24 h, kinds, the largest jump, the longest run of one player, planning time. `--viewer=<id> --time=25`: the
first page built 25 times for that player (no Twig) with p50/p90 of the whole and of its statements.

## Tests

`FeedScoreTest` (each weight, first try alone = 0, a bare rank 1 = 0, R capped and silent for a masked actor, big and
rare countries, the switches), `FeedPlannerTest` (a replayed day at production's hourly volume: no clock, every row once
over the pages, pages at block edges, lifts bounded, nothing crosses the seen mark, diversity, binge → busy, records →
streak, a session cut at the mark, slots by volume, one "N more" per block, one new puzzler per block, 60-120 cards),
`HomeFeedRankingTest` (pages 1..n are the day once; a row written between pages only in "↑ N new", which holds exactly
it; "You: 41:12" and the new puzzler in the HTML), `GetBeatYourTimeTest` (parity), `HomeFeedStatsTest`,
`HomeFeedWritersTest` (first_result, the reweigh), `FeedWeightTest`, `FeedCursorTest` (the page mark),
`FeedReplayConsoleCommandTest`. The canaries (`HomeFeedCanaryTest`, blocklist, private profiles) run the planned pages.

## Replay of production (2026-12-09)

The PHP planner over the four replayed days (5-8 December, hashed rows of the proposal; the new-puzzler signal
approximated as a newcomer's first row in the window, like `sim.py`):

| viewer | Sat | Sun | Mon | Tue | largest jump | longest same-player run |
|---|---|---|---|---|---|---|
| guest | 101 | 101 | 82 | 84 | 59 min | 2 |
| newcomer (follows nobody) | 101 | 102 | 83 | 84 | 116 min (own) | 2 |
| typical (DE, follows 5) | 107 | 108 | 88 | 87 | 119 min (followed) | 2 |
| heavy (US, follows 29) | 115 | 108 | 89 | 87 | 119 min | 2 |

Planning took 4-11 ms per 24 h in a development container. The feed as built gave 113-145.

## Measured on production (2026-12-09, after the deploy)

- **Re-weigh** (`myspeedpuzzling:feed:reweigh`, run once with Jan's OK): 32,868 finish rows read, **2,683 weights
  changed** (2 → 1, exactly the read-only estimate). Weight ≥ 2: **20.5 % → 12.3 %** (5,834 → 3,151 rows); weight ≥ 1
  unchanged at 28.2 %; weight 3 unchanged (889).
- **Cards per 24 h** (`feed:replay`, a guest with the default settings, real days): Sun 6 Dec 98 (1,380 finishes),
  Mon 7 Dec 80 (989), Tue 8 Dec 80 (986) - 12 "N more" a day, longest same-player run 2, largest jump 59 min. The
  feed as built gave 113-145.
- **"Someone beat your time"**, `EXPLAIN ANALYZE` read-only, warm: the statement before 30-34 ms (heavy viewer, 1,152
  puzzles solved) and 40-45 ms (typical, 90 solved); rewritten 11-17 ms and 4-6 ms. In the timed first page: 8-16 ms.
- **First page, data** (`feed:replay --viewer --time=25` in a web container, p50, no Twig): 60-66 ms - window rows
  20-21 ms, viewer lists 5-11 ms, planning 5 ms, beat 8-16 ms, the rest (settings, the page's rows, "Since") ~15 ms.
- **First page, whole** (Jan's signed-in Home from the browser, 25 runs, network RTT 22 ms subtracted): before the
  ranking 134 ms TTFB p50 (~112 ms server). With a page budget of 400 rows the first page was 614 KB and 185 ms
  (~160 server); with 150 rows **363 KB, 163 ms TTFB p50 (~141 ms server), p90 208**; the next page 135 ms p50.
  Target was < 150 ms total and < 60 ms DB: **not met yet** (docs/TODO.md).

## Not built (docs/TODO.md "Home feed ranking")

Reason chips and "Why am I seeing this?", a dedicated streak card ("Noah set 3
puzzle records today" - the busy card shows it now) and a "New · since 20:41" label over the "↑ N new" block, the per-actor caps of the new block seeded from the list, the admin-only
`?feed_rank=` comparison, the mutual-follow ordering.
