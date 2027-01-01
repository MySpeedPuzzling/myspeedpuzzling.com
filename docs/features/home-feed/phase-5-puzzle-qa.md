# Phase 5 - Puzzle Q&A: questions routed to the players who solved the puzzle, tips, the puzzle page's community section

Part of the Home feed + Community project ([README](README.md), proposal https://claude.ai/artifact/VeHj5ddMbZZmbNs61JK3kp,
Part 3 "Ask the people who actually solved it" and the content type "Puzzle questions and tips"). Worktree
`.claude/worktrees/home-feed-p5`, branch `home-feed-p5-puzzle-qa`, test databases `sp_hf5_test*`, preview on port 18101.

Status: **built 2026-12-10, dark behind `FEED_QA`** ([As built](#as-built) - what differs from the plan, the step 0
numbers and what is left); the anonymous guest view and the data download's sections built 2026-12-11
([As built: the guest view](#as-built-the-guest-view) - D-guests reversed by Jan). The plan, decided 2026-12-10 - business, design and platform reviews folded in; every open question answered
in [Decisions](#decisions) (the planner's Q1-Q15 keep their numbers, the reviewers' questions are named). Written from
Jan's decisions (README, phase 2-4 Decisions, memory `project_home_feed_and_community`, his visual rules in
`feedback_white_cards_need_shadow`, the photo decision of 2026-12-07 in `project_result_photos_public`) and the code on
`main` at `dae5a19ef`. Where Jan must still say yes (legal, privacy), the build uses the safest reversible default and
the decision is marked **For Jan** - the phase 4 shape. Phase 4 (comments, #716) is the building kit: where this plan says "as comments", it means the code and the rule
of `phase-4-comments.md` as built and as changed by Jan on 2026-12-10.

## Goal

The proposal's promise: "We know who finished each puzzle. A question about a puzzle reaches them (*You solved Hello
Vinyl. Can you help Kate?*). Nobody else can offer that." And: "the answers and tips stay on the puzzle's page as a small
FAQ ('start with the windows', 'the sky pieces are ribbon-cut'). These are contributions to a puzzle, not statuses, and
they help the next player's time."

1. **Questions.** A signed-in player asks a question on a puzzle page (plain text, at most 500 characters, the language
   it is written in picked in the form - preselected from the page). It is
   **routed** to a few players who solved that puzzle - chosen by a fixed, capped rule (below), never more than two asks
   per player per week. Each of them gets a bell row, a push ("You solved Hello Vinyl. Can you help Kate?") and a card
   in their Home feed. Answers stay with the question on the puzzle page. The asker is told about every answer and can
   mark answers that helped.
2. **Tips.** A player who solved the puzzle leaves one short tip on it (at most 280 characters: strategy, sorting, the
   hard part) and can change it any time. Tips are shown on the puzzle page, most helpful first.
3. **The puzzle page's community section** ("Tips and questions"): the best tips, the latest questions with their answer
   counts, the way to ask - compact, Jan's visual rules, planned for iOS, Android and the web. Photos keep Jan's
   2026-12-07 form: the quiet "N player photos" link, no strip ([D-photos](#decisions)).
4. **Feed.** A question routed to you is a card in your Home feed (one partial, the beat card's shape: personal, read
   live on the first page, at its moment, capped). Answers and tips make no feed rows of their own.
5. **"Helpful"** - one mark per player on an answer or a tip, shown as a count; the asker's mark on an answer reads
   "Helped Kate" and lifts it to the top. One mechanism instead of votes plus an "accepted answer".
6. **Its own flag, `FEED_QA`** (default `0`, admins always, `1` = everybody), the `FEED_COMMENTS` shape.

Done when:
- A question can be asked, routed, answered, marked helpful, edited, deleted, reported and removed, and a tip written,
  changed, deleted, reported and removed, on iOS, Android, phone web and desktop web; the routed player gets the bell
  row, the push and the feed card; the asker gets the answer row and push.
- With `FEED_QA` off for a viewer, every **read page** (puzzle page, Home, the bell and the notifications page) is
  statement for statement what it is today (the pinned budgets of `PuzzleDetailQueryBudgetTest` 13 / 21 / 25,
  `HomeFeedActionsTest`, the notification tests). Write paths gain statements whatever the flag says, because data must
  stay consistent: the merge and revert handlers, account deletion, the prune command and `ReportContent` (each pinned in
  its own test). The sitemap is not touched in v1.
- Every new read keeps the read-side rules and is in its canary tests; the routing caps are pinned by tests; all six
  locales have every new key; the privacy policy lines are drafted in six locales (not added - Jan approves legal).

**Out of scope:** community posts, challenges, the menu; any change to reactions or comments beyond reusing their
building blocks; photos in questions (D-question-photos); machine translation; mentions, links turned into anchors;
Q&A in API v1; e-mails about Q&A; karma or XP for answers (D-recognition); community moderators removing Q&A (D-moderators); the
anonymous guest FAQ ([Later, with Jan's yes](#later-with-jans-yes)).

## What changes against the master plan, the proposal and earlier phases

- **The "community section" shows no photos of its own.** The master plan says "every photo, the questions and
  answers, the tips", and the proposal (2026-12-08) "find every photo of one puzzle (every finish photo lands on the
  puzzle's page)". Jan's explicit rule of 2026-12-07 is that the puzzle page carries only a quiet "N player photos" link
  that opens the grid of every photo ("never put a gallery back onto the puzzle page without asking"). The link already
  keeps the proposal's promise (every photo is one tap from the puzzle page), so it stays exactly as it is and becomes
  one item of the page's merged entry line ([D-photos](#decisions)); no strip.
- **The proposal's mock card** (big card, "You solved this · Answer Kate" button, "3 answers from solvers" row, " · "
  lines) loses to Jan's density rules of 2026-12-09: a compact row, no per-card button (the whole card opens the
  question, actions in ⋯), icon items instead of " · ".
- **"Helpful" is new.** Neither the proposal nor the master plan names a way to rank an FAQ. Without a signal the
  page would show tips by date only; one mark (count, no who list) ranks them and lets the asker say thanks.
- **A new foreign key to `puzzle`.** Phase 4 had none (a comment hangs on a result, the result moves with a merge).
  Q&A hangs on the puzzle itself, so a merge must move it, the merge audit must list it and a revert must move it back
  ([Puzzle merges](#puzzle-merges-and-reverts)).
- **The shadow rule changes its owner.** In phase 4 a comment is shadowed when any *owner of the result* blocks its
  author. A question has an asker instead of owners: an answer is shadowed when the *asker* blocks its author; a tip
  has no owner, so only the viewer's own blocks apply ([Blocks](#blocks-both-ways)).
- **Guests see counts only in v1**, as for comments ([D-guests](#decisions), **For Jan**): indexed text cannot be
  called back, and it would need a privacy-policy line about search engines. The anonymous guest FAQ is designed and
  parked in [Later, with Jan's yes](#later-with-jans-yes).

## The decision points (flag, switches)

| Service (`src/Services/PuzzleQa/`) | Method | Answers |
|---|---|---|
| `PuzzleQaFeature` (new, the `CommentsFeature` shape) | `isVisible()`, `isOnFor(bool $isAdmin)`, `isOn()` | the flag `FEED_QA`: the session (flag on, guests included, or `ADMIN_ACCESS`), a player without a session (a routed receiver, a notification's receiver), SQL |
| `PuzzleQaRouting` (new) | `candidatesFor(question)`, `route(question, wave)` | who is asked ([Routing](#routing-who-is-asked)) |
| `PuzzleQaNotifications` (new, the `CommentNotifications` shape) | `asked()`, `answered()`, `markedHelpful()` | the bell rows ([Notifications](#notifications)) |

Twig: `puzzle_qa_visible()` (= `isVisible()`). **While the flag is dark only admins are routed to** (`isOnFor($isAdmin)`
in the candidate statement): an admin's question on production reaches only admins who solved the puzzle - enough for
Jan's walk, invisible to everybody else.

**No full "hide Q&A" opt-out in v1** ([D-optout](#decisions)). Q&A lives on puzzle pages
as catalogue content, not on the player's own results; what a player may not want is *being asked*. So there are two
switches, both under Jan's 2026-12-10 rule (a switch hides and silences for that player, it never closes anything to
others):

| Switch (where) | Column | Off means |
|---|---|---|
| **"Ask me about puzzles I solved"** - Customize feed ("Questions for you") **and** Edit profile → Messaging & notifications - one setting in two places, exactly the beat card's ("Someone was faster than you" = `FeedCardKind::BeatYourTime`, read by the feed card and by `NotifyFasterThanYouHandler`) | a new `FeedCardKind::Questions` in `feed_settings.kinds` (jsonb, `FeedSettings::isKindOn()`; default on; no row = on) - **no new column**; the routing statement reads `COALESCE((fs.kinds ->> 'questions')::boolean, true)` | never routed to; no question card, no "asked" bell row, no push. Questions on the puzzle pages stay visible and answerable |
| **"Answers to my questions"** - Messaging & notifications | `feed_settings.notify_question_answers` (default true) | no "answered" bell row and no push; the answers are still on the page |

"Hide comments" (phase 4) does **not** touch Q&A, and the new switches do not touch comments: different features, a
player may want puzzle help without talk on their results.

**Customize feed's Reset never turns being asked back on** ([D-reset](#decisions)): `FeedSettings::reset()` clears
`kinds` today, which would silently switch `questions` on again after the player switched it off in Edit profile or with
"Stop asking me?". `reset()` keeps `questions` and resets the rest as today. Pinned by `FeedSettingsTest`. The same
pre-existing bug for `beat_your_time` ("faster than you") is not changed here - it would be an ungated change for
everybody - and goes to `docs/TODO.md`. The push page gets a `questions` category (default on),
listed while `puzzle_qa_visible()`.

## Routing: who is asked

The heart of the phase, and the part most likely to annoy people if it is loose. Everything below is a constant in one
class (`PuzzleQaRouting`), pinned by tests; step 0 measures the production numbers before the constants are final.

### Who can be asked (all of)

1. A **registered player who solved the puzzle**: the tracker or a registered pair/team member of a result of this
   puzzle that counts as a solve - `CountsAsSolve::condition()` (not an unfinished result; relax solves count) **and**
   `IsRelayResult`'s negation as a separate condition (relay legs are not a solve; `CountsAsSolve` checks
   `pieces_placed IS NULL` only) - and **does not need verification** (`suspicious = false` - a time under review is not
   a proven solve, and the review is not the asker's business). Claimed members of imported event results count (they
   solved it). The statement is classified in `SolvingTimeReadersAreClassifiedTest` and `IsRelayResultCoverageTest`.
2. Not the asker.
3. The flag on for them (`isOnFor($isAdmin)`), the feed kind `questions` not switched off.
4. **No block either way** with the asker (`user_block` both directions - the async-safe check), and the asker not in
   their feed mutes (`feed_settings.hidden_player_ids` - "Hide this player's posts" means it).
5. **Active**: they took part in a result of any puzzle tracked in the last **60 days** - as the tracker **or** as a
   registered pair/team member (the GIN `custom_pst_team_puzzlers_gin`, so a relax or pair puzzler whose partner always
   logs counts) - from a **newsworthy source only**: a bulk "Mark as solved" backlog, a spreadsheet import and an event
   import (`created_via` Bulk / SpreadsheetImport / EventImport - the feed's `PuzzleSolved::$newsworthy = false`
   sources) do not make anyone active. Step 0 checks how many solvers that leaves per puzzle.
6. **Caps** (from `puzzle_question_ask`, the routing log): at most **2 asks in any 7 days** and **1 in any 24 hours**;
   never twice for one question; never twice for the same puzzle within **30 days**.
7. **Fatigue**: a player whose **last 3 asks in a row** went unanswered by them is skipped for 30 days after the third
   ([D-fatigue](#decisions)). No "read" condition: opening the bell dropdown marks every row read, so `read_at` says
   nothing about the question. No write on GET.

Private players can be asked: they solved it, and nothing about them reaches the asker - the asker is told **neither who
nor how many** ("Sent to puzzlers who solved it", [D-sent-line](#decisions)): a number next to a public leaderboard
could show that a private player solved the puzzle (2 public solvers on the board, "Sent to 3"). A private player's
answer shows masked like any of their writing.

### Who first (one ordered statement, `LIMIT 5`)

1. **Same language** as the question: `puzzle_qa_entry.language` equals the player's `locale` **or** the language of
   their country (`CountryLanguage`) - a Polish question reaches Polish solvers who use the English UI; an answer the
   asker can read ([D-language](#decisions)).
2. **People the asker follows** - a friend is likelier to answer and the asker likelier to trust them.
3. **Solved this puzzle most recently**: the newest qualifying result's `finished_at` (null sorts last - a bulk
   backlog or an import without a finish day never ranks as a fresh solve) - fresher memory of the hard part.
4. **Has answered before** (a live answer by them in the last 180 days) - people who help, help.
5. `random()` - spreads the load across equals instead of always picking the same top solvers.

### Waves

- **Wave 1** at ask time, **synchronously in its own transaction right after the question commits**
  ([D-wave1](#decisions), the review's blocker): up to **5**. **The controller makes two dispatches**: first
  `AskPuzzleQuestion` (its own transaction - committed when `dispatch()` returns), then `RoutePuzzleQuestion(wave: 1)`.
  The routing message is **not routed** to a transport, so it is handled at once in a transaction of its own (CLAUDE.md
  "not routed = handled at once", the `CheckOnlineFinishPhoto` → `RecordOnlineMediaCheck` shape: a separate message,
  its own transaction). No `DispatchAfterCurrentBusStamp` from inside the ask handler - two explicit dispatches make the
  order and the failure obvious. A routing failure never loses the question: the controller wraps only the second
  dispatch in `try { … } catch (HandlerFailedException $e)`, logs a warning (`'exception' => $e` - the
  `UnwrapMessengerExceptionProcessor` shows the real cause) and re-dispatches the same message to `async`
  (`TransportNamesStamp(['async'])`). The handler stamps `puzzle_qa_entry.routed_at` when the wave ran (also with 0
  receivers). The page rendered after the POST therefore always knows the truth: `routed_at` null = "Finding puzzlers
  who solved it…" (only after a failure, until the async retry ran), asks > 0 = "Sent to puzzlers who solved it",
  `routed_at` set and no asks = the nobody line. Pushes stay async (`PushOnNotificationCreated`).
- **Wave 2** after **24 hours**, only when the question still has **no answer** shown to the asker: up to **5 more**.
  At most **10** per question, ever. **How it waits**: a `DelayStamp` of 24 h on `RoutePuzzleQuestion` sent to `async`
  with a `TransportNamesStamp` (the "faster than you" precedent is 60 minutes). The `async` transport is Doctrine (`MESSENGER_TRANSPORT_DSN=doctrine://default` in
  `.env`): a delayed message is a `messenger_messages` row with `available_at`, so it survives deploys and worker
  restarts - **the build verifies production's DSN** (lily.srv); if it is not Doctrine there, wave 2 becomes an hourly
  sweep command over questions 24-48 h old without an answer (one crontab line). Either way the handler re-checks
  everything when it runs (the question may be answered, deleted or merged by then).
- **No wave** once the question is older than 30 days, deleted, or its puzzle became secret / unapproved / merged away
  (the handler re-checks; a merged-away question routes on the survivor).
- **Nobody eligible** (niche puzzles - step 0 counts them): the question still stands on the page for every signed-in
  visitor, the asker is told so in one line on the question and in their section row ("Nobody who solved it can be
  asked right now - your question stays on the puzzle page"), and wave 2 is not scheduled.
- **Concurrency**: `RoutePuzzleQuestion` is `SerializedByLock` per *question* (`puzzle-qa:<questionId>` - one wave at a
  time) and inserts with `INSERT … ON CONFLICT DO NOTHING` on the PK (never twice per question). Two *different*
  questions routed at the same moment could both pick a player at the edge of a cap, so each insert re-reads that
  player's caps under a transaction-scoped advisory lock on the receiver (`pg_advisory_xact_lock`) and skips them when a
  cap is reached - pinned by a test.

### What the asker can and cannot do

- **Limits**: 3 questions a day, 10 a week (`puzzle_question_per_player*` rate limiters); **one unanswered question per
  puzzle per asker** ([D-open-question](#decisions)): a second one is refused with "Your question about this puzzle has
  no answer yet - you can still change it" and the first one linked. A question **can be edited until its first
  answer** shown to the asker (then it is frozen, so no answer is left under a changed question); once it has an answer
  the asker may ask again ("stuck on the sky" a week after "is it hard?"). Receivers are still protected by "never twice
  for the same puzzle within 30 days".
- **No replies under answers in v1** ([D-follow-ups](#decisions)): the asker clarifies by editing until the first answer,
  then by a new question or the chat; the asker cannot post an answer to their own question.
- **Not**: choose who is asked, see who was asked, re-route, ask a specific player (the chat exists for that).

## Per surface

Words: **"Tips and questions"** (the section), "Ask a question", "Add your tip", "Helpful", "Solved it", "Hidden Puzzler"
(the site's word for a masked player, `secret_puzzler_name`). Neutral, never race-first, never "suspicious".

### The puzzle page (`templates/puzzle_detail.html.twig`, new partial `templates/puzzle_qa/_section.html.twig`)

**Placement - one DOM block, placed per width** ([D-placement](#decisions)). The page today: `.puzzle-layout` is a grid
from 992 px (`340px | 1fr`): the aside (box, name, actions, difficulty) left, `PuzzleTimes` (the leaderboard, hundreds
of rows behind "Show more") right; below 992 px one column: head, actions, difficulty, leaderboard. "The top of the page
belongs to the puzzle and its leaderboard" (Jan 2026-09-30) and "the photo strip should not be the first thing users
see" (Jan 2026-12-07). So:

| Width / platform | Where | Why |
|---|---|---|
| **Desktop web ≥ 992 px** | the section sits in the DOM **after `.puzzle-main`** (the leaderboard) and is placed by an explicit `grid-column: 1; grid-row: 2` - **under the aside, beside the leaderboard** (`.puzzle-main` gets `grid-column: 2; grid-row: 1 / span 2`). `.puzzle-layout` gets `grid-template-rows: auto 1fr` in `assets/styles/app.scss` (`@media (min-width: 992px)`), so the leaderboard's extra height goes into the flexible row 2 and no gap opens between the aside and the section. `.compact-bar` (the first, fixed child) is not counted - the section is placed by its own grid lines, never by "third child" | the left column ends after difficulty and is empty for the length of the leaderboard; the section fills dead space without pushing the leaderboard down; 340 px fits compact rows |
| **Phones and tablets < 992 px (web)** | ~~the section after the leaderboard~~ - **superseded 2026-12-11**: folded under a third toggle "Tips and questions 3" next to Puzzle Insights and Details ("Phone web: the third toggle" below) | the leaderboard keeps the top; the section is one tap away instead of a screen of rows below |
| **iOS / Android app** | the same place; the entry line (below) **pushes** the Q&A page (`puzzle_qa_list`) instead of scrolling | iOS HIG hierarchical navigation (drill down, swipe back) and Material 3 (a new screen, system Back) - a jump far down a long WebView page feels like a web page in a wrapper |

**Superseded 2026-12-23 by the chip** ("The chip" below): there is no entry line any more. As designed then:

**The entry line - Q&A items appended to the photos link** ([D-entry-line](#decisions)). The existing "N player photos"
link (phones: the line under name/brand; desktop: `rp-photos-link-aside` under the box) **stays exactly as it is**
(Jan's 2026-12-07 form); with `FEED_QA` off for the viewer its markup is byte for byte today's. With the flag on, the
Q&A items are **appended after it on the same wrapping line**, as icon items, no " · ": `bi-chat-square-text`
"3 questions", `bi-signpost` "5 tips" (not `bi-lightbulb` - the page's "Help improve this puzzle" line uses it).
**Guests** get the Q&A items only when a count is above zero, and they scroll to the count line (web) or open sign-in
(apps - `puzzle_qa_list` is not for guests); no "Ask a question" item for guests. Each item is `white-space: nowrap`, the line wraps
between items, so the head grows by at most one line at 320 px in every locale; with no photos the Q&A items stand
alone in the link's place. An item exists only when its count is
> 0; with no Q&A yet the Q&A item is the short "Ask a question" (also nowrap). The photos link keeps its target (the
grid); the Q&A items scroll to `#puzzle-qa` on the web (desktop too - the section starts below the fold at 1280×800)
and push `puzzle_qa_list` in the apps. The line is also the **skip link** past the leaderboard for keyboard and
screen-reader users at both widths (the section follows the leaderboard in the DOM, WCAG 2.4.1 / 1.3.2 - the visual
order on desktop differs on purpose, the link bridges it). `#puzzle-qa` gets `scroll-margin-top: calc(var(--header-height)
+ <compact bar height> + .75rem)` (the `_achievements-shelf.scss` / `_duplicate-results.scss` precedent), tested at 320
and 390 px.

**The section** (header on the page, content in a white card with `$box-shadow-sm` from 460 px up, edge-to-edge white
block on the 8 px grey band below - Jan's "section header outside, content inside", "a white card on white always has
the shadow"):

```
Tips and questions                                         (_part_head, id="puzzle-qa-title")
┌────────────────────────────────────────────────────────┐
│ ◯ Anna Nováková                                     ⋯  │  a tip: avatar 32, name its own element (wraps,
│   Sort the sky by the knob shapes, the blues are       │  never cut), ⋯ in the name line; text in full
│   nearly identical.                                    │
│   [👍︎] 12                                    DE        │  footer: Helpful toggle + count; language code
│ ◯ Petr                                              ⋯  │  only when not the page's language
│   Do the record sleeves first - they are ribbon-cut.   │
│   [👍︎] 4                                               │
│ All 5 tips ›                                           │  _show_all.html.twig
│────────────────────────────────────────────────────────│
│ ◯ Kate  asks                                      2 h  │  name element + muted "asks"; FeedTimeWords stamp
│   Are the record sleeves all the same piece shape?     │  clamped to 3 lines (the page opens it whole)
│   💬 2 answers  ✓ Helped Kate                           │  icon items
│ ◯ Hidden Puzzler  asks                            Tue  │
│   Any tips for the bottom row?                         │
│   💬 No answers yet                                     │
│ All 3 questions →                                      │
│────────────────────────────────────────────────────────│
│ [ Ask a question ] [ Add your tip ]                    │  btn-outline-primary, normal height on touch
│ Goes to a few puzzlers who solved it.                  │  muted; no eligibility check, no number
└────────────────────────────────────────────────────────┘
```
(`[👍︎]` stands for the Helpful icon `own_icon('thumb')` - never an emoji, see below.)

- **What is listed**: up to **3 tips** (the viewer's language first, then most Helpful, then newest) and up to **3
  questions** (the viewer's language first, then the newest activity - asked or last answered); **unanswered questions
  older than 30 days are left out of the section** (the list page keeps them - no months-old "No answers yet" as the
  most visible Q&A); each with its counts; "All N tips" / "All N questions" open `puzzle_qa_list?kind=tips|questions`. A
  question row opens the question (`puzzle_qa_question`).
- **Your own tip** shows first for you, with "Edit" in its ⋯; "Add your tip" becomes "Edit your tip". **Your own
  unanswered question** shows first for you with its routing state line ("Sent to puzzlers who solved it" / the nobody
  line / "Finding puzzlers who solved it…").
- **Buttons**: `btn btn-outline-primary` at normal height on touch (44 pt / 48 dp - never `btn-sm` there; `btn-sm` only
  from 992 px with a pointer), in a `flex-wrap` row with a gap; below 360 px both stack full width (German "Eine Frage
  stellen" + "Tipp hinzufügen", French "Poser une question" + "Ajouter votre astuce" measured at 320 px). "Add your tip"
  only for a viewer who solved it (`puzzle_statuses`, a hint - the handler decides).
- **The routing line** is neutral and needs no per-viewer eligibility read ([D-routing-line](#decisions)): "Goes to a few
  puzzlers who solved it." The real outcome is told to the asker after asking (the question's state line), never
  promised before.
- **Empty** (signed in): the heading, one line "No tips or questions yet." and the buttons - never an empty card.
- **Language** ([D-language](#decisions)): **every** entry (question, answer, tip) stores its language; an entry in
  another language than the page's carries a small code ("DE") in its footer, in an ink that passes AA as text
  (`$gray-700`, result-badges.md: the theme greys fail as text), and its text element carries `lang="de"` (WCAG 3.1.2:
  the right screen-reader voice and hyphenation of long German words at 320 px).
- **The Helpful toggle** ([D-helpful](#decisions)) follows the phase 3 post footer: a footer row under the text,
  our own `thumb`, a grey line → red with white lines when on (until 2026-12-23 a Bootstrap icon in the site's style,
  visibly different from the applause hands), the count 4 px after it only when > 0, a 44 px / 48 dp hit area from
  padding, `aria-pressed`, an accessible name ("Mark Anna's tip helpful" / "Mark Petr's answer helpful"), the stream
  morphs the toggle so focus stays (the `reactions_controller.js` precedent, POSTs chained per entry). ⋯ sits in the
  name line as on comments and feed posts - never next to Helpful. Not shown on questions, nor on one's own entry (the
  count is then plain text).
- **Not shown on**: secret (`hide_until`) or competition-secret puzzles (the page 404s anyway), **unapproved puzzles**
  ([D-unapproved](#decisions)), and nowhere while `puzzle_qa_visible()` is false.

**Guests** - superseded 2026-12-11 by [As built: the guest view](#as-built-the-guest-view) (guests read tips and answered
questions anonymously). The v1 plan was ([D-guests](#decisions)): **no Q&A text, names or rows**. When the puzzle has tips or questions a
guest sees the heading and one line "5 tips and 3 questions from puzzlers - sign in to read them" (`rel="nofollow"`
sign-in link, ICU plurals); with nothing to show, **nothing at all** (no boilerplate on every puzzle page). The line is
identical for every guest, so the shared edge cache (`AnonymousCacheHeadersSubscriber`, 60 s) may keep it; it carries no
`<img>` (the "own picture is the only preview candidate" test stays green). The counts are what a guest would be shown:
rules 1, 2 and 4 of the predicate, answered and unanswered alike. The anonymous FAQ for guests is parked under
[Later, with Jan's yes](#later-with-jans-yes).

**SEO**: no Q&A text in the guest page in v1, so no structured data, **no sitemap change** (`GetPuzzleIdsForSitemap`
already takes `MAX(tracked_at)`; admins' dark-launch entries must never move `lastmod`), `X-Robots-Tag: noindex` on
every `puzzle_qa_*` route; the puzzle page stays indexable and unchanged for crawlers apart from the count line.

**Class B refresh in the apps**: `puzzle_detail` is a `REFRESH_ROUTES` page (`NativeSnapshotPolicy`) - kept for Back,
morphed in place. The section is plain server HTML (no lazy frame - a lazy frame is not reloaded by the refresh, the
result-photos lesson) and holds **no composer**: asking and tipping happen in a native modal in the apps and in the site
modal on the web, never in a kept page.

### The question (`puzzle_qa_question`, `templates/puzzle_qa/question.html.twig` + `_question_body.html.twig`)

- **Desktop web ≥ 992 px**: opens in the site modal (`modal-frame`, `modal-lg`) from the section, the list page and the
  feed card (the result detail's precedent).
- **Phone web < 992 px**: a **full page** ([D-phone-question](#decisions)) - a question, its answers and a composer are
  a page, not a peek; this avoids the in-flow composer inside the full-height site modal on iOS Safari, the phase 4
  D-prototype that never ran (`docs/TODO.md`). The links carry the modal-frame target only when `is_web()` and the
  viewport is ≥ 992 px (`data-turbo-frame` set by a tiny media-query controller, the page works without it).
- **Apps**: a **pushed page** (default context) - swipe back on iOS, system Back on Android; the answer composer sits in
  an ordinary page (the phase 4 result-detail shape).
- **Every direct visit** (bell, push, shared link, no JS) gets the full page.
- **Title**: short `<title>`s, because the apps take the native bar title from it and the shell truncates long ones:
  "Question", "Tips and questions", "Ask a question", "Your tip". The puzzle's name lives in the page's mini header,
  where it wraps.
- **Content**: the puzzle on top as the shared compact row (`puzzle/_row_alone.html.twig`: picture in its own proportion, none
  while it is kept secret, the whole name, pieces, brand; links to the puzzle);
  the asker (avatar, the name as its own element + muted "asks", or "Hidden Puzzler"), time stamp, the question in full
  (`nl2br`, `lang`), the language code when it differs from the page; for the asker only the routing state line
  (above - never a number, never who); answers, ordered **the asker's "This helped" first, then answers by players who
  solved the puzzle ("Solved it"), then the rest; within each by Helpful count, then oldest** ([D-who-answers](#decisions)):
  author, "Solved it" fact (computed at read time, also for a masked author - it says nothing about who), time stamp,
  "edited", text, the Helpful footer, "Helped Kate" (the asker's mark, `bi-check2` coral icon + grey text -
  result-badges.md facts; masked asker: "Helped the asker"); ⋯ per entry (Edit for the author - a question until its
  first answer, an answer within 15 minutes -, Delete for the author; Report and "Block this puzzler" for others; Remove
  for admins).
- **The asker's Helpful** shows a visible label: icon + "This helped" (the asker's mark is the one that lifts and thanks,
  so it is worth the words); everybody else gets icon + count.
- **The answer composer** at the bottom for a signed-in viewer (anyone signed in may answer, but not the asker on their
  own question): a textarea (auto-grow, the character counter near the limit as `aria-live="polite"` announced once,
  Ctrl/Cmd+Enter on desktop), "Answer" (`btn-primary`, normal height on touch), and **one muted line for every writer**
  ([D-public-line](#decisions)): "Shown on the puzzle page to signed-in puzzlers." + for a private player "Your answer
  shows as Hidden Puzzler to people who can't see your profile". Posting answers a Turbo Stream that re-renders the
  answers block and every count of the question on the page (the section row under the modal too) and moves focus to
  the new answer; without the stream header a 303 back to `#answers-<id>`; invalid → 422 re-render with the message
  (CLAUDE.md Turbo rules; the form in the modal sets `action:`). Haptic in the apps: iOS `success` notification feedback
  on a posted answer, `light` on Helpful (Android `light` for both) - through the `haptic` bridge, never on the web.
- **Guests**: the 404 every `puzzle_qa_*` route gives a guest in v1 is replaced by the sign-in page redirect for
  `puzzle_qa_question` (a shared link should lead somewhere): 302 to sign-in with `ReturnUrl`.

### Asking and tipping (`puzzle_qa_ask`, `puzzle_qa_tip`)

- **Form** (one per kind): the textarea first (autofocus), then the language select ("Written in: English ▾" - the six
  UI languages + the asker's country language when it is another, preselected from the page locale; questions and
  tips), the counter, the button, the muted lines (the routing line for a question; the public line for every writer;
  the private line for a private player), and **after them** the "Already asked" links (up to 3 questions in the asker's
  language - the cheapest de-duplication) - so the links never push the field under the keyboard. Words not
  sent yet are kept like the other words (since 2026-12-28, `kept-words` on the field, per player, puzzle and kind, an
  answer per question; [feedback-screenshots.md](../feedback-screenshots.md) "Words not sent yet"); an edit keeps none
  and asks "Leave without saving?" instead (since 2027-01-01, [windows.md](../../design-system/windows.md#leaving-with-something-not-saved)).
- **Web** (phone and desktop): the site modal (`modal-frame`, explicit `action:` on `form_start` - CLAUDE.md gotcha 1);
  the field sits at the top, so the phone keyboard leaves it in view. Success with the `Turbo-Frame: modal-frame` header:
  a stream that replaces the section (and the entry line) and closes the modal; for a question the section then shows
  the asker's own question first with its state line. Without the header: 303 to the puzzle page `#puzzle-qa`. Invalid:
  422.
- **Apps: a native modal** ([D-app-forms](#decisions)) - a new `NativePathConfiguration::QA_FORM_ROUTES` list,
  `context: modal`, pull-to-refresh off (the `FEED_SETTINGS_ROUTES` properties: on iOS a full-height sheet, on Android
  the shells' modal). Creating an item is a modal task in both HIG and Material 3, and forms with the keyboard up in
  this modal context are proven in the shipped shells (sign-in, sign-up, Customize feed) - no shell code, no app build.
  The submit button sits right under the field, in view with the keyboard up at 390×844. Success: 303 to
  `/refresh_historical_location` - the modal closes and the page below (puzzle page or Q&A page, both class B) refreshes
  in place and shows the new tip / the asker's question with its state line; nothing is pushed twice (no puzzle →
  puzzle stack). Not `FORM_RESULT_ROUTES` (that list belongs to the Add tab's flow). Swipe-down / Back closes the modal;
  the kept words stand in for a "discard changes?" prompt.
- **Tip rule**: only a player who solved the puzzle (the routing's "solved" rule, checked in the handler - the button's
  visibility comes from `puzzle_statuses`, already loaded, and is a hint only) ([D-tip-solved](#decisions)).
  One live tip per player per puzzle: the form edits it when it exists. **Checked when written, not re-checked when
  read**: a tip stays when its author's only solve is later deleted, edited to another puzzle or marked as needing
  verification (a tip is advice about the puzzle, not a ranking; re-checking would add a join per tip on every read).
  Editing such a tip later needs a solve again (the handler's check). Tips carry no "Solved it" fact - every tip is a
  solver's by rule.

### The Q&A page (`puzzle_qa_list`, `templates/puzzle_qa/list.html.twig`)

`/en/puzzle/{puzzleId}/tips-and-questions?kind=tips|questions` (localized; no `kind` = tips when there are any, else
questions): **one list at a time with a switch** ([D-list-switch](#decisions)) - every tip (the viewer's language first,
then most Helpful, then newest) or every question (the viewer's language first, then newest activity), 20 a page with a
"Show more" frame, the buttons on top. The switch is two server links in the shared switch
(`_seg_switch.html.twig`, connected segments on Android) - each pane its own URL with `data-turbo-action="replace"`, so Back, the class B refresh and deep links stay
right and nothing jumps. Web: an ordinary page with the puzzle's mini header and a back link; apps: pushed, in
`NativeSnapshotPolicy::REFRESH_ROUTES` (counts move) with its description. `noindex, follow`.

The page has no `#puzzle-qa` section, so a write answers with the changed tip's own row too (`.qa-page #qa-entry-{id}`,
`_changed.stream.html.twig`): "Helpful" and an edited tip show at once, also in rows loaded by "Show more".

### "Your questions and tips" (`puzzle_qa_mine`, `/en/my-questions` - the `/my-comments` precedent)

A small own-data page ([D-mine](#decisions)), linked from Features options and from the "Ask me about puzzles I solved"
help: the player's own questions (with their state line and answer counts), answers and tips, newest first, with Delete;
and **"Asked to you"** - the questions routed to the player in the last 30 days (the same rows the feed card uses, past
its 14 days), so a routed solver finds an older ask again. Two statements, 20 a page each. Private, `noindex`.
**Built 2026-12-12** - "As built: Your questions and tips, the private help" below.

### The feed card (`templates/home_feed/cards/question.html.twig` - the one partial)

A question routed to you, the beat card's shape (`GetBeatYourTime` → `HomeFeedReader::withBeatCards()`):

```
[64 px puzzle]  ◯ Kate  asks about Hello Vinyl          2 h  ⋯
                Are the record sleeves all the same piece shape?    (the question, clamped to 3 lines)
                ✓ You: 41:12   💬 2 answers                         (icon items, tabular nums)
```

- **What**: `GetQuestionsForYou::forViewer(viewerId, hiddenPlayerIds)` - the viewer's asks of the last **14 days** whose
  question is still live and shown to the viewer, not answered by the viewer, not dismissed, and **still needs help**
  ([D-card-retire](#decisions)): the asker has not marked an answer "This helped" and the question has fewer than **3**
  answers shown to the viewer. At most **2** cards (asks are capped at 2 a week anyway), newest first.
- **Where** ([D-card-chips](#decisions)): the first page of **All and Following** (the two people chips - Home opens on
  the remembered chip, D6 reversed 2026-12-09), each at its ask moment (`asked_at`), one older than the page last -
  exactly `withBeatCards()`. Not under the content chips (Photos, Records, Market, Events - a player who chose Market
  wants listings). **The bell row and the push are the delivery**; the card is the second place. Not for guests.
- **Words**: the head names the asker as its own element (public to the viewer by `PrivateProfileAccess`, else "Hidden
  Puzzler" with the neutral avatar, no id) followed by muted "asks about" + the puzzle name; "You: 41:12" = the viewer's
  best solo time on it (the feed's `extra.viewer_seconds` shape; pair/team/relax solves: "You solved it"). The
  proposal's "You solved Hello Vinyl. Can you help Kate?" is the **bell and push** text.
- **Tap**: the puzzle's picture and name open the puzzle's card (`docs/features/puzzle-card.md` "On Home"), the rest of the card opens the question (desktop web modal / phone web page / apps push) - no button on the card
  (Jan's density rule). The `stretched-link` carries an `aria-label` naming the asker and the puzzle (the beat card
  pattern).
- **⋯**: "Open the puzzle", "Not now" (hides this card), then inline "Stop asking me?" → switches the kind `questions`
  off - the beat card's flow (`_beaten_ask.html.twig` / `_beaten_off.html.twig`, `ChangeFeedSetting` with
  `switchKind()`), the same routes and stream answers. **Where "Not now" is stored differs from the beat**: the beat keeps
  dismissed `feed_event` ids in `feed_settings.dismissed_beaten` (a map pruned after 8 days, ≤ 200) because a beat has no
  row of its own per viewer; a question card has one - the viewer's `puzzle_question_ask` row - so "Not now" is its
  `dismissed_at` (one store for everything about an ask; nothing to prune in `feed_settings`). Implemented as one more
  `ChangeFeedSetting` action (`dismiss_question`) so the feed's existing POST route, CSRF id and stream answer serve it -
  no `puzzle_qa_dismiss` route.
- **Answered or retired - changed in place, never removed while you look** ([D-card-in-place](#decisions)): removing a
  card above the viewport would move everything the player is looking at (WebKit has no reliable `overflow-anchor`,
  phase 4). So:
  - web: the answer is posted in the modal / on the page over or after Home; the POST's stream **replaces**
    `#feed-question-<id>` with its done state - one quiet line in the card's place, "You answered Kate ✓" (masked: "You
    answered ✓"), at the card's height or less **only when the card is below the viewport** (a small controller checks
    `getBoundingClientRect()` and, when the card is above, corrects `scrollTop` by the height difference). A full load
    within 12 hours of the answer shows the same done line in the card's place (below, "As built: the done state on a
    fresh Home"); after that the card is gone.
  - apps: `#home-feed` is the held block of a class B route (`data-live-ignore` - neither a stream on another page nor
    the morph touches it). The card carries the phase 4 refresh pattern: a small controller asks
    `hub_feed_question_state?ids=` on `msp:shown-again` / `msp:page-refreshed` (and a Turbo restoration visit,
    `pageshow` with `persisted`) and swaps answered / retired cards to the same done state with the same scroll
    correction (the `result_comments_refresh_controller.js` precedent). One statement, ≤ 2 ids; a new guest-404 route in
    `HomeFeedGateTest`.
  - "Not now" is already in place (the beat flow replaces the card with the "Stop asking me?" line).
- **Card id**: `feed-question-<ask row's question id>` - never a player id.
- **Customize feed**: the kind "Questions for you" (`FeedCardKind::Questions`) - the same setting Edit profile shows
  (one setting, two places; only kinds that exist are listed - it appears only while `puzzle_qa_visible()`); Reset
  keeps it ([D-reset](#decisions)).
- Answers and tips make **no feed rows** in v1 ([D-feed](#decisions)): Jan's density rule ("compact - users loved it
  because they immediately saw what is fresh"); the asker hears through the bell; a "tips from people you follow" card
  is not in v1 (Q11).

### Per platform summary

| | iOS app | Android app | Web phone (< 992 px) | Web desktop (≥ 992 px) |
|---|---|---|---|---|
| Section | after the leaderboard; the entry line (photos + Q&A items) high up pushes the Q&A page | same | folded under the third toggle "Tips and questions N" (2026-12-11); no Q&A items in the entry line | the aside's last block, always open (2026-12-11; was explicit grid lines); the entry line in the aside scrolls to it |
| Q&A page | pushed; segmented-control switch | pushed; M3 segmented buttons | page; `btn-check` toggle | page; `btn-check` toggle |
| Question | pushed page, swipe back (HIG hierarchical navigation) | pushed page, system Back (Material 3) | full page | site modal `modal-lg` |
| Ask / tip form | native modal (full-height sheet, swipe down closes) | native modal, Back closes | site modal | site modal |
| ⋯ menu | the comments' dropdown (Popper `fixed`) | same; **system Back closes ⋯ first, then the Report modal, then the page** (`native_overlay_controller.js` already tracks `shown.bs.dropdown` - a walk requirement, the phase 4 deviation is not kept) | same | same |
| Delete / Remove confirm | native alert with the red button (`ConfirmHints` `data-native-confirm-style`) - HIG destructive style | WebView confirm (Material dialog look) | browser confirm | browser confirm |
| Haptic | `success` on a posted answer, `light` on Helpful (`haptic` bridge) | `light` on both | - | - |
| Push | category `questions`, `threadId` `qa-<questionId>` (lock screen groups one question), opens in **Home** | channel `questions` "Questions about puzzles" (default importance like `comments`; from the next app build - older builds show it in the default channel), opens in **Home** | - | - |
| Feed card | first page of All and Following; done state in place | same | same | same, centre column |
| Dark mode | none (the apps have none - native-chrome.md; no dark CSS is added) | same | - | - |

## Data (migrations by `doctrine:migrations:diff` against a scratch DB `sp_hf5_test_migdiff`; never run `migrate`)

### New table `puzzle_qa_entry` (entity `PuzzleQaEntry`) - questions, answers and tips in one table

One table because the three share everything that costs code: moderation (report, admin remove, soft delete, 30-day
retention, prune), the visibility predicate, the merge move, the export, the Helpful mark and the account-deletion step.

| Column | Type | Notes |
|---|---|---|
| `id` | uuid | `Uuid::uuid7()` |
| `kind` | varchar(10), enum `PuzzleQaKind`: `question`, `answer`, `tip` | |
| `puzzle_id` | uuid, FK `puzzle` **ON DELETE CASCADE** | answers carry it too (denormalised: the merge moves one column, the section reads one index). A merge moves the rows **before** it deletes the merged puzzle ([Puzzle merges](#puzzle-merges-and-reverts)) |
| `question_id` | uuid null, FK `puzzle_qa_entry` **ON DELETE CASCADE** | answers only; a question row is deleted only by the prune, and only without live answers |
| `player_id` | uuid null, FK `player` **ON DELETE SET NULL** | the author. Nullable because a deleted account's *question* stays as an empty tombstone while it has other people's answers ([Account deletion](#account-deletion)) |
| `language` | varchar(2) | **every kind** (ISO 639-1): questions and tips - picked in the form (preselected from the page locale); answers - the question's language (people answer in the language they were asked in). Ranks tips and questions by the viewer's language, shows the code and sets `lang` |
| `routed_at` | timestamp null | questions only: when wave 1 ran (also with 0 receivers) - the state line's "Finding … / Sent … / Nobody …" ([D-wave1](#decisions)) |
| `content` | text | normalised (`PuzzleQaText`: the comments' rules), ≤ 500 (question) / 1,000 (answer) / 280 (tip); `''` once erased |
| `helpful_count` | - | **not stored** - counted from `puzzle_qa_helpful` in the reading statement |
| `created_at`, `edited_at` null | timestamp | |
| `deleted_at` null, `deleted_by` varchar(10) null (`author`, `moderator`, `account`) | | soft delete as comments |

Indexes: `(puzzle_id, kind, created_at)` - the section, the list, the counts; `(question_id, created_at)` - answers;
`(player_id, created_at)` - limits, the export, account deletion. No unique index for "one tip per player and puzzle":
the handler enforces it, and after a merge one player may hold two tips on the survivor - both stay (merging text is not
the system's job).

### New table `puzzle_qa_helpful` (entity `PuzzleQaHelpful`)

`entry_id` FK `puzzle_qa_entry` CASCADE, `player_id` FK `player` CASCADE, `created_at`; PK `(entry_id, player_id)`.
Not on questions, not on one's own entry. Counts are an **aggregate** (like applause - no who list, nothing to mask);
the asker's mark is the same row, recognised by `player_id = question.player_id`.

### New table `puzzle_question_ask` (entity `PuzzleQuestionAsk`) - the routing log

`question_id` FK CASCADE, `player_id` FK CASCADE, `asked_at`, `wave` smallint, `dismissed_at` null; PK
`(question_id, player_id)`; index `(player_id, asked_at)`. **One store for everything about "X was asked Y"**: the caps,
"never twice", fatigue, the feed card, "Not now", the asker's state line ("Sent to puzzlers…" / nobody), the routing statistics. "Answered by them" is
derived (a live answer by that player under the question), never stored.

### `feed_settings`: one new column

`notify_question_answers` - boolean, default true (the `notify_comments` precedent; no row = defaults). Being asked is
the kind `questions` in the existing `kinds` jsonb (above) - the beat precedent, no column.

### `notification`: one new column, three new types

`target_puzzle_qa_entry_id` uuid null, FK `puzzle_qa_entry` **ON DELETE CASCADE** (a question for "asked" and
"answered", an answer for "helpful"). No existing `target_*` column fits (there is no puzzle target, and a question is
not a puzzle). **Index** (database.md "Foreign keys that are nearly always NULL"): the migration replaces Doctrine's full
`IDX_…` with the partial `custom_notification_fk_target_puzzle_qa_entry_id ON notification (target_puzzle_qa_entry_id)
WHERE target_puzzle_qa_entry_id IS NOT NULL`, mirrored in `tests/bootstrap.php` (precedents `Version20261118000200`,
`Version20261208102106`). Without it every `puzzle_qa_entry` delete (prune, account deletion, cascade) would scan
~4.55M notification rows; with Doctrine's full index the build would be a large write-blocking index on the busiest
table. The partial index is empty when built (every row null), so it needs no `CONCURRENTLY`. Per `notifications.md`: the new branch reads `FROM page notification` like every branch (a new column has
no statistics for weeks - #286 / #288; the page CTE keeps its plan independent of them). Blue-green: an old worker
hydrating a new type's row would throw on the enum; the writers write only for receivers with the flag on (admins while
dark) - the phase 3/4 reasoning, accepted.

### Deploy and migration risk

Additive only: three new tables, one boolean column with a constant default on `feed_settings`, one nullable column on
`notification` (metadata-only in PG 18) with its partial index (above). The FK is added `NOT VALID` and then
`VALIDATE`d in a separate statement, under `SET LOCAL lock_timeout = '5s'` (the `Version20261205083109` practice):
`VALIDATE` **still scans** the 4.55M rows, but under `SHARE UPDATE EXCLUSIVE`, so writes to `notification` go on while it
runs; it is never a plain `ADD CONSTRAINT` (that holds the write-blocking lock for the scan). No backfill. The migration
runs before the new code serves (the usual order).

## Rules

### Who may write (checked on the server; buttons only mirror it)

All of: signed in; `puzzle_qa_visible()`; not messaging-muted (403 "You can't write right now.", the comments'
precedent); the puzzle approved, not `hide_until`, not competition-secret (`SecretPuzzleAccess`, `PuzzleSecrecy`);
within the rate limits; and per kind:
- **Question**: no unanswered question of the asker on this puzzle ([D-open-question](#decisions)).
- **Answer**: the question live and shown to the writer (not a hidden asker - you cannot answer what you do not see),
  and the writer is not the asker.
- **Tip**: the writer solved the puzzle (the routing's rule 1, checked in the handler); one live tip (a second POST
  edits).
- **Helpful**: signed in, not on own entry, not on a question; toggles; rate limiter `puzzle_qa_helpful` (60 per
  10 minutes per player - the asker's toggle writes a bell row, at most one per answer ever).

Otherwise the 404 an unknown entry gets (`PuzzleQaNotWritable`, `WithHttpStatus`).

### What a viewer sees (one predicate, `PuzzleQaRules::sqlShown()`, used by the section, the list, the question, the counts, the feed card and the bell)

An entry `e` is shown to viewer `v` when:
1. its puzzle is approved and not secret (`PuzzleSecrecy::sqlNotSecret`) - the page's rule;
2. `e` is not deleted - **a deleted question with live answers** shows as a "Question deleted" line, its answers stay;
3. `e`'s author is not hidden for `v` (`HiddenPlayers::sqlExclude('e.player_id')`, the viewer's own blocks) - **a
   hidden question** shows as "Hidden question" (no text, no author), its answers stay; a hidden answer or tip is left
   out;
4. **answers only - the shadow rule**: the question's asker does not block `e`'s author, unless `v` is that author
   ([Blocks](#blocks-both-ways)).

For **guests**: only the counts, by rules 1, 2 and 4 with no author exception ([D-guests](#decisions)). **Counts are the count of what the viewer is shown** (rules 1-4) - a list shown in full must never count more
than it shows (phase 4's reasoning); Helpful counts are aggregates.

### Blocks (both ways)

- **The asker blocked an answerer** (self or admin block): the answerer can still open the question (puzzle pages are
  public), so their answer is **accepted with the normal answer**, shown **to its author only** (rule 4), notifies
  nobody, is never named. Answers from before the block disappear for others from the moment of the block; an unblock
  brings them back. In effect the blocked player cannot answer the blocker's questions, and cannot tell (D-shadow, the
  phase 4 shape; player-blocklist.md "the blocked side must never be able to tell").
- **The answerer blocked the asker**: they see "Hidden question" - no text, no composer.
- **Tips and questions** have no owner to shadow for: only the viewer's own blocks (rule 3). A blocked player's tip on a
  puzzle stays for everybody else - a tip is about the puzzle, not about the blocker.
- **Routing never crosses a block** in either direction (routing rule 4); "answered" / "helpful" rows never either
  (`GetUserBlocks::blockedEitherWay()` per receiver, async-safe).
- **Known tell, accepted** (as comments): the shadowed author's own count includes their shadowed answer, and signed
  out the guest count line is one lower. Accepted on the same ground as the blocklist doc's "signed out or on a second
  account" limit (player-blocklist.md "What it cannot do").
- **Feed mutes** (`feed_settings.hidden_player_ids`, "Hide this player's posts") apply to routing and to the question
  card only, not to puzzle pages ([D-mutes](#decisions)): a mute is a feed tool; Block is the tool that hides a person
  everywhere.

### Private players

- A private player may ask, answer and tip; to every viewer `PrivateProfileAccess` does not reveal them to, they show as
  **"Hidden Puzzler"** with the neutral avatar, no link, code or player id anywhere in the DOM, the JSON, the bell row
  or the push (memory `project_masked_rows_leak_ids`). Report and "Block this puzzler" work by **entry id**. The composer
  tells a private player first (muted line). `private_profile_help` gets a variant naming comments, questions, answers
  and tips as shown under "Hidden Puzzler", rendered **only while `puzzle_qa_visible()`** (6 locales; the current text
  stays for everybody else, so nothing ungated changes) ([D-private-help](#decisions)).
- **Routed questions** name the asker in the bell row and the push only when they are public **by their own setting**
  (`PrivateProfileAccess::sqlPublicByOwnSetting` - the push worker reveals nobody, the "faster than you" precedent):
  "You solved Hello Vinyl. Can you help a puzzler?" otherwise. The feed card and the question page use the viewer's
  normal `PrivateProfileAccess` (an allowed viewer sees the name).
- "Solved it" next to a masked author reveals nothing about who; no time is shown next to any author (a time could
  point at a leaderboard row).

### Text

Plain text, `PuzzleQaText` = `ResultCommentText`'s normalisation (trim, control characters out but `\n`, 3+ blank lines
collapsed), per-kind maximum; rendered with auto-escape + `nl2br`, never `|raw`; bell rows print their translation with
`raw`, so every value is escaped by hand (`|e`) - `HtmlEscapingCanaryTest`. No links turned into anchors, no mentions, no
markdown (spam with SEO value is the obvious abuse of an indexed FAQ - nothing to click, nothing to gain).

### Edits, deletes, retention

- **Questions**: edit **until the first answer** shown to the asker ("edited"). **Answers**: edit within **15 minutes**.
  **Tips**: edit any time (living advice - "edited" shown). Every kind: delete own any time.
- **Nobody deletes other people's entries but admins** - the asker cannot delete answers to their question (an asker
  removing a correct but unwelcome answer would damage the FAQ; Report covers abuse) ([D-delete](#decisions)).
- **Soft delete**, text kept **30 days** for moderation only, then erased: the existing daily
  `myspeedpuzzling:prune-deleted-comments` grows a second statement for `puzzle_qa_entry` (no new crontab line), rows
  without live answers removed, questions with live answers kept as an empty tombstone.
- **Admin remove**: `RemovePuzzleQaEntryByModerators` (soft delete, `deleted_by = moderator`,
  `ModerationActionType::PuzzleQaEntryRemoved` on the author's history), from the ⋯ and the report queue.

### Account deletion

- The player's **answers and tips** are deleted with the account; their **questions** are erased: deleted outright when
  no live answer of somebody else hangs on them, else kept as an empty tombstone (`player_id` null, `content` `''`,
  `deleted_by = account`) so other people's answers keep their place under "Question deleted". One explicit step in
  `DeletePlayerHandler` (the single place that knows what a deletion removes - account-deletion.md), pinned by
  `DeletePlayerHandlerTest`. The FK is `SET NULL` so a forgotten step can never block a deletion (account-deletion.md
  "When adding a column that references `player`"). Helpful marks and routing rows cascade.
- The data download gets a `puzzle_qa` section (own entries: puzzle, kind, text, created / edited, for answers the
  question's text only when it is the player's own - never another player's id or text) - `data-export.md`.

### Puzzle merges and reverts

- `ApprovePuzzleMergeRequestHandler` moves every `puzzle_qa_entry` of the merged puzzles onto the survivor (one bulk
  `UPDATE … SET puzzle_id`, commented as the handler's existing genuine bulk exception) **before** deleting them, and
  lists the moved **questions and tips** in the `puzzle_merge_audit` inventory.
- `RevertPuzzleMergeRequestHandler` moves those questions and tips back ("a new kind of row a merge moves needs its way
  back there too" - catalogue.md), and **every answer follows its question** - also an answer written on the survivor
  after the merge (`UPDATE … SET puzzle_id = q.puzzle_id FROM … WHERE a.question_id = q.id`). The rule both ways: an
  answer's `puzzle_id` is always its question's; the denormalised column exists for reads only. Questions and tips
  written on the survivor after the merge stay there.
- **Old links**: `puzzle_qa_question` and the edit / delete routes resolve the entry **by its id** and, when the URL's
  puzzle is not the entry's (a merged-away puzzle in a delivered push, a bell row or a shared link), answer a 302 (private, no-store: a merge is reversible, a cached 301 would loop after a revert) to the
  entry's current puzzle URL (the `puzzle_detail` → survivor precedent). The pages never trust the URL's puzzle id.
- `PuzzleMergeForeignKeyCoverageTest`: `'puzzle_qa_entry.puzzle_id' => 'moved onto the survivor (reverted by id)'`.
- `puzzle_question_ask` and `puzzle_qa_helpful` hang on the entry and follow it.
- **One live tip per player and puzzle** survives the merge: a player with a live tip on both puzzles keeps the newer
  one; the older one is soft-deleted (`deleted_by = 'merge'`) and listed in the audit (`puzzleQaDuplicateTips`), and the
  revert brings it back unless it was deleted otherwise meanwhile (or pruned after 30 days). Two open questions of one
  asker may stay on the survivor - each carries its answers, and "one open question" only stops a new ask.

## Notifications

All three in the new branch of `GetNotifications` (by `target_puzzle_qa_entry_id`, `FROM page notification`), all shown
only while `PuzzleQaFeature::isOnFor(reader)` and their entry is shown to the reader (the predicate) - one more arm in
the shared fragment (`socialRowsShown()`), list, badge and oldest-unread alike, never a filter after the LIMIT;
`COUNT(e.id)`, never `COUNT(*)` (the badge guard). Text built when read.

| Type | Receiver | Row | Text (en) | Push |
|---|---|---|---|---|
| `PuzzleQuestionAsked` | each routed player (`asked()` from the routing handler) | one per (receiver, question), never reopened | "You solved **Hello Vinyl**. Can you help **Kate**?" + the question's start muted on the next line; masked asker: "… Can you help a puzzler?". **Once the question no longer needs help** (the asker marked an answer, or 3 answers - [D-card-retire](#decisions)) the text built at read time becomes "**Kate**'s question about **Hello Vinyl** has answers" (no "Can you help") | category `questions` (default on), title = the puzzle's name, body = the bell text + the question's start; path = the question; tab `home` |
| `PuzzleQuestionAnswered` | the asker, while `notify_question_answers` | one per question, reopened by every answer (`happenedAgain()`) | "**Petr** answered your question about **Hello Vinyl**" / "**Petr** and 2 others answered …" (ICU) / "2 puzzlers answered …" (nobody nameable) + the newest answer's start **with its own author** (one LATERAL - the phase 4 review fix: never a private player's words under a public name) | category `questions`; at most 1 per question per 10 min (`push_qa_per_question`), 20 a day (`push_qa_per_player`) |
| `PuzzleAnswerHelpful` | the answer's author, when **the asker** marks it | one per answer, never reopened | "**Kate** found your answer about **Hello Vinyl** helpful" (masked: "The puzzler who asked …") | **none** - in-app only (a thank-you is no reason to buzz a phone) |

Other people's Helpful marks notify nobody (quiet, like the counts they are). Earlier answerers are not told about later
answers (no "someone also answered" noise). A shadowed answer notifies nobody (rule 4). Nothing is written for a receiver
with the flag off for them, blocked either way, or with the switch off.

**Push category** `PushCategory::Questions` (`enabledByDefault` on - asks are capped at 2 a week; `shownFor` while
`puzzle_qa_visible()`; `ofNotificationType` for the three types; **tab `home`** - with `Reactions`, `Faster` and
`Comments` in `PushCategory::tab()`: the bell and the question card live in Home, and a push opened in Puzzles would land
on whatever deep stack that tab holds ([D-push-tab](#decisions))). Android: channel `questions` in `PushNotifications.kt` (2026-12-12, default importance like
`comments` - sound, no heads-up; name/description = the push page's label/help in 6 locales; `AndroidPushChannelsTest`
pins every category's channel), effective from the next app build - older builds show it in the default channel. `PushOnNotificationCreated::namedPlayerIds()` gets the named
asker / answerer so the existing block check drops the push across a block.

## Write path

| Message | Handler | Notes |
|---|---|---|
| `AskPuzzleQuestion(entryId, playerId, puzzleId, text, language)` | `AskPuzzleQuestionHandler` | gate + unanswered-question rule + rate limits; writes the row. The controller then dispatches `RoutePuzzleQuestion(entryId, wave: 1)` itself (not routed: handled at once, own transaction) |
| `RoutePuzzleQuestion(entryId, wave)` | `RoutePuzzleQuestionHandler` | wave 1 sync (above; on failure the controller logs and re-dispatches to `async`), wave 2 async (`DelayStamp` 24 h + `TransportNamesStamp(['async'])`); `SerializedByLock` `puzzle-qa:<entryId>`; re-checks the question; `PuzzleQaRouting` picks ≤ 5; writes `puzzle_question_ask` rows (`ON CONFLICT DO NOTHING`), the `PuzzleQuestionAsked` rows and `routed_at`; wave 1 schedules wave 2 when anybody was asked |
| `AnswerPuzzleQuestion(entryId, playerId, questionId, text)` | `AnswerPuzzleQuestionHandler` | `SerializedByLock` `puzzle-qa:<questionId>` (two answers at once see each other's bell row); `PuzzleQaNotifications::answered()` |
| `WritePuzzleTip(entryId, playerId, puzzleId, text)` | `WritePuzzleTipHandler` | solved check; creates or edits the player's live tip |
| `EditPuzzleQaEntry(entryId, playerId, text, ?language)` | `EditPuzzleQaEntryHandler` | author + window (a question until its first answer, an answer 15 min, a tip any time) |
| `DeletePuzzleQaEntry(entryId, playerId)` | `DeletePuzzleQaEntryHandler` | author only; soft delete |
| `MarkPuzzleQaHelpful(entryId, playerId, on)` | `MarkPuzzleQaHelpfulHandler` | toggle; the asker's mark on an answer → `markedHelpful()` |
| `ChangeFeedSetting` (changed) | its handler | new action `dismiss_question` → `puzzle_question_ask.dismissed_at` of the viewer's ask; "Stop asking me?" = the existing `switchKind(Questions, false)` |
| `RemovePuzzleQaEntryByModerators(entryId, adminId, ?reportId)` | `RemovePuzzleQaEntryByModeratorsHandler` | admins |
| `PruneDeletedResultComments` (changed) | its handler | + the `puzzle_qa_entry` statement |
| `EditMessagingSettings` (changed) | | "Ask me about puzzles I solved" (writes the kind) and "Answers to my questions" (`null` = not shown, keep) |
| `ReportContent` (changed) | | new `ReportedContentType::PuzzleQaEntry` (one type, by entry id): the reporter must be shown the entry; snapshot = author, puzzle, kind, text, the question's text for an answer |
| `block_by_content` (changed) | | type `puzzle_qa_entry`: the author, by the entry id |
| `DeletePlayer` / `ApprovePuzzleMergeRequest` / `RevertPuzzleMergeRequest` (changed) | | above |

The add-result handlers are untouched.

## Read model and endpoints

Queries (`src/Query`, each statement carries its read-side fragments):
- `GetPuzzleQa::sectionOf(puzzleId, ?viewerId, locale)` - **one statement**: the counts (tips, questions - shown to the
  viewer), the top 3 tips and top 3 questions (CTEs + `json_agg`), the viewer's own tip and open question, the Helpful
  marks by the viewer, the asker's routing state. Guests: the counts only.
- `GetPuzzleQa::question(entryId, ?viewerId)` - the question, its answers, the viewer's marks, the routing state for the asker (`routed_at` + whether any ask row exists - never a count).
- `GetPuzzleQa::list(puzzleId, kind, ?viewerId, offset)` - the Q&A page.
- `GetPuzzleQa::countsFor(list<questionId>, ?viewerId)` - the stream answers' counts.
- `GetQuestionsForYou::forViewer(viewerId, hiddenPlayerIds)` - the feed card; `::stateOf(viewerId, ids)` - the apps'
  card refresh; `::recentFor(viewerId, offset)` - "Asked to you" on `puzzle_qa_mine`.
- `GetPuzzleQa::mine(playerId, offset)` - the player's own entries on `puzzle_qa_mine`.
- `GetPuzzleQa::guestCounts(puzzleId)` - the guest line's counts (or folded into `sectionOf` for a null viewer).
- `PuzzleQaRouting::candidatesFor()` - one ordered statement (the rules above); `GetExportablePuzzleQa::ofPlayer()`.
- `GetNotifications` - the new branch + the fragment arm; `PlayerNotification` gains the Q&A fields.

Endpoints (single-action controllers in `src/Controller/PuzzleQa/`, localized paths under `/en/puzzle/{puzzleId}/…`,
`X-Robots-Tag: noindex`, `private, no-store` for signed-in answers, 404 while `puzzle_qa_visible()` is false - **every**
route, `PuzzleQaGateTest` reads them from the router; own stateless CSRF id `puzzle_qa`):

| Route | Method | Answer |
|---|---|---|
| `puzzle_qa_list` | GET `?kind=tips\|questions&offset=` | the Q&A page (one list, switch); "Show more" frames |
| `puzzle_qa_mine` | GET `/{_locale}/my-questions` | "Your questions and tips" + "Asked to you" (signed in) |
| `hub_feed_question_state` | GET `?ids=` | the apps' card refresh (guest 404, `HomeFeedGateTest`) |
| `puzzle_qa_question` | GET | the question (frame for the desktop modal, full page otherwise; a guest is sent to sign in) |
| `puzzle_qa_ask` | GET form / POST | site modal on the web, native modal in the apps; stream / 303 (apps: `/refresh_historical_location`) / 422 |
| `puzzle_qa_tip` | GET form / POST | the same for the player's tip |
| `puzzle_qa_answer` | POST | stream (answers block + counts + the feed card's done state in place) / 303 / 422 |
| `puzzle_qa_edit` | GET form / POST | the entry's frame |
| `puzzle_qa_delete` | POST | stream / 303 |
| `puzzle_qa_helpful` | POST | stream of the toggle + count (the `reactions_controller.js` precedent: chained per entry) |
| `admin_remove_puzzle_qa_entry` | POST | admins, from ⋯ and the report queue |

## Read-side rules and canary tests

| Rule | How | Canary / guard |
|---|---|---|
| Blocked players never show | `HiddenPlayers` on authors (rule 3), the shadow rule (rule 4), routing never across a block, bell rows name only nameable people, the push block check | `BlocklistCanaryTest`: the section, the list, the question, the feed card, the bell row - a blocked author's tip / question / answer absent; **the blocked side answering the blocker's question gets the normal answer and sees it, the asker and a third viewer do not**; a block stops routing both ways. `BlocklistQueryCoverageTest`: the new statements |
| Private players masked | "Hidden Puzzler", no id / code / name / avatar / link; asker named in bell / push only by own setting | `PrivateProfileCanaryTest`: grep the private player's id and code in the section, the list, the question, the feed card, the bell row, the push body, the report form, the guest page. `PrivateProfileQueryCoverageTest` |
| Times that need verification | a time needing verification is no "solved" (routing, tips, "Solved it") and no "You: 41:12" | `SuspiciousTimeQueryCoverageTest` (new statements) + routing tests |
| Tracker-less results | a claimed member of an imported result is a solver; the tracker-less row itself names nobody | `TrackerlessTimeQueryCoverageTest` (the routing statement) |
| Unfinished results | not a solve (`CountsAsSolve`) | `SolvingTimeReadersAreClassifiedTest` (the routing and solved statements classified) |
| Secret / unapproved puzzles | no section, no route answers, no card, no bell row, no push, never named | gate tests + `PuzzleQaGateTest` (`testASecretPuzzleIsClosedOnEverySurface`: the ask, tip, list and question routes, the puzzle page, the Home card, the bell row) + `PuzzleQaPushTest` (an "asked" / "answered" push - new or reopened - about a puzzle secret by the time the worker runs pushes nothing; the same rows push while open) + `PuzzleQaNotificationsTest` (every row type leaves list, badge and the worker's read) + `GetPuzzleQaTest` (section, list, question, guest reads empty) |
| Drafts / unapproved events | no Q&A statement reads `competition`, `competition_series` or `organization`; none prints an event name | `DraftVisibilityCoverageTest` scans every file that reads those tables, so a later join fails it until it embeds the rule or is listed with a reason; stated in the rule file |
| Home's feed | the card carries the question id only, never a player id | `HomeFeedCanaryTest` (a private asker masked on Home and the Following chip, absent on a content chip; a block either way and a feed mute take it away) |
| User text | auto-escape + `nl2br`; bell rows escape by hand | `HtmlEscapingCanaryTest` (a `<script>` question, answer and tip: the ask / tip / answer streams, the puzzle page, the Home card, the Q&A list, the question page, `/my-questions` (both parts), the asked / has-answers / answered / helpful bell rows; `testPuzzleQaPushBodiesAndTheReportEmail`: the asked / answered push title and body carry the typed name, puzzle, question and answer verbatim - no entities, no bell markup - and the moderation e-mail of a reported answer quotes answer, question, the reporter's words and the puzzle escaped) |
| Members-only | none - free for everybody (no `_benefits.html.twig` change) | - |
| SEO / guest page | guests get one count line, the same for every guest; no Q&A text, no avatars → the own picture stays the only preview candidate | `PuzzleDetailControllerTest` (guest markup has no Q&A text, no player name / id / code; `testThePuzzlesOwnPictureIsTheOnlyPreviewCandidate` green) |
| Routing state never reveals | the asker sees "Sent to puzzlers…", never a number or who | `PrivateProfileCanaryTest` (a private solver routed - the asker's pages carry no count, id or name) |

## Statement budget

Pinned by `PuzzleQaQueryBudgetTest` (as built, 2026-12-10): the puzzle page, Home and the bell as the difference to the
same request with `FEED_QA` off, the Q&A pages exactly. Flag-off numbers are today's exactly
(`PuzzleDetailQueryBudgetTest`, `HomeFeedActionsTest`).

| Page | Today | `FEED_QA` on (pinned) |
|---|---|---|
| Puzzle page, guest | 13 | **+ 1** (the guest counts) |
| Puzzle page, player | 21 | **+ 1** (`sectionOf` with the viewer's marks); **+ 2** for a player whose statuses say solved (+ the tip gate's "solved", `GetPuzzleQaWriteContext::hasSolved()` - "Add your tip" uses the gate's own rule) |
| `puzzle_qa_question` (page) | - | **7** (account, profile, the question with its puzzle and the viewer's "solved", the answers, the layout's 3: 2 badges + Puzzled's menu row `HasYearInPuzzles`, added to every page after this table was written) |
| `puzzle_qa_question` (modal frame) | - | **4** |
| `puzzle_qa_list` | - | **8** since 2026-12-12 (was 10 = the 9 written here + Puzzled's layout statement): account, profile, the counts, the puzzle's header, the list, the layout's 3. The page's own 7 meet the plan's ≤ 7: `sectionOf(…, withPageChecks: true)` answers the open check (`EXISTS (SELECT 1 FROM open_puzzle)` - the CTE was already there) and the viewer's "solved" (`PuzzleQaRules::sqlSolved()`) in the counts statement, before the header is read (a closed puzzle is still a 404 first). Folded into the counts rather than the header: `GetPuzzleOverview::byId()` is the puzzle page's statement too, and the puzzle page's SQL stays byte for byte (the columns are opt-in) |
| `puzzle_qa_list`, guest | - | **3** (was 4): the guest counts with the open check, the header, the list |
| `hub_feed_question_state` (apps' card refresh) | - | **3** |
| Home, signed in, first page | `HomeFeedActionsTest` | **+ 1** (`GetQuestionsForYou`) |
| Notifications page | - | **+ 0** (a branch and an arm inside the existing statements) |
| Ask POST | - | planned ≤ 30 incl. transaction control (not pinned) |
| Answer POST | - | planned ≤ 20 (not pinned) |
| `RoutePuzzleQuestion` wave 2 (worker) | - | planned ≤ 5 + 2 per receiver (not pinned) |
| `puzzle_qa_mine` | - | **7** (the own entries, "Asked to you" with the feed mutes read inside it, + a base of 5 inferred from the question page - 7 with 2 of its own; not itemised) |

**Plans on production sizes** (read-only `EXPLAIN`, before the switch-on): the routing statement on the puzzle with the
most solvers, `sectionOf` on the busiest puzzle, the notifications branch with the heaviest reader, the badge arm. A
review measured the routing's solver set + "active" on the dev DB for the most-solved puzzle (2,111 solvers): about
230 ms warm, 1.5-3.7 s cold, every per-candidate check running for every active solver (`ORDER BY … random()` needs
all rows before `LIMIT 5`); a set-based "active in 60 days" CTE was slower there. If production is similar, pre-limit
the solver set (for example the 300 most recent solvers plus the people the asker follows) before the per-candidate
checks - measure first (`docs/TODO.md`).

**Measured on production 2026-12-12** (read-only `EXPLAIN ANALYZE` inside `BEGIN READ ONLY`, Q&A live, the ask log still
empty): the routing statement with the `q` row replaced by a literal question on the two most-solved puzzles (6,207 and
6,125 results; 2,115 distinct solvers, 1,474 of them active in 60 days) runs **134-153 ms**, every buffer a hit, 3-7 ms
planning. The largest part is the per-candidate "active" check (~80 ms); the caps and fatigue subqueries are index
lookups on an empty log and grow with it only by the per-player caps (≤ 2 rows a week each). **No pre-limit** - re-run
it in the week check if the ask POST shows up in Tempo.

## Caching

- Signed-in reads and every POST: live, `private, no-store`.
- The guest puzzle page keeps the shared 60 s edge cache (the count line is identical for every guest); no own cache
  layer in v1 (one indexed statement - measure in step 0).
- `PuzzleQaFeature` and the routing hold no state (worker mode safe - no `ResetInterface`); `GetFeedSettings` is memoized
  per request already.

## Feature flag (`FEED_QA`, docs/features/feature_flags.md)

The entry to add (the `FEED_COMMENTS` shape):
- **Feature:** puzzle Q&A - the puzzle page's "Tips and questions" section and entry line, the Q&A page, the question
  page, asking / answering / tips / Helpful, routing, the feed's question card and its Customize kind, the three
  notification types and the `questions` push category, the two switches, the `puzzle_qa_entry` report type
  (docs/features/home-feed/phase-5-puzzle-qa.md).
- **Flag:** env var `FEED_QA` → parameter `feedQa` (`config/services.php`, default `0` as an `env(...)` parameter - no
  `.env` line), bound as `$feedQa` → `PuzzleQaFeature`; Twig `puzzle_qa_visible()`.
- **Independent** of `FEED_REACTIONS` and `FEED_COMMENTS` (both retired 2026-12-11).
- **Default:** off. Every `puzzle_qa_*` route 404s to everybody but admins; the puzzle page, the feed and the bell are
  statement for statement today's; **only admins are routed to** (so an admin's test question on production reaches
  only admins who solved the puzzle). The full routing loop is therefore walked **on the sandbox** with `FEED_QA=1`
  ([D-walk](#decisions)).
- **Switch on (Jan):** sandbox first (the routing walk below); production after his walk (web, iOS, Android), after
  the privacy lines are approved and live, after the mobile-apps UGC [1.2] checklist names Q&A (report, block, admin
  remove), and **not while an iOS App Review runs** (mobile-apps/README.md submission day). Kill switch `0`: the section, the card and the
  rows disappear at once (the fragment arm); routing stops (no receiver passes `isOnFor`); data stays.
- **Remove when:** a few weeks after on for everybody.

## Translations (all 6: en, cs, de, es, fr, ja - none may fall back to English)

New key families (en first, the other five in the same commit; the `missing-translations` skill checks):
- `puzzle_qa.*`: "Tips and questions", "Ask a question", "Add your tip", "Edit your tip", "All %count% tips" /
  "All %count% questions" (ICU), the entry line items ("%count% photos" stays the existing key, "%count% questions",
  "%count% tips" (ICU), "Ask a question"), the switch labels ("Tips", "Questions"), "asks" / "asks about" (muted words
  after the name element - the name is never inside a translated sentence), "No answers yet", "%count% answers" (ICU),
  "Answer", the Helpful accessible names ("Mark %name%'s tip helpful", "Mark %name%'s answer helpful"), "This helped",
  "Helped %name%" (masked: "Helped the asker"), "You answered %name% ✓" (masked: "You answered ✓"), "Solved it",
  "Question deleted", "Hidden question", "No tips or questions yet.", the routing line ("Goes to a few puzzlers who
  solved it."), the state lines ("Finding puzzlers who solved it…", "Sent to puzzlers who solved it", the nobody line),
  "Written in", the language names (ICU display names), "Already asked", the unanswered-question refusal, the public
  composer line ("Shown on the puzzle page to signed-in puzzlers."), the private composer line, edit / delete / remove /
  report labels and confirms, "edited", validation (empty, too long with `%max%`), the 429 text, "You can't write right
  now.", "Only players who solved this puzzle can leave a tip.", the guest count line ("%tips% tips and %questions%
  questions from puzzlers - sign in to read them", ICU), short page titles ("Question", "Your tip"), "Your questions and
  tips", "Asked to you", the hidden status texts, the `private_profile_help` variant.
- `home_feed.card.question*`, `home_feed.menu.question_not_now`, `home_feed.question_stop_asking*`,
  `home_feed.settings.kind.questions`.
- `notifications.puzzle_question_asked.*` (open / has answers), `notifications.puzzle_question_answered.*` (named /
  named + others (ICU) / nobody nameable), `notifications.puzzle_answer_helpful.*`.
- `native_app.push.categories.questions.{label,help}`, `native_app.push.question_body*`.
- `edit_profile.ask_me_questions` (the kind's second place; + help: "We send a question about a puzzle you solved to a few players who solved it
  - at most two a week."), `edit_profile.notify_question_answers` (+ help).
- `content_report.action.puzzle_qa_entry`, `content_report.type.puzzle_qa_entry`, the admin queue strings,
  `moderation.action.puzzle_qa_entry_removed`, `blocklist.block_by_content.puzzle_qa_entry`.
- `privacy_policy` lines: **drafted only** (below; the other five locales under "As built" → "Privacy policy lines - the five other locales").

Words: "puzzlers who solved it", "tip", "question", "answer", "helpful" - neutral; never "suspicious" (a time needing
verification is simply not a solve here), never "rival", never "expert". cs: "tip" = "tip", "Pomohlo" for Helpful (the
build checks every locale's word at 320 px). Plurals render for 0/1/2/5/21 in every locale (`PuzzleQaPluralsTest`).

### Privacy policy lines (D-legal - drafted 2026-12-10; superseded)

**Added 2026-12-11** (Jan: "we can do the privacy policy right away to prod already even before revealing the QA,
yes even unsigned people could read tips and answers"): section "Questions and tips about puzzles" in
`privacy_policy.content_v2` after "Comments on results", 6 locales, pinned by
`ContactControllerTest::questionLines()`. It differs from the draft below: people without an account read tips and
answered questions with their answers, anonymous ("a puzzler"), private profiles' entries never shown to them, search
engines may index the pages, a removed entry can live up to a minute in a cache; "Your questions and tips" is not
named (not built). The same commit made the applause lines true again: guests see who applauded, "faster than you"
reaches only players who have the finisher among their favorites. The guest view itself is built to match (D-guests
reversed - see "Later, with Jan's yes").

The draft as written on 2026-12-10:

**en** (for `privacy_policy.content_v2`, a section "Questions and tips about puzzles" after "Comments on results"):
- When you ask a question about a puzzle, answer one or leave a tip, we store its text, the language it is written in,
  the puzzle, your account, when you wrote it and when you last edited it. We also store which players a question was sent to and when.
- A question is sent to a few players who solved the puzzle and are active, chosen automatically (players who write in
  the question's language first) - at most two questions a week reach the same player. The people it is sent to see
  your name only if your profile is public; otherwise "a puzzler". You are never told who your question was sent to,
  nor how many players.
- Questions, answers and tips are shown on the puzzle's page to signed-in players. People without an account see only
  how many there are. Signed-in players see your name only if your profile is public or you have allowed them to see
  it - otherwise "Hidden Puzzler" - and never if they blocked you or you blocked them.
- Anyone signed in can mark an answer or a tip as helpful; we store the mark and show only how many there are. The player
  who asked is told when you answer and, if they mark your answer, you are told.
- You can edit a question until it gets its first answer, an answer for 15 minutes and a tip at any time, and delete
  any of them at any time. MySpeedPuzzling's administrators can remove what breaks the rules; signed-in players can
  report it. Others stop seeing a deleted entry at once; we keep its text for 30 days, only to deal with reports of
  abuse, then erase it (Art. 6(1)(f) GDPR - the same wording as for comments; Jan approves both together).
- In the settings you can stop questions being sent to you and switch off the notifications about answers.
- Your questions, answers and tips are listed on "Your questions and tips" and are part of your data download. When
  you delete your account, your answers and tips are deleted at once, and the text of your questions is erased (other
  players' answers to them stay, without your question).

## Tests to add

- `PuzzleQaGateTest` (router-driven: every `puzzle_qa_*` route - flag off non-admin 404, admin 200, guest rules).
- `PuzzleQaRoutingTest` (the heart): eligible = solved (tracker, pair member, claimed imported member) / not: unfinished,
  relay leg (`IsRelayResult`), needs verification, the asker, flag off for them, switch off, blocked either way, muted
  in the feed, inactive 60 days; **active** counts a pair/team member whose partner logged, and **not** a bulk backlog,
  spreadsheet import or event import; **recency** by `finished_at`, an import without a finish day last; caps: 2 per 7
  days, 1 per 24 h, once per question, once per puzzle per 30 days, fatigue after 3 unanswered in a row; order: language
  (locale or country language), followed, recent solve, answered before; wave 1 ≤ 5 **synchronous: the page after the
  POST shows "Sent…" / the nobody line, a failure leaves the question and re-queues the wave**; wave 2 only without an
  answer, total ≤ 10; nobody eligible → no wave 2; while dark only admins; two questions routed at once never push a
  receiver past a cap.
- `PuzzleQaTest` (handlers end to end): ask / one open question per puzzle / answer / tip only after solving / one tip
  (second POST edits) / edit windows / delete own / nobody deletes others' / admin remove / soft delete, prune after 30
  days (tombstone with live answers) / muted refused / rate limits / secret, hidden, unapproved puzzle refused / Helpful
  toggle, not on own, not on questions.
- `PuzzleQaNotificationsTest`: asked row per routed player with the asker named or masked by own setting; answered row
  reopened per answer, the newest answer with its own author; helpful only from the asker, no push; switches; blocks;
  shadowed answer notifies nobody; flag per receiver.
- `GetPuzzleQaTest`: the predicate on every viewer kind (guest, asker, answerer, stranger, blocker, blocked author,
  allowed / not allowed viewer of a private author, admin); counts equal the list; masked rows carry no id; guests get
  the counts only (no text, no names).
- Merge: `ApprovePuzzleMergeRequestHandlerTest` moves the entries and lists them in the audit; the revert test moves them
  back, **moves an answer written on the survivor after the merge back with its question**, and leaves newer questions
  and tips; a question URL with the merged-away puzzle id answers 302 to the survivor's; `PuzzleMergeForeignKeyCoverageTest`
  line.
- Account deletion: `DeletePlayerHandlerTest` - answers and tips gone, a question with others' answers a tombstone, one
  without deleted.
- Feed: `HomeFeedReaderTest` / `HomeFeedActionsTest` - the card on the first page of All and Following at its moment,
  ≤ 2, the done state after answering (in place), "Not now", "Stop asking me?" turns the switch off, retired once the
  asker marked an answer or 3 answers exist, not under the content chips, not for guests. `FeedSettingsTest`: Reset
  keeps `questions`.
- `PuzzleQaTest` also: a question editable until its first answer, a second question refused while the first has no
  answer and allowed after; the asker cannot answer their own question; tip and question store the picked language,
  an answer the question's.
- Canaries: Blocklist, PrivateProfile, HomeFeed, HtmlEscaping, Trackerless, the coverage tests (above).
- Budgets: `PuzzleQaQueryBudgetTest` + the Q&A-on cases of `PuzzleDetailQueryBudgetTest` (and flag off unchanged),
  `HomeFeedActionsTest`, the notifications budget.
- `PushComposerTest` (the two pushed types, named / masked, every locale), the push page lists `questions` only while
  visible (hidden keeps its value).
- `ReportContentControllerTest` / handler for `puzzle_qa_entry`; `ModerationDashboardControllerTest` renders it with
  Remove.
- Export row test; `PuzzleQaPluralsTest` (ICU 0/1/2/5/21 × 6 locales); `NativeSnapshotPolicyTest` with the new routes
  classified; `NativePathConfigurationTest` (`QA_FORM_ROUTES` modal, no pull-to-refresh); `PushCategoryTest` (`questions`
  opens in `home`); the migration's partial index mirrored in `tests/bootstrap.php`.
- The add-result form is untouched - its tests stay green unchanged.

## Build order (inside the phase)

0. **Measure first - it gates the routing constants** ([D-step0](#decisions); read-only, production -
   `reference_production_access`; before any routing code is written): how many puzzles have 0 / 1-4 / 5-9 / 10+
   eligible solvers by the rules above, with 60 / 90 / 120 days of activity, **weighted by puzzle page views** (Tempo /
   Loki, the last 30 days); the locale and country-language mix of active solvers; how often the most prolific solvers
   would hit the 2-a-week cap; `EXPLAIN` of the candidate statement on the most-solved puzzle and of `sectionOf` on the
   busiest puzzle. **Adjustment rule, decided now** (no second round with Jan): if fewer than half of the page views
   land on puzzles with ≥ 5 eligible solvers at 60 days, the window becomes 120 days; if still fewer than half, wave 2
   comes after 12 h instead of 24 h; if most page views have 0 eligible even at 120 days, the feature still ships (the
   question stays as page content and the nobody line is honest), and the PR says so with the numbers. Wave sizes and
   the 2-a-week cap do not change without Jan. Record the numbers in "As built" and the PR.
1. Data: entities, columns, migration (diff against `sp_hf5_test_migdiff`, `lock_timeout`), value objects
   (`PuzzleQaKind`, `PuzzleQaText`, `PuzzleQaDeletedBy`).
2. `PuzzleQaFeature`, the gate, the write path (ask, answer, tip, edit, delete, Helpful, admin remove), rate limits,
   prune, account deletion, merge + revert - with their tests.
3. Routing (`PuzzleQaRouting`, the async handler, waves) + `PuzzleQaRoutingTest`.
4. Reads: `GetPuzzleQa` + the predicate tests; the section (desktop column, phone after the leaderboard, entry line),
   the question page, the list page, the ask / tip forms (web site modal, apps native modal). **Render at 320 / 390 px in all six
   locales and at 1280 px** (iframe wrapper, `sips -c H 390`; the iOS / Android user agents; long names and puzzle names
   wrap, nothing cut; 999 counts).
5. **Device walk** on the iOS simulator and the Android emulator (or Jan's phones): the native-modal ask and tip forms
   with the keyboard up at 390×844 (field and button in view), swipe down / Back closing them with the draft restored on
   reopening, success closing the modal and refreshing the page below; the pushed question page with the composer and
   the keyboard; swipe back / system Back; **Android Back closes ⋯ first, then the Report modal, then the page**; the
   entry line push; the list page's switch; the feed card's done state without a jump. Record the result in Risks;
   never claim it if not run.
6. The feed card + Customize kind; notifications + push + switches.
7. Report / block / admin remove; export.
8. Canaries, budgets, translations (6 locales), docs (`feature_flags.md`, `notifications.md`, `content-reports.md`,
   `player-blocklist.md`, `data-export.md`, `account-deletion.md`, `puzzle-approvals.md` (merge / revert),
   `mobile-apps/push-notifications.md`, `docs/TODO.md`, this file's "As built", README, `.claude/rules/features/home-feed.md`
   (a "Phase 5" section + `paths:` for `src/**/PuzzleQa/**`, `src/**/*PuzzleQa*`, `src/**/*PuzzleQuestion*`,
   `templates/puzzle_qa/**`, `assets/**/puzzle_qa*`, `tests/**/PuzzleQa/**`) and **one pointer line** in `catalogue.md`
   (it is at 34.4k of its 35k budget - the summary lives in `home-feed.md`)), privacy drafts in six locales in the PR
   body.

## Rollout

- Merge dark (`FEED_QA=0`): admins only - also the only people routed to.
- Sandbox: `FEED_QA=1` in lily.srv for the sandbox only (the phase 3/4 path). **The routing loop is walked there**
  ([D-walk](#decisions)): on production while dark only admins are routed to and the asker never is, so a walk as one
  admin shows no routed bell, push or card. The PR checklist: (1) as player A ask on a puzzle that sandbox players B and
  C solved (fixture data, B with the app on a phone); (2) B gets the bell row, the push on the phone (opens in Home) and
  the card on All and Following; (3) B answers from the card - the card turns into "You answered A ✓" in place; (4) A
  gets the "answered" bell row and push; (5) A marks "This helped" - B gets the in-app row, B's card is retired, C's
  bell text becomes "has answers"; (6) B leaves a tip, C marks it Helpful; (7) report, block (both ways), admin remove;
  (8) "Stop asking me?" and Customize Reset (stays off).
- Production: after Jan's walk as admin (web, iOS, Android), the privacy lines approved and live, the UGC checklist
  updated, and not during an iOS App Review. **Done 2026-12-11: Jan "run it for everyone publicly, we will try it out
  on public"** - `FEED_QA=1` on production and the sandbox (lily.srv), with the phone-web third toggle.
- **No app build needed**: every surface is web; the `questions` Android channel came 2026-12-12 and takes effect with the
  next app build (older builds: the default channel).
- Watch after a week: questions a day, share answered within 24 h, asks per receiver (the cap's distribution), fatigue
  skips, "Stop asking me" switch-offs, reports per entry, tips a day, askers who never opened their answered question (the e-mail follow-up's signal), the share of questions
  that hit the nobody line.

## Risks

- **Unanswered questions** - niche puzzles have few active solvers; a question nobody answers is a worse experience than
  no feature. Mitigation: the neutral routing line ("a few", no number, no promise), the honest state line after
  asking (sent / nobody), wave 2, step 0's numbers and its pre-decided adjustment rule.
- **Ask fatigue** - the feature's reputation rides on not being spammy: 2 a week, 1 a day, fatigue skip, one switch in
  two places, "Stop asking me?" on the card. Watch the switch-offs.
- **Language** - six locales, 60 countries: a German question routed to Japanese solvers dies. Routing prefers the
  question's language; the page shows the language code. Machine translation is out of scope.
- **Spam** - text on puzzle pages attracts spam, more so once guests read it (later). No links, rate limits, mute, report,
  admin remove, no structured data; the first week's report numbers decide whether an account-standing rule (e.g. one
  logged result before writing) is needed (D-standing).
- **Moderation load** - admins only in v1 (as comments); community moderators are catalogue people and Q&A is catalogue
  content - a natural later step (D-moderators).
- **Merge correctness** - a new FK to `puzzle`; a merge that forgets it deletes Q&A by cascade.
  Mitigation: the coverage test, the audit inventory, the revert test.
- **The composer in the apps** - avoided in the kept class B page; the ask and tip forms use the native modal context
  that sign-in already proves with the keyboard; the answer composer sits in a pushed page; phone web opens the
  question as a full page. The device walk (step 5) checks them; fallback for the forms = drop them from
  `QA_FORM_ROUTES` (a pushed page, one line). The phase 4 modal composer gate stays open in `docs/TODO.md`.
- **Web-only askers** - no e-mail in v1, so an asker without the app learns about answers from the bell badge on their
  next visit and from "Your questions and tips". Watched: share of answered questions whose asker never opened them;
  an opt-out "Your question got an answer" e-mail is the first follow-up if that share is high (`docs/TODO.md`).
- **Density** - one more card kind in the feed and one more section on the puzzle page; both are capped and compact,
  and the puzzle page's top is unchanged (an entry line only).
- **Blue-green** - the enum column and the new target column, as phases 3/4 (writers only for flag-on receivers).

## Decisions

Decided 2026-12-10 in the decide step (business, design and platform reviews folded in). **For Jan** = built on the
safest reversible default and asked in the PR; everything else is decided. The planner's questions keep their numbers
(Q1-Q15); the reviewers' extra questions are named where they merge.

| Id | Question | Decision | Why |
|---|---|---|---|
| D-guests (Q1) | May guests and search engines read tips and answered questions? | **Reversed by Jan 2026-12-11: yes, anonymous - built, see [As built: the guest view](#as-built-the-guest-view).** Was: **Not in v1: guests get one count line + "sign in to read them" (`nofollow`), nothing when empty.** The anonymous guest FAQ is designed and parked under [Later, with Jan's yes](#later-with-jans-yes). **For Jan** | Indexed text cannot be called back, and it needs a privacy-policy line about search engines (legal). The count line is the comments' shape. It also removes the stronger block tell, the private writers' unconsented indexing, the guest avatar variant, the sitemap change and the boilerplate empty state |
| D-photos (Q2) | Photos in the section | **None**: the existing "N player photos" link stays, now one item of the entry line; no strip | Jan's explicit 2026-12-07 rule ("never put a gallery back onto the puzzle page without asking"); the link already meets the proposal's "every photo of one puzzle" - every photo is one tap from the page |
| D-placement (Q3 + reviewers) | Where on the page; above or after the leaderboard on phones | Phones and apps: **after the leaderboard** (guests: before "More … puzzles"); desktop: left column under the aside via explicit grid lines and `grid-template-rows: auto 1fr`; DOM after `.puzzle-main`, the entry line is the skip link at both widths | Jan: "the top belongs to the puzzle and its leaderboard"; the photo strip lesson; the explicit rows stop the gap; one DOM order with a skip link is the honest a11y fix (moving the DOM would only move the mismatch to phones) |
| D-entry-line (reviewer) | Merge the entry line with the photos link; desktop too? | **Yes, by appending**: the photos link stays exactly as Jan set it (flag off = today's markup), the Q&A items follow on the same wrapping line as nowrap icon items, at most one extra line at 320 px; empty Q&A = "Ask a question" (signed in only); guests get items only with counts > 0; desktop gets it in the aside; Q&A items scroll on the web, push the Q&A page in the apps | Keeps the head short in de/fr/es without restyling Jan's photo link; desktop's section starts below the fold, so it needs the entry too |
| D-step0 + D-routing (Q4 + review) | Routing numbers | 5 at ask time + 5 more after 24 h without an answer (≤ 10); ≤ 2 asks a week, ≤ 1 a day, once per puzzle per 30 days; active = took part (tracker or registered member) in a newsworthy result in 60 days; recency by `finished_at`; relays out by `IsRelayResult`. **Step 0 runs first and its pre-decided adjustment rule may lengthen the window to 120 days and bring wave 2 to 12 h**; wave sizes and the cap only change with Jan | Enough people on a popular puzzle, never a broadcast; the caps protect prolific solvers; the rule written in advance means the numbers decide, not a second round |
| D-helpful (Q5 + reviewers) | Helpful marks | **One Helpful mark** per player on answers and tips (count only, no who list); the asker's mark shows a visible "This helped", lifts the answer, notifies its author in-app. Component: `bi-hand-thumbs-up` outline grey → fill primary in a footer row, count 4 px after, 44 pt / 48 dp hit area, `aria-pressed`, accessible name, morph keeps focus, limiter 60 / 10 min | One mechanism ranks the FAQ and says thanks; Jan's "icons seem OS native" rules out the emoji; a real icon distinct from applause; the asker's mark carries the meaning, so it gets words |
| D-optout (Q6) | A full "Hide questions and tips" switch? | **No** in v1: "Ask me about puzzles I solved" (the feed kind `questions`, also in Customize) + "Answers to my questions"; "Hide comments" does not touch Q&A | Q&A is puzzle content, not talk on one's own results; what people may not want is being asked. Jan's 2026-12-10 rule kept: a switch hides and silences, it never closes anything |
| D-reset (review) | Customize Reset re-subscribing | `FeedSettings::reset()` keeps `questions`; `FeedSettingsTest`. The same pre-existing `beat_your_time` bug goes to `docs/TODO.md` (fixing it here would be ungated). **Fixed 2026-12-12:** Reset keeps every kind that is also a notification switch (`FeedCardKind::isNotificationSwitch()` = `beat_your_time` - the FasterThanYou bell row and push, read by `GetOvertakenPlayers` - and `questions` - read by `PuzzleQaRouting`); the other kinds are feed-only (`GetHomeFeedRows`, `FeedAssembler`); `tests/Entity/FeedSettingsTest.php` | A reset must never switch bell rows and pushes back on |
| D-private-help (Q7) | `private_profile_help` | A variant naming comments, questions, answers and tips as "Hidden Puzzler", rendered **only while `puzzle_qa_visible()`**, 6 locales | Tells private players the truth where Q&A exists; nothing ungated changes on the web |
| D-push-tab (Q8 + reviewer) | Push and bell tab | **Home** (`PushCategory::tab()` with Reactions, Faster, Comments) | The bell and the question card live in Home; opening in Puzzles pushes onto whatever deep stack that tab holds; the tab rule is about where content lives, a notification is "now" |
| D-moderators (Q9) | Who removes | **Admins only in v1** | Jan 2026-12-10 for comments: "comment removal by admins only"; community moderators can come later with the report numbers (their guide and pledge would change) |
| D-standing (Q10) | One logged result before writing? | **No rule in v1**; decide with the first week's reports | Guests read no text, so there is no SEO prize for spam in v1; rate limits, no links, mute, report, remove cover it |
| D-feed (Q11) | Tips / answers as feed rows; "tips from people you follow" | **No** in v1 - only the routed question card | Jan's density rule; the bell carries answers |
| D-name (Q12) | Section name | **"Tips and questions"** | "Community" is a tab; the plain words say what is inside |
| D-question-photos (Q13) | Photos in questions | **Not in v1**; `docs/TODO.md` with the numbers | Moderation of user pictures and privacy; the photo publicity rules took a whole phase |
| D-recognition (Q14) | Helpful answers on profile / karma | **Not in v1** | Karma counts catalogue contributions only (karma.md); recognition invites gaming before we know the volume |
| D-legal (Q15 + reviewer retention) | Privacy policy lines | Drafted (en above, five locales under "As built"), **not added**; `FEED_QA` on for everybody only after they are live; Jan approves the 30-day retention wording **together with the comments' one** he has not seen yet. **For Jan** | Legal needs Jan's OK (phase 3/4 precedent) |
| D-who-answers (reviewer) | Non-solvers answering; solvers first? | Anyone signed in may answer, except the asker on their own question; order: the asker's "This helped", then **answers by solvers ("Solved it")**, then the rest; each by Helpful, then oldest | Keeps the proposal's "ask the people who actually solved it" in the order and the mark, without turning away a brand expert |
| D-tip-solved (reviewer listing) | Tips need a solve? | Yes, checked in the handler; checked when written | A tip claims experience; also the spam bar |
| D-delete (reviewer listing) | Can the asker delete answers? | No: authors delete their own, admins anything | An FAQ must not lose a correct answer to its asker's mood; Report covers abuse |
| D-unapproved (reviewer listing) | Q&A on puzzles waiting for approval | **No** | A waiting puzzle may be merged or renamed, and has few solvers to route to; it gets Q&A the moment it is approved |
| D-open-question (review + reviewer listing) | One open question vs the edit window | **One unanswered question per puzzle per asker**; a question is **editable until its first answer**; after an answer the asker may ask again | Resolves the dead end (could neither add nor ask for 30 days); an answer never sits under a changed question; receivers stay protected by "once per puzzle per 30 days" |
| D-follow-ups (reviewer) | Asker replies under an answer | **No in v1**; edit until the first answer, then a new question or the chat; `docs/TODO.md` | A reply level with its own notifications is a second comments system; watch how often askers ask again |
| D-email (reviewer) | "Your question got an answer" e-mail | **No in v1** (e-mails out of scope); the bell badge + "Your questions and tips"; watched metric and first follow-up in `docs/TODO.md` | Keeps the phase small; the numbers show whether web-only askers miss answers |
| D-sent-line (reviewer) | "Sent to N" can reveal a private solver | **No number**: "Sent to puzzlers who solved it" / nobody line / "Finding…" | A count next to the public leaderboard can expose a private player who solved it |
| D-wave1 (review blocker) | The asker's first view before routing ran | **Wave 1 synchronous**: the controller dispatches the ask, then the not-routed `RoutePuzzleQuestion` (own transaction, after the ask committed; `HandlerFailedException` caught on the second dispatch only); `routed_at` stamps it; on failure logged + re-queued async with the "Finding…" line; push and wave 2 stay async | The page after the POST always tells the truth; a routing failure never loses the question |
| D-routing-line (two reviews) | The section's routing line | Neutral "Goes to a few puzzlers who solved it." - no eligibility read, no number; the outcome is told after asking | No unbudgeted per-viewer statement; "up to 5" was wrong with wave 2 anyway |
| D-mine (reviewer) | A "Your questions and tips" page | **Yes**: `/my-questions` with own entries (Delete) + "Asked to you" (30 days) | The `/my-comments` precedent; every author can reach their words; a routed solver finds older asks after the 14-day card |
| D-mutes (reviewer) | Feed mutes on puzzle pages | Routing and the question card only | A mute is a feed tool; Block hides a person everywhere |
| D-app-forms (reviewers disagree) | Ask / tip forms in the apps: pushed page or native modal | **Native modal** (`QA_FORM_ROUTES`, `context: modal`, no pull-to-refresh; iOS full-height sheet), submit button under the field, success → `/refresh_historical_location`, `sessionStorage` draft; fallback = a pushed page by leaving the list | HIG and Material 3 treat creating an item as a modal task; the shipped shells already run keyboard forms in this context (sign-in, sign-up, Customize) - no shell code, no app build; the refresh shows the result in place, no puzzle → puzzle stack |
| D-phone-question (reviewer) | Phone web question: modal or page | **Full page below 992 px**; `modal-lg` only on desktop | Avoids the unproven in-flow composer in the full-height modal on iOS Safari |
| D-list-switch (review) | The Q&A page's two lists | **One list at a time** with a switch (`?kind=`), per platform look | No anchor jump past a long tips list; each pane is its own URL |
| D-card-chips (review) | The card only on All | **All and Following** first pages; the bell + push are the delivery | Home opens on the remembered chip; content chips stay pure |
| D-card-retire (review) | Asking after the asker is satisfied | The card is retired and the bell text changes to "has answers" once the asker marked an answer or there are 3 answers | Solvers' goodwill is the scarcest resource |
| D-card-in-place (reviewers) | Answered card: vanish or done state | **Done state in place** ("You answered Kate ✓"), with a scroll correction when above the viewport; a fresh Home keeps the done line for 12 hours after the answer (2026-12-12, "As built: the done state on a fresh Home"), then it is gone | No jump (WebKit has no `overflow-anchor`), and a small sense of having helped |
| D-public-line (review) | Telling writers their text is public | Every composer: "Shown on the puzzle page to signed-in puzzlers."; private writers also get the Hidden Puzzler line | Writers know who reads before posting; with guests in v1 reading no text, nobody is indexed |
| D-language (two reviews) | Language model | `language` on every kind; picked in the ask and tip forms (six UI languages + the asker's country language), answers take the question's; routing matches locale or country language; tips and questions ranked by the viewer's language; code (AA ink) + `lang` on every kind | The page locale alone is a weak signal (Polish and Dutch players on the English UI); one consistent rule for all three kinds |
| D-fatigue (review) | Fatigue signal | 3 unanswered asks in a row → skipped 30 days; no read condition | The bell dropdown marks everything read, so `read_at` never fires |
| D-walk (review) | Walking the routing loop while dark | **On the sandbox** with `FEED_QA=1`, the 8-step checklist in the PR | While dark only admins are routed to and the asker never is |
| D-sitemap (review) | Sitemap lastmod | **Unchanged in v1** | Guests read no text; `MAX(tracked_at)` already refreshes solved puzzles; dark-launch entries must not move it |
| D-limits | Limits | Question 500, answer 1,000, tip 280 characters; question edit until its first answer, answer 15 min, tips any time; 3 questions a day, 10 a week, one unanswered per puzzle; answers 10 / 10 min, 100 a day; tips 10 a day; Helpful 60 / 10 min | Short and scannable; tips are living advice |
| D-account | Account deletion | Answers and tips deleted; questions erased, kept as a tombstone while others' answers hang on them | Deletion must not destroy other people's answers |
| D-shadow | Blocks | The asker's blocks shadow answers (author sees own); tips / questions only the viewer's blocks; routing never across a block | The blocked side must never be able to tell (phase 4 shape, new owner) |

### Smaller review points, folded in (where)

- Relay legs: `IsRelayResult` named in routing rule 1 and its coverage tests.
- Grid gap: `grid-template-rows: auto 1fr` + explicit `grid-row` / `grid-column`; rendered at 1280 px with a 2-result
  and a 300-result leaderboard and with a member's Insights / Details open (build step 4).
- Old unanswered questions (> 30 days) left out of the section.
- Flag-off claim scoped to read pages; unconditional write-path statements listed under Goal.
- Draft guard: `DraftVisibilityCoverageTest` catches a later join automatically.
- Notification FK: partial `custom_notification_fk_target_puzzle_qa_entry_id`, `NOT VALID` + `VALIDATE` wording fixed.
- Tap targets, `flex-wrap`, stacking below 360 px; `scroll-margin-top` on `#puzzle-qa`.
- Android Back closes ⋯ first (`native_overlay_controller.js`); walk requirement.
- Name as its own element + muted "asks"; short `<title>`s; `sessionStorage` drafts; counter `aria-live`; focus to the
  new answer; the card's `stretched-link` `aria-label`; iOS `success` haptic for a posted answer, none on the web; no
  dark-mode CSS.
- Guest placement and guest avatar nits: no guest rows in v1; the count line sits where the section sits.

## Later, with Jan's yes

**The anonymous guest FAQ** - Jan said yes on 2026-12-11 and it is built: [As built: the guest view](#as-built-the-guest-view)
wins where it differs from this design (D-guests' alternative, as designed): guests read tips and **answered** questions
with their answers, anonymous - no names, avatars, codes, times, ids or links ("A puzzler who solved it" / "A puzzler"),
the Helpful count as text, no avatar column (rows aligned the same way as signed-in rows with the avatar space removed
by one class), **private players' entries left out entirely** (they did not opt into searchable text), one
`nofollow` sign-in line; identical for every guest (edge cache 60 s; the privacy line must then say a removed entry can
live up to a minute in an internet cache); no structured data (verify Google's current FAQ / QAPage guidance then);
the sitemap's `lastmod` takes `COALESCE(edited_at, created_at)` of guest-visible entries only while it is on for
guests; the composer's public line becomes "Shown on the puzzle page to everyone, also without an account"; the privacy
line about search engines is added. Cost: a shadowed author signed out sees the list without their answer. Switching it
on is one constant in `PuzzleQaFeature` plus the privacy line.

## As built

Built on branch `home-feed-p5-puzzle-qa` (2026-12-10), dark behind `FEED_QA`. Where the build differs from the plan
above, this section wins.

**Step 0 (production, read-only, 2026-12-10).** Of the 10,903 puzzles with a result logged in the last 30 days, by the
routing's rules ("solved" + a newsworthy result in the window):

| Eligible solvers | 60 days | 120 days |
|---|---|---|
| 0 | 4 | 4 |
| 1-4 | 5,613 (51.5 %) | 5,539 |
| 5-9 | 1,619 | 1,623 |
| 10+ | 3,667 | 3,737 |

3,718 players logged a result in the last 60 days. **Not weighted by page views** (Tempo / Loki were not read), so the
adjustment rule could not be applied as written: unweighted, 48.5 % of the puzzles have ≥ 5 eligible solvers at 60 days
and 49.2 % at 120 - the longer window buys almost nothing, so the build keeps **60 days and wave 2 after 24 hours**;
weighted by views the share is expected to be higher (popular puzzles have more solvers). The weighted count and the
plans (`EXPLAIN`) are in `docs/TODO.md`. Production's `MESSENGER_TRANSPORT_DSN` is Doctrine (checked): wave 2's
`DelayStamp` survives deploys.

**What differs from the plan**
- **"Not now" and "Stop asking me"** are two small routes of the feed (`hub_feed_dismiss_question`,
  `hub_feed_stop_questions`, the beat card's pair) instead of a new `ChangeFeedSetting` action - the same CSRF id,
  stream answers and Undo; listed in `HomeFeedGateTest`.
- **Editing** an answer or a tip uses the same form as asking (site modal / native modal - `puzzle_qa_edit` is in
  `QA_FORM_ROUTES`), not an in-place frame.
- **A hidden question** (its asker blocked by the viewer) and a deleted one are left out of the section and the list;
  the question page shows the "Hidden question" / "Question deleted" tombstone with the answers.
- **The migration:** `NOT VALID` + `VALIDATE` are two statements, but the migrations run all-or-nothing
  in one transaction (`doctrine_migrations.all_or_nothing`), so the ADD's lock is held through the scan - the cost of
  the precedent `Version20261208102106` (a scan of NULLs), with `lock_timeout = 5s` on the wait.
- **The answer composer's 15-minute edit** is offered by the template from the app clock (`now()`), checked again by
  the handler.
- **The guest line** is "1 tip and 1 question from puzzlers. Sign in to read them" (two plural fragments, no ICU).
- **Fatigue** counts an ask as ignored only while it still needed the receiver: no live answer of theirs, the question
  live, no "This helped" by its asker on a live answer, fewer than `RETIRED_AT` (3) live answers - a question somebody
  else settled never tires the receiver (review, 2026-12-10).
- **"Has an answer"** (the asker's edit freeze, "one open question", wave 2's skip) uses no block **either way** between
  the asker and the answer's author - what the asker is shown.
- **An old link** with a merged-away puzzle answers **302**, private and no-store (a merge is reversible).

**Not built in this branch** (`docs/TODO.md`): everything listed here followed later - the data download's
`puzzle_qa` section (2026-12-11 with the guest view), the Android `questions` channel (2026-12-12), "Your questions and
tips" (`/my-questions`) and the `private_profile_help` variant (2026-12-12, "As built: Your questions and tips, the
private help"). Not run: the device walk (step 5) and the sandbox routing walk.

**The planned tests left out of the build - built 2026-12-12:**
- `tests/Services/PuzzleQa/PuzzleQaNotificationsTest.php` - the bell rows on their own: "asked" one per receiver (a
  retried wave writes none twice), the asker named only when public by their OWN setting (not even to her allow list);
  "answered" for the asker only, reopened by every answer with the newest answer and its own author, a private
  answerer's words in the anonymous form unless the asker may see her; nobody told across a block either way nor about
  a shadowed answer, and "This helped" across a block thanks nobody; a block after the row takes it away; "Answers to my
  questions" off; while dark only admins get rows and the rows written before leave the players' bell; "helpful" only
  for the asker's mark, once per answer ever, and the "asked" row turns into "has answers"; a deleted answer, an admin
  removal and a secret puzzle take their rows away - every "gone" checked in the list, the unread count and
  `oneForPlayer()` (the push worker's read) together.
- `tests/Query/GetPuzzleQaTest.php` - the read model through the session (`TestingViewer`): for a stranger, a blocker,
  the asker and the shadowed author the lists' order (own first, language, Helpful, newest / own unanswered, language,
  newest activity), counts equal to the lists, the section's top 3 and its 30-day rule for unanswered questions, rule 3
  and rule 4 (also on the question page for the asker and a third viewer), a private author masked with no id, name or
  code and revealed to her allow list, the guest's anonymous view (private authors left out, unanswered questions out,
  the shadowed answer not counted, nobody's id anywhere), the Q&A page's folded open + "solved" checks, a secret puzzle
  empty everywhere.
- `tests/PuzzleQaPluralsTest.php` - every counted Q&A text in all 6 locales: defined in the locale itself, a whole form
  with the number for 1 / 2 / 3 / 5 / 21 / 22, 0 at least one whole form; 0 is never printed (French reads 0 as
  singular) and the templates' "> 0" guards are pinned.
- `NativeEndpointsTest::testThePuzzleQaFormsOpenAsAModalWithoutPullToRefresh` - every `QA_FORM_ROUTES` path in every
  locale, both platforms: modal, default detent, no pull-to-refresh, also with `?return=`; the Q&A page, the question
  page and the puzzle page stay pushed pages; every listed name is a route and a header-less modal page.
- `tests/Value/PushCategoryTest.php` - the three types are `questions`, on by default, open in Home, listed only while
  Q&A is visible; `PushNotificationsTest::testTheQuestionsSwitchIsListedWhilePuzzleQaIsVisibleAndKeptWhileNot`.
- `HtmlEscapingCanaryTest::testPuzzleQaPushBodiesAndTheReportEmail` - the push bodies and the report e-mail.
- `tests/MessageHandler/PuzzleQaPushTest.php` - the secret-puzzle push.
- The Q&A case of `ReportContentControllerTest` stays covered by `PuzzleQaTest::testReportAndBlockWorkByEntryButNeverOnOnesOwn`.

**Tests:** `PuzzleQaTest` (end to end: ask → routed → answer → bell → This helped → ask again; tips need a solve, one
per player; guests see counts only; dark = today's page; private author masked; the shadow rule; delete / admin
remove; a merged-away puzzle's link 302s; the feed card, its done state, "Not now", "Stop asking me", Reset keeps it),
`PuzzleQaGateTest` (every `puzzle_qa_*` route from the router), `PuzzleQaRoutingTest` (solved = not unfinished, not
needing verification; inactive and imports; the switch and the mutes; dark = admins only; the caps, once per puzzle per
30 days, fatigue, language first, wave 1 stamps and asks, wave 2 skips an answered question, the recorded ask rechecks
the caps, settled questions never tire a receiver), the canaries (`HtmlEscapingCanaryTest`, `PrivateProfileCanaryTest`,
`BlocklistCanaryTest`, `HomeFeedCanaryTest`), the merge / revert (one live tip per player) and account deletion cases,
the coverage lists, `PushComposerTest`; after the review: `PuzzleQaQueryBudgetTest`, `PuzzleQaLimitsTest` (3 questions
a day, 10 answers in 10 minutes - in-memory limiters of production's shape), `PrunePuzzleQaEntriesTest` (tombstone,
removal, the cascade), the secret puzzle on every surface (`PuzzleQaGateTest`), and in `PuzzleQaTest` the answer's
15-minute window, the tombstones, the card's limits and "Add your tip" with the gate's "solved".

## As built: Your questions and tips, the private help

Built 2026-12-12 (D-mine, D-private-help). Where it differs from the plan above, this section wins.

**"Your questions and tips"** - `puzzle_qa_mine`, `/{_locale}/my-questions` (`MyPuzzleQaController`,
`templates/puzzle_qa/mine.html.twig`), the `/my-comments` shape: one path with the locale prefix, a full-page "Show
more" link per part.
- **Gate:** 404 while `puzzle_qa_visible()` is false; a guest is sent to sign in (`return` = the page); `private,
  no-store`, `X-Robots-Tag: noindex` + `noindex, follow`. Listed in `PuzzleQaGateTest` (route + guest rule 302).
- **"Asked to you" first** (a few rows at most - the caps allow two asks a week - and the part that waits for the
  player), then **"What you wrote"**. Page 1 shows both; "Show more" continues one part on a page of its own
  (`?asked=` / `?offset=`, 20 a page), a web back link to page 1 above it.
- **"Asked to you"** = `GetQuestionsForYou::recentFor(viewerId, offset)` - the card's statement over 30 days
  (`RECENT_DAYS`) instead of 14, paged, with the card's **safety rules** (the question live, the puzzle open, no block
  either way, the feed mutes, the asker masked) and "not answered by the player" (their answer is in the other part),
  but **without its "still needs help" rules** (review 2026-12-12, decided for Jan: finding an older ask again is the
  point): an ask put off with **"Not now"** is listed ("Not now" means later, not never), and so is a question
  **settled by others** - the asker's "This helped" (state item "Has a helpful answer", a column in the same statement)
  or 3 answers (the answer count says it). "Stop asking me" hides no past ask - it only stops new routing. The card
  (`forViewer`) and the apps' refresh (`stillOpen`) keep every rule (`sql(stillNeedsHelp: true)`). The feed mutes are
  read inside the statement (`feed_settings.hidden_player_ids`, the `GetOvertakenPlayers` precedent), not by a
  statement of their own. Rows: the asker (masked = "Hidden Puzzler", no id, code, link or avatar) + muted "asks
  about" + the puzzle, the question (3 lines), the time and the answer count; the whole row opens the question
  (`puzzle-qa-link`: the site modal from 992 px on the web, a page elsewhere).
- **Own entries** = `GetPuzzleQa::mine(playerId, offset)` over the same `columns()` as every Q&A read (the routing
  state line, answer counts and Helpful counts of what the author is shown), newest first. Left out: deleted entries
  (a delete from the page takes the row away) and every entry about a puzzle closed now (secret, unapproved). Rules 3-4
  do not apply to one's own words (a shadowed answer is shown to its author). A row shows the kind ("Your question
  about" / "Your answer about" / "Your tip for") + the puzzle, the player's own text, the items, the state line, then
  **Open** (question → its page, answer → its question's page at the answer, tip → the tips pane) and **Delete** -
  **never the question behind an own answer or its asker** (no hidden/masked rules to carry for that row).
- **Deleted own entries leave the list** - unlike `/my-comments`, which keeps a deleted comment with a "Deleted" line;
  the data download still carries them until the 30-day prune.
- **Delete** reuses `puzzle_qa_delete` (CSRF `puzzle_qa`, the kind's confirm, the apps' native destructive confirm)
  with `from=mine` + `return`: back to the page with a 303 whatever the kind (Turbo asks every form submit for a
  stream; the stream has no target on this page, and a deleted question's usual way is the puzzle page).
- **Links:** Edit profile's Features options (always while Q&A is shown - "Asked to you" can hold rows without any own
  entry, so no query decides it), the end of the "Ask me about puzzles I solved" help (the row's help translated in
  the template, `help_html`) and Customize feed - a hint line under the "Questions for you" row (outside its `<label>`,
  `_top` like the "no country" hint).
- **Platforms:** one template; the Q&A pages' look (an edge-to-edge white block on the grey band below 460 px, a white
  card with the soft shadow from 460 px, a reading width from 992 px). The apps push it like any page - class C (always
  fresh: it holds Delete forms and counts that move), no path-configuration entry; Delete confirms natively
  (`data-native-confirm-style="destructive"`). iOS / Android Back is the shells'; the web back link only on a
  continuation page.
- **Budget:** 7 statements, measured (`PuzzleQaQueryBudgetTest`) - its 2 + a base of 5 inferred from the question page
  (7 with 2 of its own), not itemised.

**`private_profile_help` variant** - `forms.private_profile_help_qa` (6 locales): today's text plus "Your comments,
questions, answers and tips are shown as Hidden Puzzler too." - chosen by `PlayerVisibilityFormType`'s option
`puzzle_qa_visible` (= `PuzzleQaFeature::isVisible()`), so everybody else keeps today's text.

**Tests:** `MyPuzzleQaTest` (own entries newest first and only the own; Delete of a tip and a question from the page
with a stream Accept → 303 back; paging; "Asked to you" 30 days, past the card's 14, a private asker masked, a block
either way takes the ask away, a feed mute (written through the card's "Hide" route) too, an answered ask left out, an
ask put off with "Not now" and one after "Stop asking me" still listed, settled questions ("This helped" with its state
item, 3 answers) still listed while the card retires them; a secret puzzle's entries left out; guest → sign-in;
dark = 404 and no links in Edit profile or Customize feed; the help variant on and off), `PuzzleQaGateTest`, `PuzzleQaQueryBudgetTest`, the
canaries (`HtmlEscapingCanaryTest` both parts, `PrivateProfileCanaryTest` the member's "Asked to you",
`BlocklistCanaryTest` an ask that reached the blocker before the block).

## As built: the done state on a fresh Home (2026-12-12)

**Found by the device walk** (iOS + Android, debug builds): a routed player taps the question card on Home, answers on the
pushed question page, goes Back - and Home shows no "You answered …", the card is simply gone. **Root cause**: the answer
is a form submit, and `native_page_cache.js` drops every kept page on any form submit (`turbo:submit-start` →
`dropEverywhere()`), so Back loads Home fresh - no kept card for `feed_question_state_controller.js` to swap - and the
fresh Home's `GetQuestionsForYou` left out every question the viewer had answered. The web has the same gap whenever Home
is loaded again after answering on the question page (a phone's full page, not the desktop modal's stream).

**Decision**: the done state was meant to tell the player their answer landed; a card that silently vanishes reads as
"lost". So a **fresh render shows the done line** for a question the viewer answered in the last
`GetQuestionsForYou::DONE_HOURS` = **12 hours** - the rest of the visit and the evening, never a second day's feed (Jan's
density rule). Shown whatever happened to the question since (the viewer's answer may be its third, or the one that
helped - the open card would have retired); still left out when the ask is dismissed ("Not now"), the question deleted,
the puzzle closed, a block either way or the asker muted in the feed (the done line names the asker). A deleted answer
brings the open card back (the question needs the viewer again).

**Built**: the same one statement (no statement more - `PuzzleQaQueryBudgetTest` "Home + 1" unchanged): the open branch
OR "a live answer of the viewer since `done_since`", `answered_by_viewer` selected, and a window
(`ROW_NUMBER() OVER (PARTITION BY answered …)`) keeps at most `CARDS` open and `CARDS` done ones - a done line never takes
an open card's place. `QuestionForYou::$answeredByViewer` → `cards/question.html.twig` renders `_question_done.html.twig`
(the same id `feed-question-<id>`, the asker's name or the masked line, no refresh controller). `stillOpen()` (the apps'
card refresh) keeps the open branch only. Tests: `PuzzleQaTest::testTheRoutedSolverGetsTheCardOnHomeUntilAnswered` (the
next load shows the done line), `testTheDoneLineOnAFreshHome` (12-hour edge, helped, deleted answer, the open cards kept,
"Not now" and a block). **Device re-check after merge**: answer from the card on the pushed page, Back → the done line.

## The chip

Built 2026-12-23 with the puzzle page's new head (`docs/features/puzzle-page.md`): the entry line and the third toggle are
one chip in `.puzzle-head-toggles`, `puzzle_qa/_chip_label.html.twig` in `.qa-chip-label-<puzzleId>` (put anew by
`_changed.stream`): **"5 tips"** while there are tips alone, **"Tips and questions 8"** once somebody asked (a number of
tips would hide the questions), **"Ask a question"** while there is nothing. Web: a button opening `#puzzleQa` below 992 px,
hidden from 992 px where the section is always open. Apps: a link pushing `puzzle_qa_list`, for guests too. Everything
else of the next section stands.

## Phone web: the third toggle

Built 2026-12-11 (Jan: "lets try the third toggle"), the proposal's placement 1 (mock `s1-web`). **Web only** - the
apps are unchanged (section after the leaderboard, `.puzzle-layout.has-qa`, the entry line pushes the Q&A page).

- On the web the section is the **aside's last block** (after the difficulty section), wrapped in
  `<div class="collapse puzzle-qa-collapse" id="puzzleQa">` - outside `#puzzle-qa`, so the morph of `_changed.stream`
  keeps it open. One DOM order for both widths: below 992 px folded under the toggle, from 992 px always open under the
  box (`.puzzle-qa-collapse.collapse:not(.show) { display: block }`, the toggle hidden) - the explicit grid lines are
  not used on the web any more (`has-qa` only in the apps).
- The toggle `.puzzle-toggle-qa` in `.puzzle-head-toggles`: `bi-chat-square-text` + "Tips and questions" +
  `.puzzle-toggle-count` (tips + questions the viewer is shown; none = no pill) + the chevron; rendered whenever the
  section is (a guest with nothing gets neither). Below 992 px the section's own `h2` is visually hidden (the toggle
  names it). The info line under name/brand carries no Q&A items on the web (the toggle sits two lines below).
- `#puzzle-qa` in the URL (the redirects after a delete / the no-JS answers) opens it: `puzzle_qa_open_controller.js`
  (on connect and `hashchange`) adds `show`, flips the toggle and scrolls to the section.
- Test: `PuzzleQaTest::testTheWebFoldsTheSectionUnderAToggleAndTheAppsKeepItAfterTheLeaderboard`.

## As built: the guest view

Built 2026-12-11 on branch `hf5-guest-faq` after Jan's "yes even unsigned people could read tips and answers" (D-guests
reversed), to match the privacy policy section "Questions and tips about puzzles" that went live first (commit
4db1c20fe). Behind `FEED_QA` like everything else: a guest has no admin flag, so while dark a guest gets exactly the page
of before (`PuzzleQaTest::testTheGuestViewIsDarkWhileTheFlagIsOff`).

**What a guest is shown** - one predicate, `PuzzleQaRules::sqlGuestShown()`, for the section, its counts and entry-line
items, the Q&A page, the question page and the sitemap: rule 1 (puzzle approved, not secret), rule 2 (not deleted) and
rule 4 (the shadow rule, no author exception), and on top the author is a live account **public by their own setting**
(`PrivateProfileAccess::sqlPublicByOwnSetting()` - nobody is revealed to a guest). Then per kind: a tip as is; an answer
only under a question that passes the same author rule and is not deleted; a question only with at least one answer a
guest is shown (`sqlGuestAnswerShown()`). Left out entirely, never masked: unanswered questions, tombstones ("Question
deleted" / "Hidden question"), every entry of a private author, a public answer under a private asker's question, a
shadowed answer. An answered question whose answers are all left out counts as unanswered. Known and accepted: a
shadowed author signed out does not see their answer (the plan's "Cost").

**What a guest reads** - anonymous by construction: `PuzzleQaGuestEntry` has no field for an author, code, avatar,
player id, link or time (`GetPuzzleQa::guestColumns()` selects none of them; `created_at` only orders), and the guest
partials (`_guest_tip`, `_guest_question_row`, `_guest_answer`, `_guest_question_body`, `_guest_helpful`,
`_guest_sign_in`) never include `_author`, `_menu`, `_helpful` or `_composer`. Labels: **"A puzzler"** (tips),
**"A puzzler asks"** (questions), **"A puzzler who solved it"** where a signed-in reader sees "Solved it" (answers),
otherwise "A puzzler" - each locale's word taken from its policy line (skládač, Puzzler, puzzlero, puzzleur, パズラー).
Helpful = "N found it helpful" as text, no button; the asker's mark = "Helped the asker" (never a name); "edited" and the
language code stay (no time). No `id` on tips and answers (uuid7 carries the write time); a question's id only in its
link. The rows keep the signed-in layout with the avatar column taken out by one class (`.qa-anon`).

**Per surface**
| Surface | Guest | Statements |
|---|---|---|
| Puzzle page section | up to 3 tips (page language, Helpful, newest) + up to 3 answered questions (page language, newest activity), "All N …" links, one `rel="nofollow"` sign-in line "Sign in to ask a question, answer or add your tip" (back to the page); nothing at all when a guest is shown nothing | + 1 (`guestSectionOf()`, as before) |
| Entry line | "N questions" / "N tips" = what a guest is shown; web scrolls to `#puzzle-qa`, **the apps push `puzzle_qa_list` - for guests too now** (before: scrolled); no "Ask a question" | 0 |
| `puzzle_qa_list` | 200 for guests (was a sign-in redirect): the switch, the rows, the sign-in line in the buttons' place, "Show more" frames | 4, 3 since the open check rides on the counts (`PuzzleQaQueryBudgetTest`) |
| `puzzle_qa_question` | an answered question a guest is shown: the page (or the modal frame if asked) with the answers, the sign-in line, no composer; **every other id** (unknown, unanswered, deleted, private, closed puzzle) keeps the sign-in redirect - it tells nothing | 2 |
| Ask / tip forms | sign-in redirect (unchanged) | - |
| Answer / edit / delete / Helpful | 404 (unchanged) | - |
| `/my-questions` | sign-in redirect (`PuzzleQaGateTest`) | - |

`PuzzleQaGateTest::testWhatAGuestMayOpenWhileOn` pins the guest rule of every route (a new route fails until listed).

**Same answer for every guest**: the guest responses go through `PuzzleQaResponder::guest()` (noindex only, no
`private, no-store`), so `AnonymousCacheHeadersSubscriber` makes them `public, s-maxage=60` - the policy's "up to a
minute". No CSRF token, no session, no viewer-specific markup (`testTwoGuestsGetTheSameCacheableAnswer` compares two
guests byte for byte and checks the header and no cookie). Guest question rows are **plain links** (no
`puzzle_qa_link_controller` modal): one page variant, cacheable; a desktop guest opens the full page.

**SEO**: no structured data (no FAQPage / QAPage JSON-LD). The puzzle page carries the guest text and is indexable; the
Q&A page and the question page **stay `noindex, follow`** (meta + `X-Robots-Tag`) - they repeat what the puzzle page
shows, and a page per question invites thin pages; reversible, `docs/TODO.md` asks Jan. **Sitemap**:
`GetPuzzleIdsForSitemap` already took the puzzle's last change (`MAX(tracked_at)`), so `lastmod` now also takes
`MAX(COALESCE(edited_at, created_at))` of the entries a guest is shown (`qaChange()`, a correlated subquery per puzzle
of the page, the puzzle-open rule too) **only while `PuzzleQaFeature::isOn()`** - dark, the SQL is what it was and an
admin's test entries never move it (`GetPuzzleIdsForSitemapTest`).

**The composer line** (D-public-line, changed): a public writer reads "Shown on the puzzle page to everyone - people
without an account see it without your name." (a question: "… to signed-in puzzlers and, once it has an answer, also to
people without an account - without your name."); a private writer keeps "Shown on the puzzle page to signed-in
puzzlers." + the Hidden Puzzler line - never the "everyone" one, because their words are never shown to guests. 6
locales. The v1 guest count line (`guest_line_*`) is gone.

**Platforms**: web phone and desktop - the section in its place, rows open the question page (no modal for guests); iOS
and Android - the entry line pushes the Q&A page and a question row pushes the question page (HIG hierarchical
navigation / Material 3 new screen), the sign-in line opens the apps' sign-in like every guest sign-in link; nothing is
cached in the shells for guests beyond what class B does already (`puzzle_qa_list` is a REFRESH route).

**Data download** (the policy's promise, same branch): `puzzle_qa` + `puzzle_qa_helpful` sections of the library export
(`GetExportablePuzzleQa`, docs/features/data-export.md).

**Tests**: `PuzzleQaTest` (guests read tips and answered questions anonymously - unanswered, private author, private-only
answers, private asker all absent; the shadowed answer; two guests identical and cacheable; dark), `PuzzleQaGateTest`
(guest rule per route), `PuzzleQaQueryBudgetTest` (guest list 4, guest question 2, the section + 1), the canaries
(`PrivateProfileCanaryTest`: her tip and her answered question absent for guests, no id/code/name, no "Hidden Puzzler";
`BlocklistCanaryTest`: the blocked side's answer shadowed for guests; `HtmlEscapingCanaryTest`: the guest puzzle page,
both panes and the question page), `GetPuzzleIdsForSitemapTest`, `PuzzleLibraryExportBuilderTest`.

### Privacy policy lines - the five other locales (drafted, NOT added; Jan approves)

From the English draft above. cs, de and fr use the formal register of the policy's comments section (vy / Sie /
vous); es and ja match their policy as it is.

**cs**
- Když položíte otázku k puzzle, odpovíte na ni nebo přidáte tip, uložíme jeho text, jazyk, ve kterém je napsaný,
  puzzle, váš účet, kdy jste ho napsali a kdy naposledy upravili. Ukládáme také, kterým hráčům byla otázka poslána a kdy.
- Otázka se automaticky pošle několika aktivním hráčům, kteří puzzle složili (přednostně těm, kteří píší jazykem
  otázky) - stejnému hráči přijdou nejvýš dvě otázky týdně. Lidé, kterým přijde, uvidí vaše jméno jen při veřejném
  profilu, jinak „skládač". Nikdy se nedozvíte, komu ani kolika hráčům byla vaše otázka poslána.
- Otázky, odpovědi a tipy se zobrazují na stránce puzzle přihlášeným hráčům. Lidé bez účtu vidí jen jejich počet.
  Přihlášení hráči vidí vaše jméno jen při veřejném profilu nebo když jste jim to dovolili - jinak „Utajený Puzzler" -
  a nikdy, když zablokovali oni vás nebo vy je.
- Kdokoli přihlášený může odpověď nebo tip označit jako užitečný; ukládáme označení a ukazujeme jen jejich počet.
  Tazatel se dozví, že jste odpověděli, a pokud vaši odpověď označí, dozvíte se to vy.
- Otázku můžete upravit, dokud nedostane první odpověď, odpověď 15 minut a tip kdykoli; smazat můžete cokoli kdykoli.
  Správci MySpeedPuzzling mohou odstranit, co porušuje pravidla; přihlášení hráči to mohou nahlásit. Smazaný záznam
  ostatní přestanou vidět hned; jeho text uchováme 30 dní jen pro řešení nahlášeného zneužití, pak ho vymažeme (čl. 6
  odst. 1 písm. f) GDPR).
- V nastavení můžete vypnout posílání otázek vám i upozornění na odpovědi.
- Vaše otázky, odpovědi a tipy jsou součástí stažení vašich dat. Při smazání účtu se vaše odpovědi a tipy smažou hned
  a text vašich otázek se vymaže (odpovědi ostatních zůstanou, bez vaší otázky).

**de**
- Wenn Sie eine Frage zu einem Puzzle stellen, eine beantworten oder einen Tipp geben, speichern wir den Text, die
  Sprache, in der er geschrieben ist, das Puzzle, Ihr Konto, wann Sie ihn geschrieben und zuletzt bearbeitet haben. Wir
  speichern auch, an welche Spieler eine Frage geschickt wurde und wann.
- Eine Frage geht automatisch an einige aktive Spieler, die das Puzzle gelöst haben (zuerst an die, die in der Sprache
  der Frage schreiben) - derselbe Spieler bekommt höchstens zwei Fragen pro Woche. Die Empfänger sehen Ihren Namen nur
  bei einem öffentlichen Profil, sonst „ein Puzzler". Sie erfahren nie, an wen und an wie viele Spieler Ihre Frage ging.
- Fragen, Antworten und Tipps werden angemeldeten Spielern auf der Puzzleseite gezeigt. Personen ohne Konto sehen nur,
  wie viele es gibt. Angemeldete Spieler sehen Ihren Namen nur bei einem öffentlichen Profil oder wenn Sie es ihnen
  erlaubt haben - sonst „Versteckter Puzzler" - und nie, wenn sie Sie oder Sie sie blockiert haben.
- Jeder Angemeldete kann eine Antwort oder einen Tipp als hilfreich markieren; wir speichern die Markierung und zeigen
  nur ihre Anzahl. Der Fragende erfährt von Ihrer Antwort, und wenn er sie markiert, erfahren Sie es.
- Eine Frage können Sie bis zur ersten Antwort bearbeiten, eine Antwort 15 Minuten lang und einen Tipp jederzeit;
  löschen können Sie alles jederzeit. Die Administratoren von MySpeedPuzzling können entfernen, was gegen die Regeln
  verstößt; angemeldete Spieler können es melden. Andere sehen einen gelöschten Eintrag sofort nicht mehr; seinen Text
  bewahren wir 30 Tage nur zur Bearbeitung von Missbrauchsmeldungen auf und löschen ihn dann (Art. 6 Abs. 1 lit. f
  DSGVO).
- In den Einstellungen können Sie Fragen an Sie und die Benachrichtigungen über Antworten abschalten.
- Ihre Fragen, Antworten und Tipps sind Teil Ihres Datendownloads. Wenn Sie Ihr Konto löschen, werden Ihre Antworten
  und Tipps sofort gelöscht und der Text Ihrer Fragen entfernt (die Antworten anderer bleiben, ohne Ihre Frage).

**es**
- Cuando haces una pregunta sobre un puzzle, respondes una o dejas un consejo, guardamos su texto, el idioma en que está
  escrito, el puzzle, tu cuenta, cuándo lo escribiste y cuándo lo editaste por última vez. También guardamos a qué
  jugadores se envió una pregunta y cuándo.
- Una pregunta se envía automáticamente a algunos jugadores activos que completaron el puzzle (primero a quienes
  escriben en el idioma de la pregunta) - el mismo jugador recibe como máximo dos preguntas por semana. Quienes la
  reciben ven tu nombre solo si tu perfil es público; si no, «un puzzlero». Nunca se te dice a quién ni a cuántos
  jugadores se envió tu pregunta.
- Las preguntas, respuestas y consejos se muestran en la página del puzzle a los jugadores con sesión iniciada. Las
  personas sin cuenta solo ven cuántos hay. Los jugadores con sesión ven tu nombre solo si tu perfil es público o se lo
  has permitido - si no, «Puzzlero Oculto» - y nunca si te bloquearon o los bloqueaste.
- Cualquiera con sesión puede marcar una respuesta o un consejo como útil; guardamos la marca y mostramos solo cuántas
  hay. Quien preguntó se entera de tu respuesta y, si la marca, te enteras tú.
- Puedes editar una pregunta hasta su primera respuesta, una respuesta durante 15 minutos y un consejo en cualquier
  momento, y eliminar cualquiera cuando quieras. Los administradores de MySpeedPuzzling pueden retirar lo que incumpla
  las normas; los jugadores con sesión pueden denunciarlo. Los demás dejan de ver una entrada eliminada al instante;
  guardamos su texto 30 días solo para tratar denuncias de abuso y luego lo borramos (art. 6.1.f RGPD).
- En los ajustes puedes dejar de recibir preguntas y desactivar las notificaciones de respuestas.
- Tus preguntas, respuestas y consejos forman parte de la descarga de tus datos. Al eliminar tu cuenta, tus respuestas
  y consejos se eliminan al momento y el texto de tus preguntas se borra (las respuestas de otros se quedan, sin tu
  pregunta).

**fr**
- Quand vous posez une question sur un puzzle, que vous y répondez ou que vous laissez une astuce, nous enregistrons
  son texte, la langue dans laquelle il est écrit, le puzzle, votre compte, quand vous l'avez écrit et quand vous l'avez
  modifié pour la dernière fois. Nous enregistrons aussi à quels joueurs une question a été envoyée et quand.
- Une question est envoyée automatiquement à quelques joueurs actifs qui ont terminé le puzzle (d'abord ceux qui
  écrivent dans la langue de la question) - un même joueur reçoit au plus deux questions par semaine. Les destinataires
  voient votre nom seulement si votre profil est public ; sinon « un puzzleur ». Vous ne savez jamais à qui ni à combien
  de joueurs votre question a été envoyée.
- Les questions, réponses et astuces sont affichées sur la page du puzzle aux joueurs connectés. Les personnes sans
  compte en voient seulement le nombre. Les joueurs connectés voient votre nom seulement si votre profil est public ou
  si vous le leur avez permis - sinon « Puzzleur masqué » - et jamais s'ils vous ont bloqué ou si vous les avez bloqués.
- Tout joueur connecté peut marquer une réponse ou une astuce comme utile ; nous enregistrons la marque et n'en montrons
  que le nombre. La personne qui a demandé apprend votre réponse et, si elle la marque, vous l'apprenez.
- Vous pouvez modifier une question jusqu'à sa première réponse, une réponse pendant 15 minutes et une astuce à tout
  moment, et tout supprimer à tout moment. Les administrateurs de MySpeedPuzzling peuvent retirer ce qui enfreint les
  règles ; les joueurs connectés peuvent le signaler. Les autres ne voient plus une entrée supprimée immédiatement ;
  nous gardons son texte 30 jours uniquement pour traiter les signalements d'abus, puis nous l'effaçons (art. 6, par. 1,
  point f du RGPD).
- Dans les réglages, vous pouvez arrêter de recevoir des questions et désactiver les notifications de réponses.
- Vos questions, réponses et astuces font partie du téléchargement de vos données. Quand vous supprimez votre compte,
  vos réponses et astuces sont supprimées tout de suite et le texte de vos questions est effacé (les réponses des autres
  restent, sans votre question).

**ja**
- パズルについて質問・回答・コツを書くと、その本文、書かれた言語、パズル、あなたのアカウント、書いた日時と最終編集日時を保存します。質問をどのプレイヤーにいつ送ったかも保存します。
- 質問は、そのパズルを完成させたアクティブなプレイヤー数人に自動で送られます（質問の言語で書く人が優先）。同じプレイヤーに届く質問は週に2件までです。受け取った人には、プロフィールが公開の場合だけあなたの名前が表示され、それ以外は「パズラー」と表示されます。誰に・何人に送られたかがあなたに知らされることはありません。
- 質問・回答・コツは、ログインしているプレイヤーにパズルのページで表示されます。アカウントのない人には件数だけが表示されます。ログインしているプレイヤーにあなたの名前が表示されるのは、プロフィールが公開か、あなたが許可した場合だけで、それ以外は「秘密のパズラー」と表示されます。相手があなたをブロックしているか、あなたが相手をブロックしている場合は表示されません。
- ログインしている人は誰でも回答やコツを「役に立った」と評価できます。評価を保存し、件数だけを表示します。あなたが回答すると質問者に通知され、質問者があなたの回答を評価するとあなたに通知されます。
- 質問は最初の回答が付くまで、回答は15分間、コツはいつでも編集でき、いつでも削除できます。MySpeedPuzzlingの管理者はルール違反の内容を取り下げることができ、ログインしているプレイヤーは報告できます。削除された内容は他の人からすぐに見えなくなります。本文は不正利用の報告に対応するためだけに30日間保存し、その後消去します（GDPR第6条1項(f)）。
- 設定で、質問を受け取らないようにしたり、回答の通知をオフにしたりできます。
- あなたの質問・回答・コツはデータダウンロードに含まれます。アカウントを削除すると、回答とコツはすぐに削除され、質問の本文は消去されます（他の人の回答は、あなたの質問なしで残ります）。

