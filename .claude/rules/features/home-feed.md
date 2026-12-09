---
paths:
  - "src/**/HomeFeed/**"
  - "src/**/*FeedEvent*"
  - "src/**/*FeedSetting*"
  - "src/**/*InFeed*"
  - "src/ConsoleCommands/Feed*ConsoleCommand.php"
  - "src/Value/FeedC*"
  - "src/Value/FeedE*"
  - "src/Value/FeedF*"
  - "src/Value/FeedP*"
  - "src/Value/FeedQ*"
  - "src/Value/FeedR*"
  - "src/Value/FeedW*"
  - "src/**/*HomeFeed*"
  - "src/**/*FeedPlayer*"
  - "src/**/MarkFeedSeen*"
  - "src/**/GetBeatYourTime.php"
  - "src/**/GetFeedViewerSets.php"
  - "src/**/*FeedDailyStat*"
  - "src/**/*FeedStats*"
  - "src/**/ReweighFeedEvents*"
  - "src/**/*BeatenTime*"
  - "src/**/*FeedRefresh*"
  - "src/**/*FeedHidden*"
  - "src/Controller/HubController.php"
  - "templates/home_feed/**"
  - "templates/hub.html.twig"
  - "assets/**/home_feed*"
  - "assets/styles/_home-feed.scss"
  - "docs/features/home-feed/**"
  - "tests/**/HomeFeed/**"
  - "tests/**/*HomeFeed*"
---

# Home feed (Home as the catch-up feed)

Loaded when you touch the feed's code, templates, assets or docs. Design of record:
`docs/features/home-feed/phase-2-feed.md` (plan, decisions D1-D22 and the design decisions, "As built"); the All
chip's ranking `docs/features/home-feed/ranking.md`; master plan `docs/features/home-feed/README.md`. Update them when
behaviour changes.

- **Ships dark** behind `HOME_FEED` (`HomeFeedFeature::isVisible()` = admins, or the flag on; feature_flags.md). Off:
  `hub` renders today's `hub.html.twig` statement for statement; every `hub_feed_*` route 404s (`HomeFeedGateTest` reads
  them from the router - a new route fails until listed). The writers, backfill and prune run whatever the flag says.
- **The log** `feed_event` (append-only, `FeedEvent`): `kind` (`FeedEventKind`), `dedupe_key` unique (`finish:<time>`,
  `listing:<id>`, `round:<id>`), `occurred_at` (finish = `tracked_at`), actor (FK cascade), `participant_ids` jsonb
  (actor + registered pair/team members, GIN `custom_feed_event_participants` - filter with one
  `participant_ids @> '["<uuid>"]'` per id, never `?|`: DBAL reads `?` as a parameter), `actor_country`,
  `competition_id` (no FK), FKs cascade to the result / listing / round, `pieces_count`, `weight` 0-3 (`FeedWeight`),
  `facts` jsonb (`FeedFacts`, never names or another player's id). Pruned at 90 days (`myspeedpuzzling:feed:prune`).
- **Writers never slow the add form**: `QueueFeedEventWhenPuzzleSolved` (sync `PuzzleSolved`) and the two refresh
  queuers only dispatch `RecordResultInFeed` / `RefreshResultInFeed` (routed `async`); the add handlers are untouched.
  `FeedResultRows::belongsInFeed()` = tracker, not imported, not a bulk "Mark as solved" backlog, finished, not a relay
  leg, solve day ≤ 7 days before logging (D3); imports and bulk queue nothing (`PuzzleSolved::$newsworthy`), an edit
  that breaks the rule removes the row. Facts by `FeedFactsCalculator` "as of" `tracked_at` (live, edit refresh and backfill alike - two
  statements a result). `PuzzleListedForSale` (recorded by `SellSwapListItem`, async) → one listing row per listing
  ever; `OfficialRoundResultsPublished` → one row per round. No achievement rows in v1. Backfill
  `myspeedpuzzling:feed:backfill --days=N [--sync]` (one message a day on `imports`, `ON CONFLICT DO NOTHING`).
- **Privacy is read time only**: `GetHomeFeedRows` (one keyset statement over `(occurred_at, id)`) carries HiddenPlayers
  (actor, team, seller), `PrivateProfileAccess::sqlIsPublic('actor')` (own rows always), masked members with no id
  (`FeedMember::masked()`), `suspicious = false`, `PuzzleSecrecy`, `IsCompetitionPubliclyVisible`, photos through
  `ResultPhotosVisibility`, the marketplace's listing rule + private-to-viewer and marketplace-banned sellers out, the
  feed mutes (`feed_settings.hidden_player_ids`). Guards: `HomeFeedCanaryTest` (blocked, private, needs verification,
  Hidden players list) - **add a new feed surface there**.
- **Ranking "Balanced"** (Jan 2026-12-09, `ranking.md`): All's last 24 h are planned by `FeedPlanner` (PHP only, no
  clock) with `FeedScore` (S = notable + photo + min(you, 60) + novelty, ≥ 25; no stored score - weights are code).
  Units = absolute 2-hour UTC blocks × part (new since the seen mark / seen); multi-row cards never cross one. Own and
  followed always (session 3+ = busy card, lift 120 min), rare always (one player's in a block = streak via the busy
  card, lift 60), one new puzzler's first result per block (`first_result` fact, public only, takes an hour slot), the
  hour's best of everyone in 1-3 slots by volume with penalties (lift 20), per unit one busy/group + one "N more".
  `FeedPlan::order()`: part first, then moment + lift, then the diversity pass. A lift is minutes, never decay.
- **Pages**: `GetHomeFeedRows::candidates()` (the window's narrow rows, same `conditions()`) + `GetFeedViewerSets`
  (viewer's puzzles + best solo time, partners, wishlist, collection; live) → plan → `pageRead()` of the page's time
  range only. The window is anchored at the page mark (uuid7, `fe.id <= mark`); the cursor carries the block edge +
  mark (`FeedCursor::$pageMark`), a page = whole blocks until 25 cards or 150 rows: no row twice or skipped. No cache
  for a signed-in viewer. The first All page takes ~10 cards (`FeedAssembler::FIRST_PAGE_CARDS`), the next ones 25
  (asked 1.5 screens ahead). A group of 4+ finishes loads its rows on open: a lazy `target="_top"` frame in the closed
  `<details>` → `hub_feed_group` (the rows' feed_event ids, `FeedRowIds`; read again through every condition,
  `FeedQuery::$ids`); the canary reads every page with its frames. Then one earlier local day per page (`FeedAssembler::earlierDay()`, `highlightsOnly`,
  ≤ 12 cards); other chips one card a row, 25 a page (Following scans 30 days). One caught-up marker (between the
  parts; else at 24 h), settled once across pages (`seen=done`); it marks where
  the part seen before this visit starts and only moves with that mark. Nothing after the mark (own rows aside) =
  "Nothing new since your last visit" instead of the "Since" line, no marker, `seen=done` for every later read (the pill
  never puts a marker under the cards it brings). The seen beacon goes after 2 s with the top in view (and on leaving if
  the top moved). "↑ N new"
  counts rows written after the read mark (uuid7 in the top cursor), never by moment; a tap plans only those rows and
  puts them on the very top (above any lifted card), tinted 1.5 s; the list below never reorders; a followed session
  that grew to 3+ comes as one merged busy card and its old cards leave (`X-Feed-Replaces`). A guest's window rows: 30 s
  `HomeFeedGuestCache`. Beat your time (`GetBeatYourTime`, overtakes only, solo, 7 days, ≤ 3 + "N more", driven from
  the results tracked in 7 days - `GetBeatYourTimeTest` pins parity) on the first All page. Cards: "You: 41:12"
  (`extra.viewer_seconds`), "New puzzler · first puzzle logged". Counters `feed_daily_stats` (no player id; Redis
  per request via `FeedStatsRecorder`, daily `myspeedpuzzling:feed:snapshot-stats`); read-only
  `myspeedpuzzling:feed:replay` (replay / `--viewer --time`). `FeedWeight` changes need `myspeedpuzzling:feed:reweigh`.
- **Settings** `feed_settings` (`FeedSettings`, one row per player on the first change): Finishes from, kind switches
  (`FeedCardKind` - only kinds that exist are listed: no dead controls), piece buckets, hidden players, dismissed beat
  cards, seen mark (forward only), `settings_version`. Every change is a `ChangeFeedSetting` (autosave, "Show fewer",
  Undo, "Stop showing these"); POSTs use the stateless CSRF id `home_feed`.
- **Look** (Jan 2026-12-09): the site's primary + `rgba($primary, .12)` only, no darkened reds (fact pills excepted
  until the badge rework); selected = tint + primary icon (row chips a primary edge, the desktop list none), dark text; compact rows
  (`.hf-row-card`: 64 px picture, name line, puzzle + right-aligned time, meta, facts; 8 px between cards, 12 px inside);
  every card action in ⋯ (the beat card's too); links `.hf-link-more`; standard components
  (pill = `btn btn-primary btn-sm rounded-pill btn-shadow`, toggles = `btn-check` + `btn-outline-secondary`); cards =
  card border + `$box-shadow-sm`; a name is always the card's strongest text. Group rows: puzzle picture + name + muted
  "who · pieces" + time, one block per player (`FeedCard::byPlayer()`), one row per puzzle with all its times
  (`FeedCard::byPuzzle()`, "×N" on the cover). Customize in the site modal: actions in the
  fixed `.modal-footer`. Phone-web chips bar = `position: fixed` under `--header-height` in a `.hf-chips-slot` of its height (the puzzle page's compact-bar approach; sticky spiked on iOS - Jan 2026-12-09); the apps keep sticky.
- **Platforms**: one template set (`templates/home_feed/`), branches by `is_web()` / `is_ios()` / `is_android()`. Apps:
  `#home-feed` is the held block of the class B route (`data-live-ignore` - the morph keeps chips, pages and scroll; new
  rows only via "↑ N new"), Customize is `NativePathConfiguration::FEED_SETTINGS_ROUTES` (modal, default detent, no
  pull-to-refresh), Done → `/refresh_historical_location`. Web: chips + left list / right rail from 992 / 1200 px,
  Customize in `modal-frame`, "Show more" for earlier days (D19). Card ids are feed_event ids or hour+puzzle keys -
  never a player id. Statement budget pinned in `HomeFeedActionsTest`.
