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
  - "src/Value/FeedM*"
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
  - "src/**/*CommentsVisibility*"
  - "src/**/*ReactionsVisibility*"
  - "src/**/PuzzleQa/**"
  - "src/**/*PuzzleQa*"
  - "src/**/*PuzzleQuestion*"
  - "src/**/*QuestionForYou*"
  - "src/**/*QuestionsForYou*"
  - "src/**/*PuzzleTip*"
  - "templates/puzzle_qa/**"
  - "assets/**/puzzle_qa*"
  - "assets/styles/_puzzle-qa.scss"
  - "assets/**/feed_question*"
  - "tests/**/PuzzleQa/**"
  - "templates/result_comments/**"
  - "assets/**/result_comments*"
  - "assets/styles/_result-comments.scss"
  - "tests/**/ResultComments/**"
  - "docs/features/home-feed/phase-4-comments.md"
  - "docs/features/home-feed/phase-5-puzzle-qa.md"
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
  - "assets/**/result_share*"
  - "assets/styles/_result-social.scss"
  - "tests/**/ResultSocial/**"
---

# Home feed (Home as the catch-up feed)

Design of record:
`docs/features/home-feed/phase-2-feed.md` (plan, decisions D1-D22 and the design decisions, "As built"); the All
chip's ranking `docs/features/home-feed/ranking.md`; master plan `docs/features/home-feed/README.md`. Update them when
behaviour changes.

- **Always on since 2026-12-09** (the `HOME_FEED` flag is removed - feature_flags.md "Retired"): `hub` always renders
  `home_feed/feed.html.twig`; the old Recent activity Home is gone, the Recent activity page stays (D15). Every
  `hub_feed_*` route keeps only its own rules - guests get the reads and the seen beacon, Customize sends them to sign
  in, personal actions 404 (`HomeFeedGateTest` reads the routes from the router - a new one fails until listed with
  its guest rule).
- **Above the feed: one notice, in its season one card under it** (`WhatStandsAboveTheContent`): a new one joins there.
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
  statements a result); a place counts who the puzzle page shows a guest: private out, opted-out in; a changed rule =
  `feed:recalculate-places`. `PuzzleListedForSale` (recorded by `SellSwapListItem`, async) → one listing row per listing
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
  (the viewer's own times; live) → groups → `pageRead()` of the page's time range only. The window is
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
  the results tracked in 7 days - `GetBeatYourTimeTest` pins parity) on the first All page. Cards: "You 00:41:12"
  (`extra.viewer_seconds`). Counters `feed_daily_stats` (no player id; Redis
  per request via `FeedStatsRecorder`, daily `myspeedpuzzling:feed:snapshot-stats`); read-only
  `myspeedpuzzling:feed:replay` (replay / `--viewer --time`). `FeedWeight` changes need `myspeedpuzzling:feed:reweigh`.
- **Settings** `feed_settings` (`FeedSettings`, one row per player on the first change): the last chip (`last_chip`,
  Home opens on it - D6 reversed 2026-12-09; a tap saves it, `?chip=` wins - a widget tap's (`&tap=`) only until the next pick, `WidgetTapChip` - guests All), Finishes from, kind switches
  (`FeedCardKind` - only kinds that exist are listed: no dead controls), piece buckets, hidden players, dismissed beat
  cards, seen mark (forward only), `settings_version`. Every change is a `ChangeFeedSetting` (autosave, "Show fewer",
  Undo, "Stop showing these"); POSTs use the stateless CSRF id `home_feed`.
- **Big moments** (2026-12-23, phase-2-feed.md "Big moments"): a record (≥ 10 solvers) or personal best without
  photos and outside a group = `cards/_moment.html.twig` (`FeedCard::$moment`): the picture beside the words in its own
  light (the same file twice, one request), never under a word; no picture = the same words on a low card; own time as a
  pill (`_own_time.html.twig`).
- **Look** (Jan 2026-12-09): the site's primary + `rgba($primary, .12)` only, no darkened reds; selected = tint + primary icon (row chips a primary edge, the desktop list none), dark text; **an ordinary finish
  is a row without a card** (`cards/_row.html.twig`, `.hf-card-row`, 2026-12-23: the puzzle's name first, no brand, a place only
  in the top 3 of ≥ 10, one's own from 3; "Today" above the list on All, by `data-hf-chip`); `.hf-row-card` = with photos and the other
  kinds; below 460 px those are edge-to-edge blocks between hairlines on the white page; group cards end in a "Show all N …" row; names, puzzles, brands and pieces wrap, never cut, no " · " anywhere (`_meta.html.twig`);
  every card action in ⋯ (the beat card's too); members see the difficulty corner on puzzle pictures and the skill tier
  icon beside names (`HomeFeedTiers`, two statements a page, `home_feed_tiers()` in `_cards.html.twig`; none for
  opted-out or masked people); links `.hf-link-more`; standard components
  (pill = `btn btn-primary btn-sm rounded-pill`, toggles = `btn-check` + `btn-outline-secondary`); cards =
  card border + `$box-shadow-sm`. Group rows: puzzle picture + name + muted
  "who · pieces" + time, one block per player (`FeedCard::byPlayer()`), one row per puzzle with all its times
  (`byPuzzle()`, "×N" on the cover); a puzzle's picture and name open its card (`_opens_card.html.twig`), never on an offer; a session of one puzzle = the quiet row, all times on it (`_same_puzzle.html.twig`); a puzzle group opens fastest first (`rowsFastestFirst()`, relax last), its
  title bolds only the puzzle's name (sentence split around a marker, no `|raw`); under a full-width photo caption,
  event and post footer start at the photo's edge. Customize in the site modal: actions in the
  fixed `.modal-footer`. Phone-web chips bar = `position: fixed` under `--header-height` in a `.hf-chips-slot` of its height (sticky spiked on iOS); the apps keep sticky.
- **Platforms**: one template set (`templates/home_feed/`), branches by `is_web()` / `is_ios()` / `is_android()`. Apps:
  `#home-feed` is the held block of the class B route (`data-live-ignore` - the morph keeps chips, pages and scroll; new
  rows only via "↑ N new"), Customize is `NativePathConfiguration::FEED_SETTINGS_ROUTES` (modal, default detent, no
  pull-to-refresh), Done → `/refresh_historical_location`. Web: chips + left list / right rail from 992 / 1200 px,
  Customize in `modal-frame`, "Show more" past a week of earlier days (D19 replaced). Card ids are feed_event ids or hour+puzzle keys -
  never a player id. Statement budget pinned in `HomeFeedActionsTest`.

## Phase 3: applause, the post's footer, the story share card, "faster than you" notifications

Design of record `docs/features/home-feed/phase-3-reactions-share.md` (rules, Decisions, "As built", and first "As built:
the post's footer" - Jan's round 2, 2026-12-09).

- **On for everybody**: the `FEED_REACTIONS` flag was retired 2026-12-11 (feature_flags.md "Retired"); only the
  "Hide applause" opt-out (`ReactionsVisibility`) hides it. Stateless CSRF id `result_social`.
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
  `GetNotifications::socialRowsShown()` (the reader's own opt-outs by `reader.id = :playerId` - correlated to
  `notification.player_id` Postgres seq-scans `player`) (not opted out, a reaction still there, faster still true), used by the page
  CTE, the badge count and the oldest-unread read alike - never a filter after the LIMIT. Counts in that statement are `COUNT(rr.id)`: the bell-badge guard counts
  `COUNT(*)` statements. Push category `reactions` (on), limiters per result (6 h) and per receiver (8/day), none for a
  result older than 30 days.
- **"Faster than you"** (`FasterThanYou`): `RecordResultInFeedHandler` (live finishes only - the dedupe key stops the
  backfill and edits) dispatches `NotifyFasterThanYou` with a 60-minute `DelayStamp` (async); the handler re-checks the
  live row (same seconds and puzzle, not suspicious, no pending case, not raised by `SingleTimeSuspicionCheck`,
  finisher public) and asks `GetOvertakenPlayers::byFinish()` - phase 2's overtake rule from the finish (parity with
  `GetBeatYourTime` pinned in `NotifyFasterThanYouHandlerTest`), blocks either way, the beat switch (shared with the
  feed card), feed mutes, **only receivers who follow the finisher** (2026-12-10: all overtaken
  players measured ~18,100 bell rows a week on production, followers only ~2,100 - strangers stay on Home's card), ≤ 10
  per finish, 1 per puzzle and 3 per receiver per 24 h. Android has its own channels `reactions` / `faster` (silent) and
  `comments` (sound, no heads-up) - before them these fell into `messages`. The bell row shows only while still true (finisher public by own setting - `PrivateProfileAccess::sqlPublicByOwnSetting()` - and not opted out of rankings). Push category `faster` (off by default), titled by the puzzle.
- **The post's footer** (`result_social/_post_footer.html.twig`):
  one row of actions under the text, **the same 20 px between every icon** (a count 4 px after its icon only when
  there is one - never an empty slot; 44 px targets / 48 dp from padding hanging into the row, never visible space):
  applause + count (`_reactions.html.twig`, Phosphor clapping hands `_applause_icon.html.twig`, grey outline / primary
  fill, 280 ms pop, label "Applaud Anna's finish"), comments (**`_comments_entry.html.twig` = THE phase-4 hook**: phase 4
  replaces its body, nothing else; today a bubble to the result detail on a post, nothing on the detail), edit for your
  own (the existing `edit_time` modal - never a new form); icons 2 px over 1.25 rem (`--post-icon`). **Share is in ⋯**
  (`_share_menu_items.html.twig`, `bi-box-arrow-up`: the result's own people "Share" = the share sheet, everybody else
  "Share link") - the feed post's ⋯ in its name line, a ⋯ at the detail footer's right end. **The timestamp stays in the
  name line** (Jan: "put the 'ago' time back up"): `home_feed/_when.html.twig` = `FeedTimeWords::stamp()` ("2 h" → "Tue"
  → "8 Dec") on every feed card; the name line is a flex row, so a short name stays beside its avatar at 320 px. The
  detail keeps each attempt's date on its first line; its footer is actions only. `reactions_controller.js` chains one
  result's POSTs in tap order and posts the hands' label back for the morph.
- **Recent activity** (the profile's and the global page): `RecentActivity` rows are the row of every list of results
  (`docs/features/result-row.md`) with the compact control below (surface `activity`, guest return = the profile /
  `/recent-activity`) for results `ReactionCounts::$reactable` says may be applauded
  (`GetReactableResult::sqlReactable()` = the gate as SQL, `GetReactableResultAgreementTest`).
- **Everywhere** (Jan 2026-12-11, doc "Everywhere"): every other list row of a result carries the
  compact control `result_social/_compact_social.html.twig` (the footer's `_reactions` + `_comments_entry` unchanged in
  `.social-compact` - the react / comment answers morph it like any copy; toggle at 0 for signed-in others, guests and
  own rows counts only above 0; `people` → own, label, masked = no control; id `sc-<surface>-<time>`, in it `data-live-ignore`,
  return = the page): feed group rows (inline `_cards.html.twig`, opened `group_frame.html.twig`), puzzle leaderboard +
  relax board (`PuzzleTimes::getSocialTimeIds()`), Times boards + `LadderRowsController` rows, Solved puzzles, the bell's finish rows (`bell`). One row =
  one result's own counts ("×N" = its best time, Solved puzzles = the result it opens; never summed). Data
  `result_social_for(ids)` = `countsFor()` + `summariesFor(max: null)`, one statement each per list, none for a viewer who hid both.
  Skipped: rating / XP boards (rows are players). Guards `ListSocialQueryBudgetTest`, `PuzzleDetailQueryBudgetTest`,
  `ProfileSocialTest`, `HomeFeedGroupSocialTest`, `PuzzleTimesSocialTest`, the canaries.
- **Who applauded** (anyone, guests too - 2026-12-11; the count is the link): "You" first, then followed (★), then newest; header count from the same statement; phones the site
  modal sheet / the apps' native sheet, desktop web a popover of 8 + "Show all" (`reactions_who_controller.js`,
  `?popover=1` + `Turbo-Frame: rx-popover`), the detail inline.
- **Applauded by** (2026-12-12, doc "Applauded by"): the result detail's line beside or under the applause of the opened attempt, "Applauded by
  you, Anna and 2 others" = the list's first rows (≤ 2 named, "you" takes a slot; `ApplaudedBy`, two LATERALs in
  `countsFor(withNames: true)` with the list's fragments - + 0 statements). Viewer's blocks (one way, as the list)
  neither named nor counted, hidden private players counted only, guests the public names; shown only when somebody but
  the viewer is nameable (own tap never adds or removes the line). Wrapper `.rx-by-<time>` always there; the react
  POST's `by=1` and `result_social_counts?by=1` return it. Names part ellipsised, no `|raw` (marker split). Guards
  `ApplaudedByTest`, `ApplaudedByPluralsTest`, both canaries.
- **Story card** 1080×1920 JPEG (`ResultStoryCardRenderer`, Imagick; text laid out first, a contained picture never
  under the text - `ResultStoryCardRendererTest`; bump `VERSION` on any drawing change), the tracker's own public result only; signed URL per
  time + locale (`ResultStorySignature`, no session - the apps' share bridge downloads it), privacy checked live on
  every request, `private, no-cache`. **The share sheet** (2026-12-11, doc "The share sheet"; `ResultShareSheetController`, `_share_sheet.html.twig`,
  `result_share_controller.js`): every platform, owners only (`isOwnedBy`), square card first + Story where allowed, last
  choice in the cookie `msp_share_format`; Share / Copy image / Save image / Copy link (apps: bridge `image-actions`).
  og tags on the result detail.
- **Settings**: Notification settings "In the app" switches (`feed_settings.notify_reactions`; "faster" = the feed's
  beat switch), the apps' push page lists `reactions` only while applause is shown (opt-out) - a hidden one keeps its
  stored value; `faster` always.
- **Guards**: `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `HtmlEscapingCanaryTest` (both bell rows print `raw`),
  the coverage lists, `ResultStoryCardControllerTest`, `PushComposerTest`. The privacy policy lines (applause only) are
  live.

## Phase 4: comments on results, opt-outs of comments and of applause

Design of record `docs/features/home-feed/phase-4-comments.md` (rules, Decisions, "As built").

- **On for everybody**: the `FEED_COMMENTS` flag was retired 2026-12-11; every `result_comments_*` route but "Your
  comments" 404s to a player who hid comments (`ResultCommentsGateTest` reads them from the router). Stateless CSRF id
  `result_comments`.
- **Opt-outs on `player`**: `comments_opted_out`, `reactions_opted_out` ("Hide comments" / "Hide applause" in Features
  options). One decision service per feature - `CommentsVisibility` / `ReactionsVisibility::forViewer()` (session),
  `forReceiver(Player)` (writers, push) - asked by every surface: Twig `comments_shown()` / `reactions_shown()`;
  Share, og and "faster" are no applause - never hidden by it. **An opt-out only hides the feature from that
  player and stops their notifications - it never closes their results** (Jan 2026-12-10, D-optout-reach): others
  comment and applaud on them as on any result, also on a pair/team with an opted-out member (the other members are
  told as usual). Opted-out readers' rows leave list and badge in `socialRowsShown()`.
- **`result_comment`**: one level (parent always top level; a reply to a reply keeps `reply_to_id` - shown as "▸ Anna"
  read from that reply's own view, never a stored name, gone when the viewer isn't shown it), ≤ 1,000 chars (`ResultCommentText`), edit 15 min, soft
  delete (`deleted_at`, `deleted_by`), text kept 30 days then erased by `myspeedpuzzling:prune-deleted-comments`
  (daily on lily - crontab line with the deploy). FKs cascade with the result and the author; replies `SET NULL`.
- **Gate** = `GetReactableResult` extended (`commentable`, `closedForVerification`); owners comment on their own
  result too. Muted players refused (the calm shared notice under the field, no toast - also for the rate limits); rate limits
  `comment_per_player` (10/10 min), `_day` (100), `comment_per_result_player` (20/day, owners 60).
- **Thread rules 2-4 = `ResultCommentRules`** (one predicate for thread, counts and bell): not deleted, author not
  hidden for the viewer, not shadowed - a comment whose author any owner blocks is shown to its author only and notifies
  nobody (D-shadow). Counts = what the viewer is shown. A private author not revealed is "Hidden Puzzler" with no id,
  code, name, avatar or link in the DOM; report / block by comment id.
- **Surfaces**: the result detail's thread after the attempt list (`result_comments/_thread.html.twig`, guests get the
  count + sign-in line), the 💬 + count in the post footer (phase 3's hook `result_social/_comments_entry.html.twig`:
  the feed post opens the detail at `?focus=comments`, the opened attempt jumps to `#comments-<time>` (scrolled by `comments_jump_controller.js`, never followed: inside the
  site modal Turbo would load the page under it into the frame and close the modal), another attempt
  opens its detail; no bubble for a viewer who hid comments), "Your comments" (`/my-comments`, linked from Features
  options when the player wrote one). Every POST answers a stream that morphs the whole thread and every
  `.rc-entry-n-<time>` count on the page; without the stream header a 303. A refused **edit** answers only its
  `rc-body-<id>` frame (typed text + message), Cancel = `result_comments_edit?cancel=1` (that frame only). "Show
  earlier" answers the frame that asked (`rc-earlier-<time>` or the nested `…-<first id>`). Counts on a page shown
  again from a cache: `result_comments_refresh_controller.js` → `result_comments_counts`. The comment head is a `<div>`
  (never `<header>`: the fixed ⋯ dropdown).
- **Composer**: the field and a round send icon in one frame (`.rc-input`, like the chat), Reply with `bi-reply`;
  focus on the footer's 💬 / applause = primary colour, no ring.
- **Bell**: the comment row's whole text opens the result page at the thread (`stretched-link`, `_top`, never the
  modal); the notifications page's ⚙ opens Notification settings (mute a type without hiding it).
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
  canaries (Blocklist, PrivateProfile, HtmlEscaping, HomeFeed, TrackerlessTime). Privacy policy lines live since 2026-12-10.

## Phase 5: puzzle Q&A - questions routed to solvers, tips, the puzzle page's "Tips and questions"

Design of record `docs/features/home-feed/phase-5-puzzle-qa.md` (plan, Decisions, "As built").

- **Own switch `FEED_QA`** (`PuzzleQaFeature`; Twig `puzzle_qa_visible()`) - **ON for everybody on production since
  2026-12-11** (Jan: "try it out on public"; `0` = kill switch): every
  `puzzle_qa_*` route 404s while hidden (`PuzzleQaGateTest` reads them from the router); **while dark only admins are
  routed to**. Stateless CSRF id `puzzle_qa`. No full opt-out: "Ask me about puzzles I solved" = the feed kind
  `questions` (Customize "Questions for you" + Edit profile; Reset keeps it and `beat_your_time` -
  `FeedCardKind::isNotificationSwitch()`), "Answers to my questions" = `feed_settings.notify_question_answers`.
- **One table `puzzle_qa_entry`** (kind question / answer / tip, `language` on every kind, an answer carries its
  question's puzzle and language, soft delete + 30-day prune in `PruneDeletedResultCommentsHandler`), `puzzle_qa_helpful`
  (count only; the asker's mark = "This helped"), `puzzle_question_ask` (the routing log: caps, never twice, fatigue,
  the card, "Not now"). Limits: question 500 / answer 1,000 / tip 280; edit a question until its first answer, an answer
  15 min, a tip any time; one unanswered question per puzzle and asker; a tip needs a solve (checked when written).
- **One predicate** `PuzzleQaRules` (puzzle approved + not secret, not deleted, author not hidden, the shadow rule: an
  answer whose author the ASKER blocks is shown to its author only and notifies nobody) for section, list, question,
  card and bell; private authors "Hidden Puzzler" with no id (`PrivateProfileAccess`); while shown, the private
  profile help says so (`forms.private_profile_help_qa`).
- **Guests read anonymously** (Jan 2026-12-11, doc "As built: the guest view"): `PuzzleQaRules::sqlGuestShown()` =
  rules 1, 2, 4 (no author exception) + a live author public by own setting; tips, and questions with ≥ 1 such answer
  (answers only under such a question) - everything else left out, never masked. `PuzzleQaGuestEntry` has no author,
  id-of-a-person or time field; guest partials `_guest_*` ("A puzzler", "A puzzler asks", "A puzzler who solved it",
  Helpful as text, one nofollow sign-in line), never `_author` / `_menu` / `_helpful`. Section, `puzzle_qa_list` and
  `puzzle_qa_question` (answered only; any other id = the sign-in redirect) answer guests via
  `PuzzleQaResponder::guest()` → edge cache 60 s, identical for every guest (no CSRF, plain links, no modal); noindex
  on the Q&A pages, no JSON-LD; sitemap `lastmod` takes these entries only while `isOn()`. A private writer's composer
  line never says "everyone". Data download: `puzzle_qa` + `puzzle_qa_helpful` (`GetExportablePuzzleQa`).
- **Routing** `PuzzleQaRouting` (one ordered statement): solved (`CountsAsSolve`, not relay, not suspicious, tracker or
  registered member), active 60 days (newsworthy sources), switch on, no block either way, not muted, caps 2/week,
  1/day, never twice per question, once per puzzle per 30 days, fatigue 3 ignored (an ask settled by somebody else -
  the asker's "This helped", 3 answers, deleted - never counts); order language → followed →
  recent solve → answered before → random. Wave 1 (≤ 5) is the ask controller's SECOND dispatch (not routed: own
  transaction; failure logged + re-queued to `async`); wave 2 (≤ 5 more, ≤ 10 total) after 24 h by `DelayStamp` +
  `TransportNamesStamp(['async'])` only without an answer. `recordAsk()` re-checks the caps under an advisory lock.
- **Surfaces**: the puzzle page - web: the section is the aside's last block (`#puzzleQa` collapse), folded under the
  chip "5 tips" / "Tips and questions N" below 992 px and always open from 992 px (`puzzle_qa_open_controller.js` opens it
  for `#puzzle-qa`; doc "The chip"); apps: `puzzle_qa/_section.html.twig` after `.puzzle-main`
  (`.puzzle-layout.has-qa` grid lines on a wide tablet), their chip pushes the Q&A page - flag off = today's markup, the Q&A page `puzzle_qa_list` (class B in the apps), the question page (site modal ≥ 992 px via
  `puzzle_qa_link_controller.js`, a page elsewhere), the ask / tip / edit form (site modal; the apps' native modal -
  `NativePathConfiguration::QA_FORM_ROUTES`, success → `/refresh_historical_location`), the feed card
  (`home_feed/cards/question.html.twig`, first page of All and Following, ≤ 2, done state in place, the apps' refresh
  `hub_feed_question_state`; a fresh Home renders the done line for `GetQuestionsForYou::DONE_HOURS` (12 h) after the
  viewer's answer, ≤ 2 besides the open ones - the apps' Back after answering loads Home fresh), "Your questions and tips" `puzzle_qa_mine` (`/my-questions`: "Asked to you" =
  `GetQuestionsForYou::recentFor()`, 30 days, the card's safety rules but also "Not now" and settled asks; own entries `GetPuzzleQa::mine()` with Delete
  `from=mine` → 303 back; linked from Edit profile and Customize feed). Every POST answers `PuzzleQaResponder` (stream: section + entry items + question body
  morphed + card done state + modal closed + toast).
- **Bell** (the whole text opens the question - `stretched-link`, `_top`, like a comment row) `PuzzleQuestionAsked` / `PuzzleQuestionAnswered` / `PuzzleAnswerHelpful` (target
  `notification.target_puzzle_qa_entry_id`, one UNION branch reusing the comment columns, one `socialRowsShown()` arm);
  the asker named in "asked" only when public by own setting; push category `questions` (tab `home`; Android channel `questions`, default importance like
  `comments`), helpful in-app only. Merge moves every entry (bulk, questions + tips in the audit; a player's older second live tip is dropped as
  `deleted_by = 'merge'`, listed as `puzzleQaDuplicateTips`, restored by the revert), the revert moves them back with
  every answer; an old link with the merged-away puzzle answers 302, never 301 (reversible);
  account deletion deletes answers and tips, erases questions (tombstone while others' answers hang on them).
- **"Add your tip"** uses the tip gate's own "solved" (`GetPuzzleQaWriteContext::hasSolved()`, one statement only for a
  viewer whose statuses say solved), never `puzzle_statuses` alone (a relay leg or a time waiting for verification).
- **Guards**: `PuzzleQaTest`, `PuzzleQaGateTest` (also a secret puzzle on every surface), `PuzzleQaRoutingTest`,
  `PuzzleQaLimitsTest`, `PuzzleQaQueryBudgetTest` (pinned: puzzle page + 1 / + 2 for a solver, question page 7, list 8 -
  the counts statement answers open + "solved" (`sectionOf(withPageChecks: true)`) -, guest list 3, guest question 2,
  `/my-questions` 7, Home + 1, bell + 0), `MyPuzzleQaTest`, `PuzzleQaNotificationsTest`, `GetPuzzleQaTest`,
  `PuzzleQaPluralsTest`, `PuzzleQaPushTest`, `PrunePuzzleQaEntriesTest`, the canaries (HtmlEscaping incl. push bodies +
  report e-mail, PrivateProfile, Blocklist - each with a guest case - and HomeFeed), `GetPuzzleIdsForSitemapTest`,
  `PuzzleMergeForeignKeyCoverageTest`, the coverage lists. Privacy policy section "Questions and tips about puzzles" LIVE
  since 2026-12-11 (Jan: before the reveal); the guest view matches it.

