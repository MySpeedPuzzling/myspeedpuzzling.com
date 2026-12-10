# Phase 5 - Puzzle Q&A: questions routed to the players who solved the puzzle, tips, the puzzle page's community section

Part of the Home feed + Community project ([README](README.md), proposal https://claude.ai/artifact/VeHj5ddMbZZmbNs61JK3kp,
Part 3 "Ask the people who actually solved it" and the content type "Puzzle questions and tips"). Worktree
`.claude/worktrees/home-feed-p5`, branch `home-feed-p5-puzzle-qa`, test databases `sp_hf5_test*`, preview on port 18101.

Status: **plan, 2026-12-10** - not reviewed, not decided. Written from Jan's decisions (README, phase 2-4 Decisions,
memory `project_home_feed_and_community`, his visual rules in `feedback_white_cards_need_shadow`, the photo decision of
2026-12-07 in `project_result_photos_public`) and the code on `main` at `dae5a19ef`. Every choice Jan has not made is
built on a recommended, reversible default and listed under [Open questions](#open-questions) - the phase 4 "For Jan"
shape. Phase 4 (comments, #716) is the building kit: where this plan says "as comments", it means the code and the rule
of `phase-4-comments.md` as built and as changed by Jan on 2026-12-10.

## Goal

The proposal's promise: "We know who finished each puzzle. A question about a puzzle reaches them (*You solved Hello
Vinyl. Can you help Kate?*). Nobody else can offer that." And: "the answers and tips stay on the puzzle's page as a small
FAQ ('start with the windows', 'the sky pieces are ribbon-cut'). These are contributions to a puzzle, not statuses, and
they help the next player's time."

1. **Questions.** A signed-in player asks a question on a puzzle page (plain text, at most 500 characters). It is
   **routed** to a few players who solved that puzzle - chosen by a fixed, capped rule (below), never more than two asks
   per player per week. Each of them gets a bell row, a push ("You solved Hello Vinyl. Can you help Kate?") and a card
   in their Home feed. Answers stay with the question on the puzzle page. The asker is told about every answer and can
   mark answers that helped.
2. **Tips.** A player who solved the puzzle leaves one short tip on it (at most 280 characters: strategy, sorting, the
   hard part) and can change it any time. Tips are shown on the puzzle page, most helpful first.
3. **The puzzle page's community section** ("Tips and questions"): the best tips, the latest questions with their answer
   counts, the way to ask - compact, Jan's visual rules, planned for iOS, Android and the web. Photos keep Jan's
   2026-12-07 form: the quiet "N player photos" link, no strip ([D-photos](#decisions-recommended)).
4. **Feed.** A question routed to you is a card in your Home feed (one partial, the beat card's shape: personal, read
   live on the first page, at its moment, capped). Answers and tips make no feed rows of their own.
5. **"Helpful"** - one mark per player on an answer or a tip, shown as a count; the asker's mark on an answer reads
   "Helped Kate" and lifts it to the top. One mechanism instead of votes plus an "accepted answer".
6. **Its own flag, `FEED_QA`** (default `0`, admins always, `1` = everybody), the `FEED_COMMENTS` shape.

Done when:
- A question can be asked, routed, answered, marked helpful, edited, deleted, reported and removed, and a tip written,
  changed, deleted, reported and removed, on iOS, Android, phone web and desktop web; the routed player gets the bell
  row, the push and the feed card; the asker gets the answer row and push.
- With `FEED_QA` off for a viewer, every page is statement for statement what it is today (the pinned budgets of
  `PuzzleDetailQueryBudgetTest` 13 / 21 / 25, `HomeFeedActionsTest`, the notification tests).
- Every new read keeps the read-side rules and is in its canary tests; the routing caps are pinned by tests; all six
  locales have every new key; the privacy policy lines are drafted in six locales (not added - Jan approves legal).

**Out of scope:** community posts, challenges, the menu; any change to reactions or comments beyond reusing their
building blocks; photos in questions (open question Q13); machine translation; mentions, links turned into anchors;
Q&A in API v1; e-mails about Q&A; karma or XP for answers (open question Q14); community moderators removing Q&A
(open question Q9).

## What changes against the master plan, the proposal and earlier phases

- **The "community section" shows no photos of its own.** The master plan says "every photo, the questions and
  answers, the tips"; Jan decided on 2026-12-07 (after the proposal) that the puzzle page carries only a quiet
  "N player photos" link ("never put a gallery back onto the puzzle page without asking"). The link stays exactly where
  it is; a strip inside the section is open question Q2.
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
- **Guests may read the FAQ** (recommended, open question Q1) - unlike comments, which guests see as a count only. The
  puzzle page is the site's main landing page and a shared, edge-cached page; what guests get is anonymous and the
  same for every guest.

## The decision points (flag, switches)

| Service (`src/Services/PuzzleQa/`) | Method | Answers |
|---|---|---|
| `PuzzleQaFeature` (new, the `CommentsFeature` shape) | `isVisible()`, `isOnFor(bool $isAdmin)`, `isOn()` | the flag `FEED_QA`: the session (flag on, guests included, or `ADMIN_ACCESS`), a player without a session (a routed receiver, a notification's receiver), SQL |
| `PuzzleQaRouting` (new) | `candidatesFor(question)`, `route(question, wave)` | who is asked ([Routing](#routing-who-is-asked)) |
| `PuzzleQaNotifications` (new, the `CommentNotifications` shape) | `asked()`, `answered()`, `markedHelpful()` | the bell rows ([Notifications](#notifications)) |

Twig: `puzzle_qa_visible()` (= `isVisible()`). **While the flag is dark only admins are routed to** (`isOnFor($isAdmin)`
in the candidate statement): an admin's question on production reaches only admins who solved the puzzle - enough for
Jan's walk, invisible to everybody else.

**No full "hide Q&A" opt-out in v1** ([D-optout](#decisions-recommended), open question Q6). Q&A lives on puzzle pages
as catalogue content, not on the player's own results; what a player may not want is *being asked*. So there are two
switches, both under Jan's 2026-12-10 rule (a switch hides and silences for that player, it never closes anything to
others):

| Switch (where) | Column | Off means |
|---|---|---|
| **"Ask me about puzzles I solved"** - Customize feed ("Questions for you") **and** Edit profile → Messaging & notifications - one setting in two places, exactly the beat card's ("Someone was faster than you" = `FeedCardKind::BeatYourTime`, read by the feed card and by `NotifyFasterThanYouHandler`) | a new `FeedCardKind::Questions` in `feed_settings.kinds` (jsonb, `FeedSettings::isKindOn()`; default on; no row = on) - **no new column**; the routing statement reads `COALESCE((fs.kinds ->> 'questions')::boolean, true)` | never routed to; no question card, no "asked" bell row, no push. Questions on the puzzle pages stay visible and answerable |
| **"Answers to my questions"** - Messaging & notifications | `feed_settings.notify_question_answers` (default true) | no "answered" bell row and no push; the answers are still on the page |

"Hide comments" (phase 4) does **not** touch Q&A, and the new switches do not touch comments: different features, a
player may want puzzle help without talk on their results. The push page gets a `questions` category (default on),
listed while `puzzle_qa_visible()`.

## Routing: who is asked

The heart of the phase, and the part most likely to annoy people if it is loose. Everything below is a constant in one
class (`PuzzleQaRouting`), pinned by tests; step 0 measures the production numbers before the constants are final.

### Who can be asked (all of)

1. A **registered player who solved the puzzle**: the tracker or a registered pair/team member of a result of this
   puzzle that counts as a solve (`CountsAsSolve::condition()` - not an unfinished result; relax solves count, relay
   legs do not) and **does not need verification** (`suspicious = false` - a time under review is not a proven solve,
   and the review is not the asker's business). Claimed members of imported event results count (they solved it).
2. Not the asker.
3. The flag on for them (`isOnFor($isAdmin)`), the feed kind `questions` not switched off.
4. **No block either way** with the asker (`user_block` both directions - the async-safe check), and the asker not in
   their feed mutes (`feed_settings.hidden_player_ids` - "Hide this player's posts" means it).
5. **Active**: they logged a result in the last **60 days** (a recent `tracked_at` - the one activity signal every
   player has; step 0 checks how many solvers that leaves per puzzle).
6. **Caps** (from `puzzle_question_ask`, the routing log): at most **2 asks in any 7 days** and **1 in any 24 hours**;
   never twice for one question; never twice for the same puzzle within **30 days**.
7. **Fatigue**: a player whose **last 3 asks** went unanswered by them **and** whose bell rows for them were never read
   is skipped for 30 days (no write on GET: the bell's own `read_at` is the "seen" signal).

Private players can be asked: they solved it, and nothing about them reaches the asker - the asker is told a number
("Sent to 5 puzzlers who solved it"), never who. A private player's answer shows masked like any of their writing.

### Who first (one ordered statement, `LIMIT 5`)

1. **Same language** as the question (`puzzle_qa_entry.language` = `player.locale`; a player without a locale counts
   by `CountryLanguage` of their country) - an answer the asker can read ([D-language](#decisions-recommended)).
2. **People the asker follows** - a friend is likelier to answer and the asker likelier to trust them.
3. **Solved this puzzle most recently** (by the newest qualifying result's day) - fresher memory of the hard part.
4. **Has answered before** (a live answer by them in the last 180 days) - people who help, help.
5. `random()` - spreads the load across equals instead of always picking the same top solvers.

### Waves

- **Wave 1** at ask time: up to **5**. `AskPuzzleQuestion` commits the question, then dispatches `RoutePuzzleQuestion`
  (routed `async`) - the asker's POST never waits for routing.
- **Wave 2** after **24 hours**, only when the question still has **no answer** shown to the asker: up to **5 more**.
  At most **10** per question, ever. **How it waits**: a `DelayStamp` of 24 h on `RoutePuzzleQuestion` (the "faster than
  you" precedent is 60 minutes). The `async` transport is Doctrine (`MESSENGER_TRANSPORT_DSN=doctrine://default` in
  `.env`): a delayed message is a `messenger_messages` row with `available_at`, so it survives deploys and worker
  restarts - **the build verifies production's DSN** (lily.srv); if it is not Doctrine there, wave 2 becomes an hourly
  sweep command over questions 24-48 h old without an answer (one crontab line). Either way the handler re-checks
  everything when it runs (the question may be answered, deleted or merged by then).
- **No wave** once the question is older than 30 days, deleted, or its puzzle became secret / unapproved / merged away
  (the handler re-checks; a merged-away question routes on the survivor).
- **Nobody eligible** (niche puzzles - step 0 counts them): the question still stands on the page for every visitor,
  the asker is told so in one line ("Nobody who solved it can be asked right now - your question stays on the puzzle
  page for everyone who visits"), and wave 2 is not scheduled.
- **Concurrency**: `RoutePuzzleQuestion` is `SerializedByLock` per *question* (`puzzle-qa:<questionId>` - one wave at a
  time) and inserts with `INSERT … ON CONFLICT DO NOTHING` on the PK (never twice per question). Two *different*
  questions routed at the same moment could both pick a player at the edge of a cap, so each insert re-reads that
  player's caps under a transaction-scoped advisory lock on the receiver (`pg_advisory_xact_lock`) and skips them when a
  cap is reached - pinned by a test.

### What the asker can and cannot do

- **Limits**: 3 questions a day, 10 a week (`puzzle_question_per_player*` rate limiters); **one open question per puzzle
  per asker** (a second one is refused with "You already asked about this puzzle - add to your question instead", the
  first one linked) - open = asked within 30 days and not deleted.
- **Not**: choose who is asked, see who was asked, re-route, ask a specific player (the chat exists for that).

## Per surface

Words: **"Tips and questions"** (the section), "Ask a question", "Add your tip", "Helpful", "Solved it", "Hidden Puzzler"
(the site's word for a masked player, `secret_puzzler_name`). Neutral, never race-first, never "suspicious".

### The puzzle page (`templates/puzzle_detail.html.twig`, new partial `templates/puzzle_qa/_section.html.twig`)

**Placement - one DOM block, placed per width** (open question Q3). The page today: `.puzzle-layout` is a grid from
992 px (`340px | 1fr`): the aside (box, name, actions, difficulty) left, `PuzzleTimes` (the leaderboard, hundreds of rows
behind "Show more") right; below 992 px one column: head, actions, difficulty, leaderboard. "The top of the page belongs
to the puzzle and its leaderboard" (Jan 2026-09-30) and "the photo strip should not be the first thing users see" (Jan
2026-12-07). So:

| Width / platform | Where | Why |
|---|---|---|
| **Desktop web ≥ 992 px** | the section is the third child of `.puzzle-layout`: grid column 1, row 2 - **under the aside, beside the leaderboard** (`PuzzleTimes` spans rows 1-2 of column 2) | the left column ends after difficulty and is empty for the length of the leaderboard; the section fills dead space without pushing the leaderboard down; 340 px fits compact rows |
| **Phones and tablets < 992 px (web)** | the section **after the leaderboard**, and **one quiet entry line** in the info block, right after the "N player photos" link and in its style: `bi-chat-square-text` "3 questions" `bi-signpost` "5 tips" (icon items, no " · "; not `bi-lightbulb` - the page's
"Help improve this puzzle" line already uses it), or "Ask the puzzlers who solved it" when there is nothing yet - a tap scrolls to `#puzzle-qa` | the photo decision's shape: a quiet link high up, the content below; the leaderboard keeps the top |
| **iOS / Android app** | the same entry line; a tap **pushes** the Q&A page (`puzzle_qa_list`) instead of scrolling; the section after the leaderboard stays for people who scroll there | iOS HIG hierarchical navigation (drill down, swipe back) and Material 3 (a new screen, system Back) - a jump far down a long WebView page feels like a web page in a wrapper |

**The section** (header on the page, content in a white card with `$box-shadow-sm` from 460 px up, flat below - Jan's
"section header outside, content inside", "a white card on white always has the shadow"):

```
Tips and questions                                         (h2.puzzle-section-title)
┌────────────────────────────────────────────────────────┐
│ ◯ Anna Nováková                           👍 12        │  a tip: avatar 32, name (wraps, never cut),
│   Sort the sky by the knob shapes, the blues are       │  Helpful toggle + count right; text wraps in
│   nearly identical.                                    │  full (no "Solved it": every tip is a solver's)
│ ◯ Petr                                     👍 4         │
│   Do the record sleeves first - they are ribbon-cut.   │
│ All 5 tips →                                           │  .hf-link-more
│────────────────────────────────────────────────────────│
│ ◯ Kate asks                                 2 h        │  a question: asker, time stamp (FeedTimeWords)
│   Are the record sleeves all the same piece shape?     │  question text (clamped to 3 lines, the page
│   💬 2 answers  ✓ Helped Kate                           │  opens it whole); icon items
│ ◯ Hidden Puzzler asks                       Tue        │
│   Any tips for the bottom row?                         │
│   💬 No answers yet                                     │
│ All 3 questions →                                      │
│────────────────────────────────────────────────────────│
│ [ Ask a question ]   [ Add your tip ]                  │  btn-outline-primary btn-sm; "Add your tip"
│ Goes to up to 5 puzzlers who solved it.                │  only for a viewer who solved it (statuses)
└────────────────────────────────────────────────────────┘
```

- **What is listed**: up to **3 tips** (most helpful, then newest) and up to **3 questions** (the viewer's language
  first, then the newest activity - asked or last answered), each with its counts; "All N tips" / "All N questions"
  open `puzzle_qa_list` (anchor per list). A question row opens the question (`puzzle_qa_question`).
- **Your own tip** shows first for you, with "Edit" in its ⋯; "Add your tip" becomes "Edit your tip".
- **Empty**: one line, "No tips or questions yet." plus the buttons - never an empty card.
- **Language**: an entry written in another language than the page's carries a small grey code ("DE") after its
  meta - no translation in v1 ([D-language](#decisions-recommended)).
- **Not shown on**: secret (`hide_until`) or competition-secret puzzles (the page 404s anyway), **unapproved puzzles**
  (the section is absent - a puzzle still waiting may be merged, and its name is not settled), and nowhere while
  `puzzle_qa_visible()` is false.

**Guests** (recommended, open question Q1 - [D-guests](#decisions-recommended)): tips and **answered** questions only,
with their answers on the question page, **anonymous** - no names, avatars, codes, times, ids or links ("A puzzler who
solved it" / "A puzzler"), the Helpful count as text, no buttons but one "Sign in to ask the puzzlers who solved it"
(`rel="nofollow"`). Identical for every guest, so the shared edge cache (`AnonymousCacheHeadersSubscriber`, 60 s) may
keep it; a removed entry can live up to 60 s at the edge (stated in the privacy draft). Unanswered questions are not
shown to guests (nothing for a crawler in "any tips?"). No `<img>` of other people on the guest page (the "own picture
is the only preview candidate" test stays green - there are no avatars for guests at all).

**SEO** (only with guests reading): the text is real, unique content on the page that ranks; **no structured data in
v1** - as far as known, Google shows FAQ rich results only for well-known government and health sites since August
2023, and `QAPage` markup is meant for a page about one question (the question page is `noindex`); **verify the current
guidance in the build** - the no-markup decision does not depend on it. Anything ever put into JSON-LD goes through
`json_ld`. The sitemap's per-puzzle `lastmod` (`GetPuzzleIdsForSitemap`)
takes the newest guest-visible Q&A entry into its `GREATEST(…)` - the guest page's main content changed; the
`PAGE_LAST_REBUILT_AT` floor is **not** bumped (only some pages change). `X-Robots-Tag: noindex` on every `puzzle_qa_*`
route; the puzzle page stays indexable.

**Class B refresh in the apps**: `puzzle_detail` is a `REFRESH_ROUTES` page (`NativeSnapshotPolicy`) - kept for Back,
morphed in place. The section is plain server HTML (no lazy frame - a lazy frame is not reloaded by the refresh, the
result-photos lesson) and holds **no composer** in the apps: asking and tipping happen on pushed pages, so no typed text
lives in a kept page. On the web the composers open in the site modal (below), also outside the kept page.

### The question (`puzzle_qa_question`, `templates/puzzle_qa/question.html.twig` + `_question_body.html.twig`)

- **Web, phone and desktop**: opens in the site modal (`modal-frame`) from the section, the list page and the feed card
  (the result detail's precedent); a full page when opened directly (bell, push, shared link, no JS). Phones get the
  modal full height (the site's modal sheet), desktop a `modal-lg` dialog.
- **Apps**: a **pushed page** (default context) - swipe back on iOS, system Back on Android. Not the site modal: the
  answer composer then sits in an ordinary page, which avoids the unproven in-flow-composer-in-a-web-modal case (phase 4
  D-prototype, never run - `docs/TODO.md`). Links carry the modal-frame target only when `is_web()`.
- **Content**: a mini header of the puzzle (64 px picture, name, brand, pieces - never cut, wraps; links to the puzzle);
  the asker (avatar, name or "Hidden Puzzler", time stamp), the question in full (`nl2br`), the language code when it
  differs from the page; for the asker only "Sent to 5 puzzlers who solved it" (a count, never who - the
  `puzzle_question_ask` rows); answers, ordered **the asker's Helpful marks first, then most Helpful, then oldest**:
  author, "Solved it" fact when the author solved the puzzle (computed at read time, also for a masked author - it says
  nothing about who), time stamp, "edited", text, the Helpful toggle + count, "Helped Kate" (the asker's mark, `bi-check2`
  coral icon + grey text - result-badges.md facts); ⋯ per entry (Edit within 15 minutes and Delete for the author;
  Report and "Block this puzzler" for others; Remove for admins).
- **The answer composer** at the bottom for a signed-in viewer (anyone signed in may answer - [D-who-answers](#decisions-recommended)):
  a textarea (auto-grow, counter near the limit, Ctrl/Cmd+Enter on desktop), "Answer" (`btn-primary btn-sm`), a muted
  line for a private player ("Your answer shows as Hidden Puzzler to people who can't see your profile"). Posting
  answers a Turbo Stream that re-renders the answers block and every count of the question on the page (the section
  row under the modal too); without the stream header a 303 back to `#answers-<id>`; invalid → 422 re-render with the
  message (CLAUDE.md Turbo rules; the form in the modal sets `action:`).
- **The asker** sees "Helpful" on each answer as "This helped" (same toggle, same table - the label differs).
- **Guests** (if Q1 = yes): the question and its answers, anonymous as on the section; otherwise the sign-in line.

### Asking and tipping (`puzzle_qa_ask`, `puzzle_qa_tip`)

- **Web**: "Ask a question" / "Add your tip" open a small form in the site modal (`modal-frame`, explicit `action:` on
  `form_start` - CLAUDE.md gotcha 1): one textarea, the counter, the button, the muted routing line ("Goes to up to 5
  puzzlers who solved it. Answers stay on this page for everyone."). Success with the `Turbo-Frame: modal-frame` header:
  a stream that replaces the section and closes the modal (the question: the modal turns into the new question's
  page instead, so the asker sees "Sent to 5 …"); without it, 303 to the puzzle page `#puzzle-qa`. Invalid: 422.
- **Apps**: the same routes as **pushed pages** (a plain form page, `NO_PULL_TO_REFRESH_ROUTES`), success 303 to the
  question (ask) or back to the puzzle (tip) as a replace visit (`FORM_RESULT_ROUTES` precedent - build checks which list
  fits). Keyboard: the page is a normal document (no web modal), so the shells' own keyboard handling applies (Android
  `KeyboardFocus`, iOS WKWebView scroll).
- **Before asking**, the form shows the puzzle's up-to-3 questions in the asker's language as "Already asked" links -
  the cheapest de-duplication.
- **Tip rule**: only a player who solved the puzzle (the routing's "solved" rule, checked in the handler - the button's
  visibility comes from `puzzle_statuses`, already loaded, and is a hint only) ([D-tip-solved](#decisions-recommended)).
  One live tip per player per puzzle: the form edits it when it exists. **Checked when written, not re-checked when
  read**: a tip stays when its author's only solve is later deleted, edited to another puzzle or marked as needing
  verification (a tip is advice about the puzzle, not a ranking; re-checking would add a join per tip on every read).
  Editing such a tip later needs a solve again (the handler's check). Tips carry no "Solved it" fact - every tip is a
  solver's by rule.

### The Q&A page (`puzzle_qa_list`, `templates/puzzle_qa/list.html.twig`)

`/en/puzzle/{puzzleId}/tips-and-questions` (localized): every tip (most helpful first, 20 a page, "Show more" frame) and
every question (the viewer's language first, then newest activity, 20 a page), two headed lists with anchors, the
buttons on top. Web: an ordinary page with the puzzle's mini header and a back link; apps: pushed, in
`NativeSnapshotPolicy::REFRESH_ROUTES` (counts move) with its description. `noindex, follow` (the puzzle page carries the
best of it; a second indexable page with the same text would compete with it).

### The feed card (`templates/home_feed/cards/question.html.twig` - the one partial)

A question routed to you, the beat card's shape (`GetBeatYourTime` → `HomeFeedReader::withBeatCards()`):

```
[64 px puzzle]  ◯ Kate                                   2 h  ⋯
                Asks about Hello Vinyl                              (the head line, .hf-beat-line style)
                Are the record sleeves all the same piece shape?    (the question, clamped to 3 lines)
                ✓ You: 41:12   💬 2 answers                         (icon items, tabular nums)
```

- **What**: `GetQuestionsForYou::forViewer(viewerId, hiddenPlayerIds)` - the viewer's asks of the last **14 days** whose
  question is still live and shown to the viewer, not answered by the viewer, not dismissed; at most **2** cards (asks
  are capped at 2 a week anyway), newest first.
- **Where**: the **first page of All** only, each at its ask moment (`asked_at`), one older than the page last - exactly
  `withBeatCards()`. Not under the other chips (a question is neither a photo, a record, market nor an event). Not for
  guests.
- **Words**: the head names the asker (public to the viewer by `PrivateProfileAccess`, else "Hidden Puzzler" with the
  neutral avatar, no id); "You: 41:12" = the viewer's best solo time on it (the feed's `extra.viewer_seconds` shape;
  pair/team/relax solves: "You solved it"). The proposal's "You solved Hello Vinyl. Can you help Kate?" is the **bell
  and push** text; on the card the puzzle picture and "You: 41:12" carry it in fewer words.
- **Tap**: the whole card opens the question (web modal / apps push) - no button on the card (Jan's density rule).
- **⋯**: "Open the puzzle", "Not now" (hides this card), then inline "Stop asking me?" → switches the kind `questions`
  off - the beat card's flow (`_beaten_ask.html.twig` / `_beaten_off.html.twig`, `ChangeFeedSetting` with
  `switchKind()`), the same routes and stream answers. **Where "Not now" is stored differs from the beat**: the beat keeps
  dismissed `feed_event` ids in `feed_settings.dismissed_beaten` (a map pruned after 8 days, ≤ 200) because a beat has no
  row of its own per viewer; a question card has one - the viewer's `puzzle_question_ask` row - so "Not now" is its
  `dismissed_at` (one store for everything about an ask; nothing to prune in `feed_settings`). Implemented as one more
  `ChangeFeedSetting` action (`dismiss_question`) so the feed's existing POST route, CSRF id and stream answer serve it -
  no `puzzle_qa_dismiss` route.
- **Gone** once the viewer answered or dismissed it - **on every platform, never stale**:
  - web: the answer is posted in the site modal over Home, so the POST's stream also removes `#feed-question-<id>`
    from the document under the modal;
  - apps: the answer is posted on a pushed page, and `#home-feed` is the held block of a class B route
    (`data-live-ignore` - neither a stream on another page nor the morph touches it). So the card carries the phase 4
    refresh pattern: a small controller on each question card asks `hub_feed_question_state?ids=` on `msp:shown-again`
    / `msp:page-refreshed` (and a Turbo restoration visit, `pageshow` with `persisted`) and removes the cards that are
    answered or dismissed - a removal, never an insertion, so nothing above the viewport grows (the
    `result_comments_refresh_controller.js` precedent). One statement, ≤ 2 ids; a new guest-404 route in
    `HomeFeedGateTest`.
- **Card id**: `feed-question-<ask row's question id>` - never a player id.
- **Customize feed**: the kind "Questions for you" (`FeedCardKind::Questions`) - the same setting Edit profile shows
  (one setting, two places; only kinds that exist are listed - it appears only while `puzzle_qa_visible()`).
- Answers and tips make **no feed rows** in v1 ([D-feed](#decisions-recommended)): Jan's density rule ("compact - users
  loved it because they immediately saw what is fresh"); the asker hears through the bell; a "tips from people you
  follow" card is open question Q11.

### Per platform summary

| | iOS app | Android app | Web phone (< 992 px) | Web desktop (≥ 992 px) |
|---|---|---|---|---|
| Section | after the leaderboard; entry line high up pushes the Q&A page | same | after the leaderboard; entry line scrolls to it | left column under the aside, beside the leaderboard |
| Question | pushed page, swipe back (HIG hierarchical navigation) | pushed page, system Back (Material 3) | site modal, full height | site modal `modal-lg` |
| Ask / tip form | pushed form page | pushed form page | site modal | site modal |
| ⋯ menu | the comments' dropdown (Popper `fixed`) | same (Back closes the page - phase 4 deviation kept) | same | same |
| Delete / Remove confirm | native alert with the red button (`ConfirmHints` `data-native-confirm-style`) - HIG destructive style | WebView confirm (Material dialog look) | browser confirm | browser confirm |
| Haptic | `light` on Helpful and on a posted answer (`haptic` bridge) | same | - | - |
| Push | category `questions`, `threadId` `qa-<questionId>` (lock screen groups one question) | channel `questions` (needs the batched app build - until then the default channel) | - | - |
| Feed card | first page of All | same | same | same, centre column |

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
| `language` | varchar(2) null | questions: the asker's page locale at ask time (one of the six); null for answers and tips |
| `content` | text | normalised (`PuzzleQaText`: the comments' rules), ≤ 500 (question) / 1,000 (answer) / 280 (tip); `''` once erased |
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
"never twice", fatigue, the feed card, "Not now", the asker's "Sent to N", the routing statistics. "Answered by them" is
derived (a live answer by that player under the question), never stored.

### `feed_settings`: one new column

`notify_question_answers` - boolean, default true (the `notify_comments` precedent; no row = defaults). Being asked is
the kind `questions` in the existing `kinds` jsonb (above) - the beat precedent, no column.

### `notification`: one new column, three new types

`target_puzzle_qa_entry_id` uuid null, FK `puzzle_qa_entry` **ON DELETE CASCADE** (a question for "asked" and
"answered", an answer for "helpful"). No existing `target_*` column fits (there is no puzzle target, and a question is
not a puzzle). Per `notifications.md`: the new branch reads `FROM page notification` like every branch (a new column has
no statistics for weeks - #286 / #288; the page CTE keeps its plan independent of them). Blue-green: an old worker
hydrating a new type's row would throw on the enum; the writers write only for receivers with the flag on (admins while
dark) - the phase 3/4 reasoning, accepted.

### Deploy and migration risk

Additive only: three new tables, one boolean column with a constant default on `feed_settings`, one nullable column on
`notification` (metadata-only in PG 18; the FK's validation scans nothing on an all-null column - the migration adds it
`NOT VALID` + `VALIDATE` if the diff does not, under `SET LOCAL lock_timeout = '5s'`, the `Version20261205083109`
practice). No backfill. The migration runs before the new code serves (the usual order).

## Rules

### Who may write (checked on the server; buttons only mirror it)

All of: signed in; `puzzle_qa_visible()`; not messaging-muted (403 "You can't write right now.", the comments'
precedent); the puzzle approved, not `hide_until`, not competition-secret (`SecretPuzzleAccess`, `PuzzleSecrecy`);
within the rate limits; and per kind:
- **Question**: no open question of the asker on this puzzle.
- **Answer**: the question live and shown to the writer (not a hidden asker - you cannot answer what you do not see).
- **Tip**: the writer solved the puzzle (the routing's rule 1, checked in the handler); one live tip (a second POST
  edits).
- **Helpful**: signed in, not on own entry, not on a question; toggles.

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

For **guests** (Q1): rules 1, 2 and 4 with no author exception, plus "answered questions only", and every author
masked. **Counts are the count of what the viewer is shown** (rules 1-4) - a list shown in full must never count more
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
- **Known tell, accepted** (as comments): the shadowed author's own count includes their shadowed answer. **With guests
  reading (Q1) the tell is stronger**: a shadowed author who signs out sees the whole guest list without their answer,
  not just a count off by one. Accepted on the same ground as the blocklist doc's "signed out or on a second account"
  limit (player-blocklist.md "What it cannot do") - and the blocked side has to suspect a block first; Q1 names it.

### Private players

- A private player may ask, answer and tip; to every viewer `PrivateProfileAccess` does not reveal them to, they show as
  **"Hidden Puzzler"** with the neutral avatar, no link, code or player id anywhere in the DOM, the JSON, the bell row
  or the push (memory `project_masked_rows_leak_ids`). Report and "Block this puzzler" work by **entry id**. The composer
  tells a private player first (muted line). `private_profile_help` gains Q&A next to comments - **only if** the phase 4
  wording change (left out in #716) lands; otherwise the line is one of the PR questions (Q7).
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

- **Questions and answers**: edit within **15 minutes** ("edited"), delete own any time. **Tips**: edit any time (living
  advice - "edited" shown), delete own any time.
- **Nobody deletes other people's entries but admins** - the asker cannot delete answers to their question (an asker
  removing a correct but unwelcome answer would damage the FAQ; Report covers abuse) ([D-delete](#decisions-recommended)).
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
  puzzle is not the entry's (a merged-away puzzle in a delivered push, a bell row or a shared link), answer a 301 to the
  entry's current puzzle URL (the `puzzle_detail` → survivor precedent). The pages never trust the URL's puzzle id.
- `PuzzleMergeForeignKeyCoverageTest`: `'puzzle_qa_entry.puzzle_id' => 'moved onto the survivor (reverted by id)'`.
- `puzzle_question_ask` and `puzzle_qa_helpful` hang on the entry and follow it.

## Notifications

All three in the new branch of `GetNotifications` (by `target_puzzle_qa_entry_id`, `FROM page notification`), all shown
only while `PuzzleQaFeature::isOnFor(reader)` and their entry is shown to the reader (the predicate) - one more arm in
the shared fragment (`socialRowsShown()`), list, badge and oldest-unread alike, never a filter after the LIMIT;
`COUNT(e.id)`, never `COUNT(*)` (the badge guard). Text built when read.

| Type | Receiver | Row | Text (en) | Push |
|---|---|---|---|---|
| `PuzzleQuestionAsked` | each routed player (`asked()` from the routing handler) | one per (receiver, question), never reopened | "You solved **Hello Vinyl**. Can you help **Kate**?" + the question's start muted on the next line; masked asker: "… Can you help a puzzler?" | category `questions` (default on), title = the puzzle's name, body = the bell text + the question's start; path = the question; tab `puzzles` |
| `PuzzleQuestionAnswered` | the asker, while `notify_question_answers` | one per question, reopened by every answer (`happenedAgain()`) | "**Petr** answered your question about **Hello Vinyl**" / "**Petr** and 2 others answered …" (ICU) / "2 puzzlers answered …" (nobody nameable) + the newest answer's start **with its own author** (one LATERAL - the phase 4 review fix: never a private player's words under a public name) | category `questions`; at most 1 per question per 10 min (`push_qa_per_question`), 20 a day (`push_qa_per_player`) |
| `PuzzleAnswerHelpful` | the answer's author, when **the asker** marks it | one per answer, never reopened | "**Kate** found your answer about **Hello Vinyl** helpful" (masked: "The puzzler who asked …") | **none** - in-app only (a thank-you is no reason to buzz a phone) |

Other people's Helpful marks notify nobody (quiet, like the counts they are). Earlier answerers are not told about later
answers (no "someone also answered" noise). A shadowed answer notifies nobody (rule 4). Nothing is written for a receiver
with the flag off for them, blocked either way, or with the switch off.

**Push category** `PushCategory::Questions` (`enabledByDefault` on - asks are capped at 2 a week; `shownFor` while
`puzzle_qa_visible()`; `ofNotificationType` for the three types; tab `puzzles` - the tab rule: "about a puzzle →
Puzzles"; open question Q8). Android needs a `questions` channel in `PushChannels.kt` - joins the batched app build;
until then the default channel (the comments precedent). `PushOnNotificationCreated::namedPlayerIds()` gets the named
asker / answerer so the existing block check drops the push across a block.

## Write path

| Message | Handler | Notes |
|---|---|---|
| `AskPuzzleQuestion(entryId, playerId, puzzleId, text, language)` | `AskPuzzleQuestionHandler` | gate + open-question rule + rate limits; writes the row; dispatches `RoutePuzzleQuestion(entryId, wave: 1)` |
| `RoutePuzzleQuestion(entryId, wave)` | `RoutePuzzleQuestionHandler` | async; `SerializedByLock` `puzzle-qa:<entryId>`; re-checks the question; `PuzzleQaRouting` picks ≤ 5; writes `puzzle_question_ask` rows (`ON CONFLICT DO NOTHING`) and the `PuzzleQuestionAsked` rows; wave 1 schedules wave 2 (`DelayStamp` 24 h) |
| `AnswerPuzzleQuestion(entryId, playerId, questionId, text)` | `AnswerPuzzleQuestionHandler` | `SerializedByLock` `puzzle-qa:<questionId>` (two answers at once see each other's bell row); `PuzzleQaNotifications::answered()` |
| `WritePuzzleTip(entryId, playerId, puzzleId, text)` | `WritePuzzleTipHandler` | solved check; creates or edits the player's live tip |
| `EditPuzzleQaEntry(entryId, playerId, text)` | `EditPuzzleQaEntryHandler` | author + window (questions, answers) |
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
  marks by the viewer. Guests: the anonymous columns only.
- `GetPuzzleQa::question(entryId, ?viewerId)` - the question, its answers, the viewer's marks, "Sent to N" for the asker.
- `GetPuzzleQa::list(puzzleId, kind, ?viewerId, offset)` - the Q&A page.
- `GetPuzzleQa::countsFor(list<questionId>, ?viewerId)` - the stream answers' counts.
- `GetQuestionsForYou::forViewer(viewerId, hiddenPlayerIds)` - the feed card.
- `PuzzleQaRouting::candidatesFor()` - one ordered statement (the rules above); `GetExportablePuzzleQa::ofPlayer()`.
- `GetNotifications` - the new branch + the fragment arm; `PlayerNotification` gains the Q&A fields.

Endpoints (single-action controllers in `src/Controller/PuzzleQa/`, localized paths under `/en/puzzle/{puzzleId}/…`,
`X-Robots-Tag: noindex`, `private, no-store` for signed-in answers, 404 while `puzzle_qa_visible()` is false - **every**
route, `PuzzleQaGateTest` reads them from the router; own stateless CSRF id `puzzle_qa`):

| Route | Method | Answer |
|---|---|---|
| `puzzle_qa_list` | GET `?kind=&offset=` | the Q&A page; "Show more" frames |
| `puzzle_qa_question` | GET | the question (frame for the modal, full page otherwise) |
| `puzzle_qa_ask` | GET form / POST | modal form or pushed page; stream / 303 / 422 |
| `puzzle_qa_tip` | GET form / POST | the same for the player's tip |
| `puzzle_qa_answer` | POST | stream (answers block + counts + the feed card removed) / 303 / 422 |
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
| Secret / unapproved puzzles | no section, no route answers, no card, no bell row, no push, never named | gate tests + `PuzzleQaGateTest`; a canary case per surface with a `hide_until` puzzle |
| Drafts / unapproved events | no Q&A surface prints an event or competition name | stated in the rule file |
| Home's feed | the card carries the question id only, never a player id | `HomeFeedCanaryTest` (a private asker, a blocked asker) |
| User text | auto-escape + `nl2br`; bell rows escape by hand | `HtmlEscapingCanaryTest` (a `<script>` question, answer and tip on every surface, the bell rows, the push body, the report e-mail) |
| Members-only | none - free for everybody (no `_benefits.html.twig` change) | - |
| SEO / guest page | the guest variant is anonymous and the same for every guest; no avatars → the own picture stays the only preview candidate | `PuzzleDetailControllerTest` (guest markup has no player name / id / code; `testThePuzzlesOwnPictureIsTheOnlyPreviewCandidate` green) |

## Statement budget

Upper bounds; flag-off numbers are today's exactly.

| Page | Today | `FEED_QA` on |
|---|---|---|
| Puzzle page, guest | 13 | **14** (+ `sectionOf`) |
| Puzzle page, player | 21 | **22** (+ `sectionOf` with the viewer's marks; "solved it" rides on `puzzle_statuses`) |
| Puzzle page, member | 25 | **26** |
| `puzzle_qa_question` (modal frame) | - | ≤ 5 (account, profile, gate + question in one, the viewer's statuses for "Solved it" folded into the statement); full page + the layout's 2 badges ≤ 7 |
| `puzzle_qa_list` | - | ≤ 7 |
| Ask POST | - | ≤ 12 incl. transaction control (routing is async) |
| Answer POST | - | ≤ 20 incl. transaction control (gate, insert, receivers + blocks + settings, the bell row, the stream's counts) |
| `RoutePuzzleQuestion` (worker) | - | ≤ 5 + 2 per receiver |
| Home, signed in, first page | `HomeFeedActionsTest` | + 1 (`GetQuestionsForYou`) while visible; guests + 0 |
| `hub_feed_question_state` (apps' card refresh) | - | ≤ 3 |
| Notifications page / badge | pinned | + 0 statements (a branch and an arm inside the existing statements) |

New `PuzzleQaQueryBudgetTest`; `PuzzleDetailQueryBudgetTest`, `HomeFeedActionsTest` and the notification budget get the
"Q&A on" cases. **Plans on production sizes** (read-only `EXPLAIN`, step 0 and before the switch-on): the routing
statement on the puzzle with the most solvers, `sectionOf` on the busiest puzzle, the notifications branch with the
heaviest reader, the badge arm.

## Caching

- Signed-in reads and every POST: live, `private, no-store`.
- The guest puzzle page keeps the shared 60 s edge cache (anonymous, identical for every guest); no own cache layer in
  v1 (one indexed statement - measure in step 0).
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
- **Independent** of `FEED_REACTIONS` and `FEED_COMMENTS`.
- **Default:** off. Every `puzzle_qa_*` route 404s to everybody but admins; the puzzle page, the feed and the bell are
  statement for statement today's; **only admins are routed to** (so an admin's test question on production reaches
  only admins who solved the puzzle).
- **Switch on (Jan):** sandbox first; production after his walk as admin (web, iOS, Android), after the privacy lines
  are approved and live, after the mobile-apps UGC [1.2] checklist names Q&A (report, block, admin remove), and **not
  while an iOS App Review runs** (mobile-apps/README.md submission day). Kill switch `0`: the section, the card and the
  rows disappear at once (the fragment arm); routing stops (no receiver passes `isOnFor`); data stays.
- **Remove when:** a few weeks after on for everybody.

## Translations (all 6: en, cs, de, es, fr, ja - none may fall back to English)

New key families (en first, the other five in the same commit; the `missing-translations` skill checks):
- `puzzle_qa.*`: "Tips and questions", "Ask a question", "Add your tip", "Edit your tip", "All %count% tips" /
  "All %count% questions" (ICU), the entry line ("%count% questions", "%count% tips" (ICU), "Ask the puzzlers who solved
  it"), "%name% asks", "Asks about %puzzle%", "No answers yet", "%count% answers" (ICU), "Answer", "Helpful",
  "This helped", "Helped %name%" (masked: "Helped the asker"), "Solved it", "Question deleted", "Hidden question",
  "No tips or questions yet.", the routing line ("Goes to up to %count% puzzlers who solved it. Answers stay on this
  page for everyone."), "Sent to %count% puzzlers who solved it" (ICU), the nobody-eligible line, "Already asked", the
  one-open-question refusal, the private composer line, edit / delete / remove / report labels and confirms, "edited",
  validation (empty, too long with `%max%`), the 429 text, "You can't write right now.", "Only players who solved this
  puzzle can leave a tip.", "Sign in to ask the puzzlers who solved it", the guest author words ("A puzzler who solved
  it", "A puzzler"), the hidden status texts.
- `home_feed.card.question*`, `home_feed.menu.question_not_now`, `home_feed.question_stop_asking*`,
  `home_feed.settings.kind.questions`.
- `notifications.puzzle_question_asked.*`, `notifications.puzzle_question_answered.*` (named / named + others (ICU) /
  nobody nameable), `notifications.puzzle_answer_helpful.*`.
- `native_app.push.categories.questions.{label,help}`, `native_app.push.question_body*`.
- `edit_profile.ask_me_questions` (the kind's second place; + help: "We send a question about a puzzle you solved to a few players who solved it
  - at most two a week."), `edit_profile.notify_question_answers` (+ help).
- `content_report.action.puzzle_qa_entry`, `content_report.type.puzzle_qa_entry`, the admin queue strings,
  `moderation.action.puzzle_qa_entry_removed`, `blocklist.block_by_content.puzzle_qa_entry`.
- `privacy_policy` lines: **drafted only** (below; the other five locales drafted in the build, in the PR body).

Words: "puzzlers who solved it", "tip", "question", "answer", "helpful" - neutral; never "suspicious" (a time needing
verification is simply not a solve here), never "rival", never "expert". cs: "tip" = "tip", "Pomohlo" for Helpful (the
build checks every locale's word at 320 px). Plurals render for 0/1/2/5/21 in every locale (`PuzzleQaPluralsTest`).

### Privacy policy lines (D-legal - drafted, NOT added; Jan approves)

**en** (for `privacy_policy.content_v2`, a section "Questions and tips about puzzles" after "Comments on results"):
- When you ask a question about a puzzle, answer one or leave a tip, we store its text, the puzzle, your account, when you
  wrote it and when you last edited it. We also store which players a question was sent to and when.
- A question is sent to a few players who solved the puzzle and are active, chosen automatically - at most two questions
  a week reach the same player. The people it is sent to see your name only if your profile is public; otherwise "a
  puzzler". You are never told who your question was sent to.
- Questions, answers and tips are shown on the puzzle's page to everyone who can see the puzzle. [If guests read - Q1:]
  People without an account and search engines see tips and answered questions without any name; they can appear in
  search results. Signed-in players see your name only if your profile is public or you have allowed them to see it -
  otherwise "Hidden Puzzler" - and never if they blocked you or you blocked them.
- Anyone signed in can mark an answer or a tip as helpful; we store the mark and show only how many there are. The player
  who asked is told when you answer and, if they mark your answer, you are told.
- You can edit a question or an answer for 15 minutes and a tip at any time, and delete any of them at any time.
  MySpeedPuzzling's administrators can remove what breaks the rules; signed-in players can report it. Others stop
  seeing a deleted entry at once [guest page: an internet cache can show it for up to a minute]; we keep its text for 30
  days, only to deal with reports of abuse, then erase it (Art. 6(1)(f) GDPR).
- In the settings you can stop questions being sent to you and switch off the notifications about answers.
- Your questions, answers and tips are part of your data download. When you delete your account, your answers and tips
  are deleted at once, and the text of your questions is erased (other players' answers to them stay, without your
  question).

## Tests to add

- `PuzzleQaGateTest` (router-driven: every `puzzle_qa_*` route - flag off non-admin 404, admin 200, guest rules).
- `PuzzleQaRoutingTest` (the heart): eligible = solved (tracker, pair member, claimed imported member) / not: unfinished,
  relay leg, needs verification, the asker, flag off for them, switch off, blocked either way, muted in the feed,
  inactive 60 days; caps: 2 per 7 days, 1 per 24 h, once per question, once per puzzle per 30 days, fatigue after 3
  unread unanswered; order: language, followed, recent solve, answered before; wave 1 ≤ 5, wave 2 only without an
  answer, total ≤ 10; nobody eligible → no wave 2; while dark only admins.
- `PuzzleQaTest` (handlers end to end): ask / one open question per puzzle / answer / tip only after solving / one tip
  (second POST edits) / edit windows / delete own / nobody deletes others' / admin remove / soft delete, prune after 30
  days (tombstone with live answers) / muted refused / rate limits / secret, hidden, unapproved puzzle refused / Helpful
  toggle, not on own, not on questions.
- `PuzzleQaNotificationsTest`: asked row per routed player with the asker named or masked by own setting; answered row
  reopened per answer, the newest answer with its own author; helpful only from the asker, no push; switches; blocks;
  shadowed answer notifies nobody; flag per receiver.
- `GetPuzzleQaTest`: the predicate on every viewer kind (guest, asker, answerer, stranger, blocker, blocked author,
  allowed / not allowed viewer of a private author, admin); counts equal the list; masked rows carry no id; guests get
  answered questions only, anonymous.
- Merge: `ApprovePuzzleMergeRequestHandlerTest` moves the entries and lists them in the audit; the revert test moves them
  back, **moves an answer written on the survivor after the merge back with its question**, and leaves newer questions
  and tips; a question URL with the merged-away puzzle id answers 301 to the survivor's; `PuzzleMergeForeignKeyCoverageTest`
  line.
- Account deletion: `DeletePlayerHandlerTest` - answers and tips gone, a question with others' answers a tombstone, one
  without deleted.
- Feed: `HomeFeedReaderTest` / `HomeFeedActionsTest` - the card on the first All page at its moment, ≤ 2, gone after
  answering / "Not now", "Stop asking me?" turns the switch off, not under other chips, not for guests.
- Canaries: Blocklist, PrivateProfile, HomeFeed, HtmlEscaping, Trackerless, the coverage tests (above).
- Budgets: `PuzzleQaQueryBudgetTest` + the Q&A-on cases of `PuzzleDetailQueryBudgetTest` (and flag off unchanged),
  `HomeFeedActionsTest`, the notifications budget.
- `PushComposerTest` (the two pushed types, named / masked, every locale), the push page lists `questions` only while
  visible (hidden keeps its value).
- `ReportContentControllerTest` / handler for `puzzle_qa_entry`; `ModerationDashboardControllerTest` renders it with
  Remove.
- Export row test; `PuzzleQaPluralsTest` (ICU 0/1/2/5/21 × 6 locales); `NativeSnapshotPolicyTest` with the new routes
  classified; `NativePathConfigurationTest` if the form routes join a list.
- The add-result form is untouched - its tests stay green unchanged.

## Build order (inside the phase)

0. **Measure** (read-only, production - `reference_production_access`): solvers per puzzle (distribution; how many
   puzzles have 0 / 1-4 / 5-9 / 10+ eligible solvers by the rules above, with 60 / 90 days of activity); the locale mix
   of active solvers; how often the most prolific solvers would hit the 2-a-week cap; `EXPLAIN` of the candidate
   statement on the most-solved puzzle. Record in "As built"; adjust the constants (wave size, activity window) only with
   the numbers and say so in the PR.
1. Data: entities, columns, migration (diff against `sp_hf5_test_migdiff`, `lock_timeout`), value objects
   (`PuzzleQaKind`, `PuzzleQaText`, `PuzzleQaDeletedBy`).
2. `PuzzleQaFeature`, the gate, the write path (ask, answer, tip, edit, delete, Helpful, admin remove), rate limits,
   prune, account deletion, merge + revert - with their tests.
3. Routing (`PuzzleQaRouting`, the async handler, waves) + `PuzzleQaRoutingTest`.
4. Reads: `GetPuzzleQa` + the predicate tests; the section (desktop column, phone after the leaderboard, entry line),
   the question page, the list page, the ask / tip forms (web modal, apps pushed). **Render at 320 / 390 px in all six
   locales and at 1280 px** (iframe wrapper, `sips -c H 390`; the iOS / Android user agents; long names and puzzle names
   wrap, nothing cut; 999 counts).
5. **Device walk** on the iOS simulator and the Android emulator (or Jan's phones): the pushed ask form and question page
   with the keyboard up, swipe back / system Back, the entry line push, the class B refresh of the puzzle page after
   posting. Record the result in Risks; never claim it if not run.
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
- Sandbox: `FEED_QA=1` in lily.srv for the sandbox only (the phase 3/4 path); Jan tries it there.
- Production: after Jan's walk as admin (web, iOS, Android), the privacy lines approved and live, the UGC checklist
  updated, and not during an iOS App Review.
- **No app build needed**: every surface is web; the `questions` Android channel joins the batched app build (until then
  the default channel).
- Watch after a week: questions a day, share answered within 24 h, asks per receiver (the cap's distribution), fatigue
  skips, "Stop asking me" switch-offs, reports per entry, tips a day, the guest page's search impressions (if Q1).

## Risks

- **Unanswered questions** - niche puzzles have few active solvers; a question nobody answers is a worse experience than
  no feature. Mitigation: the nobody-eligible line, wave 2, step 0's numbers; the section never advertises routing on a
  puzzle with no eligible solver ("Ask a question" stays, the routing line changes).
- **Ask fatigue** - the feature's reputation rides on not being spammy: 2 a week, 1 a day, fatigue skip, one switch in
  two places, "Stop asking me?" on the card. Watch the switch-offs.
- **Language** - six locales, 60 countries: a German question routed to Japanese solvers dies. Routing prefers the
  question's language; the page shows the language code. Machine translation is out of scope.
- **Spam on an indexed page** (if guests read) - text with SEO value attracts spam. No links, rate limits, mute, report,
  admin remove, no structured data; the first week's report numbers decide whether an account-standing rule (e.g. one
  logged result before writing) is needed (open question Q10).
- **Moderation load** - admins only in v1 (as comments); community moderators are catalogue people and Q&A is catalogue
  content - a natural later step (open question Q9).
- **Merge correctness** - a new FK to `puzzle`; a merge that forgets it deletes Q&A by cascade.
  Mitigation: the coverage test, the audit inventory, the revert test.
- **The composer in the apps** - avoided in the kept class B page and in the web modal (pushed pages); the device walk
  (step 5) checks the pushed pages. The phase 4 modal composer gate stays open in `docs/TODO.md`.
- **Density** - one more card kind in the feed and one more section on the puzzle page; both are capped and compact,
  and the puzzle page's top is unchanged (an entry line only).
- **Blue-green** - the enum column and the new target column, as phases 3/4 (writers only for flag-on receivers).

## Decisions (recommended)

Built on these unless Jan or the review says otherwise; the ones he must see are in [Open questions](#open-questions).

| Id | Question | Recommendation | Why |
|---|---|---|---|
| D-routing | How many, who first, throttle | 5 at once, 5 more after 24 h without an answer, ≤ 10; solved (no verification pending), active 60 days, not blocked / muted / switched off; language → followed → recent solve → answered before → random; ≤ 2 a week, ≤ 1 a day, once per puzzle per 30 days, fatigue after 3 unread unanswered | Enough people for an answer on a popular puzzle, never a broadcast; the caps protect prolific solvers |
| D-helpful | Helpful / accepted answer | One "Helpful" mark per player on answers and tips (count only); the asker's mark = "Helped Kate", lifts the answer, notifies its author (in-app) | One mechanism ranks the FAQ and says thanks; no who list = nothing to mask |
| D-guests | Guests | Read tips and answered questions, anonymous; no composer (Q1) | The FAQ's purpose and real content on the landing page; anonymity means nothing private or blocked can leak; identical for every guest = safe for the edge cache |
| D-tip-solved | Tips need solving first? | Yes (checked in the handler) | A tip claims experience; it is also the spam bar |
| D-who-answers | Who may answer | Anyone signed in; solvers marked "Solved it" | A brand expert who did the 1000-piece version helps too; the mark tells readers who has done this one |
| D-optout | Own opt-out or follow Comments | Own: "Ask me about puzzles I solved" (the feed kind `questions`, also in Customize - the beat precedent) + "Answers to my questions"; no full "hide Q&A" in v1 (Q6); "Hide comments" does not touch Q&A | Q&A is puzzle content, not talk on one's results; what people may not want is being asked |
| D-feed | Tips / answers as feed events | No - only the routed question card | Jan's density rule; the bell carries answers |
| D-photos | Photos in the section | None - the existing "N player photos" link stays where it is (Q2) | Jan 2026-12-07: "never put a gallery back onto the puzzle page without asking" |
| D-placement | Where on the puzzle page | Desktop: left column under the aside; phones: after the leaderboard + a quiet entry line high up; apps: the line pushes the Q&A page (Q3) | The top stays the puzzle and its leaderboard; the photo link's shape |
| D-surfaces | Modal or page | Web: the site modal for the question and the forms; apps: pushed pages | Web keeps context; apps drill down natively and avoid typing in a web modal (unproven) or in a kept page |
| D-language | Language | A question stores the asker's page locale; routing prefers it; the page shows other languages' code; no translation | Questions in a language the solver cannot read die |
| D-shadow | Blocks | The asker's blocks shadow answers (author sees own); tips / questions only the viewer's blocks; routing never across a block | The blocked side must never be able to tell (phase 4 shape, new owner) |
| D-delete | Who deletes | Authors their own; admins anything; the asker not others' answers | An FAQ must not lose a correct answer to its asker's mood; Report covers abuse |
| D-limits | Limits | Question 500, answer 1,000, tip 280 characters; questions / answers edit 15 min, tips any time; 3 questions a day, 10 a week, one open per puzzle; answers 10 / 10 min, 100 a day; tips 10 a day | Short and scannable; tips are living advice |
| D-unapproved | Unapproved puzzles | No Q&A | A waiting puzzle may be merged and is not settled |
| D-account | Account deletion | Answers and tips deleted; questions erased, kept as a tombstone while others' answers hang on them | Deletion must not destroy other people's answers |
| D-push-tab | Push tab | `puzzles` (Q8) | The tab rule: about a puzzle → Puzzles |
| D-moderators | Who removes | Admins only (Q9) | The phase 4 precedent |
| D-legal | Privacy lines | Drafted in six locales, not added; `FEED_QA` on for everybody only after they are live | Legal needs Jan's OK |

## Open questions

For Jan (each has the recommended, reversible default above):

1. **Guests (D-guests):** may people without an account (and search engines) read tips and answered questions,
   without names? Recommended **yes** - the FAQ helps the next player and is real content on the puzzle page; the
   alternative is counts + "Sign in" (as comments). It also decides the privacy line about search engines. Cost: a
   player shadowed by a block can see, signed out, that their answer is missing for others (Blocks, "Known tell").
2. **Photos (D-photos):** the master plan's "every photo" in the community section vs your 2026-12-07 "link only".
   Recommended: **keep the link only**; a strip only with your explicit yes.
3. **Placement (D-placement):** desktop in the left column under the box and difficulty, phones after the leaderboard
   with a quiet entry line high up (in the apps the line opens the Q&A page). OK, or would you rather have the section
   above the leaderboard on phones?
4. **Routing numbers (D-routing):** 5 at once + 5 more after a day without an answer; at most 2 asks per player a week.
   Step 0 measures first - OK as the starting point?
5. **"Helpful" (D-helpful):** one mark (count only) for answers and tips, the asker's mark lifts an answer and thanks its
   author. OK, or no marks at all in v1 (tips by date)?
6. **Opt-out (D-optout):** a switch for being asked + one for answer notifications; no switch that hides Q&A from a
   player entirely. Do you want a "Hide questions and tips" like "Hide comments"?
7. **`private_profile_help`:** the help text promising where a private player's name still appears - phase 4 left its
   change out; should it now name comments and Q&A as anonymous ("Hidden Puzzler")?
8. **Push tab (D-push-tab):** a tap on an "asked" / "answered" push opens the question in the **Puzzles** tab (the tab
   rule) or in **Home** (where the card and the bell live, like comments)?
9. **Moderators:** admins only in v1 - or may community moderators remove Q&A (it is catalogue content, closer to their
   role than comments)?
10. **Account standing:** anyone signed in may ask and answer (rate limits, mute, report, remove); or require one logged
    result before writing (stops drive-by spam on indexed pages)? Recommended: no rule in v1, decide with the first
    week's reports.
11. **Tips in the feed:** later, a "tips from people you follow" card in Following? Recommended: not in v1.
12. **Name of the section:** "Tips and questions" - or "Community" (the master plan's word, but Community is a tab)?
13. **Photos in questions:** "stuck on the bottom row" begs for a picture. Not in v1 (moderation of user pictures,
    privacy) - later?
14. **Recognition:** count helpful answers somewhere (profile, karma)? Recommended: not in v1 (karma is catalogue
    contributions only, karma.md).
15. **Privacy policy lines:** the six drafts (en above, five in the PR) - approve to add before the switch-on.
