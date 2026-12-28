# Phase 4 - Comments on results, and a per-player opt-out of comments and of applause

Part of the Home feed + Community project ([README](README.md), proposal https://claude.ai/artifact/VeHj5ddMbZZmbNs61JK3kp,
Part 3 "I'm leaving Instagram for this" + "Likes and comments, as a later phase"). Worktree
`.claude/worktrees/home-feed-p4`, branch `home-feed-p4-comments`, test databases `sp_hf4_test*`, preview on port 18100.

Status: **shipped - on for everybody since 2026-12-11, the `FEED_COMMENTS` flag removed the same day** (`feature_flags.md`
"Retired"; the flag, `CommentsFeature` and `comments_visible()` below are history - only the opt-outs decide). **Built
2026-12-09, merged as #716 (`fc1b618e1`) - see [As built](#as-built-2026-12-09); plan reviewed and decided - see [Decisions](#decisions). Jan 2026-12-10: the opt-outs only hide and silence for the player, never close their results; the privacy policy lines are live - see [Follow-ups after the merge](#follow-ups-after-the-merge-2026-12-10).** Written
from Jan's decisions (README, phase 3 Decisions, memory `project_home_feed_and_community`, his message of 2026-12-09:
"start building next phase (comments) … allow opt-out for both comments and the thumbs up/likes (different option) in
the user profile settings - would completely hide for the user including the notifications") and the code on `main` at
`9f2719260`. The body below already follows the decisions; the items marked **for Jan** are built on the safest
reversible default and listed in the PR for his answer.

## Goal

The result is the post (README "Social"). Phase 3 gave it applause; this phase gives it a conversation, and gives every
player a way to keep both out of their MySpeedPuzzling.

1. **Comments on a result** (`puzzle_solving_time`) by other players: plain text, at most 1,000 characters, threaded one
   level deep (a comment and its replies, master plan "Phase 4"). Edit within 15 minutes ("edited"), delete own any
   time; the result's owners delete any comment on it; admins remove any comment; "Report" like other content.
   **Words:** the owner's own text on a result becomes the **caption** in every visible label (it was "Comment" - the
   proposal's own word, "the result is the post (gets a caption)"); "comments" are only what other players write
   ([D-caption](#decisions)).
2. **Where:** the **result detail** is the one home of the thread on every platform - read, write, reply, edit
   (readable from a notification, a profile row or a shared link); the **feed's finish card** gets a minimal entry point
   - 💬 + count, only once a comment exists - in one partial of its own, because the reactions row is being redesigned
   in parallel. No native comments sheet in the apps ([D-one-surface](#decisions)).
3. **Notifications:** the owner gets one bell row per result ("Anna and 2 others commented on your finish of London
   Postcard"), reopened by every new comment, pushed through the existing pipeline; a reply tells the people in that
   sub-thread ("Anna replied to your comment on Petr's finish of …"). Each has its own off switch; one push category.
4. **Per-player opt-out, two separate switches** (Jan, explicit): **"Hide comments"** and **"Hide applause"** in Edit
   profile → Features options. Off means the feature does not exist **for that player**: no UI to see or add it
   anywhere, no bell row, no push, the settings that belong to it hidden. **Jan 2026-12-10: that is all it does** -
   others comment and applaud on the player's results as on any result; the player just never sees it or hears of it
   ([D-optout-reach](#decisions); the first build also closed the player's results to new ones - removed). Nothing is
   deleted; switching back shows everything.
   The applause switch applies to phase 3's reactions as they are (the ♡ "Want it" reaction is being removed in the
   reactions redesign - nothing here builds on it).
5. **Its own flag, `FEED_COMMENTS`** (default `0`, admins always, `1` = everybody), the `FEED_REACTIONS` shape.

Done when:
- A comment can be written, read, replied to, edited, deleted, reported and removed on iOS, Android, phone web and
  desktop web; the feed card shows the entry point; both notification kinds arrive as bell rows and pushes.
- Both opt-outs hide every surface of their feature for the player and stop every notification of it, and leave their
  results open to others (Jan 2026-12-10) - pinned by tests per path (hidden UI, no notification, an opted-out owner's
  result still takes comments and applause from others, a pair's other member still told, switching back shows all).
- With `FEED_COMMENTS` off for a viewer, every page is statement for statement what it is today; with both opt-outs off
  (the default), every page is statement for statement what it is with this phase's flag alone.
- Every new read keeps the read-side rules and is in its canary test; the statement budgets are pinned; all six locales
  have every new key; the privacy policy lines are in the policy in force in six locales (added 2026-12-10).

**Out of scope:** puzzle Q&A (phase 5), community posts, the reactions icon and placement redesign (in progress
separately - the reactions row is reused as it is, the comment entry sits next to it in its own partial), mentions,
links turned into anchors, photos or emoji pickers in comments, comment reactions ("like a comment"), e-mails about
comments, comments in API v1, comments on anything but a result.

## What changes against the master plan, the proposal and phase 3

- **The opt-out is new and wider than the proposal's "allow comments" setting.** The proposal and the README planned a
  per-player "allow comments" on one's own results. Jan asked (2026-12-09) for two switches that hide the feature
  completely *for the player*, notifications included. **Jan 2026-12-10: only for the player** - they see nothing and
  are told nothing; others still comment and applaud on their results ([D-optout-reach](#decisions)). So, like every
  other opt-out in `docs/features/opt-out.md`, these two have no effect on other players.
- **Private players' results take comments from the people who may see them** - the proposal's "private profiles only
  for their allowed people", not the computed brief's "not commentable by others" ([D-private-results](#decisions)).
- **The moderators' queue is deferred.** The proposal and the README promise "reporting + the moderators' queue (the
  community moderators exist)"; v1 removes comments by **admins only** - giving community moderators comment removal
  changes their role, guide and pledge ([D-moderators](#decisions)).
- **The feed shows the count, not the latest comment.** The proposal says "the feed card shows the counts and the latest
  comment"; Jan's later density rule (2026-12-09) and the reactions redesign in progress win for v1. The preview line
  is deferred to the redesign pass, with renders for Jan in the PR ([D-feed-entry](#decisions)).
- **No native comments sheet.** The thread lives in the result detail on every platform, written in place
  ([D-one-surface](#decisions)), behind a device prototype gate before build step 5.
- **Phase 3's D-optout is superseded.** It said "no per-player switch to turn reactions off on one's own results in v1;
  revisit with phase 4" and `docs/TODO.md` "Home feed phase 3" carries "Revisit with phase 4's allow comments". This
  phase builds it; the TODO line is ticked when it ships.
- **The blocklist rule "they cannot comment on each other's results" is kept without a refusal.** The blocked side must
  never be able to tell (docs/features/player-blocklist.md), so phase 3's D-blocked shape is reused: the blocked
  player's comment on the blocker's result is accepted with the same answer, but **only its author ever sees it** -
  never the owner, never anybody else, no notification. The other direction needs nothing: a blocker cannot open the
  blocked player's results at all ([Blocks](#blocks-both-ways)).
- **Two notification types, not one** (unlike phase 3's single `ResultReactions`): the owner's row and the reply row
  read differently and have separate switches; both share one push category `comments`.

## The decision points (flag, opt-out, owner)

Phase 3 has one decision point, `ReactionsFeature` (the flag: `isVisible()` for a session, `isOnFor(isAdmin)` for a
receiver, `isOn()` for SQL). It also gates the **story Share**, the **og tags**, **"Someone was faster than you"** and
their settings - none of which is "applause". So the opt-out is **not** folded into `ReactionsFeature`; two layers sit
on top of the flags, one service per feature (the brief's "e.g. `ReactionsVisibility::forViewer`"):

| Service (`src/Services/ResultSocial/`) | Method | Answers |
|---|---|---|
| `CommentsFeature` (new, the `ReactionsFeature` shape) | `isVisible()`, `isOnFor(bool $isAdmin)`, `isOn()` | the flag `FEED_COMMENTS`: the session (flag on, guests included, or `ADMIN_ACCESS`), a player without a session, SQL |
| `CommentsVisibility` (new) | `forViewer(): bool` | the flag visible **and** the signed-in viewer not opted out (`PlayerProfile::$commentsOptedOut`, already loaded - no statement); a guest = the flag |
| | `forReceiver(Player $receiver): bool` | `isOnFor($receiver->isAdmin)` **and** not `$receiver->commentsOptedOut` (writers, push worker) |
| `ReactionsVisibility` (new) | `forViewer()`, `forReceiver()` | the same over `ReactionsFeature` and `reactions_opted_out` |

(The first build had a third method, `sqlOwnersAccept()`, closing an opted-out owner's results to new ones - removed with
Jan's decision of 2026-12-10, D-optout-reach.)

Twig: `comments_shown()` and `reactions_shown()` (= `forViewer()`); `reactions_visible()` keeps meaning "the flag"
(Share, og, faster). `ResultSocialTwigExtension` / a new `ResultCommentsTwigExtension` register them.

### Every reactions call site, flag only vs flag + opt-out (the advisor's table; grep of `main` 2026-12-09)

| Call site | Today | After this phase |
|---|---|---|
| Feed finish card: the reactions row (`home_feed/cards/finish.html.twig`) | `rx is not null` (flag) | `reactions_shown()` (an owner's opt-out changes nothing for others - Jan 2026-12-10) |
| Feed finish card ⋯ → Share to story (`share_time_id`) | needs `rx` (for `secret`, `imageHeld`) | **unchanged, flag only**: `result_reaction_feed_counts()` keeps running while the *flag* is visible, so `rx` exists for Share even when the viewer opted out; only the row's rendering changes |
| Result detail: reactions row per attempt (`puzzle_result/_body.html.twig`) | `rx is not null` | `reactions_shown()` |
| Result detail: Share button (same block) | inside `rx is not null` | moved out of the row's `if`, still flag only |
| Result detail og tags (`detail.html.twig`) | `reactions_visible()` | unchanged |
| Recap "Share to story" (`added_time_recap.html.twig`) | `reactions_visible()` | unchanged |
| `result_social_react` POST | flag | + reactor not opted out - else the same 404 as "not reactable" (the owners' opt-outs: no effect, Jan 2026-12-10) |
| `result_social_reactions` (who applauded) | flag | + viewer not opted out (else 404); an owner's opt-out does not hide it from others |
| `result_social_counts` | flag | + viewer not opted out (else `{}`) |
| `ReactionNotifications::reacted()` (writer) | `isOnFor(receiver)` + `notify_reactions` | `ReactionsVisibility::forReceiver()` + `notify_reactions` |
| `GetNotifications::socialRowsShown()` `ResultReactions` | flag or admin | + reader not `reactions_opted_out` - list, badge and oldest-unread alike (a pair's other member keeps their row: the applause is still on the result) |
| `NotifyFasterThanYouHandler`, `FasterThanYou` rows, the beat switch | flag | **unchanged** - "faster" is not applause (D-faster) |
| Edit profile "Reactions to my results" switch | flag | `reactions_shown()` (hidden = the stored value kept, null in `EditMessagingSettings`) |
| Edit profile "Someone was faster than me" | flag | unchanged |
| Push page category `reactions` | flag | `reactions_shown()` (hidden keeps its value - D-push-keep) |
| Push page category `faster` | flag | unchanged |
| Story card image (`ResultStoryCardController`) | `isOnFor(tracker)` | unchanged |
| Data download `reactions` section | always | always (own data) |
| Features options "Hide applause" switch (new) | - | shown while `reactions_visible()` (the flag), **also when opted out** - it is where one turns it back on |

The comments side has the same shape from the start (every surface asks `CommentsVisibility`), so it needs no table of its own beyond [Per surface](#per-surface).

### The opt-out rules (both switches; [D-optout-reach](#decisions), D-pairs, D-own-earlier)

- **The player's own view:** no row, no 💬, no thread, no composer, no "who applauded", no counts endpoint answers,
  nothing in the bell (existing rows of the type disappear from list and badge at once - read-time rule), no push,
  the notify switches and push category of that feature hidden (stored values kept).
- **The player's own results** (they are a registered owner - tracker or pair/team member): **open to others as any
  result** (Jan 2026-12-10, D-optout-reach: "if they opt out it just means they will not see it and not get
  notifications, does not mean others can not comment and applaud on their results"). Others see the composer, the
  toggle and every comment; the opted-out owner sees none of it and gets no bell row and no push for it
  (`forReceiver()` in the writers). To delete a comment on their result, the owner switches comments back on.
- **A pair/team where one registered member opted out:** the same - open to everybody; the members who did not opt out
  are told as usual, the opted-out one is not (D-pairs, Jan 2026-12-10).
- **What the player said before, on other people's results** (comments, applause): **stays** - it is part of other
  people's conversations; counts include it as before. The player does not see it in threads while opted out; they can
  still delete their comments from **My data → Your comments** (below), which works whatever the switch says
  (D-own-earlier). Their own comments are in the data download either way.
- **Reversible:** both are booleans on `player`; nothing is pruned or rewritten when they change. **Switching back on**
  shows everything, also what others wrote or gave meanwhile, and marks the player's unread rows of that type read (one bulk `UPDATE` in the repository, commented as the genuine bulk
  exception), so weeks-old rows do not light up the badge (D-switch-on-read; pinned in the opt-out tests).
- **Independent:** each switch touches only its feature. The applause switch never touches "Someone was faster than
  you" or the story Share (D-faster).
- **Where the switch lives:** Edit profile → **Features options** (the `karma_opted_out` / `achievements_opted_out`
  precedent - `docs/features/opt-out.md`), labels **"Hide applause"** / **"Hide comments"** with a help line - since
  2026-12-10 exactly what it does: "You won't see comments and won't get notified about them. Nothing is deleted." (the
  applause one alike), no claim that others can't comment. "Hide applause" shows while
  `reactions_visible()`, "Hide comments" while `CommentsFeature::isVisible()`: each ships with its own flag, so the
  applause opt-out reaches the sandbox (where `FEED_REACTIONS` is on) without comments.

## Per surface

### The comment entry on the feed card (one partial: `templates/result_comments/_feed_entry.html.twig`)

Jan's density rule (2026-12-09): compact rows, "users loved it because they immediately saw what is fresh". So the
entry is **one footer item and never a new line on its own** (D-feed-entry):

```
👏 12   💬 3                                      (the card's existing footer line, .hf-card-foot)
```

- **💬 + count** (`bi-chat` outline, the count in the reactions' reserved slot style: `min-width: 3ch`, tabular nums,
  `$gray-700`), beside 👏 in the same footer line, **only once the viewer is shown at least one comment** on the result.
  A result without comments shows no 💬 (no icon on almost every card; writing starts on the result detail, which the
  card already opens).
- **The footer in every combination** (rendered and budget-tested in step 4):
  - reactions row shown, comments 0 → today's row, unchanged;
  - reactions row shown, comments ≥ 1 → `👏 12  💬 3` in the same line (no extra height);
  - reactions hidden (flag off, the viewer's applause opt-out) and comments ≥ 1 → a footer line with `💬 3` alone (the
    card was asking for one anyway: there is something to read);
  - reactions hidden and comments 0 → no footer line at all (today's card).
  The modifier classes are separate: `.has-reactions` keeps meaning the reactions row, `.has-comments` is new.
- **No preview line in v1.** The newest comment under the card is deferred to the reactions redesign pass (renders of
  both orders - caption / preview / footer and caption / footer / preview - at 320 and 390 px go into the PR for Jan).
  Dropping it also drops the stale-preview and the card-grows-on-refresh problems: the refresh only changes the number
  inside a reserved slot; a 💬 that appears or goes away does so only on a full render.
- **Counts over 999** get a compact format (`1.2k`, to build - shared with the reactions row if it has none); the Android user agent at 320 px with `999` counts in
  all 6 locales is rendered in step 4 - if the line does not fit, the targets overlap through negative margins (the hit
  area grows, never the visible width), the line never wraps.
- **Tap targets:** 💬 opens the result detail scrolled to the thread (below, per platform); it is `.hf-above` (above the
  card's stretched link); the hit area is ≥ 44×44 pt / 48×48 dp through padding and negative margins, as
  `_result-social.scss` does (`$rx-target`), never visual height.
- **Which cards:** the single-result finish card only, like the reactions row (D-q12). Not group cards, busy cards,
  listings, round results or the beat card.
- **Never** when the result is not displayable for comments (needs verification, unfinished, relay leg, tracker-less,
  secret) or the viewer does not see comments. An owner's opt-out does not remove the count of what is already there.
- **The final look** comes with the reactions redesign (Jan: "there might be some visual overlap and tweaking"): the
  entry stays in its own partial and its own SCSS block so the redesign can move it without touching the comment code.

### The thread on the result detail (`templates/result_comments/_thread.html.twig`)

The result detail lists **every attempt** of one player (or pair) on a puzzle; a thread belongs to one result. So:

- **Placement (D-thread-place):** the thread of the opened attempt (`aria-current`, `result.focusTimeId`) comes **after
  the attempt list** (the existing detail is not reordered), under a small heading naming the attempt - "Comments on
  the finish of 12 Dec (N)" (as built: "Comments N on 12 Dec", the day only with several attempts) - with the anchor `#comments-<timeId>`. So a player with several attempts keeps the list
  together, and the thread is one block at the end.
- **Every other attempt** with comments shows "💬 N" as a link to its own result detail (same modal frame on the web
  and in the apps' web modal) - never eight threads on one page.
- **Arriving at the thread** (💬 on a card, a notification): the result detail is loaded with `?focus=comments`
  (or `?comment=<id>`); the frame's content is scrolled **before** the modal is shown (the scroll position of
  `.pr-modal-body` is set once the frame has rendered and before the modal becomes visible - **to build**: how the
  site modal is shown around a frame load is checked in step 4 and the hook chosen there; Turbo applies no fragment to
  a frame load, and a scroll after paint is a visible jump). A full-page load uses the real anchor.
- **Order:** top-level comments **oldest first** (a conversation reads top down), each with its replies oldest first,
  indented one step (no deeper - a reply to a reply is a reply to the same top-level comment). **No "@Name" prefix**
  is ever stored (D-at-name): the composer's "Replying to Anna ✕" chip is UI only and never part of `content`, so
  nothing typed by the composer can carry a name past `PrivateProfileAccess` or `HiddenPlayers`. Since 2026-12-10 (Jan:
  "replying to: xx?") a reply to a reply stores the **id** of the reply it answers (`result_comment.reply_to_id`, FK
  `ON DELETE SET NULL`) and shows "Simonka ▸ Anna" in its name line, a link to `#comment-<id>`: the name is read from
  that reply's own view in the same thread read, so it is "Hidden Puzzler" for a masked author and absent when the
  viewer is not shown that reply (blocked, deleted, shadowed) - `GetResultCommentsTest`
  `testAReplyToAReplyNamesItsReplyOnlyAsTheViewerSeesIt`. The thread stays one level deep (D-depth).
  **The newest 20 top-level comments** are rendered; "Show earlier comments (N)" loads the rest into a frame above
  (`result_comments_thread?before=`). A top-level comment shows at most its 3 newest replies, "Show N more replies"
  loads the others.
- **Position keeping (D-scroll):** "Show earlier comments" measures the first visible comment's offset before the
  frame renders and restores it after (`turbo:before-frame-render` → `turbo:frame-render`, the `anchorKeeper` approach
  of `native_page_refresh.js`; CSS `overflow-anchor` is not relied on - WebKit). Reduced motion: no smooth scroll
  anywhere.
- **Deep link to one comment** (reply notifications, D-deeplink): `?comment=<id>` renders the window that contains it
  - its top-level comment with **all** its replies, and the top-level page around it - scrolls to `#comment-<id>`
  before show and tints it 1.5 s like the feed's new rows (no tint under `prefers-reduced-motion`).
- **One comment:** avatar 28 px (country flag on it, the site's `_person` rules), name (link to the profile, `_top`),
  time ago (`<time datetime>`), "edited" when edited, the text (auto-escaped + `nl2br`, `text-break`), then quiet
  actions: **Reply** (signed in, comments shown, the result takes new comments) and **⋯** (Edit - author within 15 min;
  Delete - author, any owner, admin "Remove"; Report - anybody else; Block this puzzler - anybody else,
  `block_by_content`). The header (avatar, name, time, ⋯) wraps the name and never pushes ⋯ off the line; a reply is
  indented by the avatar width plus the gap (~36 px), so at 320 px it keeps ≥ 230 px for text. Reply and ⋯ grow their
  hit area by padding and negative margins (visible line ~22 px), never by height. Muted text (time, "edited", "Comment
  deleted", "Hidden comment", the counter) is `$gray-700` (≥ 4.5:1 on white); colour only on icons.
- **The ⋯ menu per surface (D-menu)** - since 2026-12-24 the site's list behind ⋯ instead (DESIGN.md "The List Rule"): desktop (≥ 992 px) a Bootstrap dropdown with Popper `strategy: fixed` (never
  clipped by `.pr-modal-body`'s `overflow: auto`); phone web and the apps a **web action sheet owned by the thread**
  (the `#hf-card-menu` pattern of Home, one instance per thread, copied in by `result_comments_controller.js`), closed
  by Escape and - **to build and walk on the emulator** - first by Android Back (whether Home's sheet already handles
  Back is checked in step 5; if not, the thread's sheet adds it). No menu opens a second sheet.
- **A deleted comment with replies** stays as a muted "Comment deleted" line (no name, no text, no id) so its replies
  keep their context; without replies it is not shown (the row is kept 30 days for moderation - [Edits and
  deletes](#edits-and-deletes)).
- **A reply under a top-level comment the viewer cannot see** (its author is hidden for the viewer, or shadowed): a
  muted **"Hidden comment"** line with no name or id, then the replies the viewer may see. The wording stays neutral -
  a third party seeing it learns nothing about who blocks whom.
- **Composer** at the end of the thread (signed in, comments shown, the result takes new comments for this viewer):
  in place on every platform, below. A muted player (`Player::isMessagingMuted()`) gets "You can't comment right
  now." instead (they have been told about the mute). (An owner's opt-out changes nothing here - the first build's
  "Comments are turned off" line was removed 2026-12-10.) A guest gets "Sign in to read and write comments" (link, `rel="nofollow"`, return = the page). A private
  viewer (by own setting) sees one muted line above the field: "Others see your comment as from a Hidden Puzzler,
  unless they may see your profile." (D-private-commenters).

### The apps: one surface, written in place (D-one-surface)

The review found that a native comments sheet would bring more problems than it solves: no "shown again" hook fires
when a sheet closes over a page that stays on screen, and the refresh is skipped while a web modal is open
(`OPEN_OVER_THE_PAGE`, `assets/native_page_cache.js`), so the detail and the card would go stale; a composer pinned in a
WKWebView sheet has the same visual-viewport panning as one in a web modal; `?compose=1` cannot raise the keyboard
(WKWebView shows it only during a user gesture); Report would stack a web modal on a native sheet; the sheet would need
its own context header. So **the result detail is the only surface** in both shells, as on the web:

- **From the feed:** 💬 opens the result detail exactly like a tap on the card (the web modal inside the WebView),
  with `?focus=comments`, already scrolled to the thread before it is shown. A notification opens the result detail
  as a pushed page (as today) at `?focus=comments` / `?comment=<id>`.
- **The composer is in-flow** - the last element of the thread, never `position: fixed`. The player taps the field
  (a real gesture, so the keyboard comes up); Reply sets the "Replying to …" chip and focuses the field inside the
  same tap. Posting answers a Turbo Stream into **the same document**: the comment is appended, the field cleared,
  and every `.rc-<timeId>` count on the page - the feed card under the modal too - updated. Nothing is stale, because
  nothing lives in another WebView.
- **Words not sent yet stay on the device** (since 2026-12-28; also in a chat, on a feature request and in
  "Send feedback"):
  `kept_words_controller.js` on the field keeps them in `localStorage` per player and place, with the comment they answer,
  and puts them into the empty field after Back, a pull down or another page. Gone when sent (a page left before the
  answer came counts as sent: never twice), after a day, with the sign-out, when another account is seen. What the server
  sends into the field wins.
- **Prototype gate before build step 5 (D-prototype):** on the iOS simulator (iPhone SE 3rd gen and iPhone 16, iOS 26)
  and an Android emulator (API 35, small and default sizes), with the preview server and the app user agents: the
  in-flow composer at the end of a 20-comment thread (1) in the result-detail web modal opened from Home, (2) in the
  pushed result detail, (3) in iOS Safari's web modal. **Pass** = the focused field stays visible above the keyboard
  without jumping, typing does not move the page under the modal, Post is reachable, and dismissing the keyboard leaves
  the scroll where it was. **Evidence** = a real WKWebView / Android WebView (simulator, emulator or a phone), never a
  desktop browser with the app user agent; if the build cannot run a simulator, the gate goes to Jan's phone walk and
  nothing is recorded as passed. **Fallback if the web modal fails on iOS:** in the apps the field in the web modal
  becomes a field-shaped button that visits `result_comments_thread` as a **pushed page** (a normal page, in-flow
  composer, no web modal over it). Its refresh is **unproven**: going back lands on Home with `.modal.show` open, the
  case `OPEN_OVER_THE_PAGE` skips; so the fallback passes only when, after posting there and going back, the thread
  and the card count are fresh (a `/refresh_historical_location` back-navigation like `hub_feed_settings`, checked not to
  drop Home's scroll, or a counts + thread-frame re-read on the modal's return). The result goes into [Risks](#risks)
  and "As built" before step 5 continues.
- **Composer:** a `textarea` that grows to 5 lines then scrolls, placeholder "Add a comment…", a **Post** text button
  (primary, disabled while empty, a short verb per locale - en Post, cs Odeslat, de Senden, es Publicar, fr Publier,
  ja 投稿), a character counter only from 900 on. Return inserts a new line (no send-key convention for multi-line
  text). An unsent draft is kept per result in `sessionStorage` for the visit (try/catch) - closing the modal never
  asks (a deliberate choice: nothing is lost, no confirm in the way).
- **iOS** [HIG]: Delete / Remove carry `data-native-confirm-style="destructive"` and `data-native-confirm-button` (the
  translated "Delete" / "Remove"), so `ConfirmHints` (`ios/MySpeedPuzzling/FrameGuard.swift`) shows the native alert
  with a red destructive button instead of OK. Swipe back and the modal's ✕ as today.
- **Android** [M3]: the M3 filled text-field look the site already gives forms in the apps (`_native-app.scss`), Post
  as a text button; system Back closes the keyboard, then the thread's action sheet (to build, see D-menu), then the
  modal; `KeyboardFocus` already scrolls a focused field into view
  (docs/features/mobile-apps/keyboard.md). Delete keeps the WebView confirm (Material dialog look).
- **Haptic** `light` on a posted comment on both shells (`haptics.js` → the `haptic` bridge component, which both
  shells register - `HapticComponent.kt` on Android).
- Push: category `comments` has its own Android channel since 2026-12-10 (`PushNotifications.kt`, default importance;
  an older build posts it into the default channel) - [Rollout](#rollout).
- Light palette only (both shells are light only - native-chrome.md "Light only"); no dark mode to check.

### Web, phone (< 992 px)

- 💬 → the **result detail in the site modal** (`modal-frame`, as the card's stretched link), `?focus=comments`,
  scrolled before show. The thread and an **inline composer** at its end (the textarea grows; **Post** button;
  `enterkeyhint="send"` is *not* set - Enter is a new line on phones). Posting answers a Turbo Stream that appends the
  comment, clears the field and updates every `.rc-<timeId>` count on the page (the feed card under the modal too).
  No visible "posted" toast - the comment appearing is the feedback; a visually hidden `role="status"` region announces
  it. Errors get a visible toast ("That didn't work - try again") and keep the text.
- The composer sits in the modal body (not fixed to the viewport bottom), so iOS Safari's keyboard panning only scrolls
  the modal; checked at 320×568 and 390×844 in the build walk.
- A full-page result detail (shared link, no JS) gets the same thread; the composer posts a normal form (303 back to
  `#comments-<timeId>`, 422 with the error).

### Web, desktop (≥ 992 px)

- The result detail modal (`modal-lg`) as today; the thread after the attempt list (D-thread-place); the composer inline.
- **Ctrl/Cmd+Enter posts**, Enter is a new line (the GitHub / Slack-thread convention for multi-line fields); hover
  tints on actions; ⋯ is a dropdown (Popper `strategy: fixed`); focus returns to the composer after posting.
- The feed's desktop column: the same entry as on phones.

### Edit, delete, report, block (every platform)

- **Edit** (author, 15 minutes from `created_at` - D-limits): the comment turns into the composer in place (every
  platform); saving answers a stream that replaces the comment; after the window the item is gone from ⋯ and the POST
  answers 404.
- **Delete** (author any time; any registered owner of the result; admins as "Remove"): a confirm ("Delete this
  comment?" / "Remove this comment?") - `data-turbo-confirm`; on iOS a native alert with a red "Delete" / "Remove"
  (`data-native-confirm-style="destructive"` + `data-native-confirm-button`, the strings in 6 locales), on Android and
  the web the WebView / browser confirm. The answer removes it (or turns it into "Comment deleted" when it has replies).
- **Report** (anybody signed in but the author): `report_content` with the new type `result_comment` in `modal-frame`
  (an explicit `action:` on `form_start` - the modal-frame rule) - on the web and in the apps alike, since the thread is
  in the same web modal (the caption's Report works the same way today); no native sheet to stack on.
- **Block this puzzler** (anybody but the author): `block_by_content` with the new type `result_comment` - also for a
  private author masked to the viewer (the event-photo precedent), back to the page it came from.

### Settings (every platform)

- **Edit profile → Features options:** "Hide applause" (while `reactions_visible()`), "Hide comments" (while
  `CommentsFeature::isVisible()`), both `EditFeaturesOptions` fields with `null` = not shown, keep.
- **Edit profile → Messaging & notifications → "In MySpeedPuzzling":** "Comments on my results" and "Replies to my
  comments" (new `feed_settings.notify_comments`, `notify_comment_replies`, default on), shown while
  `comments_shown()`; "Reactions to my results" now only while `reactions_shown()`. Hidden = `null` = kept.
- **Push notifications page:** a new category `comments` (default on, "Comments and replies"), listed while
  `comments_shown()`; `reactions` only while `reactions_shown()`. Saving keeps every hidden category's stored value
  (the controller already does this - `shownCategories()` gains the two new conditions).
- **My data → Your comments** (new, D-own-earlier): the player's own comments, newest first, 30 a page - the puzzle's
  name, the result's date, the text, edited / deleted state, and **Delete** (and a link to the thread while the player
  may still see it). No other player's name, id or text (the result's owner is not named); the puzzle's name only
  while the player may still open the result (else "A result you can no longer see" - a tracker gone private, a
  secret puzzle). Reachable while `CommentsFeature::isVisible()` **whatever the opt-out says** (it is one's own data,
  like the data download), so an author always reaches their words: opted out, the owner gone private, a block either
  way. The My data entry shows **only when the player has a comment** (a ride-along `EXISTS` on the My data page, not
  on every page) - no comments UI for a player who never wrote one. Route `result_comments_mine`, noindex.
- **Caption wording (D-caption):** the owner's own field keeps its data name (`comment`) and its handlers; only the
  visible labels change to **"Caption"** in all 6 locales - the add / edit result forms, the result detail, the
  collection filter "With a caption", the "Report" under it ("Report caption"). The add-result handlers and form logic
  are untouched (label strings only; the add form is walked after the change). `content-reports.md` and the store UGC
  checklist (mobile-apps/README.md [1.2]) are updated to "captions and comments". **This relabel is the one change of
  the phase that is not behind a flag** - listed at the top of the PR for Jan's OK (web-visible changes wait for it).
  The `private_profile_help` change **is** tied to the flag: the comments half of the sentence is added only while
  `CommentsFeature::isVisible()` (two keys, the current text kept for everybody else), so private players are not told
  about comments they cannot see yet.

### Accessibility

- The thread is a `<section aria-labelledby>` with an `<h3>`; each comment an `<article>` with the author and time in
  its header; replies in a nested list. The 💬 entry's label: "Comments, 3".
- The composer has a visible label (visually hidden "Comment" + the placeholder), `aria-describedby` for the counter
  and errors; errors are `role="alert"`; a posted comment is announced through a visually hidden `role="status"` region
  ("Comment posted" - never a visible toast) and focus stays in the composer (as built 2026-12-12: the Post button's
  `mousedown` is cancelled while the field has the focus, and the stream's morph keeps that same field - on a phone the
  keyboard used to close; mobile-apps/keyboard.md "Focus after posting a comment").
- Hit areas ≥ 44×44 pt / 48×48 dp in both directions for 💬, Reply, ⋯ and Post - grown by padding and negative margins
  (`$rx-target`), never by visible height.
- Every new string is measured at 320 px in all 6 locales in step 4: the composer with Post, the "Replying to %name% ✕"
  chip, "Show earlier comments (%count%)", "Show %count% more replies", "Comments are turned off", the two Features
  options labels with their help texts.

## Comments: the rules

### Who may comment (checked on the server, the buttons only mirror it)

All of:
- signed in; `CommentsVisibility::forViewer()` (flag, not opted out); not messaging-muted;
- the result is one the viewer can open (`GetReactableResult` - exactly the result detail's visibility: the viewer's own
  blocks only, a private tracker only through `PrivateProfileAccess` - so a private player's allowed people may comment,
  D-private-results - a pair/team visible while any member is, decided by the **members**, never by who logged it;
  never a relay leg);
- the result is **commentable**: reactable (not needing verification, finished, tracker present, puzzle not secret -
  unfinished results stay out in v1, D-unfinished) - an owner's opt-out does not close it (Jan 2026-12-10);
- for a reply: the parent is a live top-level comment of the same result that the viewer can see;
- within the rate limits.

Owners comment on their own result too (answering is the point of a thread) - no "not an owner" rule, unlike reactions.
Otherwise the POST answers the 404 an unknown result gets (`ResultNotCommentable`).

`GetReactableResult` is **extended, not copied** (one gate, no drift): `ReactableResult` gains `commentable` and
`closedForVerification` (the first build also read the owners' opt-outs here - removed 2026-12-10). Its comparison test against
`GetPuzzleResultDetail::byTimeId()` covers the new fields.

### What a viewer sees of a thread (one predicate, used by the thread, the counts and the bell)

A comment `c` on result `r` is shown to viewer `v` when:
1. the thread is shown at all: `v` can open `r` (the gate's visibility - a private tracker's thread only for the
   people who may see the result) and `r` is displayable (finished, tracker present, not secret, not a relay leg, not
   needing verification), **or `v` is an owner or an admin and the only reason it is closed is that the time needs
   verification** (an owner keeps reading and deleting then - nobody else sees it). An owner's opt-out does **not**
   hide the thread from others (D-optout-reach);
2. `c` is not deleted (a deleted one with visible replies shows as the "Comment deleted" line only);
3. `c`'s author is not hidden for `v` (`HiddenPlayers::sqlExclude('c.player_id')`, the viewer's own blocks);
4. **no registered owner of `r` blocks `c`'s author** (`NOT EXISTS user_block WHERE blocker_id IN owners AND blocked_id =
   c.player_id`), **unless `v` is that author** - the shadow rule ([Blocks](#blocks-both-ways)).

**Counts are the count of what the viewer is shown** (rules 1-4), not an unfiltered aggregate: a thread is listed in
full, so a count higher than the list would point at the hidden comment (and, for rule 4, at a block). This is a
deliberate difference from applause counts (an aggregate - README rules table); the per-viewer cost stays inside one
statement per page ([Statement budget](#statement-budget)).

### Blocks (both ways)

- **The owner blocked the commenter** (self or admin block - `user_block (blocker = owner, blocked = commenter)`): the
  commenter can still open the result (blocks are one-way), so their comment is **accepted with exactly the answer
  anyone gets**, appears **for its author only** (rule 4), creates no notification (`blockedEitherWay` in the writer)
  and is never named anywhere. The owner, other viewers and the counts never see it. The same applies to comments
  written **before** the block: from the moment of the block only their author sees them; an unblock brings them back.
  So, in effect, the blocked player cannot comment on the blocker's results, and cannot tell (D-shadow).
- **The commenter blocked the owner:** the commenter cannot open the owner's results (404) - no composer, no thread.
  Comments written before stay for everybody else (bilateral history is not rewritten; the owner can delete them).
- **Between commenters:** a viewer never sees comments of players they block (rule 3); replies of others under such a
  comment keep their place under "Hidden comment".
- **Replies notify nobody across a block** in either direction (`GetUserBlocks::blockedEitherWay()` per receiver).
- **Pair/team owners:** "owners" = the tracker and every registered member; a block by any of them shadows the author.

### Private players

- **A private player's results** (D-private-results, the proposal's "private profiles only for their allowed people"):
  commentable by exactly the people who may open the result - the owners and the players `PrivateProfileAccess`
  reveals the tracker to (the allow list); the thread is shown to those people only (rule 1). **Pairs and teams**: the
  result's visibility already follows the members (visible while any member is visible to the viewer), so A (private)
  + B (public) is commentable the same way whether A or B logged it - a test for both orders. A private member stays
  masked on the result as today.
- **A private player commenting** (D-private-commenters): allowed; to every viewer `PrivateProfileAccess` does not
  reveal them to, the comment shows as **"Hidden Puzzler"** (the site's word - `secret_puzzler_name`, the help text,
  the blocklist page) with the neutral avatar, no link, no code, no player id anywhere in the DOM (memory
  `project_masked_rows_leak_ids`); the viewer's own comments are never masked for themself. Several masked commenters
  in one thread all read "Hidden Puzzler" - accepted (masking can be relaxed later; a name once shown cannot be taken
  back). Report and "Block this puzzler" work by the **comment id** (the server finds the author), so a masked author
  can still be reported and blocked. The private player is told before writing (the composer's muted line), and
  `private_profile_help` changes in all 6 locales: comments join the anonymous side ("…shown anonymously, as a Hidden
  Puzzler - also your comments on other players' results - …"), so the promise "your name still appears where you act
  in person" stays true for the list it names.
- The bell row and the push name only a commenter who is public to the reader (the push worker reveals nobody: a
  private commenter is never named in a push - "A puzzler commented: …").
- **No name typed by the system:** the reply chip is never stored (D-at-name); a `PrivateProfileCanaryTest` case writes
  a reply to a masked author's comment as a viewer who may see them, then greps the masked author's name, code and id
  in the thread for a viewer who may not.

### Text

- Plain text. Trimmed; control characters except `\n` removed; runs of 3+ blank lines collapsed to one; at most
  **1,000 characters** after that (D-limits); empty after trimming = invalid (422 with the message). Stored
  as typed, rendered with Twig auto-escape + `nl2br` - **never `|raw`**; in the bell rows (which print their
  translations with `raw`) every value is escaped by hand (`|e`) - `HtmlEscapingCanaryTest`.
- No links turned into anchors, no mentions, no markdown (D-links): an URL stays text. (Anti-spam:
  nothing to click; can be revisited with the report numbers.)
- **No JSON-LD**: the result detail has no structured data and the thread adds none; the full-page detail stays
  `noindex, follow`. If a page ever puts a comment into JSON-LD it goes through the `json_ld` filter (CLAUDE.md).

### Rate limits (Redis, `config/packages/rate_limiter.php`, the reactions precedent)

- `comment_per_player`: 10 comments (new + replies) per 10 minutes, sliding; `comment_per_player_day`: 100 per 24 h.
- `comment_per_result_player`: 20 per result per player per 24 h (a two-person chat in someone's thread is not the
  place; the existing chat is). **Owners of the result get 60** (an owner thanking each commenter on a popular post
  must not hit 429).
- No account-standing rule in v1 (no "at least one result" or account age, D-standing): rate limits, the messaging
  mute, report, block, owner delete and admin remove cover it; revisit with the first week's report numbers.
- `comment_edit_per_player`: 30 edits per 10 minutes.
- Over a limit: 429, the composer keeps the text and says "You're commenting a lot - try again in a few minutes."
  (logged `info`, never Sentry).

### Edits and deletes

- **Edit window 15 minutes** from `created_at` (author only; not after a reply exists? - no: editing after a reply is
  allowed inside the window, "edited" shows). `edited_at` set; the notification text reads the live text.
- **Delete:** the author any time; any registered owner of the result; admins ("Remove", moderation action). Every
  delete is **soft** (`deleted_at`, `deleted_by`): the text is **kept 30 days for moderation only** (admins, the report
  queue, the author's own "Your comments" list) and then erased by the daily
  `myspeedpuzzling:prune-deleted-comments` (rows without replies removed, rows with live replies kept as an empty
  tombstone). To everybody else a deleted comment is gone at once, or the "Comment deleted" line when it has replies.
  Why (D-retention): post abuse, let the push reach the lock screen, delete - without retention nothing would be left
  for the victim's report (a report of the **player** from their profile ⋯ shows the admin that player's comments of
  the last 30 days, deleted ones marked) or for an admin. This is a privacy-policy line ([Privacy
  draft](#privacy-policy-lines-d-legal---drafted-live-since-2026-12-10), for Jan).
- **Account deletion:** the player's comments go with the account at once, retention or not (`player_id` FK
  `ON DELETE CASCADE`); replies to them lose their parent (`parent_id` FK `ON DELETE SET NULL`) and show as top-level
  comments - accepted (there is no feed preview line in v1, so an orphan never stands alone on a card). Content reports
  keep their text copy (no FK - content-reports.md).
- **The result deleted:** every comment goes with it (`solving_time_id` FK `ON DELETE CASCADE`; the repository's
  `delete()` path is unchanged - its grave snapshot does not need comments).
- **The result edited** (another puzzle, new time): the thread stays on the result. **Marked as needing verification
  later:** the thread disappears for everybody but owners and admins (rule 1) and takes no new comments; it returns
  when the time is verified. **The tracker goes private:** the thread follows the result's visibility (rule 1) - only
  the people who may still open it see it.

## Notifications

### `ResultComments` - a comment on your result

**One rule for both types: a shadowed comment notifies nobody.** A comment whose author **any** registered owner of the
result blocks (rule 4 - it is shown to its author only) creates, reopens and pushes **no** row of either type, for any
receiver: not the co-owner of a pair who does not block the author, not the parent's author or earlier repliers of a
reply. Otherwise they would get a ghost row with nothing new to read - and a tell. `CommentNotifications` checks
`GetUserBlocks::blockersOf(author)` against the result's owners first, then the per-receiver checks below. The bell's
read-time arms use the thread predicate for the reader, so an older row reopened before a block shows nothing of it.

- **Receivers:** every registered owner of the result, never the commenter; each only when
  `CommentsVisibility::forReceiver()` (flag for them, not opted out), `feed_settings.notify_comments` not off, no block
  either way with the commenter (`GetUserBlocks::blockedEitherWay()` - async-safe).
- **One row per (receiver, result), ever** (phase 3's D-one-row): `target_solving_time_id` = the result, **no actor**
  (a block of one commenter would hide every later comment). Each new comment calls `Notification::happenedAgain()`
  (moves `notified_at`, clears `read_at` - the row returns to the top, unread). Unlike reactions there is **no
  once-a-day-per-actor damper**: every comment is new content. Edits and deletes never touch the row.
- **Concurrent comments:** `AddResultComment` implements `SerializedByLock` with the reactions' key
  `result-social:<timeId>`, so two comments at once see each other's bell row.
- **Text built when read** (`GetNotifications`, solving-time branch, `FROM page notification`): the number of distinct
  other commenters the reader is shown (the thread predicate for the reader), the newest one the reader may name (not
  private to the reader, no block either way), and the newest comment's text (one line, clamped in CSS):
  "Anna and 2 others commented on your finish of London Postcard" · "Anna commented on your finish of …" · "3 puzzlers
  commented on your finish of …" (nobody nameable) - then the quoted text muted on the next line. Left out of list and
  badge when no comment is left for the reader, when the reader opted out, or when the flag is off for them - one
  more
  arm in the shared fragment (`socialRowsShown()`), never a filter after the LIMIT. `COUNT(c.id)`, never `COUNT(*)`
  (the badge guard in `NotificationsControllerTest`).
- **Link:** the result detail at `?focus=comments` (`#comments-<timeId>` on a full page).
- **Cost:** the badge arm is a cheap `EXISTS` over `result_comment (solving_time_id, created_at)` with the reader's
  thread predicate - never a count.

### `ResultCommentReplies` - a reply in a sub-thread you are part of

- **Receivers:** the author of the parent comment and everybody who replied under it before, **minus** the replier,
  minus **the owners who actually receive the `ResultComments` row for this comment** (an owner who switched off
  "Comments on my results" but kept "Replies to my comments" still hears about a reply to their own comment), each
  with the same checks and `feed_settings.notify_comment_replies` (D-replies). Top-level comments never notify other top-level
  commenters (no "someone also commented" noise).
- **One row per (receiver, result)**, reopened per reply, no actor, text read live: "Anna replied to your comment on
  Petr's finish of London Postcard" / "Anna and 2 others replied on …" (the owner named by the same rules: a private
  owner not revealed to the reader → "a puzzler's finish of …"). A reader who opted out of comments or a sub-thread
  where the reader's comments are all gone: no row. Link: `?comment=<id>` of the newest reply (the deep link renders
  its window and tints it - D-deeplink).

### Push (both types, `PushCategory::Comments`, default on)

- Title: the puzzle's name; body = the bell text built in the worker where nobody is revealed, plus the newest comment
  shortened ("Anna: Beautiful colours, how long…") - the chat push precedent (`forChatMessage()` carries text). A
  private commenter: "A puzzler: …". `PushOnNotificationCreated::namedPlayerIds()` gets the named commenter; the
  existing block check then drops the push across a block.
- `threadId` `comments-<timeId>` (the lock screen groups one result's comments). Path = the result detail at
  `?focus=comments` (replies: `?comment=<id>`), tab `home`.
- **Limits:** at most one push per (receiver, result) per 10 minutes (`push_comments_per_result` - the bell row carries
  the rest), at most 20 comment pushes per receiver per 24 h (`push_comments_per_player`), on top of `PushFanOut`'s
  existing burst limit. Comments on results older than 30 days **do** push (D-old-push) - unlike applause, a
  comment on an old result is a person talking to you.

## Data (migrations by `doctrine:migrations:diff` against a scratch DB `sp_hf4_test_migdiff`; never run `migrate`)

### New table `result_comment` (entity `ResultComment`)

| Column | Type | Notes |
|---|---|---|
| `id` | uuid | `Uuid::uuid7()` (sortable - the thread's tie-breaker) |
| `solving_time_id` | uuid, FK `puzzle_solving_time` **ON DELETE CASCADE** | the result is the post |
| `player_id` | uuid, FK `player` **ON DELETE CASCADE** | the author (account-deletion.md rule for columns referencing `player`) |
| `parent_id` | uuid null, FK `result_comment` **ON DELETE SET NULL** | a top-level comment's id for a reply; null = top level. Always a top-level id (one level) |
| `content` | text | ≤ 1,000 characters after normalisation (`ResultCommentText` value object); `''` once erased by the prune (30 days after a delete) |
| `created_at` | timestamp | |
| `edited_at` | timestamp null | |
| `deleted_at` | timestamp null | soft delete: hidden at once; text kept 30 days for moderation, then erased (row removed when it has no replies, else an empty tombstone) |
| `deleted_by` | varchar(10) null, enum `ResultCommentDeletedBy`: `author`, `owner`, `moderator` | audit |

- Index `(solving_time_id, created_at)` - the thread, the counts (`WHERE solving_time_id IN (…)`), the
  badge's `EXISTS`; index `(player_id, created_at)` - rate checks, the data download, "Your comments", account deletion; index
  `(parent_id)` - the replies and `SET NULL`; partial index `(deleted_at) WHERE deleted_at IS NOT NULL` - the prune.
- `puzzle_solving_time` is not touched (no counter columns; the add-result path stays as it is).
- Expected size: a fraction of results get comments; even 2,000 comments a day is ~0.7 M rows a year - index lookups.
  Pruning only of deleted comments after 30 days (`myspeedpuzzling:prune-deleted-comments`, daily on lily - a crontab
  line for the orchestrating session).
- No foreign key to `puzzle` → no `PuzzleMergeForeignKeyCoverageTest` entry (the result moves, the thread with it).

### `player`: two new columns

`comments_opted_out` and `reactions_opted_out`, `BOOLEAN DEFAULT false NOT NULL` (metadata-only default in PG 18, no
rewrite of `player`), `#[Immutable(PRIVATE_WRITE_SCOPE)]` with `changeCommentsOptedOut()` / `changeReactionsOptedOut()`.
**Why `player` and not `feed_settings`:** the viewer's flags ride on `PlayerProfile` (selected by `GetPlayerProfile`,
which every page runs - no statement), and the owners' flags are read inside statements that already join the
tracker's `player` row (`GetReactableResult`, the counts, `socialRowsShown()`'s `reader` subquery); `feed_settings` has
no row for most players, so it would need an extra LEFT JOIN per owner. It is also where every other opt-out lives
(`docs/features/opt-out.md`).

### `feed_settings`: two new columns

`notify_comments`, `notify_comment_replies` - boolean, default true (the `notify_reactions` precedent; no row =
defaults).

### `notification`: no new column

Both new types use `target_solving_time_id` (no new `target_*` column - notifications.md, #286 / #288). Blue-green: the
`Notification::$type` enum column means an old worker hydrating a new type's row would throw; the old
`GetNotifications` has no branch for them, and the writers write only for receivers with the flag on (admins while
dark) - the phase 3 reasoning, accepted.

### Deploy and migration risk

Additive only: one new table, four boolean columns with constant defaults, no backfill, no data rewrite. The FKs from
`result_comment` change nothing on an insert into `puzzle_solving_time`.

**Blue-green order:** the migration runs before the new code serves (the usual order here) - `GetPlayerProfile`
selects the two new `player` columns on every page. `ALTER TABLE player ADD COLUMN … DEFAULT false NOT NULL` takes a
brief ACCESS EXCLUSIVE lock; the migration wraps it in `SET LOCAL lock_timeout = '5s'` … `DEFAULT` (the project's
practice, `Version20261205083109`), so a long transaction on `player` makes the deploy retry instead of queueing every
request behind it.

## Write path

| Message | Handler | Notes |
|---|---|---|
| `AddResultComment(commentId, playerId, timeId, ?parentId, text)` | `AddResultCommentHandler` | `SerializedByLock` (`result-social:<timeId>`); re-checks the gate (`GetReactableResult` for the author + `commentable` + not muted + parent valid); writes the row; calls `CommentNotifications::commented()` |
| `EditResultComment(commentId, playerId, text)` | `EditResultCommentHandler` | author + window + comments still shown for them; `ResultComment::edit()` |
| `DeleteResultComment(commentId, playerId)` | `DeleteResultCommentHandler` | author (always - also opted out, from "Your comments") or registered owner (also while the thread is closed for needs-verification); soft delete (`deleted_at`, `deleted_by`) |
| `PruneDeletedResultComments` | `PruneDeletedResultCommentsHandler` | the daily cron: erase the text of comments deleted > 30 days ago; remove those without live replies (genuine bulk - a set-based statement, commented) |
| `RemoveResultCommentByModerators(commentId, adminId, ?reportId)` | `RemoveResultCommentByModeratorsHandler` | admins; soft delete with `deleted_by = moderator` (the 30-day retention applies); `ModerationActionType::ResultCommentRemoved` on the author's history; the report stays pending (Remove photo precedent) |
| - | `CommentNotifications` (service) | receivers for both types, settings, blocks, opt-outs, create or `happenedAgain()` |
| `EditFeaturesOptions` (changed) | `EditFeaturesOptionsHandler` | two new nullable bools (`commentsOptedOut`, `reactionsOptedOut`): `null` = not shown, keep; switching one back on marks that type's unread rows read (`NotificationRepository` bulk method) |
| `EditMessagingSettings` (changed) | `EditMessagingSettingsHandler` | two new nullable bools (`notifyComments`, `notifyCommentReplies`) |
| `ReportContent` (changed) | `ReportContentHandler` | new `ReportedContentType::ResultComment`: the reporter must be shown the comment (the thread predicate for the reporter, checked before the form renders - the gallery precedent - and again in the handler); snapshot = author, result, puzzle, the comment text, parent text for a reply; reported player = the author |
| `BlockUser` via `block_by_content` (changed) | - | type `result_comment`: the author, found by the comment id, only when the reporter's rule passes |

Muted / limited / not commentable all end before anything is written. The add-result handlers are untouched.

## Read model and endpoints

Queries (`src/Query`, each statement carries its read-side fragments):
- `GetResultComments::thread(timeId, ?viewerId, ?beforeId)`: one statement - the top-level page (newest 20 by
  `created_at DESC` then reversed), each with its newest 3 replies (`LATERAL`) and its reply count, the authors
  (`PrivateProfileAccess::sqlIsPrivate('a')` → masked rows carry no id, name, code or avatar), the predicate rules 1-4,
  `edited_at`, `deleted_at`. `HiddenPlayers::sqlExclude()` inside the CTE (rule: filter inside the counted set).
- `GetResultComments::replies(commentId, ?viewerId, offset)`: "Show N more replies".
- `GetResultComments::summariesFor(list<timeId>, ?viewerId)`: one grouped statement per page of finish cards / per
  result detail - the visible count per result (the viewer's thread predicate) and whether the result takes new
  comments for the viewer. No preview columns in v1 (D-feed-entry); the preview, when it comes, is one `LATERAL …
  LIMIT 1` more in this statement.
- `GetResultComments::mine(playerId, offset)`: "Your comments" (own rows, deleted ones within 30 days marked).
- `GetReactableResult::forViewer()` (extended - see above).
- `GetExportableComments::ofPlayer(playerId)`: the data download.
- `GetNotifications`: two new arms in the solving-time branch + `socialRowsShown()` (renamed in spirit: the social
  rows' one fragment) for `ResultComments` / `ResultCommentReplies` and the reactions opt-out; `PlayerNotification`
  gains `commentCount`, `commentNamedPlayer…`, `commentText`, `commentOwnerName…` (replies).

Endpoints (single-action controllers in `src/Controller/ResultComments/`, localized paths under the result's
`/en/result/{timeId}` family, `X-Robots-Tag: noindex` on every one, `private, no-store`, 404 while
`CommentsVisibility::forViewer()` is false - **except** `result_comments_mine` and the author's own
`result_comments_delete`, which need only `CommentsFeature::isVisible()` (D-own-earlier); own stateless CSRF id `result_comments` in `config/packages/csrf.php`):

| Route | Method | Answer |
|---|---|---|
| `result_comments_thread` | GET `?before=` | the `Turbo-Frame` fragment for "Show earlier"; a full page (no-JS link, and the apps' pushed-page fallback of D-prototype) with an in-flow composer |
| `result_comments_replies` | GET `?offset=` | "Show N more replies" frame |
| `result_comments_add` | POST `text`, `parent` | Turbo Stream (append + counts + clear the composer + the hidden status text) with the stream `Accept`; otherwise **303** back to the page's `#comments-<timeId>` (`ReturnUrl`); invalid → **422** re-render of the composer with the error (a full-page form POST never answers 200 - CLAUDE.md Turbo rules) |
| `result_comments_edit` | GET (form) / POST `text` | the inline form / stream replacing the comment; 303 / 422 as above |
| `result_comments_delete` | POST | stream removing (or tombstoning) the comment + counts; 303 without the stream header |
| `result_comments_counts` | GET `?ids=` (≤ 30) | JSON counts for ids that pass the gate for the viewer (others silently left out) - the held-block refresh; changes only the number in a reserved slot |
| `result_comments_mine` | GET `?offset=` | My data → Your comments (own comments only, D-own-earlier) |
| `admin_remove_result_comment` | POST | admin only (`/admin`), from the thread ⋯ and the report queue; 303 back |

- Forms inside the site modal set an explicit `action:` (CLAUDE.md); stream answers are gated on the
  `Turbo-Frame: modal-frame` header or the stream `Accept`, never on the format alone.
- **`ResultCommentsGateTest`** reads every `result_comments_*` route from the router (a new one fails until listed):
  404 with the flag off for a non-admin, 404 for an opted-out viewer (except `result_comments_mine` and the author's
  own delete), the guest rules.
- **Fresh state:** posting, editing and deleting answer streams into the same document (the thread and every
  `.rc-<timeId>` count on the page - the card under the modal included), so the page the player acted on is never
  stale. Comments by others arriving while a page is open: `result_comments_refresh_controller.js` (on every counted
  💬 entry) asks `result_comments_counts` on the phase 3 hooks - `msp:page-refreshed` / `msp:shown-again` in the apps,
  a Turbo restoration visit, `pageshow` with `persisted` - and writes the numbers into `.rc-entry-n-<time id>` in
  place, reserved count slot, no reflow; a 💬 that should appear or go away waits for the next full
  render (never a card that grows above the viewport). The result detail already has its `NativeSnapshotPolicy`
  refresh-when-shown. (With no native sheet there is no "sheet closed" moment to hook.)
- **SEO (checked, no impact - keep it in later phases):** the result detail stays `noindex, follow`; guests and
  crawlers get counts only, never comment text or names; the sign-in link is `rel="nofollow"`; every
  `result_comments_*` route is noindex; no JSON-LD and no links in comments.

## Read-side rules and canary tests

| Rule | How | Canary / guard |
|---|---|---|
| Blocked players never show | thread / summaries / replies: `HiddenPlayers` on authors (rule 3) + the owners' blocks shadow rule (rule 4); the gate uses the viewer's own blocks only; writers check `blockedEitherWay`; bell rows name only nameable commenters; push block check | `BlocklistCanaryTest`: blocker never sees the blocked author's comment (thread, count, bell); **the blocked side posting on the blocker's result gets the same answer as anyone and sees their comment, a third viewer and the owner do not**; a comment from before the block disappears for others and returns on unblock; a reply from a blocked player notifies nobody across the block. `BlocklistQueryCoverageTest`: the new statements |
| Private players masked | masked authors: "Hidden Puzzler", no id/code/name/avatar/link in the DOM, the JSON or the push; a private tracker's thread only for the people who may open the result; bell names only revealed commenters; no name ever stored by the composer (D-at-name) | `PrivateProfileCanaryTest` (grep the private player's id and code in the thread, the counts JSON, the bell row, the push body, the report form; a reply to a masked author's comment; a private tracker's thread for a not-allowed viewer: 404); `PrivateProfileQueryCoverageTest` |
| Times that need verification | not commentable, thread hidden for non-owners, no entry on cards (the feed never shows them anyway) | `SuspiciousTimeQueryCoverageTest` (new statements), handler tests |
| Tracker-less results | no thread, no entry (no owner to talk to, nobody to notify) | `TrackerlessTimeCanaryTest` gets the result detail of an imported result (no composer) |
| Secret puzzles | not commentable (`PuzzleSecrecy` in the gate) | handler + gate tests (the routes take a time id) |
| Drafts / unapproved events | **no new surface prints an event or competition name** (thread, bell rows, push, "Your comments") - if one ever does, `IsCompetitionPubliclyVisible` + `DraftCanaryTest` | stated in the rule file |
| Home's feed | the entry carries the time id and a count only (`.rc-<timeId>`, `data-rc-time`) - never a player id or a name | `HomeFeedCanaryTest` (a pair with a private member; a result whose only comment is by a private commenter and one by a blocked player: the count excludes the blocked one, no id anywhere) |
| Copy photos | none - comments have no pictures; avatars through the existing helpers | - |
| User text | auto-escape + `nl2br`; bell rows print translations with `raw`, so every name / puzzle / comment text is escaped by hand; report snapshot and e-mail auto-escaped + `nl2br` | `HtmlEscapingCanaryTest` (a `<script>` comment in the thread, the bell row, the push body, "Your comments", the report e-mail) |
| Members-only | none - comments are free for everybody (no `_benefits.html.twig` change) | - |
| Statement budgets | see below | `ResultCommentsQueryBudgetTest` + the existing budgets |

## Statement budget

Upper bounds; the flag-off numbers are today's exactly (pinned in the tests below, measured again in the build - the
phase 3 lesson: count the session's two statements, the layout's badges and transaction control).

| Page | Today | `FEED_COMMENTS` on (viewer not opted out) |
|---|---|---|
| Home, guest | ≤ 3 | ≤ 4 (+ summaries: counts only, cached 30 s per page of ids next to the guest rows - identical for every guest; usually 3) |
| Home, signed in (`HomeFeedActionsTest` 11 + reactions' counts) | ≤ 12 | ≤ 13 (+ summaries) |
| `hub_feed_page` first page | 8 | 9 |
| Result detail modal, guest | 3 | 4 (+ summaries of every attempt) |
| Result detail, signed in | today | today + 2 (summaries of every attempt; the opened attempt's thread) |
| `result_comments_thread` (frame / full page) | - | ≤ 5 (account, profile, gate, thread; the layout's two badges on a full page → ≤ 7) |
| `result_comments_add` POST | - | ≤ 22 incl. transaction control (account, profile, gate, re-check under the lock, rate checks are Redis, insert, receivers' players + blocks + settings, bell rows find/write per receiver type, the answer's summary) |
| `result_comments_counts` | - | ≤ 4 |
| Opt-outs | - | **0 extra** - the viewer's flags come with `PlayerProfile`; owners' flags inside the gate / counts statements; the bell's fragment reads `reader` once per row of those types |

New `ResultCommentsQueryBudgetTest`; `ResultSocialQueryBudgetTest` and `HomeFeedActionsTest` get the "comments on"
cases. **Plans on production sizes** (read-only `EXPLAIN`, `reference_production_access`, before the switch-on): the
summaries statement with 25 ids, the thread of a result with 200 comments, `socialRowsShown()` with the heaviest reader
(22k rows), the badge count (index-only scan check - the phase 3 TODO already asks for it).

## Caching

- Thread, signed-in summaries, counts, every POST: read live, `private, no-store`. The guest feed's 30-second row
  cache stays as it is; summaries are a separate statement, so cached rows never carry a viewer's comments. **Guest
  summaries** (counts only, the same for every guest) are cached 30 s per page of ids next to the guest rows (D-cost).
- `CommentsFeature`, `CommentsVisibility`, `ReactionsVisibility` hold no state (worker mode safe - no `ResetInterface`
  needed); `GetFeedSettings` is memoized per request already.
- The result detail keeps `Vary: Turbo-Frame`.

## Feature flag (`FEED_COMMENTS`, docs/features/feature_flags.md)

The entry to add (the `FEED_REACTIONS` shape):
- **Feature:** comments on results (thread on the result detail, the feed card's entry, "Your comments" under My data),
  the `ResultComments` / `ResultCommentReplies` notifications and pushes, their settings, the "Hide comments" opt-out
  switch, the `result_comment` report type (docs/features/home-feed/phase-4-comments.md). The "Caption" relabel of the
  owner's own field is **not** gated (labels only).
- **Flag:** env var `FEED_COMMENTS` → parameter `feedComments` (`config/services.php`, default `0` as an `env(...)`
  parameter - **no `.env` line**), bound as `$feedComments` → `CommentsFeature`; `CommentsVisibility` on top (opt-out).
  Twig `comments_shown()`.
- **Independent of `FEED_REACTIONS`:** either can be on alone. The applause opt-out ships with `FEED_REACTIONS`.
- **Default:** off. Every `result_comments_*` route 404s to everybody but admins (`ResultCommentsGateTest`); no entry,
  no thread, no new notification, no new setting.
- **Not gated:** nothing writes on its own - comments only come from people who see the composer (admins while dark).
- **Switch on:** Jan, after trying it as admin on production (web, iOS, Android) **and after approving the privacy
  policy lines and after they are live** (the D-legal precedent) **and not while an iOS App Review runs**
  (mobile-apps/README.md submission day: nothing new that shows players' content to others is switched on while the
  review runs - iOS 1.0 goes in before Christmas). Kill switch: `0` (rows stay; list and badge drop
  the two types at once through the shared fragment - no data write needed).
- **Remove when:** a few weeks after on for everybody, together with `FEED_REACTIONS` if both are on; then the flags
  go and only `CommentsVisibility` / `ReactionsVisibility` (the opt-outs) stay.

## Code: add, change

### Add
- `src/Entity/ResultComment.php`, `src/Repository/ResultCommentRepository.php` (plain readonly, `persist` only,
  `delete()`).
- `src/Value/ResultCommentText.php` (normalise + length), `src/Value/ResultCommentDeletedBy.php`.
- `src/Message/{AddResultComment,EditResultComment,DeleteResultComment,RemoveResultCommentByModerators}.php` + handlers.
- `src/Services/ResultSocial/{CommentsFeature,CommentsVisibility,ReactionsVisibility,CommentNotifications}.php`.
- `src/Query/{GetResultComments,GetExportableComments}.php`; `src/Results/ResultSocial/{ResultCommentView,CommentThread,CommentSummary,CommentAuthor}.php`.
- `src/Controller/ResultComments/*` (seven controllers above, "Your comments" included) +
  `src/Controller/Admin/RemoveResultCommentController.php`; `src/ConsoleCommands/PruneDeletedResultCommentsConsoleCommand.php`
  (dispatches `PruneDeletedResultComments`).
- `src/Exceptions/ResultNotCommentable.php` (404, `WithHttpStatus`), `ResultCommentNotEditable.php`.
- `src/Twig/ResultCommentsTwigExtension.php` (`comments_shown()`, `reactions_shown()`, `result_comment_feed_summaries(cards)`).
- `templates/result_comments/`: `_feed_entry.html.twig`, `_thread.html.twig`, `_comment.html.twig`,
  `_composer.html.twig`, `_replies.html.twig`, `_menu_sheet.html.twig` (phones / apps ⋯), `thread.html.twig` (full
  page), `mine.html.twig` ("Your comments"), `_add.stream.html.twig`, `_edit.stream.html.twig`,
  `_delete.stream.html.twig`; `notifications/` rows for the two types.
- `assets/controllers/result_comments_controller.js` (auto-grow, counter, Ctrl/Cmd+Enter on desktop, disable while
  posting, one request at a time per composer, draft in `sessionStorage`, refresh hooks, scroll-before-show for
  `?focus=` / `?comment=`, the position keeping of "Show earlier", the ⋯ sheet); `assets/styles/_result-comments.scss`.
- Migration (diff), `config/packages/rate_limiter.php` (the limiters above), `config/packages/csrf.php`
  (`result_comments`), `config/services.php` (`feedComments`).
- Tests (below).

### Change
- `Player` (+2 columns, 2 methods), `PlayerProfile` + `GetPlayerProfile` (select the two flags), `FeedSettings`
  (+2 columns, methods).
- `FeaturesOptionsFormType` / `FeaturesOptionsFormData` / `EditFeaturesOptions` + handler (two switches, `null` = keep);
  `MessagingSettingsFormType` / data / `EditMessagingSettings` + handler (two switches); `EditProfileController`
  (`show_comments`, `show_reactions_opt_out` options; reads only while shown); `templates/edit-profile.html.twig`.
- `PushCategory` (`Comments`, `enabledByDefault` on, tab `home`, `ofNotificationType` for both types, a
  `shownFor(reactionsShown, commentsShown)` replacing `isReactionsCategory()`), `PushNotificationSettingsController`,
  `PushComposer` (two types), `PushOnNotificationCreated` (named commenter, limiters), `NotificationType` (+2).
- `GetNotifications` (two arms + the shared fragment), `PlayerNotification`, `templates/notifications/_event.html.twig`.
- `GetReactableResult` / `ReactableResult` (commentable; the owners' opt-outs too until 2026-12-10) and its comparison
  test.
- `GetResultReactions::countsFor()` + `ReactionCounts` (`ownersAccept` until 2026-12-10, removed with D-optout-reach),
  `GetResultReactions::applauders()` callers.
- `ReactionNotifications` (`ReactionsVisibility::forReceiver()`), `ReactToResultController`, `ResultReactionsController`,
  `ResultReactionCountsController` (opt-outs), `ResultSocialTwigExtension` (counts still run on the flag for Share).
- `templates/home_feed/cards/finish.html.twig` (reactions row on `reactions_shown()`, toggle only while owners accept;
  include `result_comments/_feed_entry.html.twig` in the footer, `.has-comments`), `templates/home_feed/_cards.html.twig`
  (summaries once per page).
- `templates/puzzle_result/_body.html.twig` (reactions on `reactions_shown()`, toggle only while owners accept; Share
  out of the row's `if`; the thread after the attempt list; "💬 N" on the others), `PuzzleResultDetailController`
  (summaries + thread while shown, `?focus=` / `?comment=`).
- Caption relabel (D-caption): the label keys of the add / edit result forms, the result detail, the collection filter
  and the Report link under the caption - **label strings only**, 6 locales; `private_profile_help` (6 locales,
  D-private-commenters).
- `docs/features/mobile-apps/README.md` UGC [1.2] and the review notes: "Report on … result captions and comments",
  owner delete, admin remove, block, the terms' zero-tolerance clause covers comments; the submission-day rule names
  `FEED_COMMENTS`.
- `NativePathConfiguration`: **no change** (no native comments sheet - D-one-surface). Only if the D-prototype
  fallback is taken does `result_comments_thread` become a pushed page there (default context, no modal).
- `ReportedContentType` (+`ResultComment`), `ReportContentController` (route regex, reasons without "Inappropriate
  picture"), `ReportContentHandler` (snapshot, visibility), `GetContentReports` / admin section (the comment as it is
  now + "Remove comment"), `ModerationActionType` (+`ResultCommentRemoved`), `block_by_content` (+type).
- `PuzzleLibraryExportBuilder` (new section `comments`: puzzle, the result's date, own text, created / edited, reply or
  not - never another player's id or text), `docs/features/data-export.md`.
- Docs: this file's "As built", README, `.claude/rules/features/home-feed.md` (paths: `src/**/ResultComments/**`,
  `src/**/*ResultComment*`, `src/**/*CommentsFeature*`, `src/**/*Visibility.php` under ResultSocial is already covered,
  `templates/result_comments/**`, `assets/**/result_comments*`, `assets/styles/_result-comments.scss`,
  `tests/**/ResultComments/**`), `docs/features/opt-out.md` (two sections), `notifications.md`, `content-reports.md`,
  `player-blocklist.md` (the shadow rule), `feature_flags.md`, `docs/features/mobile-apps/push-notifications.md`
  (category), `docs/TODO.md` (tick "Revisit with phase 4", add this phase's loose ends).

## Translations (all 6: en, cs, de, es, fr, ja - none may fall back to English)

New key families (en written first, then cs, de, es, fr, ja in the same commit; `missing-translations` skill to check):
- `result_comments.*`: heading "Comments", count label (ICU plural), "Add a comment…", Post, Reply, "Replying to %name%",
  Cancel, Edit, Save, Delete, Remove (the native confirm buttons too), "Delete this comment?", "Remove this comment?",
  "edited", "Comment deleted", "Hidden comment", "Comments are turned off", "Comments on the finish of %date% (%count%)",
  the private composer line, "Show earlier comments (%count%)", "Show %count% more replies" (ICU), "Sign in to read and
  write comments", "You can't comment right now.", the 429 text, validation (empty, too long with `%max%`), the hidden
  status "Comment posted", the error toast "That didn't work - try again", aria label "Comments, %count%", "Your
  comments" page strings. A masked author reuses `secret_puzzler_name` ("Hidden Puzzler") - no new word.
- `notifications.comments.*` (owner: named / named + others (ICU) / nobody nameable) and `notifications.comment_replies.*`
  (the owner named / masked).
- `native_app.push.categories.comments.{label,help}`, `native_app.push.comment_body*`.
- `edit_profile.notify_comments`, `edit_profile.notify_comment_replies` (+ help), `comments_opt_out.{label,help}`,
  `reactions_opt_out.{label,help}` (the help names pairs/teams and points to Messaging & notifications).
- Caption relabel (existing keys, new text): the add / edit form label, the result detail, the filter "With a caption",
  "Report caption"; `private_profile_help`.
- `content_report.action.result_comment`, `content_report.type.result_comment`, admin queue strings,
  `moderation.action.result_comment_removed`, `blocklist.block_by_content.result_comment`.
- `privacy_policy` lines: **drafted only** (below, en here; the other five in the PR body), not added to the catalogues.

Words: neutral ("comment", "reply"), never race-first; "your finish of %puzzle%" as in phase 3 (relax solves have no
time); never "suspicious" (`.claude/rules/translations.md`). Plurals render for 0/1/2/5/21 in every locale (a test).

### Privacy policy lines (D-legal - drafted; live since 2026-12-10)

- **en** (for `privacy_policy.content_v2`, section 23 next to "Applause and sharing your results"): Comments. When you
  comment on a result, we store your comment with that result, your account and the time, and the time of any edit.
  Anyone signed in who can see the result can read its comments; your name is shown with your comment only if your
  profile is public or you have let them see it - otherwise it shows as "Hidden Puzzler". [For Jan: the shadow rule is
  left out on purpose - saying "a comment on the result of a player who has blocked you is shown to you only" would tell
  the blocked side how to find out; "we do not show comments to players who blocked their author" is the neutral form
  if a line is wanted.] The result's owner can delete comments on their result,
  and we can remove comments that break the rules. The owner of the result and the people you reply to get a
  notification, which you can switch off; a notification can show the start of the comment. You can edit a comment for
  15 minutes and delete it at any time; others stop seeing a deleted comment at once, and we keep its text for 30 days
  only so that we can deal with reports of abuse, then erase it. Your comments are part of your data download and are
  deleted with your account at once. You can hide comments and applause completely in your settings: you then see
  none, get no notifications about them, and nobody can comment on or applaud your results - also results you share
  with others; what others gave before stays visible to them; nothing is deleted.
- cs, de, es, fr, ja: drafted in the build, in the PR body, for Jan's approval (the phase 3 precedent).
- **Superseded 2026-12-10:** the live text differs - see [Follow-ups after the merge](#follow-ups-after-the-merge-2026-12-10).

## Tests to add

- `ResultCommentsGateTest` (router-driven: every `result_comments_*` route - flag off non-admin 404, admin 200, opted-out
  viewer 404 (except `result_comments_mine` and the author's delete), guest rules).
- `ResultCommentsTest` (handlers end to end): add / reply (parent must be top-level of the same result) / edit inside and
  after the window / delete by author (also while opted out), by an owner, by a stranger (404) / soft delete hidden at
  once, kept for admins, erased by the prune after 30 days (row removed without replies, tombstone with) / muted player
  refused / rate limits (the owner's higher per-result limit) / not commentable: needs verification, unfinished, relay,
  tracker-less, secret, opted-out owner, pair with one opted-out member / **a private tracker's result: an allowed viewer
  may comment, a stranger 404** / **a pair A (private) + B (public), logged by A and logged by B: the same answer for
  the same viewer** / commenter opted out / account deletion keeps replies as top level / a result marked as needing
  verification later hides the thread for non-owners / the reply chip never lands in `content`.
- `CommentNotificationsTest`: one row per receiver and result, reopened per comment; reply receivers (parent author +
  earlier repliers, minus the replier and minus only the owners who receive the `ResultComments` row - an owner with
  "Comments on my results" off and replies on gets the reply row); the switches; opt-outs (no row; existing rows gone
  from list and badge); blocks either way (no row, no reopen); a shadowed comment notifies nobody; the flag per
  receiver; the reply link is `?comment=<id>`.
- **Opt-out per path** (`CommentsOptOutTest`, `ReactionsOptOutTest`): hidden UI on the feed card, the result detail,
  the counts endpoint, the who list, the settings page and the push page (each asserts the markup is absent);
  no notification written and existing rows hidden; **since 2026-12-10: an opted-out owner's result still takes
  comments and applause from others, the owner sees none and gets no row, a pair's other member is told**;
  the story Share and "faster" untouched by the applause switch; switching back restores counts, rows and threads and
  leaves the old rows of that type read (D-switch-on-read); "Your comments" still reachable while opted out.
- `GetResultCommentsTest`: the predicate rules 1-4 on every viewer kind (guest, owner, stranger, blocker, blocked author,
  allowed / not allowed viewer of a private tracker, revealed / not revealed to a private author, admin); counts equal
  the list; masked rows carry no id.
- `GetReactableResult` comparison test: the new fields for the five viewer kinds.
- Canaries: `BlocklistCanaryTest` (the cases in the read-side table; a reply under a blocked author's comment shows
  "Hidden comment" with no name or id), `PrivateProfileCanaryTest` (a masked author in the thread, the counts JSON, the
  bell row, the push body, the report form, "Your comments" of another player never; **a reply to a masked author's
  comment written by a viewer who may see them, read by one who may not - no name, code or id**),
  `HtmlEscapingCanaryTest`, `HomeFeedCanaryTest`, `TrackerlessTimeCanaryTest` + `BlocklistQueryCoverageTest`,
  `PrivateProfileQueryCoverageTest`, `SuspiciousTimeQueryCoverageTest` entries.
- `ResultCommentsQueryBudgetTest` + the new cases in `ResultSocialQueryBudgetTest` / `HomeFeedActionsTest`, **including
  comments on with reactions off (flag) and with the viewer's applause opted out** (the footer combinations of the feed
  entry), and the guest summaries cache hit.
- `PushComposerTest` (both types, named / masked / nobody, every locale), `PushNotificationsTest` (the category hidden
  keeps its value; hidden while opted out), push limiter tests.
- `ReportContentControllerTest` / handler test for `result_comment` (visibility before GET, snapshot, shadowed comment
  not reportable by others - they cannot see it), `ModerationDashboardControllerTest` (the section renders, Remove; a
  reported player's comments of the last 30 days, deleted ones marked).
- `EditFeaturesOptionsHandlerTest`, `EditMessagingSettingsHandlerTest` (null = keep).
- Export test (the `comments` section has no foreign id or text); "Your comments" test (own rows only).
- `NativePathConfigurationTest` unchanged (no new native route) - it stays green as a guard that nothing was added.
- The add-result form after the caption relabel: the existing add / edit form tests stay green unchanged (labels only),
  plus a browser walk of the add form in the build.
- ICU plural test for the new plural keys (0/1/2/5/21 × 6 locales).

## Build order (inside the phase)

0. **Measure** (read-only, production): comments do not exist yet - measure what they ride on: `EXPLAIN` of the
   extended `GetReactableResult` and the reactions counts with the owners' opt-out join on 25 ids; the badge count with
   the extra fragment arm. Record in "As built".
1. Data: entity, columns, migration (diff against `sp_hf4_test_migdiff`, `lock_timeout` around the `player` columns),
   value objects.
2. The decision services + the opt-out switches + every reactions call site in the table (smallest, ships the applause
   opt-out on its own, on the narrow reading of D-optout-reach) + their tests. The PR asks Jan the D-optout-reach
   question at the top; the applause opt-out reaches only the sandbox and admins until he answers.
3. The gate extension, the write path, rate limits, soft delete + prune, the thread / summaries queries + their
   predicate tests.
4. Result detail thread (web), then the feed entry (count only), then the caption relabel; **render at 320 / 390 px in
   all 6 locales and 1280 px before going on** (iframe wrapper, `sips -c H 390`; app user agents for iOS / Android; the
   Android UA at 320 px with 999 counts; the footer combinations; the composer and the long strings listed under
   Accessibility). Renders of the deferred preview line in both orders for the PR.
5. **The prototype gate (D-prototype)** on the iOS simulator and the Android emulator - the in-flow composer in the web
   modal, the pushed detail and iOS Safari; write the result into Risks and "As built"; only then the apps' polish
   (scroll before show, the ⋯ sheet with Android Back, ConfirmHints attributes, haptics). If it fails, take the named
   fallback and say so in the PR.
6. Notifications + push + settings.
7. Report / block / admin remove; "Your comments"; data download.
8. Canaries, budgets, translations (6 locales), docs (opt-out.md, content-reports.md, mobile-apps/README.md UGC,
   notifications.md, player-blocklist.md, feature_flags.md, push-notifications.md, TODO.md), privacy drafts in the PR body.

## Rollout

- Merge dark (`FEED_COMMENTS=0`): admins only. The applause opt-out is live wherever `FEED_REACTIONS` is (today the
  sandbox and admins on production) - on the narrow reading until Jan answers D-optout-reach.
- Sandbox first (`FEED_COMMENTS=1` in lily.srv for sandbox only, the phase 3 path), Jan tries it there.
- Production: after Jan's walk as admin on web, iOS and Android **and** after the privacy lines are approved and live
  **and not while the iOS 1.0 App Review runs** - `FEED_COMMENTS` stays `0` on production until the review has passed
  (mobile-apps/README.md submission day). The UGC [1.2] checklist and the review notes gain comments (report, block,
  owner delete, admin remove, the terms' zero-tolerance clause) before the switch.
- The daily prune of deleted comments goes into lily's crontab with the deploy (orchestrating session).
- **No app build needed** - every surface is web (no native sheet, no path-configuration change); the `comments`
  Android channel joins the batched app build (until then the default channel). If the D-prototype fallback is taken,
  it is still web only (a pushed page is the default context).
- Watch after a week: comments per day, reports per comment, deletes within 10 minutes of posting, opt-out counts
  (both switches), push opt-outs, the 429s.

## Risks

- **Keyboard with an in-flow composer in the apps' web modal** (D-prototype): iOS may pan the visual viewport under a
  fixed web modal while a field inside it is focused. Gate before step 5 with pass criteria; fallback = a pushed
  full page for writing in the apps. Result recorded here before step 5 continues. Android: `KeyboardFocus` brings a
  focused field into view (keyboard.md); the emulator check covers the web modal there too.
- **Moderation load**: free text is what the README warned about. Mitigations: plain text, no links, rate limits, report
  + owner delete + block, admin remove, the e-mail on every report, 30-day retention of deleted text. The numbers decide
  whether community moderators get the queue (D-moderators) and whether an account-standing rule is needed
  (D-standing).
- **Post-and-delete**: the push carries the text to the lock screen before a delete. Bounded by the 30-day retention
  (an admin can still read it after a player report) - accepted.
- **The shadow rule is invisible by design** - a blocked player may keep writing into a void. Accepted (the alternative
  tells them they are blocked); the rate limits bound it. **Known tell, accepted:** the author's own signed-in count
  includes their shadowed comment, so it is one higher than what a guest or a second account sees for the same result
  (the blocklist doc's "signed out or on a second account" limit, player-blocklist.md "What it cannot do").
- **Per-viewer counts** cost a predicate per comment row per page (blocks of owners, the viewer's hidden list) - fine at
  expected sizes; the `EXPLAIN`s before switch-on confirm.
- **Pair results and opt-outs**: one member's switch closes new comments for the pair (D-pairs) - may surprise the
  others; the help text says so.
- **Several masked commenters** in one thread all read "Hidden Puzzler" (D-private-commenters) - a conversation between
  two of them is hard to follow. Accepted for v1; masking can be relaxed later, a shown name cannot be taken back.
- **Visual overlap with the reactions redesign**: the entry is one partial + one SCSS block; the redesign may move it
  and decide the deferred preview line.

## Decisions

Decided 2026-12-09 in the decide step (business, design and platform reviews folded in). **For Jan** = built on the
safest reversible default and asked in the PR; everything else is decided. The planner's questions keep their numbers
(Q1-Q19); the reviewers' extra questions are named where they merge.

| Id | Question | Decision | Why |
|---|---|---|---|
| D-depth (Q1) | Thread depth | One level: a comment and its replies; a reply to a reply goes under the same top-level comment | The master plan and the proposal; what Instagram / Facebook do |
| D-at-name (Q1, review blocker; changed 2026-12-10) | The "@Name" prefix on a reply to a reply | Never stored as text; the "Replying to Anna ✕" chip is composer UI only. **Since 2026-12-10 (Jan's feedback):** the reply stores the replied reply's id (`reply_to_id`) and renders "▸ Anna" from that reply's view at read time | A stored name would carry a private player's name past `PrivateProfileAccess` and a blocked player's past `HiddenPlayers`; an id read through the thread's own rules cannot. One level stays (D-depth: deeper nesting leaves no text width at 320 px). `PrivateProfileCanaryTest` + `GetResultCommentsTest` pin it |
| D-wait-notice (2026-12-10) | A refused POST for a rate limit or a mute | A calm notice under the field (the shared `_notice.html.twig`, `inside`, hourglass), the field not red, no toast; the text says it is kept | Jan: the red toast over the composer "is not very nice" - waiting is no mistake in what was typed |
| D-private-results (Q2 + reviewer) | Do private players' results take comments? Pairs? | **Yes, from exactly the people who may open the result** (owners and the allow list); the thread is shown to those people only. Pairs/teams follow the members' visibility (the gate's rule), never who logged it - a test for both orders | Jan's approved proposal says "private profiles only for their allowed people"; the computed brief carries no user authority. The gate already does it (no extra `sqlPublicByOwnSetting` rule - simpler) |
| D-private-commenters (Q3 + reviewer) | How does a private player's comment show? | **Masked as "Hidden Puzzler"** (the site's word, `secret_puzzler_name`) to everyone not revealed by `PrivateProfileAccess`; no id/code/link/avatar in the DOM; a muted line in the composer tells the private player first; `private_profile_help` changes in 6 locales so comments join the anonymous side. Report / block by comment id. **For Jan** (privacy policy wording) | Masking can be relaxed later, a shown name cannot be taken back; one word for masked people across the site. Several masked commenters read alike - accepted |
| D-guests (Q4) | Guests | 💬 count only + "Sign in to read and write comments" (`rel=nofollow`); no text or names | Phase 3's D-q11 reasoning; nothing for crawlers to index |
| D-moderators (Q5) | Who removes besides owners | **Admins only in v1**; listed under "What changes against the master plan" as a deferral of the proposal's moderators' queue. **For Jan** (it departs from his approved proposal) | Community moderators are catalogue moderators; comment removal changes their role, guide and pledge - a decision for later with the report numbers |
| D-feed-entry (Q6 + reviewers) | Feed entry: count only or count + newest comment? 💬 on cards with none? | **💬 + count only, and only once a comment exists**; the footer in all four reactions / comments combinations specified; no preview line in v1 - deferred to the reactions redesign with renders of both orders for Jan | Jan's density rule (2026-12-09, explicit and later than the 12-08 proposal: "compact - users loved it because they immediately saw what is fresh") and "keep the feed part minimal"; removes the stale-preview, card-growth, name-overflow and two-free-texts problems; no icon on almost every card |
| D-pairs (Q7) | A pair/team where one registered member opted out | ~~No **new** comments / applause on that result for anybody~~ - **Jan 2026-12-10: open to everybody**; the opted-out member sees nothing and is not told, the other members are told as usual | Jan: the opt-out means the player does not see it and is not notified, never that others cannot comment or applaud |
| D-optout-reach (Q8, Q19 + reviewer) | What does an opt-out do to the player's own results? | **Jan 2026-12-10: nothing.** "It stays, if they opt out it just means they will not see it and not get notifications, does not mean others can not comment and applaud on their results." Hidden for the player everywhere, no bell row, no push; others comment and applaud as on any result. (Built first as "no new ones on their results, what was given stays read-only with 'Comments are turned off'" - removed with `sqlOwnersAccept()`, `OwnersOptOut` and the `*Accepted` fields.) | Jan's answer to the PR question; it also keeps opt-out.md's promise that an opt-out has no effect on other players |
| D-own-earlier (Q9 + review "authors cannot reach their words") | An opted-out player's earlier comments elsewhere; authors who cannot see a thread | Stay visible to others; **My data → "Your comments"** lists the player's own comments with Delete, whatever the opt-out or visibility says | Part of other people's conversations; a small own-data page means every author can always delete their words (opted out, owner private, a block) |
| D-limits (Q10 + nit) | Limits | 1,000 characters, 15-minute edit window, 10 per 10 min, 100 a day, 20 per result a day - **owners 60 on their own result** | Room for a real sentence; the owner thanking each commenter must not hit 429 |
| D-replies (Q11 + nit) | Reply notifications | Parent's author + earlier repliers of that sub-thread, own switch "Replies to my comments" (default on), one push category; owners excluded only when they actually receive the `ResultComments` row | Simple and quiet; the nit's case (owner with comments off, replies on) gets their reply |
| D-old-push (Q12) | Pushes for comments on old results | Yes, within the per-result and per-day push limits | A comment is a person talking to you, unlike applause |
| D-links (Q13) | Links in comments | Plain text, nothing turned into a link | Spam; revisit with report numbers |
| D-shadow (Q14) | The blocked side commenting on the blocker's result | Accepted with the normal answer, shown to its author only, notifies nobody | The phase 3 D-blocked shape; the blocked side must never be able to tell (player-blocklist.md); "cannot comment on each other's results" in effect |
| D-bell-text (Q15) | Comment text in the bell row and push | Yes, shortened (the chat push precedent); a private commenter is "A puzzler" | A count alone makes people open the app to learn nothing |
| D-order (Q16 + review scroll) | Thread order | Oldest first, newest 20 top-level rendered, "Show earlier comments" above with position kept by hand (anchor measured before, restored after); arriving via 💬 / a notification scrolls before the modal is shown | A conversation reads top down; no jumps (WebKit has no reliable `overflow-anchor`) |
| D-faster (Q17) | Does "Hide applause" stop "Someone was faster than you"? | No; its own switch; the story Share stays | It is not applause |
| D-legal (Q18 + retention) | Privacy policy lines | Drafted (en above, five locales in the PR), **not added**; `FEED_COMMENTS` on for everybody only after they are live. Includes the 30-day retention of deleted text and the "Hidden Puzzler" wording. **For Jan** | Legal needs Jan's OK (phase 3 precedent) |
| D-caption (reviewer) | One word for the owner's text vs others' comments | The owner's text is the **"Caption"** in every visible label (forms, detail, filter "With a caption", "Report caption"), 6 locales; the data field and add-form logic untouched; content-reports.md and the store UGC checklist updated. The one ungated web-visible change - top of the PR; `private_profile_help`'s comments half only while the flag is visible | Jan's own word ("the result is the post (gets a caption)"); "Comment" twice on one page with two Report links would confuse |
| D-unfinished (reviewer) | Do unfinished results take comments? | **No in v1** - a conscious choice, not an inherited one | They are not in the feed and take no applause; one gate for both features keeps v1 simple. Revisit if people ask for "almost there" encouragement |
| D-standing (reviewer) | Account standing against new-account spam | No extra rule in v1 | Rate limits, mute, report, block, owner delete, admin remove and retention cover it; numbers decide |
| D-retention (reviewer) | Keep deleted comments? | **Soft delete, text kept 30 days for admins only**, then erased by a daily prune; account deletion erases at once. Kept 2026-12-12 (Claude, Jan delegated; the line is in the live privacy policy) | Post-and-delete abuse would otherwise leave nothing to report or review; privacy-policy line (D-legal) |
| D-review (reviewer) | `FEED_COMMENTS` and the iOS 1.0 App Review | Stays `0` on production until the review has passed; UGC [1.2] checklist and review notes gain comments first | The submission-day rule in mobile-apps/README.md |
| D-one-surface (reviewers, two blockers + sheet questions) | Native comments sheet or composing in place? One container? Sheet detent? | **One surface: the result detail, written in place on every platform**; no native sheet, no detent question, no path-configuration change | Removes the stale-after-sheet blocker (posting streams into the same document), the pinned-composer contradiction, `?compose=1` without a keyboard, Report stacked on a sheet, the sheet's missing context. Fewer layers, platform-plain |
| D-prototype (review blocker) | Is the in-flow composer safe in WKWebView? | **Gate before build step 5**: simulator + emulator walk of three places with pass criteria; fallback = a pushed full page for writing in the apps; result written into Risks | Not proven yet; never claimed as verified |
| D-confirm (reviewer) | Delete confirm in the apps | iOS native alert with red "Delete" / "Remove" via `data-native-confirm-style` / `data-native-confirm-button` (`ConfirmHints`); Android and web keep the WebView / browser confirm | HIG destructive style on iOS; Material dialog look on Android already |
| D-menu (review) | ⋯ per surface | Desktop dropdown (Popper `fixed`); phones and apps a web action sheet owned by the thread, closed first by Android Back | `link-menu` is the long-press bridge, not an action menu; a dropdown inside `overflow: auto` clips |
| D-thread-place (review) | Where the thread sits on the detail | After the attempt list, headed with the attempt's date | Several attempts stay together; the thread is one block |
| D-deeplink (review) | Reply notifications' target | `?comment=<id>`: renders the window that contains it, scrolls before show, tints 1.5 s (none under reduced motion) | The reply may be behind "Show more replies" or "earlier comments" |
| D-turned-off (reviewer) | What visitors see when the owner opted out | ~~A quiet "Comments are turned off" line~~ - **removed 2026-12-10**: the thread is open as on any result (D-optout-reach) | Nothing is turned off any more |
| D-switch-on-read (nit) | Rows reappearing unread after switching back on | Switching on marks that type's unread rows read (one commented bulk update) | No weeks-old badge blip |
| D-toast (nit) | "Comment posted" toast | No visible toast; a hidden `role="status"`; visible toasts only for errors | The comment appearing is the feedback (Instagram, Threads) |
| D-a11y (nits) | Contrast, targets, indent, 320 px strings | Muted text `$gray-700`, colour on icons only; hit areas by padding / negative margins; reply indent ~36 px; short Post verbs per locale; every new string measured at 320 px in 6 locales | Jan's colour rule and compactness; WCAG 4.5:1 |
| D-haptic (nit) | Haptic on Android | `light` on both shells through the `haptic` bridge (registered on Android too) | Same feedback on both; Android uses the view's haptic, no permission |
| D-settings-pointer (nit) | Split settings | The opt-out help texts point to Messaging & notifications; labels "Hide applause" / "Hide comments" (the help names replies) | A player who cannot find the notification switches learns why |
| D-orphans (nit) | Replies of a deleted account | Become top-level (`SET NULL`) - accepted | No feed preview line in v1, so an orphan never stands alone on a card |
| D-cost (nit) | Bell badge and guest cost | Badge arm = cheap `EXISTS` over `(solving_time_id, created_at)`; guest counts cached 30 s per page of ids | Every signed-in page pays the badge; guest counts are the same for every guest |
| D-seo (nit) | SEO | No impact, stated in the doc (noindex detail and routes, no text for crawlers, nofollow sign-in, no JSON-LD, no links) | So later phases keep it |
| D-deploy (nit) | Blue-green order | Migration first; `SET LOCAL lock_timeout = '5s'` around the `player` columns | The project's practice (`Version20261205083109`) |
| D-unread (Jan 2026-12-10, built 2026-12-11) | "💬 5 (2 new)" until I open and read it | A primary "2 new" after the count for a **participant** of the thread (an owner or a commenter) only; new = shown to them, by others, after their read mark; read when the thread was **in view on the result detail** for 1 s (beacon), never by the feed; writing reads; the bell rows of the thread read with it - [Unread mark](#unread-mark-2026-12-11) | Jan's ask; a thread you are part of is a conversation, a stranger's thread is not - a mark for everyone would be noise. Reading = seeing the thread, not loading a feed page |

## As built (2026-12-09)

Draft PR #716, dark behind `FEED_COMMENTS` (admins only); the applause opt-out reaches wherever `FEED_REACTIONS` is on.

**Built as planned:** the data (`result_comment`, the two `player` opt-out columns under `lock_timeout`, the two
`feed_settings` switches; migration `Version20261209184242` from `doctrine:migrations:diff` against the scratch DB
`sp_hf4_test_migdiff`); the decision points (`CommentsFeature`, `CommentsVisibility`, `ReactionsVisibility`, the
shared `OwnersOptOut` SQL) asked by every applause and comments surface in the call-site table; the gate
(`GetReactableResult` + `ReactableResult::commentable / commentsAccepted / reactionsAccepted / closedForVerification`);
the write path (add / reply one level / edit 15 min / soft delete by author or owner / admin remove / daily prune) with
the rate limits; `ResultCommentRules` (thread rules 2-4, the shadow rule) used by the thread, the summaries, the reply's
parent check, report / block and both bell arms; the thread on the result detail (after the attempt list; other
attempts get "💬 N"), the feed card's 💬 entry (its own partial and SCSS block), the composer in-flow with the stream
answer re-rendering the whole thread and every count of the result on the page; the two notification types with their
bell rows, the push (`comments` category, 10-min per result / 20 a day limits, old results too), the switches in Edit
profile and the push page; Report (`result_comment`) and "Block this player" by comment id; the moderation dashboard's
Remove; "Your comments" (`/my-comments`, linked from Features options once the player wrote one); the data download's
`comments` section; translations in all six locales; tests: `ResultCommentsGateTest`, `ResultCommentsTest` (end to
end, "Show earlier" twice, edit refusal + Cancel, owner Delete on an imported result, private tracker allow list vs
stranger, report, block by comment, admin remove), `CommentNotificationsTest` (both switches, opted-out / blocked /
no-longer-allowed reply receivers, the shadow rule, the quote under its own author, null = keep), `CommentsOptOutTest`,
`ReactionsOptOutTest` (incl. taking applause back after the owner's opt-out), `ResultCommentsQueryBudgetTest`,
`CommentPluralsTest` (6 locales), the export row test and the Blocklist / PrivateProfile / HomeFeed / Trackerless /
HtmlEscaping canaries.

**Review fixes (PR #716 review, 2026-12-09):** "Show earlier" answers the frame that asked (the nested
`rc-earlier-<time>-<id>` too, `ResultCommentsThreadController::isEarlierFrame()`); an owner's "Hide applause" stops new
applause only - an earlier applauder keeps the toggle and takes theirs back (`canBeReactedToBy($player, on: false)`,
the react answer in `own` mode afterwards); the bell row / push read the newest comment **with its own author** (one
LATERAL; a masked author = the anonymous form / "A puzzler"), never a private player's words under a public name;
reply receivers and reply rows need the result open to them (`PrivateProfileAccess::sqlResultOpenTo()`, in
`CommentNotifications` and `socialRowsShown()`); counts refreshed from a cache (above); the owner's Delete on every
comment by `ReactableResult::isOwnedBy()`'s rule on the first render too (imported results); a refused edit answers a
stream replace of its own `rc-body-<id>` with the typed text and the message, Cancel reloads only that frame
(`?cancel=1`); the reply chip names the parent after a refused reply; the comment head is a `<div>` (a `<header>` with
the critical CSS's backdrop-filter was the fixed ⋯ menu's containing block - the menu opened off screen; the critical
CSS now blurs `header.sticky-top` only), name / time / "edited" wrap in `.rc-meta` beside the avatar column, text,
Reply, replies and the edit form share `$rc-indent`; Post / Save / Cancel reach 44 pt (48 dp in the apps) by an
invisible hit area. The footer findings (Edit over the date, two-digit counts against the stamp, the first icon off the
text edge) are settled by main's footer redesign (`1bd68b76d`, merged into this branch): no stamp in the footer any
more, the same 20 px between icons, the first icon on the text edge. Measured in headless Chrome: ⋯ menu 3 px under its
button at 320 / 390 px and in the web modal (was 354 px below).

**Rebased on the reactions redesign (main `6cf13d007`, "The post's footer"):** the feed's 💬 entry is no longer a
partial of its own - it fills phase 3's hook `result_social/_comments_entry.html.twig` inside the post footer: the
bubble + the count of what the viewer is shown (hidden at 0, reserved slot), on every finish post while comments are
shown (Jan's footer shows the bubble always - it replaces D-feed-entry's "only once a comment exists"); on the result
detail the opened attempt's bubble jumps to the thread, another attempt's opens its detail. The footer shows while
`FEED_REACTIONS` is visible (phase 3's rule), so the feed entry needs both flags; with `FEED_COMMENTS` off the bubble is
phase 3's (no count). The applause in the footer asks `reactions_shown()`; the viewer opted out of applause keeps the
footer (Share, edit, the stamp) without the applause control.

**Deviations (smaller v1, each reversible):**
- **No "Caption" relabel (D-caption) and no `private_profile_help` change.** The add / edit result forms label the
  owner's own text "Additional info" (`forms.comment`), not "Comment", so the two never share a word in the forms; the
  one ungated, web-visible change of the plan is left for Jan (PR question) - the add-result form is untouched.
- **The heading is "Comments N"**, not "Comments on the finish of 12 Dec (N)": the stream answer re-renders the block
  without the attempt list; the thread sits under the attempts of the opened result.
- **Every reply renders** (no "Show N more replies" frame): replies are one level and the thread is read whole (up to
  1,000 rows) in one statement; "Show earlier comments" (newest 20 top-level, a frame above) is built.
- **The ⋯ menu is a Bootstrap dropdown everywhere** (Popper `strategy: fixed`, so the modal body never clips it) - no
  web action sheet for phones / the apps, so Android Back closes the modal, not the menu first.
- **Arriving at the thread** (`?focus=comments`, `?comment=<id>`) scrolls when the block connects (`scrollIntoView`,
  no smooth scroll, the 1.5 s tint under no reduced motion) - not "before the modal is shown".
- **No unsent draft in `sessionStorage`, no compact "1.2k" counts, no guest summaries cache** (guests run the summaries
  statement - within the ≤ 4 budget), no moderation list of a reported player's last 30 days of comments.
- **Reply rows don't name the result's owner** ("… replied to your comment on a finish of %puzzle%") - no possessive
  in six grammars and nothing to mask.
- **A muted player** sees the composer; the POST answers 403 with "You can't comment right now." (the mute lives on
  `player`, not on the profile row every page reads).

- **No partial index on `deleted_at`** (the plan's prune index): the prune reads few rows; add a `custom_*` index if the
  table grows (database.md).
- **Docs:** `notifications.md`, `content-reports.md`, `player-blocklist.md`, `data-export.md`,
  `mobile-apps/push-notifications.md` updated; the mobile-apps UGC [1.2] notes are not - `docs/TODO.md`.
- **Planned tests not written** (written 2026-12-10 - see [Production EXPLAINs and the tests left out](#production-explains-and-the-tests-left-out-2026-12-10)): `GetResultCommentsTest` (the thread / summaries rules as a query
  test - covered end to end by the controller tests), the `GetReactableResult` comparison test against
  `GetPuzzleResultDetail`, a `ModerationDashboard` render with a reported comment (the admin remove itself is tested),
  `EditFeaturesOptionsHandlerTest` null = keep for the two opt-outs, the push limiters (`push_comments_*`) and the
  comment rate limits at their limit (the test config sets them out of reach).

**Browser walk (2026-12-09, headless Chrome at 390 px against the preview server, web UA):** opened the result detail in
the site modal at `?focus=comments` - the thread is in view; posted with the button and with Ctrl+Enter - the comment
appears, the field is cleared, the count under the modal (the feed card) moves 4 → 5 → 6; Reply sets the "Replying to
John Doe" chip, `parent` and the focus, the reply lands under its comment; ⋯ → Edit swaps the body for the form, Save
re-renders the thread; ⋯ → Delete asks "Delete this comment?" and the count drops. Not walked: the apps' WebViews.

**D-prototype (not run):** no simulator or emulator in this build. The in-flow composer is built (not the pushed-page
fallback); the gate goes to Jan's phone walk - nothing is recorded as passed. Risks: unchanged.

**Measured:** `ResultCommentsQueryBudgetTest` - Home guest ≤ 4, signed in ≤ 12 (11 + the summaries), a feed page with
comments and the viewer's applause opted out ≤ 9, the result detail modal guest ≤ 3 and signed in ≤ 8 (summaries +
thread), the comment POST ≤ 24 incl. transaction control, counts ≤ 4, the thread page ≤ 7. With `FEED_COMMENTS` off
every existing budget test passes unchanged. Production `EXPLAIN`s (step 0): done 2026-12-10, see [Production EXPLAINs and the tests left out](#production-explains-and-the-tests-left-out-2026-12-10).

## Follow-ups after the merge (2026-12-10)

Jan's decisions of 2026-12-10, straight to `main`:

1. **The opt-outs only hide and silence, for the player** ([D-optout-reach](#decisions), D-pairs, D-turned-off). Jan:
   "it stays, if they opt out it just means they will not see it and not get notifications, does not mean others can
   not comment and applaud on their results". Removed: `OwnersOptOut` and both `sqlOwnersAccept()`,
   `ReactableResult::$commentsAccepted / $reactionsAccepted` (and `canBeReactedToBy()`'s `$on` exception),
   `ReactionCounts::$ownersAccept`, `CommentSummary::$accepts` with their SQL columns, the 'own' mode for others on an
   opted-out owner's result, the "Comments are turned off" line (`result_comments.turned_off`, `.rc-closed`) in six
   locales. An opted-out owner's result - also a pair/team with one opted-out member - takes comments and applause as
   any result; `forReceiver()` in the writers keeps the opted-out player out of every bell row and push (pinned in
   `CommentsOptOutTest` / `ReactionsOptOutTest`: others write and applaud, the owner sees nothing and gets no row,
   switching back shows everything, the pair's other member is told and the opted-out one is not). The help texts
   (`comments_opt_out.help`, `reactions_opt_out.help`, six locales) now say "You won't see comments and won't get
   notified about them. Nothing is deleted." (applause alike). Kept as built: private commenters masked as "Hidden
   Puzzler"; comment removal by admins only (D-moderators).
2. **The privacy policy lines are live** (D-legal) in `privacy_policy.content_v2`, six locales, a section "Comments on
   results" after "Applause and sharing your results" (last updated 10 December 2026, pinned by
   `ContactControllerTest::commentLines()`): what a comment stores; signed-in players who can see the result read it,
   guests see the count; private commenters as "Hidden Puzzler"; never shown to a player who has blocked the author;
   edit 15 minutes; delete by the author, the result's owner or an admin; reporting; the 30-day text retention after a
   delete (legitimate interest); the notifications and their switches; the opt-out (hidden for you, no notifications,
   others can still comment - applause has its own switch); data download, deletion with the account or the result.
   The drafts below are superseded: they promised that "nobody can comment on or applaud your results" and used the
   informal address, the policy uses the formal one (cs, de, fr). `FEED_COMMENTS` stays `0` on production; Jan turned
   it on in the sandbox.

### On the profile (2026-12-10)

Jan: "on player profile i would add comments and applause here too" (phase-3-reactions-share.md "On the profile" has
the whole). The profile's Recent activity rows carry the post footer, so the 💬 + count of what the viewer is shown
(`result_comment_summaries()` - `summariesFor()`, one statement for the list) opens the result detail at its thread;
no bubble for a viewer who hid comments, phase 3's bubble while `FEED_COMMENTS` is off - the feed post's rule. Solved
puzzles shows the count only (comment icon + number, above 0, summed over the row's attempts) from
`GetResultComments::shownTotals()`: the same rules as `summariesFor()` (rule 1 through the one shared
`sqlThreadShown()`, rules 2-4 `ResultCommentRules`), grouped from `result_comment`, no id cap, results without a
comment the viewer is shown left out. A blocked author's comment is not counted for the blocker, a private author is a
number only (`BlocklistCanaryTest`, `PrivateProfileCanaryTest`).

Superseded 2026-12-11 (phase-3-reactions-share.md "Everywhere"): Solved puzzles - and the feed's group rows, the puzzle
page's leaderboards and the Times boards - carry the compact control instead, its 💬 count and "N new" from
`summariesFor(…, max: null)` (one statement per list, no id cap; the counts endpoint keeps `MAX_IDS`); `shownTotals()`
is gone. The global Recent activity page has the footer too.

### Production EXPLAINs and the tests left out (2026-12-10)

Build step 0, before the switch-on. Every new read statement of phase 4 and of phase 3's applause, captured from the
code (the statements as `GetResultComments`, `GetReactableResult`, `GetResultReactions` and `GetNotifications` build
them) and run as `EXPLAIN (ANALYZE, BUFFERS)` on production inside `BEGIN READ ONLY … ROLLBACK`, with the flags'
literals flipped to "on". Parameters: the feed's first page (the newest 25 `finish` rows of `feed_event`), a busy result
(the newest team result of five on the most-solved puzzle, 6,200 results), the heaviest bell reader (19,188 unread
notifications) and the only reader with `FasterThanYou` rows. `result_comment` and `result_reaction` were empty and
`user_block` held 4 rows, so the comment and applause parts are judged **by plan shape** (index, no seq scan of a big
table, one statement per page); re-run them after a week on. The captured SQL had no session, so it carries no
blocklist / allow-list fragments (`NOT IN` lists of a viewer's own ids - filters, no change of plan).

| Statement | Production | Verdict |
|---|---|---|
| `GetResultComments::summariesFor()` - feed page, 25 ids (also the counts endpoint) | 0.46 ms | OK: `puzzle_solving_time` and `puzzle` by primary key, one correlated count per id on `result_comment (solving_time_id)`; one statement per page, never per card |
| `GetResultComments::thread()` - the busy result | 0.08 ms | OK (shape): `result_comment (solving_time_id)`, ≤ 1,000 rows sorted, authors by primary key |
| `GetResultComments::shownTo()` (report, block, a reply's parent) | 0.02 ms | OK: primary key |
| `GetResultComments::mine()` - "Your comments", heavy reader | 0.04 ms | OK: `result_comment_player_created` backwards, LIMIT 31 |
| `GetResultComments::hasAnyOf()` | 0.03 ms | OK: InitPlan on `result_comment (player_id)` |
| `GetReactableResult::forViewer()` - 25 ids (the gate of both) | 0.52 ms | OK: primary keys, member JSON per row |
| `GetResultReactions::countsFor()` - 25 ids (the reactions row) | 0.17 ms | OK (shape): `result_reaction_unique` per id |
| `GetResultReactions::applauders()` + its empty-page count | 0.05 / 0.02 ms | OK (shape): `result_reaction_unique` |
| `GetNotifications::countUnreadForPlayer()` - the badge, heaviest reader | 0.73 ms, 62 buffers | OK: `custom_notification_unread`, stops at 100 - no longer index-only (100 heap reads), as expected |
| `GetNotifications::forPlayer()` - the bell page, `FasterThanYou` reader, flag off (today) | 4-11 ms (run-order noise); the fix removes a `Seq Scan on player` node of 2.1-2.3 ms | **Fixed**: see below |
| the same, flags on | 3.8-5.2 ms | OK after the fix; the comment / reaction LATERALs are one-time filtered by `notification.type` and index-backed |
| `GetNotifications::oneForPlayer()` - the push worker, heaviest reader | 4.6 ms (page CTE 0.09 ms, 4 buffers) | OK: the page CTE by `notification_pkey`, never the reader's 19k rows |
| `GetNotifications::forPlayer()` - heaviest reader | 43-46 ms | **Not phase 3/4**: without `socialRowsShown()` the page CTE costs the same 43 ms / 15.1k buffers (a top-N sort of all 19k rows through the `player_id` index) - `docs/TODO.md` "Index `(player_id, notified_at DESC)`" |
| `GetNotifications::getOldestUnreadNotifiedAtForPlayer()` - heaviest reader | 36 ms | Not called anywhere in `src` or `templates`; it reads every unread row, as before phase 3 |

**The fix (no index):** `socialRowsShown()` read the reader's own flags (`is_admin`, `reactions_opted_out`,
`comments_opted_out`) by an EXISTS correlated to `notification.player_id`. Postgres turns that into a **hashed SubPlan
- a seq scan of all of `player`** (843 buffers) whenever a reader has one row of those types: measured on the heaviest
reader with the comments check forced, 7.8 ms / 905 buffers against 0.1 ms / 65 bound; on the `FasterThanYou` reader's
page it was the live `is_admin` check (flag off). After the switch-on every reader with a single applause or comment row
would have paid it on every page's badge. The three checks now read `reader.id = :playerId` (every caller binds it and
picks that reader's rows only): one primary-key lookup in an InitPlan.

**Still shape-only, re-EXPLAIN after a week on:** the badge's "a reaction is still there" check is a hashed SubPlan
over all applause rows (`result_reaction_unique` on `kind`) - fine at a few thousand rows, worth a look when
`result_reaction` grows; the reply rows' "a sub-thread the reader is part of" reads `result_comment (player_id)` and
filters the result - fine while a player writes ≤ 100 comments a day. `result_comment` carries Doctrine's single-column
FK indexes next to `result_comment_time_created` / `result_comment_player_created` (same leading column, redundant;
left as they are).

**One gate fix:** `GetReactableResultAgreementTest` found the gate opening a result of a puzzle without a brand, which
the result detail 404s (`puzzle.manufacturer_id` is nullable; production has none); the gate now asks
`p.manufacturer_id IS NOT NULL` too.

**The tests the build left out, written:** `ResultCommentRateLimitsTest` (10 in 10 minutes → 429 with the text kept,
the daily limit across results, 2 per result vs the owner's larger limit, edits), `CommentPushLimitsTest` (one push per
result in 10 minutes shared by both comment types, another result pushes, 20 a day cut), both with in-memory limiters
(the test environment keeps the shared ones out of reach); `GetResultCommentsTest` (rules 2-4 for a guest, the
allow-listed owner, a blocker - tombstone, the blocked author, the shadowed author and an admin; masked rows carry no
id or code; count = list = summaries; rule 1 for a time that needs verification; `shownTo()`, `mine()`);
`GetReactableResultAgreementTest` (every time × every viewer of `ResultQueriesParityScenario`: the gate opens exactly
what `GetPuzzleResultDetail` opens; tracker, owners, commentable, closed for verification agree);
`ModerationDashboardControllerTest` (a reported comment listed with the reporter's copy, Remove from the card: soft
delete by the moderators + a history line naming the report); `EditFeaturesOptionsHandlerTest` (null keeps both
opt-outs, each switch moves alone).

### Unread mark (2026-12-11)

Jan: "it would be great to have like '(icon) 5 (2 unread)' when i commented something until i open it and read"
([D-unread](#decisions)).

- **What shows**: the comments entry (`result_social/_comments_entry.html.twig` - the feed's finish card, the result
  detail's attempts, the profile's Recent activity; also the detail's "💬 N" of another attempt without the footer)
  keeps "💬 5" and adds a small primary "2 new" (`.post-unread.rc-entry-unread-<time>`, always in the markup, hidden by
  `:empty`; `result_comments.unread`, 6 locales). Its accessible name = `result_comments.entry_label_unread`
  ("Comments, 5, 2 new"), the plain name kept in `data-rc-label`. Nothing at 0; no player id anywhere in it.
- **Whose**: a participant of the thread only - a registered owner of the result (tracker or pair/team member), or a
  player who wrote a comment on it (live or deleted). Everybody else, guests and anyone who hid comments: never.
- **What is new**: of the comments the viewer is shown (`ResultCommentRules`, the same set as the count - so a blocked
  author's, a deleted or a shadowed comment is never new), those not by the viewer, created after the read mark. The
  read mark = `GREATEST(result_comment_read.read_at, the viewer's own newest comment)`: no mark = an owner has read
  nothing, a commenter has read up to their own newest comment (writing is reading - also for comments written before
  this table). Strict `created_at > mark` (whole seconds).
- **Storage**: `result_comment_read` (`ResultCommentRead`: uuid7 id, player FK cascade, solving_time FK cascade,
  `read_at`; unique `(player_id, solving_time_id)` - what the summaries' join reads; `Version20261211005332`, generated
  against a scratch database; Doctrine's own `(player_id)` index stays, redundant beside the unique key but on a small
  table). Only ever forward (`ResultCommentRead::readUpTo()`).
- **Query cost**: no new statement on any page. `GetResultComments::summariesFor()` - the feed's
  `result_comment_feed_summaries()`, the detail's summaries, the lists' `result_social_for()`, the
  counts endpoint and every stream answer - for a signed-in viewer joins the mark by its unique key, reads the viewer's own
  newest comment on the result (`MAX … FILTER (WHERE player_id = viewer)` over the result's comments - a plain `WHERE`
  let Postgres walk all of the viewer's comments backwards by `result_comment_player_created`, one walk per result),
  and counts shown + unread in ONE LATERAL pass over the result's comments (`COUNT … FILTER`). A guest's statement is
  the old one with `0 AS unread_count`. Page budgets unchanged (`ResultCommentsQueryBudgetTest`, `HomeFeedActionsTest`,
  `ProfileSocialTest`). EXPLAIN (ANALYZE) 2026-12-11 on the worktree's test database inside a rolled-back transaction
  with 200k synthetic marks, 100k comments and 5,000 comments of the viewer: the mark by `result_comment_read_unique`,
  both comment reads by the `solving_time_id` index - the dev database has no such table (it is never migrated by
  agents), so production's plan is to be checked with the deploy.
- **When it becomes read**: the thread on the result detail (page or site modal) carries the beacon only while the
  server says something is new (`data-result-comments-seen-url-value` + token): `result_comments_controller.js` watches
  it (IntersectionObserver, threshold 0), after 1 s in view POSTs `result_comments_seen`
  (`/{_locale}/result/{timeId}/comments/seen`, stateless CSRF `result_comments`; 404 for a guest, flag off or a viewer
  who hid comments; otherwise always an empty 204 `private, no-store`, also for an unknown / unopenable result or a
  non-participant, where nothing is written) → `MarkResultCommentsRead` (`SerializedByLock` on the result's
  `result-social:` key, like `AddResultComment`, so the beacon and the player's own comment never both insert the row)
  → the mark to now + the viewer's `ResultComments` / `ResultCommentReplies` bell rows of that result read
  (`Notification::readBy()`, a read row keeps its read time) - the bell and the mark agree. On the 204 the script
  empties every `.rc-entry-unread-<time>` on the page (the feed card under the modal too) and puts the entries' names
  back, and the thread drops its beacon (sent once - a copy of the page kept for Back never sends again). A tab in the
  background waits until it is shown again. The feed never marks anything read.
- **Writing** (`AddResultCommentHandler`) moves the author's mark to now; the comment POST's stream answer updates every
  `.rc-entry-unread-<time>` too (comment POST 22 → 24 statements: the mark's find + write). A thread rendered without
  anything new clears stale marks on the page by itself (`seenUrlValueChanged('')`).
- **Fresh state**: `result_comments_counts` answers `unread` (ready text, '' = none) and `labels` (the entries' whole
  names) beside `counts`; `result_comments_refresh_controller.js` writes them in place - the apps' Back from the detail
  shows the feed card read.
- **Guards**: `ResultCommentsUnreadTest` (owner "2 new" → beacon → 0 + bell read → a later comment by another = "1 new";
  writing reads, a reply is new to the commenter; a non-participant never, the beacon writes nothing for them; a
  shadowed comment never new; a bad token writes nothing; guest 404), `GetResultCommentsTest` (unread per viewer kind:
  owner with and without a mark, commenter without a mark incl. a deleted own comment, a blocker, the shadowed author,
  the newest author, a non-participant with a stray mark, guest), `ResultCommentsGateTest` (the route listed),
  `ResultCommentsQueryBudgetTest` (beacon ≤ 11), `ProfileSocialTest`, `CommentPluralsTest`, `BlocklistCanaryTest` (a
  blocked author's later comment is not new to the blocker), `PrivateProfileCanaryTest` (a private author's comment is
  "1 new" as a number only), `ResultCommentsUnreadScriptTest` (jsdom, the real Stimulus: sent once after a second in
  view, only threads in view, cleared page-wide with the names put back on a 2xx, kept on a failure, a reconnected copy
  sends nothing, a thread without the beacon clears its marks).
- **Open** (docs/TODO.md): production EXPLAIN after the deploy; a browser / apps walk (320 px, 6 locales); the mark is
  "now", so a comment arriving between the render and the beacon, or behind "Show earlier", is read unseen (the spec).

### Privacy policy lines (drafted 2026-12-09 - superseded by the live text, see Follow-ups)

- **en** - see [Privacy policy lines](#privacy-policy-lines-d-legal---drafted-live-since-2026-12-10) above.
- **cs** - Komentáře. Když okomentuješ výsledek, uložíme tvůj komentář k tomuto výsledku spolu s tvým účtem a časem,
  případně i čas úpravy. Komentáře k výsledku si může přečíst každý přihlášený, kdo daný výsledek vidí; tvé jméno se u
  komentáře zobrazí, jen pokud máš veřejný profil nebo jsi jim dovolil(a) tě vidět - jinak se zobrazí jako „Utajený
  Puzzler". Majitel výsledku může komentáře u svého výsledku mazat a my můžeme odstranit komentáře, které porušují
  pravidla. Majitel výsledku a lidé, kterým odpovídáš, dostanou upozornění, které si mohou vypnout; upozornění může
  ukázat začátek komentáře. Komentář můžeš 15 minut upravovat a kdykoli smazat; smazaný komentář ostatní hned přestanou
  vidět a jeho text si ponecháme 30 dní jen kvůli řešení nahlášeného zneužití, pak ho vymažeme. Tvé komentáře jsou
  součástí exportu tvých dat a se smazáním účtu se smažou hned. Komentáře i potlesk můžeš v nastavení úplně skrýt: pak
  žádné neuvidíš, nedostaneš o nich upozornění a nikdo nebude moct komentovat tvé výsledky ani jim tleskat - ani
  výsledky, které sdílíš s ostatními; co už ostatní dali, zůstane jim vidět; nic se nemaže.
- **de** - Kommentare. Wenn du ein Ergebnis kommentierst, speichern wir deinen Kommentar mit diesem Ergebnis, deinem
  Konto und der Uhrzeit, sowie die Zeit einer Bearbeitung. Jede angemeldete Person, die das Ergebnis sehen kann, kann
  seine Kommentare lesen; dein Name erscheint bei deinem Kommentar nur, wenn dein Profil öffentlich ist oder du ihr
  erlaubt hast, dich zu sehen - sonst als „Versteckter Puzzler". Die Person, der das Ergebnis gehört, kann Kommentare zu
  ihrem Ergebnis löschen, und wir können Kommentare entfernen, die gegen die Regeln verstoßen. Wem das Ergebnis gehört
  und wem du antwortest, bekommt eine Benachrichtigung, die man ausschalten kann; sie kann den Anfang des Kommentars
  zeigen. Du kannst einen Kommentar 15 Minuten lang bearbeiten und jederzeit löschen; andere sehen einen gelöschten
  Kommentar sofort nicht mehr, und wir bewahren seinen Text 30 Tage auf, nur um Meldungen über Missbrauch bearbeiten zu
  können, dann löschen wir ihn. Deine Kommentare sind Teil deines Datenexports und werden mit deinem Konto sofort
  gelöscht. Du kannst Kommentare und Applaus in deinen Einstellungen ganz ausblenden: dann siehst du keine, bekommst
  keine Benachrichtigungen dazu, und niemand kann deine Ergebnisse kommentieren oder ihnen applaudieren - auch nicht
  Ergebnisse, die du mit anderen teilst; was andere schon gegeben haben, bleibt für sie sichtbar; nichts wird gelöscht.
- **es** - Comentarios. Cuando comentas un resultado, guardamos tu comentario con ese resultado, tu cuenta y la hora, y
  la hora de cualquier edición. Cualquier persona con sesión iniciada que pueda ver el resultado puede leer sus
  comentarios; tu nombre aparece con tu comentario solo si tu perfil es público o le has permitido verte - si no,
  aparece como «Puzzlero Oculto». La persona dueña del resultado puede eliminar comentarios en su resultado, y nosotros
  podemos quitar comentarios que incumplan las normas. La persona dueña del resultado y a quienes respondes reciben un
  aviso que se puede desactivar; el aviso puede mostrar el inicio del comentario. Puedes editar un comentario durante 15
  minutos y eliminarlo cuando quieras; los demás dejan de ver un comentario eliminado al instante y guardamos su texto
  30 días solo para poder atender denuncias de abuso, después lo borramos. Tus comentarios forman parte de la descarga
  de tus datos y se eliminan con tu cuenta al momento. Puedes ocultar por completo los comentarios y los aplausos en tus
  ajustes: no verás ninguno, no recibirás avisos y nadie podrá comentar ni aplaudir tus resultados - tampoco los que
  compartes con otros; lo que otros ya dieron sigue visible para ellos; no se borra nada.
- **fr** - Commentaires. Quand tu commentes un résultat, nous enregistrons ton commentaire avec ce résultat, ton compte
  et l'heure, ainsi que l'heure d'une éventuelle modification. Toute personne connectée qui peut voir le résultat peut
  lire ses commentaires ; ton nom n'apparaît avec ton commentaire que si ton profil est public ou si tu lui as permis de
  te voir - sinon il apparaît comme « Puzzleur masqué ». La personne à qui appartient le résultat peut supprimer les
  commentaires sur son résultat, et nous pouvons retirer les commentaires qui enfreignent les règles. La personne à qui
  appartient le résultat et celles à qui tu réponds reçoivent une notification, désactivable ; elle peut montrer le
  début du commentaire. Tu peux modifier un commentaire pendant 15 minutes et le supprimer à tout moment ; les autres ne
  voient plus un commentaire supprimé immédiatement, et nous gardons son texte 30 jours uniquement pour traiter les
  signalements d'abus, puis nous l'effaçons. Tes commentaires font partie du téléchargement de tes données et sont
  supprimés avec ton compte immédiatement. Tu peux masquer complètement les commentaires et les applaudissements dans tes
  réglages : tu n'en vois plus, tu n'en es pas averti, et personne ne peut commenter ni applaudir tes résultats - y
  compris ceux que tu partages avec d'autres ; ce que les autres ont déjà donné reste visible pour eux ; rien n'est
  supprimé.
- **ja** - コメント。結果にコメントすると、そのコメントを結果・アカウント・日時、編集した場合はその日時とともに保存します。
  結果を見ることができるログイン中の人は誰でもコメントを読めます。あなたの名前がコメントに表示されるのは、プロフィールが公開
  されているか、その人に閲覧を許可している場合だけで、それ以外は「秘密のパズラー」と表示されます。結果の持ち主は自分の結果へ
  のコメントを削除でき、ルールに反するコメントは私たちが削除することがあります。結果の持ち主とあなたが返信した相手には通知が
  届き（オフにできます）、通知にはコメントの冒頭が表示されることがあります。コメントは15分間編集でき、いつでも削除できます。
  削除したコメントは他の人からすぐに見えなくなり、悪用の報告に対応するためだけに本文を30日間保管した後、消去します。あなたの
  コメントはデータのダウンロードに含まれ、アカウントを削除するとすぐに削除されます。設定でコメントと拍手を完全に非表示にでき
  ます。その場合、何も表示されず通知も届かず、誰もあなたの結果（他の人と共有している結果も含む）にコメントや拍手ができなく
  なります。すでに他の人がしたものはその人たちには表示されたままで、何も削除されません。
