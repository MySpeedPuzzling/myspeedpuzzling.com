# Home feed + Community (master plan, all phases)

Home becomes the catch-up feed; Community becomes the state of the puzzling world. This file is the durable record of
the project: the decisions Jan made on 2026-12-08, the reasoning behind them, and the plan for every phase. Each phase
gets its own plan file next to this one (`phase-<n>-<name>.md`) before it is built.

- Proposal with mockups for iOS, Android and the web, the production numbers and the reasoning (2026-12-08):
  https://claude.ai/artifact/VeHj5ddMbZZmbNs61JK3kp. The parts that matter are summarized here; when the two differ,
  **this file wins** (the decisions below were taken after the proposal was written, see "Where the proposal is
  overruled").
- Phase 1 plan: [`phase-1-community.md`](phase-1-community.md). Phase 2: [`phase-2-feed.md`](phase-2-feed.md). Phase 3:
  [`phase-3-reactions-share.md`](phase-3-reactions-share.md). Phase 4: [`phase-4-comments.md`](phase-4-comments.md). Phase 5: [`phase-5-puzzle-qa.md`](phase-5-puzzle-qa.md).

## Status

| Phase | Scope | Plan | State |
|-------|-------|------|-------|
| 1 | Community: the state of the puzzling world | `phase-1-community.md` | shipped 2026-12-09 (#680); fixes since straight to main |
| 2 | Feed v1 on a `feed_event` log | `phase-2-feed.md` | merged 2026-12-09 (#691), on for everybody the same day (`HOME_FEED` removed); follow-ups (compact cards, "Nothing new") on main |
| 3 | Reactions (👏, ♡ Want it), story-sized share card, "faster than you" notification | `phase-3-reactions-share.md` | merged 2026-12-09 (#706); shipped - on for everybody 2026-12-11, flag `FEED_REACTIONS` removed the same day; privacy policy lines live (applause only); ♡ Want it removed 2026-12-09 |
| 4 | Comments on results + per-player opt-out of comments and of applause | `phase-4-comments.md` | merged 2026-12-10 (#716); shipped - on for everybody 2026-12-11, flag `FEED_COMMENTS` removed the same day; Jan 2026-12-10: the opt-outs only hide and silence for the player; privacy policy lines live |
| 5 | Puzzle Q&A (questions routed to solvers, tips, the puzzle page's "Tips and questions") | `phase-5-puzzle-qa.md` | built 2026-12-10 (branch `home-feed-p5-puzzle-qa`), dark behind its own flag `FEED_QA`; questions for Jan in the PR ("As built") |
| later | Community posts (the community blog), Challenges | - | deferred |
| later | Community follow-ups (proposal items Phase 1 leaves out): Records this period, Fastest this month (incl. "fastest, people you follow"), rotation of facts (a first view that changes daily), most-finished brand, first tries and personal bests per period, a country's fastest 500 | - | not started |

## Why

Players told Jan that MySpeedPuzzling is the first thing they open to catch up. The goal is "I'm leaving Instagram for
this": MSP more useful than Instagram for puzzlers. So Home turns into an endless feed of what happened, and the numbers
and rankings that sit on Home today move to Community, where they make that tab worth its place.

What a day looks like (production, daily averages over the 7 days before 2026-12-08 - the raw material of the feed):

| | per day |
|---|---|
| results logged | 1,238 |
| players logging | 648 |
| first tries | 629 |
| finish photos | 185 |
| badges earned | 172 |
| pair and team results | 133 |
| new puzzlers | 21 |
| new market listings | 14 |
| new puzzles approved | 11 |

3,596 players follow somebody, the median follows **3** people. Two consequences for the feed:
1. About 1,700 things happen a day, far more than anybody reads - a raw list cannot be the feed; it has to **group and
   pick**.
2. A "Following only" feed would be empty most mornings - the feed **mixes the people you follow with the best of
   everyone**.

Community figures over the 30 days before 2026-12-08 (world): 38,288 puzzles finished, 19.6 M pieces, 38,519 hours,
60 countries, 614 new puzzlers.

## The tab rule

One rule for every new feature (the apps' four tabs plus Add in the middle; the web navigation follows it):

| Tab | Question | What lives there |
|-----|----------|------------------|
| **Home** | What happened? | now: an endless feed, the last 24 h first, then earlier days; challenges' cards later |
| **Puzzles** | What to puzzle? | the catalogue: Trending, the Popular chart, search (unchanged) |
| **Community** | Who and how much? | facts and numbers by period and country, rankings, people, search; challenge standings later |
| **Me** | What's mine? | anything about the player directly: library, statistics, calendar, favourites, collection - so no "Shelf" tab |

If it is about *now* → Home; about *people or numbers* → Community; about *a puzzle* → Puzzles; about *me* → Me.

## Jan's decisions (2026-12-08)

| Topic | Decision |
|-------|----------|
| The 4th app tab | **Community keeps it**, made stronger (Phase 1) |
| Order of work | Community → feed → reactions and the share card → comments → puzzle Q&A. Community posts later |
| Default chip | The feed opens on **All**, people the player follows ranked first (Following alone is too thin with a median of 3 follows) |
| Customize feed default | "Finishes from" = **Everyone**; My country and Following are one tap away |
| Market in the feed | **Wishlist matches in All**; every new listing only under the **Market** chip (14 listings a day would crowd out finishes) |
| Most active | Counts **every result**, with a **Solo / All toggle** on the full list |
| "Someone beat your time" | **In the player's own feed too**, and easy to turn off: the card's dismiss asks "Stop showing these?" and, confirmed, switches off the same setting Customize feed shows. **Also a notification** |
| Web rename | Keep the `/players` URLs (`players` route and its localized paths: `/en/puzzlers`, `/puzzleri`, …); only the **navigation label and the page title** become "Community". **No redirects** |
| Community posts | **Deferred.** The idea to work out then: anyone can write a post public on their own profile; it reaches their followers' feeds, or everyone's once popular |
| What leaves Home | Statistics and Most active go to Community; **Most solved is removed** (the Puzzles tab's Popular chart covers it) |

### Where the proposal is overruled

- The proposal's Phase 1 box says "rename to Community **with redirects**" and its question 6 recommended `/community`
  paths. Jan decided otherwise: **no new URLs, no redirects**, only the label and the title.
- The proposal recommended "Someone beat your time" as a notification only. Jan: **in the own feed too**, plus the
  notification.

### Still open from the proposal (decide in the phase that needs it)

- Who writes community posts: anyone (reviewed before publishing) or invited writers and moderators first? The proposal
  recommends invited writers and moderators first, event organisers as natural first writers of event reports.

## What moves where (today's Home, piece by piece)

| Home today | Goes to | Phase |
|------------|---------|-------|
| Recent activity (Everyone / Favourites) | stays on Home, becomes the feed (All and Following chips) | 2 |
| Statistics (`GlobalStatistics`: this month / last month / all time) | Community's fact strips, per country too | 1 |
| Most active solo players (`MostActiveSoloPlayers`) | Community's Most active, merged with "This week" (On a roll) | 1 |
| Most solved puzzles (`MostSolvedPuzzles`) | removed - the Puzzles tab's Popular chart covers it | 1 |
| Getting started, results to review, achievements to reveal | stay at the top of Home, above the feed, one at a time (phase-2-feed.md "One notice, and in its season one card under it") | - |

Between Phase 1 and Phase 2 Home is the activity feed alone (plus those cards) - accepted by Jan ("Home keeps the feed
as it is until phase 2").

## Social: the result is the post

**No statuses and no free posting.** Times are what MSP is, so the feed stays built on results. A result is already a
post: photos, the time, the facts around it, and from Phase 3/4 on a story in its caption, reactions and comments.
Players tell their story on the thing they did, not next to it.

Why no statuses or free posting:
1. **It dilutes what makes the feed worth opening.** A feed of results, records and photos has substance on every card.
   Free statuses fill up with "good morning", self-promotion and links, and the times disappear among them - exactly
   the slop to avoid.
2. **It is Instagram's and Facebook's field.** General chatter is what they do best, with every puzzler's friends
   already there. MSP wins where only MSP has the data.
3. **Moderation grows with free text, not with results.** A result is hard to abuse; a free post is easy. The
   moderators would spend their time on posts instead of the catalogue.
4. **It quietly changes who feels at home.** On a status feed the loudest posters set the tone. On a results feed
   everyone who puzzled has something to show, quiet players included.
5. **Empty status boxes create pressure.** "What's on your mind?" asks for content. Logging a puzzle never needs an
   excuse.

What Instagram structurally cannot do, and MSP can (the reason to build this at all): show the real, verified time and
the rank on the photo; find every photo of one puzzle (every finish photo lands on the puzzle's page); ask the people
who actually solved a puzzle; turn "I want that" into a wishlist entry. Instagram is the megaphone (the share card),
MSP the home.

### Content types (each one more kind of row in the same feed log, with its own card and page - never a free-form box)

- **Results** (the heart): times, photos, the caption, reactions, comments.
- **Moments** (made by the system): records, achievements, milestones, the day's numbers.
- **Puzzle questions and tips** (Phase 5): always attached to a puzzle; a question reaches the players who solved it;
  answers and tips stay on the puzzle's page as a small FAQ.
- **Community posts** (later): reviewed, longer writing - event reports, guides, interviews - with a cover and links to
  puzzles, events and players.
- **Catalogue, market, events** (made by the system): new puzzles, wishlist matches, this weekend's events.

### Never build

Stories that vanish, reels, follower counts as status, "suggested for you" engagement bait, a status box, new messaging
(the existing chat stays where private talk happens), a row of emoji reactions, ads.

## Phases

Every phase runs as its own orchestrated workflow: **(1) plan the phase → (2) review the plan (business, design) →
(3) decide the open questions → (4) build → (5) review and fix gaps.** One worktree and one PR per phase
(`.claude/worktrees/home-feed-p<n>`, branch `home-feed-p<n>-<name>`, own test databases `sp_hf<n>_test*`).
Web-visible changes wait for Jan's OK on the PR; nobody merges for him, nobody triggers store builds. Every phase is
planned for **iOS, Android and the web** (CLAUDE.md "Three platforms"), keeps the read-side rules and adds every new
surface to the canary tests (`.claude/rules/queries.md`). The add-result form is never touched.

### Phase 1 - Community: the state of the puzzling world

Plan: [`phase-1-community.md`](phase-1-community.md). In short:
- One-line header (title + World/Country picker); search moves into the native search screen in the apps.
- A **Week · Month · Last month · All time** switch driving **fact strips** per scope (puzzles, pieces, hours,
  countries, new puzzlers, busiest day, favourite piece count; for a country also its rank and share of the world).
- **Most active** = Home's "Most active solo players" merged with "This week" (On a roll): every result, Solo/All
  toggle on the full list.
- Rename Players → **Community** (label and title only, URLs kept). The rest of the page as today (people for you,
  countries, Country Cup).
- `GlobalStatistics`, `MostActiveSoloPlayers` and `MostSolvedPuzzles` leave Home and are deleted with everything only
  they used.

### Phase 2 - Feed v1 on a `feed_event` log

Plan: [`phase-2-feed.md`](phase-2-feed.md). It is decided (2026-12-09) and **wins over this summary where they
differ**. **v1 merged 2026-12-09 (#691), on for everybody the same day** (the `HOME_FEED` flag removed 2026-12-09); what is left is in docs/TODO.md "Home feed". Changes against this summary:
- The Market listings (wishlist matches in All, every listing under Market) and the in-feed "Someone beat your time"
  card are pulled forward from Phase 3. The notification stays in Phase 3.
- The feed opens on All on every launch; the last chip is not remembered.
- Customize opens as a modal sheet in the apps and as a modal on desktop.
- Every kind is pruned at 90 days.
- The assembler holds a default All feed to 60-120 cards per 24 h.

- **The feed**: infinite scroll, Instagram/Facebook style but built around times; newest first; the last 24 h, then a
  "You're all caught up" marker, then earlier days summarised more tightly (each earlier day shows only its highlights).
- **Every card says something beyond a time** (rank on the puzzle, personal best, first try, "her 100th
  Ravensburger"); a finish with nothing to say goes into a group card ("18 puzzlers finished Air Balloon Valley",
  avatar stack, fastest time) and never takes a card of its own. Busy player card ("Petr finished 3 puzzles this
  evening").
- **Card kinds in v1**: finish, grouped finishes, busy player, achievement and milestone (people you follow one card
  each; everyone else's grouped), new puzzles (one card a day, a strip of covers, approved only), events this weekend
  and live standings, day in numbers (once a day, 14-day chart, links to Community). Record (country / piece-count) and
  new-puzzler cards come with Phase 3; wishlist-for-sale listings and the in-feed beat card moved into Phase 2.
- **Ordering**: within each hour people you follow and photos first; rare moments always make it; plain results from
  people you don't follow are grouped by puzzle.
- **Controls**: chips All · Following · Photos · Records · Market · Events (opens on All on every launch; the chip lasts for the visit - phase-2 D6); a
  "Customize feed" sheet saved **per account** (the apps' modal sheet, a bottom offcanvas on phone web, a modal on desktop - phase-2 D-design 2/6): finishes from
  Everyone / My country / Following, each card kind on/off (incl. "Someone beat my time"), piece counts; "Show fewer
  like this" and "Hide this player's posts" in every card's ⋯ menu (plus Open the puzzle, Share).
- **Live**: "Since you were here" line (newest item seen, per account, not per device), a divider where you left off,
  the caught-up marker after 24 h, a "↑ N new" button (new items wait behind it, the list never jumps); the current
  live-refresh rules (`docs/features/live-activity-feed.md`) carry over.
- **Underneath**: an append-only `feed_event` table written by Messenger handlers that listen to the existing domain
  events - the add-result flow stays untouched. Each row: type, actor, subject (puzzle, badge, event, listing), a small
  JSON of facts computed **when the row is written** (a rank or a PB is true at that moment), occurred-at, visibility
  at that moment. **Privacy is checked when the feed is read** (a later block or private profile applies at once). Rows
  follow their source (deleted result, hidden photo, a time that needs verification, deleted account remove or hide
  them). A **30-day backfill** at launch; every row pruned after **90 days** (phase-2 D5). One indexed query with a cursor per page; the everyone layer shared and cached, the personal layer
  (following, wishlist, settings) applied on top. `player_moment` (personal bests, milestones, first results - already
  stored with stable ids "for the future Hub feed") is an input.
- **Desktop web**: the feed down the middle at a readable width, the chips as a filter list on the left, a right rail
  with the Community snapshot (today's numbers, this weekend's events, trending puzzles). The phone web gets the apps'
  layout (chips on top, no rails).
- Guards: every read-side rule (table below) with the feed added to its canary test; a query budget test for the feed
  page.

### Phase 3 - Reactions + share card

Plan: [`phase-3-reactions-share.md`](phase-3-reactions-share.md) (2026-12-09). It **wins over this summary where they
differ**. Changes against this summary:
- **Its own switch, `FEED_REACTIONS`** (Jan 2026-12-09: "keep different switch for the feed itself and for the
  reactions"): admins always, `1` = everybody. (The feed's own `HOME_FEED` was removed 2026-12-09 - the feed is
  always on.)
- One notification type for both reactions (one row per receiver and result ever, reopened by a new reaction); nobody
  is named for ♡ (wishlists are private by default) - count only.
- Record cards and new-puzzler cards are not in this phase (D-q1): record cards are their own item in docs/TODO.md, the
  new-puzzler card ships with the smart ranking.

- Two reactions on results: **👏** (well done) and **♡ Want it** (puts the puzzle on the wishlist and tells the owner
  how many want it). Bundled notifications ("Anna and 13 others…") and push.
- **Story-sized share card** (photo, time, rank, PB, puzzle name, MySpeedPuzzling) opening the system share sheet with
  Instagram Stories in front; the link opens the finish on MSP.
- Record cards (country, piece count) and new-puzzler cards ("6 new puzzlers from Czechia joined").
- The "Someone beat your time" **notification** + push, with the same overtake rule as the in-feed card. The card and
  the wishlist-for-sale listings shipped in Phase 2.
- Size estimate from the proposal: likes alone about a week.

### Phase 4 - Comments

Plan: [`phase-4-comments.md`](phase-4-comments.md) (2026-12-09). It **wins over this summary where they differ**.
Changes against this summary:
- **Its own switch, `FEED_COMMENTS`** (admins always, `1` = everybody), the `FEED_REACTIONS` shape.
- **Per-player opt-out, two separate switches** (Jan 2026-12-09): "Hide comments" and "Hide applause" in Edit profile
  → Features options. Off = the feature does not exist for that player (no UI, no bell, no push); others still comment
  and applaud on their results (Jan 2026-12-10); nothing is deleted. Replaces the "allow comments" setting below and phase 3's D-optout.
- **Recommended, open (phase-4 Q14, Q2, Q19)**: the blocked side's comment on the blocker's result is accepted and
  shown to its author only (the blocked side must never be able to tell); a private player's results take comments
  only from the people who may open them (their owners and the allow list - D-private-results, a departure from the
  brief, open for Jan); an opted-out player's own results still take comments and applause from others (Jan
  2026-12-10).

- Threads (one level deep) on the result detail page (the home of the thread - readable from a notification, a profile
  or a shared link), the latest comment and counts on the feed card.
- Reply notifications (and push), reporting + the moderators' queue (the community moderators exist), the owner can
  delete comments on their result, blocklist and private-profile rules, rate limit, a per-player "allow comments"
  setting, data download and account deletion.
- Size estimate from the proposal: 3-4 weeks with moderation and notifications.

### Phase 5 - Puzzle Q&A

Plan: [`phase-5-puzzle-qa.md`](phase-5-puzzle-qa.md) (built 2026-12-10 behind `FEED_QA`, decisions in the plan; its
"As built" wins). It **wins over this summary where they differ**. Changes against this summary:
- **No photos in the new section**: Jan's 2026-12-07 photo decision ("link only, never a gallery back onto the puzzle
  page without asking") is later than this summary's "every photo" - the "N player photos" link stays as it is.
- **Its own switch, `FEED_QA`** (admins always, `1` = everybody); while dark only admins are routed to.
- **Routing**: 5 solvers at once, 5 more after 24 h without an answer, at most 2 asks per player a week; one "Helpful"
  mark ranks answers and tips; guests see the counts only plus "sign in to read them" (D-guests; the anonymous FAQ is
  parked, Jan decides).

- Questions about a puzzle routed to the players who solved it ("You solved Hello Vinyl. Can you help Kate?"), tips,
  and the puzzle page's new community section: every photo, the questions and answers, the tips.

### Later

- **Community posts** - the community blog (see the deferred decision above).
- **Challenges** - generated by the computer, never written by hand: "Puzzle of the week" (this week's trending
  puzzle), brand of the month, "finish one from your pile". The card lives on Home, the standings on Community.

## The rules every phase keeps (`.claude/rules/queries.md`)

| Rule | What it means here |
|------|--------------------|
| Blocked players | filtered out of every card and list, including avatar stacks and group counts (aggregates stay unfiltered, as everywhere) |
| Private profiles | masked; a masked row carries no player id anywhere in the page (DOM ids, data-*); Community's people lists are public-only for everybody |
| Times that need verification | never in the feed, records, rankings or counts |
| Imported event results (no tracker) | not individual cards; they count in aggregates and can feed an event's card |
| Photos of a player's own copy | never; only finish photos the owner made public |
| Drafts, unapproved events and puzzles | never; the new-puzzles card shows approved ones only |

Each rule gets the new surface added to its canary test, as with every new page.

## Tester fixes (2026-12-10, Android report of 2026-12-09)

- **Chips (Android)**: the check icon is rendered in every chip and shown only on `.is-selected` - it was printed only
  in the chip the server had selected, so after a tap the tick stayed on the old chip and the new one had no tick
  (its words sat off-centre against the others).
- **Scrolling over photos**: the photo strip and the chip row contain overscroll on the x axis only
  (`overscroll-behavior-x: contain`). With `overscroll-behavior: contain` on both axes current Chrome (158; the
  emulator's WebView 133 did not) stops a vertical swipe that starts on a photo from scrolling the page.

## Related

- `docs/features/players-page/README.md` - the Players page this project turns into Community (data model:
  `community_player_stats`, `community_scope_stats`, `player_moment`, cron every 15 min).
- `docs/features/live-activity-feed.md` - today's Home feed and its refresh rules.
- `docs/features/puzzle-overview/popular-puzzles.md` - the Puzzles tab's Popular chart (replaces Home's Most solved;
  precedent for a week/month/all-time switch per platform).
- `docs/features/mobile-apps/native-chrome.md`, `docs/features/site-search.md` - top bar, native search screen, page
  cache.
