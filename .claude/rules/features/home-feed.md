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
  - "src/**/ResultComments/**"
  - "src/**/*ResultComment*"
  - "src/**/*CommentsFeature*"
  - "src/**/*CommentsVisibility*"
  - "src/**/*ReactionsVisibility*"
  - "templates/result_comments/**"
  - "assets/**/result_comments*"
  - "assets/styles/_result-comments.scss"
  - "tests/**/ResultComments/**"
  - "docs/features/home-feed/phase-4-comments.md"
  - "templates/home_feed/**"
  - "assets/**/home_feed*"
  - "assets/styles/_home-feed.scss"
  - "docs/features/home-feed/**"
  - "tests/**/HomeFeed/**"
  - "tests/**/*HomeFeed*"
  - "src/**/ResultSocial/**"
  - "src/**/*Reaction*"
  - "src/**/*FasterThanYou*"
  - "src/Query/GetOvertakenPlayers.php"
  - "src/Query/GetResultStoryFacts.php"
  - "templates/result_social/**"
  - "assets/**/reactions*"
  - "assets/**/story_share*"
  - "assets/styles/_result-social.scss"
  - "tests/**/ResultSocial/**"
---

# Home feed (Home as the catch-up feed)

Loaded when you touch the feed's code, templates, assets or docs. Design of record:
`docs/features/home-feed/phase-2-feed.md` (plan, decisions D1-D22 and the design decisions, "As built"); the All
chip's ranking `docs/features/home-feed/ranking.md`; master plan `docs/features/home-feed/README.md`. Update them when
behaviour changes.

- **Always on since 2026-12-09** (the `HOME_FEED` flag is removed - feature_flags.md "Retired"): `hub` always renders
  `home_feed/feed.html.twig`; the old Recent activity Home is gone, the Recent activity page stays (D15). Every
  `hub_feed_*` route keeps only its own rules - guests get the reads and the seen beacon, Customize sends them to sign
  in, personal actions 404 (`HomeFeedGateTest` reads the routes from the router - a new one fails until listed with
  its guest rule).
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
- **Most recent first** (Jan 2026-12-09 evening, reverting "Balanced" - `ranking.md` top): All's last 24 h in strict
  time order, every finish shown; `FeedPlanner` only groups (one player's session of 3+ = busy card, one puzzle's 3+ results (never a pair's members) = puzzle
  group, counted and stacked by results, gaps < 45 min), a group at its newest row; facts only decorate. No lift, no score, no "N more".
- **Pages**: `GetHomeFeedRows::candidates()` (the window's narrow rows, same `conditions()`) + `GetFeedViewerSets`
  (the viewer's best solo time per puzzle; live) → groups → `pageRead()` of the page's time range only. The window is
  anchored at the page mark (uuid7, `fe.id <= mark`); the cursor = the last card's moment + first row id + mark
  (`FeedCursor::$pageMark`), 25 cards or 150 rows a page: no card twice or skipped. Infinite scroll: the sentinel
  `.hf-next` is observed 1.5 screens ahead, `fetchText()` loads the fragment (missing until 2026-12-09 - scrolling never
  loaded; `HomeFeedNewItemsScriptTest`). No cache
  for a signed-in viewer. **Earlier days** (Jan 2026-12-09, `ranking.md` "Earlier days complete"): each local day
  complete, read whole under the same mark, grouped by the same planner, paged by the same card keyset (cursor: a day's
  start = edge + `LAST_ID`, a card = moment + first row id; the window is `>= windowEdge()`, a day `< ` it), its header
  on its first page; an empty day = one probe to the next row's day. Endless: the web waits for "Show more"
  (`FeedPage::$showMore`) only past a week of earlier days (`ENDLESS_EARLIER_DAYS`, D19 replaced); the apps never.
  **Group rows load on open**: a busy card / puzzle group of 4+ (`FeedCard::opensLater()`) holds a lazy `turbo-frame`
  in its closed `<details>` (`_group_body.html.twig`, placeholder rows built like the rows - no jump), loaded from
  `hub_feed_group` (the rows' feed_event ids in the URL, `FeedRowIds`, read again through every All condition,
  `FeedQuery::$ids`; a canary surface). Other chips one card a row, 25 a page (Following scans 30 days). One caught-up marker (before the first card at or
  under the seen mark; else at 24 h), settled once across pages (`seen=done`); it marks where
  the part seen before this visit starts and only moves with that mark. Nothing after the mark (own rows aside) =
  "Nothing new since your last visit" instead of the "Since" line, no marker, `seen=done` for every later read (the pill
  never puts a marker under the cards it brings). The seen beacon goes after 2 s with the top in view (and on leaving if
  the top moved). "↑ N new"
  counts rows written after the read mark (uuid7 in the top cursor), never by moment; a tap plans only those rows and
  puts them on the very top, tinted 1.5 s; the list below never reorders; a session that grew to 3+ comes as one
  merged busy card and its old cards leave (`X-Feed-Replaces`). A guest's window rows: 30 s
  `HomeFeedGuestCache`. Beat your time (`GetBeatYourTime`, overtakes only, solo, 7 days, ≤ 3 + "N more", driven from
  the results tracked in 7 days - `GetBeatYourTimeTest` pins parity) on the first All page. Cards: "You: 41:12"
  (`extra.viewer_seconds`), "New puzzler · first puzzle logged". Counters `feed_daily_stats` (no player id; Redis
  per request via `FeedStatsRecorder`, daily `myspeedpuzzling:feed:snapshot-stats`); read-only
  `myspeedpuzzling:feed:replay` (replay / `--viewer --time`). `FeedWeight` changes need `myspeedpuzzling:feed:reweigh`.
- **Settings** `feed_settings` (`FeedSettings`, one row per player on the first change): the last chip (`last_chip`,
  Home opens on it - D6 reversed 2026-12-09; a tap saves it, `?chip=` wins, guests All), Finishes from, kind switches
  (`FeedCardKind` - only kinds that exist are listed: no dead controls), piece buckets, hidden players, dismissed beat
  cards, seen mark (forward only), `settings_version`. Every change is a `ChangeFeedSetting` (autosave, "Show fewer",
  Undo, "Stop showing these"); POSTs use the stateless CSRF id `home_feed`.
- **Look** (Jan 2026-12-09): the site's primary + `rgba($primary, .12)` only, no darkened reds (fact pills excepted
  until the badge rework); selected = tint + primary icon (row chips a primary edge, the desktop list none), dark text; compact rows
  (`.hf-row-card`: 64 px picture, name line, puzzle + right-aligned time, meta, facts; 8 px between cards, 12 px inside);
  below 460 px the posts are white edge-to-edge blocks on an 8 px `$gray-200` band with a soft shadow (no cards); group cards end in a "Show all N …" footer row; names, puzzles, brands and pieces are never cut (they wrap), and no " · " anywhere - the meta is icon items
  (`_meta.html.twig`);
  every card action in ⋯ (the beat card's too); members see the difficulty corner on puzzle pictures and the skill tier
  icon beside names (`HomeFeedTiers`, two statements a page, `home_feed_tiers()` in `_cards.html.twig`; none for
  opted-out or masked people); links `.hf-link-more`; standard components
  (pill = `btn btn-primary btn-sm rounded-pill btn-shadow`, toggles = `btn-check` + `btn-outline-secondary`); cards =
  card border + `$box-shadow-sm`; a name is always the card's strongest text. Group rows: puzzle picture + name + muted
  "who · pieces" + time, one block per player (`FeedCard::byPlayer()`), one row per puzzle with all its times
  (`FeedCard::byPuzzle()`, "×N" on the cover); a puzzle group opens fastest first (`rowsFastestFirst()`, relax last), its
  title bolds only the puzzle's name (sentence split around a marker, no `|raw`); under a full-width photo caption,
  event and post footer start at the photo's edge. Customize in the site modal: actions in the
  fixed `.modal-footer`. Phone-web chips bar = `position: fixed` under `--header-height` in a `.hf-chips-slot` of its height (the puzzle page's compact-bar approach; sticky spiked on iOS - Jan 2026-12-09); the apps keep sticky.
- **Platforms**: one template set (`templates/home_feed/`), branches by `is_web()` / `is_ios()` / `is_android()`. Apps:
  `#home-feed` is the held block of the class B route (`data-live-ignore` - the morph keeps chips, pages and scroll; new
  rows only via "↑ N new"), Customize is `NativePathConfiguration::FEED_SETTINGS_ROUTES` (modal, default detent, no
  pull-to-refresh), Done → `/refresh_historical_location`. Web: chips + left list / right rail from 992 / 1200 px,
  Customize in `modal-frame`, "Show more" past a week of earlier days (D19 replaced). Card ids are feed_event ids or hour+puzzle keys -
  never a player id. Statement budget pinned in `HomeFeedActionsTest`.

## Phase 3: applause, the post's footer, the story share card, "faster than you" notifications

Design of record `docs/features/home-feed/phase-3-reactions-share.md` (rules, Decisions, "As built", and first "As built:
the post's footer" - Jan's round 2, 2026-12-09).

- **Own switch `FEED_REACTIONS`** (`ReactionsFeature`: `isVisible()` session = admins or the flag; `isOnFor(isAdmin)`
  for a receiver / card owner without a session; Twig `reactions_visible()`) - the only switch left, the feed itself
  is always on. Every `result_social_*` route 404s while hidden (`ResultSocialGateTest` reads
  them from the router). Stateless CSRF id `result_social`.
- **Applause lives on the result** (`result_reaction`: time, player, kind `applause` (`ReactionKind`); ♡ "Want it" was
  removed 2026-12-09 in two releases - the code, then the `puzzle_id` column (`Version20261209211239`); **every reader
  filters `kind = 'applause'`** and a `kind=want` POST is a 404). One per player/result; no applause on one's own
  result (any member), a time that needs verification, an unfinished, relay or tracker-less result, or a secret puzzle
  (`GetReactableResult`, checked again under the lock in `SetResultReactionHandler`).
- **Blocks**: the owner blocked the reactor → accepted with the same answer, never notified, never named (the blocked
  side can't tell). Counts are unfiltered aggregates; names are filtered (`HiddenPlayers`), private reactors are one
  closing line "and N private puzzlers" with no id. Guests: the hands sign in, the count opens who applauded.
- **Counts**: one statement per page of finish cards (`result_reaction_feed_counts(cards)` in `_cards.html.twig`, never
  inside the guest row cache) or per result detail; `result_social_counts` refreshes a held block (apps, bfcache).
  Budgets in `ResultSocialQueryBudgetTest`.
- **Bell**: one `ResultReactions` row per (receiver, result) ever, reopened by a new reaction (one reactor at most once
  a day, limiter `reaction_notify_per_reactor`); no actor stored - `GetNotifications` reads the counts now and the
  newest applauder the reader may name (never private, never blocked either way - the push worker reveals nobody);
  left out once every reaction is withdrawn. Which reaction/faster rows exist is ONE fragment,
  `GetNotifications::socialRowsShown()` (the reader's own flags by `reader.id = :playerId` - correlated to
  `notification.player_id` Postgres seq-scans `player`) (flag or admin, a reaction still there, faster still true), used by the page
  CTE, the badge count and the oldest-unread read alike - never a filter after the LIMIT. Counts in that statement are `COUNT(rr.id)`: the bell-badge guard counts
  `COUNT(*)` statements. Push category `reactions` (on), limiters per result (6 h) and per receiver (8/day), none for a
  result older than 30 days.
- **"Faster than you"** (`FasterThanYou`): `RecordResultInFeedHandler` (live finishes only - the dedupe key stops the
  backfill and edits) dispatches `NotifyFasterThanYou` with a 60-minute `DelayStamp` (async); the handler re-checks the
  live row (same seconds and puzzle, not suspicious, no pending case, not raised by `SingleTimeSuspicionCheck`,
  finisher public) and asks `GetOvertakenPlayers::byFinish()` - phase 2's overtake rule from the finish (parity with
  `GetBeatYourTime` pinned in `NotifyFasterThanYouHandlerTest`), blocks either way, the beat switch (shared with the
  feed card), feed mutes, the flag per receiver, **only receivers who follow the finisher** (2026-12-10: all overtaken
  players measured ~18,100 bell rows a week on production, followers only ~2,100 - strangers stay on Home's card), ≤ 10
  per finish, 1 per puzzle and 3 per receiver per 24 h. Android has its own channels `reactions` / `faster` (silent) and
  `comments` (sound, no heads-up) - before them these fell into `messages`. The bell row shows only while still true (finisher public by own setting - `PrivateProfileAccess::sqlPublicByOwnSetting()` - and not opted out of rankings). Push category `faster` (off by default), titled by the puzzle.
- **The post's footer** (`result_social/_post_footer.html.twig`, only while `reactions_visible()` - else no footer):
  one row of actions under the text, **the same 20 px between every icon** (a count 4 px after its icon only when
  there is one - never an empty slot; 44 px targets / 48 dp from padding hanging into the row, never visible space):
  applause + count (`_reactions.html.twig`, Phosphor clapping hands `_applause_icon.html.twig`, grey outline / primary
  fill, 280 ms pop, label "Applaud Anna's finish"), comments (**`_comments_entry.html.twig` = THE phase-4 hook**: phase 4
  replaces its body, nothing else; today a bubble to the result detail on a post, nothing on the detail), edit for your
  own (the existing `edit_time` modal - never a new form); icons 2 px over 1.25 rem (`--post-icon`). **Share is in ⋯**
  (`_share_menu_items.html.twig`, `bi-box-arrow-up`: "Share link" for everybody, + "Story image" for the tracker of a
  public result) - the feed post's ⋯ in its name line, a ⋯ at the detail footer's right end. **The timestamp stays in the
  name line** (Jan: "put the 'ago' time back up"): `home_feed/_when.html.twig` = `FeedTimeWords::stamp()` ("2 h" → "Tue"
  → "8 Dec") on every feed card; the name line is a flex row, so a short name stays beside its avatar at 320 px. The
  detail keeps each attempt's date on its first line; its footer is actions only. `reactions_controller.js` chains one
  result's POSTs in tap order and posts the hands' label back for the morph.
- **On the profile** (Jan 2026-12-10, doc "On the profile"): Recent activity (`RecentActivity` with `isOnProfile` only)
  rows get THE footer (`result_social/_recent_activity_footer.html.twig`, `data-live-ignore` + `data-row-link-ignore`,
  guest return = the profile) for results `ReactionCounts::$reactable` says may be applauded
  (`GetReactableResult::sqlReactable()` = the gate as SQL, `GetReactableResultAgreementTest`); Solved puzzles shows
  counts only (`.result-social-count` facts, > 0, summed over the row's attempts) from `result_applause_totals()` /
  `result_comment_totals()` (no id cap). One statement per list for each: + 4 on the profile with both flags on, + 0
  off (markup byte-identical). Nothing on the puzzle page or leaderboards. Guards `ProfileSocialTest` + the canaries.
  The feed's group rows (puzzle group, busy, more) show the same counts-only group (`result_social/_count_group.html.twig`,
  every time of a "×N" row summed): ids of the inline groups read once per page in `_cards.html.twig`, a lazily opened
  group reads its own in `group_frame.html.twig` (Jan 2026-12-11) - `HomeFeedGroupCountsTest`.
- **Who applauded** (anyone, guests too - 2026-12-11; the count is the link): "You" first, then followed (★), then newest; header count from the same statement; phones the site
  modal sheet / the apps' native sheet, desktop web a popover of 8 + "See all" (`reactions_who_controller.js`,
  `?popover=1` + `Turbo-Frame: rx-popover`), the detail inline.
- **Story card** 1080×1920 JPEG (`ResultStoryCardRenderer`, Imagick; text laid out first, a contained picture never
  under the text - `ResultStoryCardRendererTest`; bump `VERSION` on any drawing change), the tracker's own public result only; signed URL per
  time + locale (`ResultStorySignature`, no session - the apps' share bridge downloads it), privacy checked live on
  every request, `private, no-cache`. Share page (web: Web Share API with the file, download fallback); apps: ⋯ →
  Share hands the image to the share bridge. og tags on the result detail while visible.
- **Settings**: Edit profile "In MySpeedPuzzling" switches (`feed_settings.notify_reactions`; "faster" = the feed's
  beat switch), the apps' push page lists the two categories only while visible - a hidden one keeps its stored value.
- **Guards**: `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `HtmlEscapingCanaryTest` (both bell rows print `raw`),
  the coverage lists, `ResultStoryCardControllerTest`, `PushComposerTest`. The privacy policy lines (applause only) are
  live; the flag goes on for everybody together with phase 4 (the footer's comment bubble).

## Phase 4: comments on results, opt-outs of comments and of applause

Design of record `docs/features/home-feed/phase-4-comments.md` (rules, Decisions, "As built").

- **Own switch `FEED_COMMENTS`** (`CommentsFeature`, the `ReactionsFeature` shape); every `result_comments_*` route
  404s while hidden (`ResultCommentsGateTest` reads them from the router). Stateless CSRF id `result_comments`.
- **Opt-outs on `player`**: `comments_opted_out`, `reactions_opted_out` ("Hide comments" / "Hide applause" in Features
  options). One decision service per feature - `CommentsVisibility` / `ReactionsVisibility::forViewer()` (session),
  `forReceiver(Player)` (writers, push) - asked by every surface: Twig `comments_shown()` / `reactions_shown()`;
  `reactions_visible()` keeps meaning the flag (Share, og, "faster"). **An opt-out only hides the feature from that
  player and stops their notifications - it never closes their results** (Jan 2026-12-10, D-optout-reach): others
  comment and applaud on them as on any result, also on a pair/team with an opted-out member (the other members are
  told as usual). Opted-out readers' rows leave list and badge in `socialRowsShown()`.
- **`result_comment`**: one level (parent always top level; a reply to a reply keeps `reply_to_id` - shown as "▸ Anna"
  read from that reply's own view, never a stored name, gone when the viewer isn't shown it), ≤ 1,000 chars (`ResultCommentText`), edit 15 min, soft
  delete (`deleted_at`, `deleted_by`), text kept 30 days then erased by `myspeedpuzzling:prune-deleted-comments`
  (daily on lily - crontab line with the deploy). FKs cascade with the result and the author; replies `SET NULL`.
- **Gate** = `GetReactableResult` extended (`commentable`, `closedForVerification`); owners comment on their own
  result too. Muted players refused (a calm `.rc-notice` under the field, no toast - also for the rate limits); rate limits
  `comment_per_player` (10/10 min), `_day` (100), `comment_per_result_player` (20/day, owners 60).
- **Thread rules 2-4 = `ResultCommentRules`** (one predicate for thread, counts and bell): not deleted, author not
  hidden for the viewer, not shadowed - a comment whose author any owner blocks is shown to its author only and notifies
  nobody (D-shadow). Counts = what the viewer is shown. A private author not revealed is "Hidden Puzzler" with no id,
  code, name, avatar or link in the DOM; report / block by comment id.
- **Surfaces**: the result detail's thread after the attempt list (`result_comments/_thread.html.twig`, guests get the
  count + sign-in line), the 💬 + count in the post footer (phase 3's hook `result_social/_comments_entry.html.twig`:
  the feed post opens the detail at `?focus=comments`, the opened attempt jumps to `#comments-<time>` (scrolled by `comments_jump_controller.js`, never followed: inside the
  site modal Turbo would load the page under it into the frame and close the modal), another attempt
  opens its detail; no bubble for a viewer who hid comments; flag off = phase 3's bubble), "Your comments" (`/my-comments`, linked from Features
  options when the player wrote one). Every POST answers a stream that morphs the whole thread and every
  `.rc-entry-n-<time>` count on the page; without the stream header a 303. A refused **edit** answers only its
  `rc-body-<id>` frame (typed text + message), Cancel = `result_comments_edit?cancel=1` (that frame only). "Show
  earlier" answers the frame that asked (`rc-earlier-<time>` or the nested `…-<first id>`). Counts on a page shown
  again from a cache: `result_comments_refresh_controller.js` → `result_comments_counts`. The comment head is a `<div>`
  (never `<header>`: the fixed ⋯ dropdown).
- **Composer**: the field and a round send icon in one frame (`.rc-input`, like the chat), Reply with `bi-reply`;
  focus on the footer's 💬 / applause = primary colour, no ring.
- **Bell**: the comment row's whole text opens the result page at the thread (`stretched-link`, `_top`, never the
  modal); the notifications page has a ⚙ to Edit profile `#notification-settings` (mute a type without hiding it).
  `ResultComments` (owners) and `ResultCommentReplies` (sub-thread participants minus the owners who got the
  owner row - only those who may still open the result, `PrivateProfileAccess::sqlResultOpenTo()`, at write time and in
  `socialRowsShown()`), one row per (receiver, result, type), reopened per comment, no actor; the newest comment and
  ITS author read live in one LATERAL (masked author = anonymous form, never another name with its words); push category
  `comments` (1 per result per 10 min, 20 a day). Switches `feed_settings.notify_comments` / `notify_comment_replies`.
- **Unread mark** (2026-12-11, doc "Unread mark"): "💬 5 **2 new**" (`.rc-entry-unread-<time>`, primary, `:empty` hidden)
  for a participant only (owner, or wrote a comment - live or deleted); new = shown (`ResultCommentRules`), not own,
  after `GREATEST(result_comment_read.read_at, own newest comment)`. Counted in the same `summariesFor()` statement (mark
  joined by its unique key, one LATERAL `COUNT … FILTER`) - no statement more on any page. Read by the detail thread's
  beacon (in view 1 s → `result_comments_seen` → `MarkResultCommentsRead`, lock `result-social:<time>`; also reads the
  two bell row types; sent once) and by writing; never by the feed. Counts endpoint returns `unread` + `labels` as ready
  text. Guards also `ResultCommentsUnreadScriptTest` (jsdom).
- **Guards**: `ResultCommentsTest`, `CommentNotificationsTest`, `CommentsOptOutTest`, `ReactionsOptOutTest`,
  `ResultCommentsQueryBudgetTest`, `ResultCommentsUnreadTest`, `CommentPluralsTest`, `GetResultCommentsTest` (rules 2-4
  and unread per viewer kind, through `TestingViewer`), `GetReactableResultAgreementTest` (the gate opens exactly what the result detail opens),
  `ResultCommentRateLimitsTest` / `CommentPushLimitsTest` (own in-memory limiters - never drain the shared ones), the
  canaries (Blocklist, PrivateProfile, HtmlEscaping, HomeFeed, TrackerlessTime). Privacy policy lines drafted, not added.

