# Phase 4 - Comments on results, and a per-player opt-out of comments and of applause

Part of the Home feed + Community project ([README](README.md), proposal https://claude.ai/artifact/VeHj5ddMbZZmbNs61JK3kp,
Part 3 "I'm leaving Instagram for this" + "Likes and comments, as a later phase"). Worktree
`.claude/worktrees/home-feed-p4`, branch `home-feed-p4-comments`, test databases `sp_hf4_test*`, preview on port 18100.

Status: **plan, 2026-12-09, waiting for review and Jan's answers to the [open questions](#open-questions).** Written
from Jan's decisions (README, phase 3 Decisions, memory `project_home_feed_and_community`, his message of 2026-12-09:
"start building next phase (comments) … allow opt-out for both comments and the thumbs up/likes (different option) in
the user profile settings - would completely hide for the user including the notifications") and the code on `main` at
`9f2719260`. Every open question carries a recommended default, so the build can start on the defaults and change
course where Jan decides otherwise.

## Goal

The result is the post (README "Social"). Phase 3 gave it applause; this phase gives it a conversation, and gives every
player a way to keep both out of their MySpeedPuzzling.

1. **Comments on a result** (`puzzle_solving_time`) by other players: plain text, at most 1,000 characters, threaded one
   level deep (a comment and its replies, master plan "Phase 4"). Edit within 15 minutes ("edited"), delete own any
   time; the result's owners delete any comment on it; admins remove any comment; "Report" like other content.
2. **Where:** the **result detail** is the home of the thread (readable from a notification, a profile row or a shared
   link); the **feed's finish card** gets a minimal entry point - 💬 + count and the newest comment on one line - in one
   partial of its own, because the reactions row is being redesigned in parallel.
3. **Notifications:** the owner gets one bell row per result ("Anna and 2 others commented on your finish of London
   Postcard"), reopened by every new comment, pushed through the existing pipeline; a reply tells the people in that
   sub-thread ("Anna replied to your comment on Petr's finish of …"). Each has its own off switch; one push category.
4. **Per-player opt-out, two separate switches** (Jan, explicit): **"Hide comments"** and **"Hide applause"** in Edit
   profile → Features options. Off means the feature does not exist for that player: no UI to see or add it anywhere,
   no bell row, no push, the settings that belong to it hidden - and **their own results take none from others**
   (nothing happens on a post they cannot see). Nothing is deleted; switching back restores everything.
   The applause switch applies to phase 3's reactions as they are (the ♡ "Want it" reaction is being removed in the
   reactions redesign - nothing here builds on it).
5. **Its own flag, `FEED_COMMENTS`** (default `0`, admins always, `1` = everybody), the `FEED_REACTIONS` shape.

Done when:
- A comment can be written, read, replied to, edited, deleted, reported and removed on iOS, Android, phone web and
  desktop web; the feed card shows the entry point; both notification kinds arrive as bell rows and pushes.
- Both opt-outs hide every surface of their feature for the player, stop every notification of it, and close their own
  results to it - pinned by tests per path (hidden UI, no notification, POST refused on an opted-out owner's result).
- With `FEED_COMMENTS` off for a viewer, every page is statement for statement what it is today; with both opt-outs off
  (the default), every page is statement for statement what it is with this phase's flag alone.
- Every new read keeps the read-side rules and is in its canary test; the statement budgets are pinned; all six locales
  have every new key; the privacy policy lines are drafted in six locales (not added - Jan approves legal separately).

**Out of scope:** puzzle Q&A (phase 5), community posts, the reactions icon and placement redesign (in progress
separately - the reactions row is reused as it is, the comment entry sits next to it in its own partial), mentions,
links turned into anchors, photos or emoji pickers in comments, comment reactions ("like a comment"), e-mails about
comments, comments in API v1, comments on anything but a result.

## What changes against the master plan, the proposal and phase 3

- **The opt-out is new and wider than the proposal's "allow comments" setting.** The proposal and the README planned a
  per-player "allow comments" on one's own results. Jan asked (2026-12-09) for two switches that hide the feature
  completely *for the player*, notifications included. The plan keeps both halves: the player sees nothing, and their
  results take nothing ([Q7-Q9](#open-questions) settle the edges).
- **Phase 3's D-optout is superseded.** It said "no per-player switch to turn reactions off on one's own results in v1;
  revisit with phase 4" and `docs/TODO.md` "Home feed phase 3" carries "Revisit with phase 4's allow comments". This
  phase builds it; the TODO line is ticked when it ships.
- **The blocklist rule "they cannot comment on each other's results" is kept without a refusal.** The blocked side must
  never be able to tell (docs/features/player-blocklist.md), so phase 3's D-blocked shape is reused: the blocked
  player's comment on the blocker's result is accepted with the same answer, but **only its author ever sees it** -
  never the owner, never anybody else, no notification. The other direction needs nothing: a blocker cannot open the
  blocked player's results at all ([Blocks](#blocks-both-ways)).
- **Private results take no comments** (the brief), against the proposal's "private profiles only for their allowed
  people" - [Q2](#open-questions).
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
| | `sqlOwnersAccept(string $pstAlias): string` | SQL: no registered owner of the result (tracker or `team.puzzlers[].player_id`) has `comments_opted_out` - used inside the statements that already read the result |
| `ReactionsVisibility` (new) | `forViewer()`, `forReceiver()`, `sqlOwnersAccept()` | the same over `ReactionsFeature` and `reactions_opted_out` |

Twig: `comments_shown()` and `reactions_shown()` (= `forViewer()`); `reactions_visible()` keeps meaning "the flag"
(Share, og, faster). `ResultSocialTwigExtension` / a new `ResultCommentsTwigExtension` register them.

### Every reactions call site, flag only vs flag + opt-out (the advisor's table; grep of `main` 2026-12-09)

| Call site | Today | After this phase |
|---|---|---|
| Feed finish card: the reactions row (`home_feed/cards/finish.html.twig`) | `rx is not null` (flag) | `reactions_shown()` **and** `rx.ownersAccept` |
| Feed finish card ⋯ → Share to story (`share_time_id`) | needs `rx` (for `secret`, `imageHeld`) | **unchanged, flag only**: `result_reaction_feed_counts()` keeps running while the *flag* is visible, so `rx` exists for Share even when the viewer opted out; only the row's rendering changes |
| Result detail: reactions row per attempt (`puzzle_result/_body.html.twig`) | `rx is not null` | `reactions_shown()` and `rx.ownersAccept` |
| Result detail: Share button (same block) | inside `rx is not null` | moved out of the row's `if`, still flag only |
| Result detail og tags (`detail.html.twig`) | `reactions_visible()` | unchanged |
| Recap "Share to story" (`added_time_recap.html.twig`) | `reactions_visible()` | unchanged |
| `result_social_react` POST | flag | + reactor not opted out + `ReactableResult::$reactionsAccepted` (owners) - else the same 404 as "not reactable" |
| `result_social_reactions` (who applauded) | flag | + viewer not opted out + owners accept (else 404) |
| `result_social_counts` | flag | + viewer not opted out (else `{}`); ids of an opted-out owner left out |
| `ReactionNotifications::reacted()` (writer) | `isOnFor(receiver)` + `notify_reactions` | `ReactionsVisibility::forReceiver()` + `notify_reactions` |
| `GetNotifications::socialRowsShown()` `ResultReactions` | flag or admin | + reader not `reactions_opted_out` **and no registered owner of the result opted out** (a pair's other member loses the row too, as the row is gone from the result) - list, badge and oldest-unread alike |
| `NotifyFasterThanYouHandler`, `FasterThanYou` rows, the beat switch | flag | **unchanged** - "faster" is not applause ([Q17](#open-questions)) |
| Edit profile "Reactions to my results" switch | flag | `reactions_shown()` (hidden = the stored value kept, null in `EditMessagingSettings`) |
| Edit profile "Someone was faster than me" | flag | unchanged |
| Push page category `reactions` | flag | `reactions_shown()` (hidden keeps its value - D-push-keep) |
| Push page category `faster` | flag | unchanged |
| Story card image (`ResultStoryCardController`) | `isOnFor(tracker)` | unchanged |
| Data download `reactions` section | always | always (own data) |
| Features options "Hide applause" switch (new) | - | shown while `reactions_visible()` (the flag), **also when opted out** - it is where one turns it back on |

The comments side has the same shape from the start (every surface asks `CommentsVisibility`, every owner check is
`ReactableResult::$commentsAccepted`), so it needs no table of its own beyond [Per surface](#per-surface).

### The opt-out rules (both switches; recommended defaults, see Q7-Q9)

- **The player's own view:** no row, no 💬, no thread, no composer, no "who applauded", no counts endpoint answers,
  nothing in the bell (existing rows of the type disappear from list and badge at once - read-time rule), no push,
  the notify switches and push category of that feature hidden (stored values kept).
- **The player's own results** (they are a registered owner - tracker or pair/team member): the feature is **off on
  that result for everybody** - no row and no thread for anybody, the POSTs refused with the not-found answer, no
  notifications. Data stays; it all comes back when the player switches back ([Q8](#open-questions): hidden, not
  read-only - an owner who cannot see the thread cannot delete what is said on their post).
- **A pair/team where any registered owner opted out:** off for the whole result ([Q7](#open-questions)) - the post is
  theirs too, and they could neither see nor delete what is said on it.
- **What the player said before, on other people's results** (comments, applause): **stays** - it is part of other
  people's conversations; counts include it as before. The player does not see it while opted out; to edit or delete
  it they switch comments back on (or delete the account). Their own comments are in the data download either way
  ([Q9](#open-questions)).
- **Reversible:** both are booleans on `player`; nothing is pruned or rewritten when they change.
- **Independent:** each switch touches only its feature. The applause switch never touches "Someone was faster than
  you" or the story Share ([Q17](#open-questions)).
- **Where the switch lives:** Edit profile → **Features options** (the `karma_opted_out` / `achievements_opted_out`
  precedent - `docs/features/opt-out.md`), labels "Hide applause" / "Hide comments" with a help line ("You won't see
  applause anywhere or be told about it, and nobody can applaud your results. Nothing is deleted - switch it back any
  time."). "Hide applause" shows while `reactions_visible()`, "Hide comments" while `CommentsFeature::isVisible()`: each
  ships with its own flag, so the applause opt-out reaches the sandbox (where `FEED_REACTIONS` is on) without comments.

## Per surface

### The comment entry on the feed card (one partial: `templates/result_comments/_feed_entry.html.twig`)

Jan's density rule (2026-12-09): compact rows, "users loved it because they immediately saw what is fresh". So the
entry adds **one footer item and at most one line**:

```
👏 12   💬 3                                      (the card's existing footer line, .hf-card-foot)
Anna  Beautiful colours, how long did the sky take?   (one line, only when the result has a visible comment)
```

- **💬 + count** (`bi-chat` outline, the count in the reactions' reserved slot style: `min-width: 3ch`, tabular nums),
  beside 👏 in the same footer line - zero extra height when the card already has a reactions row. A result with no
  comments shows 💬 alone (a tap opens the composer), so the entry is discoverable; an own result with no comments
  shows nothing (nothing to read, nothing to add to one's own post first).
- **The newest visible comment, one line** ([Q6](#open-questions)): the author's display name (never cut - it wraps
  like every name; Jan's never-truncate rule) then the text, which alone clamps to the line's end ("…"). A reply is
  never the preview (its context is missing). No preview line for guests ([Q4](#open-questions)).
- **Tap targets:** 💬 and the preview line open the thread (below, per platform); both are `.hf-above` (above the
  card's stretched link), ≥ 44×44 pt / 48×48 dp.
- **Which cards:** the single-result finish card only, like the reactions row (D-q12). Not group cards, busy cards,
  listings, round results or the beat card.
- **Never** when the result is not commentable (needs verification, unfinished, relay leg, tracker-less, secret, private
  tracker, an owner opted out) or the viewer does not see comments.
- **The final look** comes with the reactions redesign (Jan: "there might be some visual overlap and tweaking"): the
  entry stays in its own partial and its own SCSS block so the redesign can move it without touching the comment code.

### The thread on the result detail (`templates/result_comments/_thread.html.twig`)

The result detail lists **every attempt** of one player (or pair) on a puzzle; a thread belongs to one result. So:

- **The opened attempt** (`aria-current`, `result.focusTimeId`) carries the thread, below its photos, under a small
  heading "Comments (N)" with the anchor `#comments-<timeId>` (the feed and notifications link there).
- **Every other attempt** with comments shows "💬 N" as a link to its own result detail (same modal frame on the web,
  a push in the apps) - never eight threads on one page.
- **Order:** top-level comments **oldest first** (a conversation reads top down), each with its replies oldest first,
  indented one step (no deeper - a reply to a reply is a reply to the same top-level comment, prefixed "@Name" as text
  only, not a mention). **The newest 20 top-level comments** are rendered; "Show earlier comments (N)" loads the rest
  into a frame above (`result_comments_thread?before=`). A top-level comment shows at most its 3 newest replies, "Show
  N more replies" loads the others.
- **One comment:** avatar 28 px (country flag on it, the site's `_person` rules), name (link to the profile, `_top`),
  time ago (`<time datetime>`), "edited" when edited, the text (auto-escaped + `nl2br`, `text-break`), then quiet
  actions: **Reply** (signed in, comments shown) and **⋯** (Edit - author within 15 min; Delete - author, any owner,
  admin "Remove"; Report - anybody else; Block this puzzler - anybody else, `block_by_content`).
- **A deleted comment with replies** stays as a muted "Comment deleted" line (no name, no text, no id) so its replies
  keep their context; without replies it is gone.
- **A reply under a top-level comment the viewer cannot see** (its author is hidden for the viewer): a muted "A comment
  you don't see" line with no name or id, then the replies the viewer may see.
- **Composer** at the end of the thread (signed in, comments shown, result commentable for this viewer): per platform
  below. A muted player (`Player::isMessagingMuted()`) gets "You can't comment right now." instead (they have been told
  about the mute). A guest gets "Sign in to read and write comments" (link, `rel="nofollow"`, return = the page).

### iOS (Hotwire Native, top-bar shells)

- **From the feed:** 💬 / the preview line open **`result_comments` as a sheet** (new
  `NativePathConfiguration::COMMENTS_SHEET_ROUTES`, `modal_style: medium` with a grabber, dragged to large) - the
  Instagram/Threads pattern: the thread in the sheet, the composer pinned at its bottom edge [HIG: sheets for a
  supplementary task the person can dismiss; the keyboard raises the sheet]. Posting appends in place (Turbo Stream);
  closing the sheet leaves Home where it was; the card's count refreshes on "shown again" (below).
- **In the result detail** (a web modal inside the WebView when opened from a card, a pushed page from a notification):
  the thread is read inline; **"Add a comment…"** is a field-shaped button that opens the same sheet with the composer
  focused (`?compose=1`), and Reply opens it with the reply set (`?reply=<commentId>`). **No textarea in the web modal
  inside the WebView**: iOS pans the visual viewport under a fixed web modal and the field jumps; the native sheet
  handles the keyboard itself. The detail's thread frame reloads when the sheet closes (the "shown again" hook), so the
  new comment is there without a blip.
- **Composer:** a `textarea` that grows to 5 lines then scrolls, placeholder "Add a comment…", a **Post** text button
  (primary, disabled while empty), a character counter only from 900 on. Return inserts a new line (iOS has no send key
  convention for multi-line text); the shell's ✕ or a drag down closes - an unsent draft is kept per result in
  `sessionStorage` for the visit (try/catch).
- **Haptic** `light` on a posted comment (`haptics.js` → `haptic` bridge).

### Android (Material 3 shell, solid bars, system Back closes overlays first)

- The same routes: `result_comments` opens as the shell's **modal bottom sheet** (`hotwire://fragment/web/modal/sheet`;
  Android ignores `modal_style`). The keyboard in sheets is handled by the shell since the `android-keyboard` stream
  (`MspWebBottomSheetFragment` fits the WebView to the visible height while the keyboard is up, `KeyboardFocus` brings
  a hidden focused field into view - docs/features/mobile-apps/keyboard.md), so **no shell change**. Back closes the
  keyboard first, then the sheet [M3 bottom sheets; Android Back].
- Composer as on iOS, the M3 filled text-field look the site already gives forms in the apps (`_native-app.scss`),
  **Post** as a text button; ripple-free state layer on actions; ⋯ menus are the site's `link-menu` bottom sheet.
- Push: category `comments` posts into the default channel until the batched app build adds a `comments` channel
  (`PushChannels.kt`; an unknown category falls back today) - [Rollout](#rollout).

### Web, phone (< 992 px)

- 💬 / preview → the **result detail in the site modal** (`modal-frame`, as the card's stretched link), scrolled to
  `#comments-<timeId>`. The thread and an **inline composer** at its end (the textarea grows; **Post** button;
  `enterkeyhint="send"` is *not* set - Enter is a new line on phones). Posting answers a Turbo Stream that appends the
  comment, clears the field and updates every `.rc-<timeId>` count on the page (the feed card under the modal too).
- The composer sits in the modal body (not fixed to the viewport bottom), so iOS Safari's keyboard panning only scrolls
  the modal; checked at 320×568 and 390×844 in the build walk.
- A full-page result detail (shared link, no JS) gets the same thread; the composer posts a normal form (303 back to
  `#comments-<timeId>`, 422 with the error).

### Web, desktop (≥ 992 px)

- The result detail modal (`modal-lg`) as today; the thread under the opened attempt; the composer inline.
- **Ctrl/Cmd+Enter posts**, Enter is a new line (the GitHub / Slack-thread convention for multi-line fields); hover
  tints on actions; ⋯ is a dropdown; focus returns to the composer after posting.
- The feed's desktop column: the same entry as on phones.

### Edit, delete, report, block (every platform)

- **Edit** (author, 15 minutes from `created_at` - [Q10](#open-questions)): the comment turns into the composer in place
  (web) / opens the sheet with the text (apps); saving answers a stream that replaces the comment; after the window the
  item is gone from ⋯ and the POST answers 404.
- **Delete** (author any time; any registered owner of the result; admins as "Remove"): a confirm ("Delete this
  comment?" / "Remove this comment?") - `turbo-confirm` on the web, the same dialog in the apps (the site's confirm is a
  web dialog in both shells today). The answer removes it (or turns it into "Comment deleted" when it has replies).
- **Report** (anybody signed in but the author): `report_content` with the new type `result_comment` in the site modal
  (an explicit `action:` on `form_start` - the modal-frame rule).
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

### Accessibility

- The thread is a `<section aria-labelledby>` with an `<h3>`; each comment an `<article>` with the author and time in
  its header; replies in a nested list. The 💬 entry's label: "Comments, 3" / "Add a comment"; the preview line is a
  link labelled "Read comments - newest by Anna".
- The composer has a visible label (visually hidden "Comment" + the placeholder), `aria-describedby` for the counter
  and errors; errors are `role="alert"`; a posted comment is announced through the site toast's `role="status"`
  ("Comment posted") and focus stays in the composer.
- Hit areas ≥ 44×44 pt / 48×48 dp in both directions for 💬, Reply, ⋯ and Post.

## Comments: the rules

### Who may comment (checked on the server, the buttons only mirror it)

All of:
- signed in; `CommentsVisibility::forViewer()` (flag, not opted out); not messaging-muted;
- the result is one the viewer can open (`GetReactableResult` - exactly the result detail's visibility: the viewer's own
  blocks only, a private tracker only through `PrivateProfileAccess`, a pair/team visible while any member is, never a
  relay leg);
- the result is **commentable**: reactable (not needing verification, finished, tracker present, puzzle not secret) **and
  the tracker public by their own setting** (`PrivateProfileAccess::sqlPublicByOwnSetting()`, [Q2](#open-questions))
  **and no registered owner opted out of comments** (`CommentsVisibility::sqlOwnersAccept()`);
- for a reply: the parent is a live top-level comment of the same result that the viewer can see;
- within the rate limits.

Owners comment on their own result too (answering is the point of a thread) - no "not an owner" rule, unlike reactions.
Otherwise the POST answers the 404 an unknown result gets (`ResultNotCommentable`).

`GetReactableResult` is **extended, not copied** (one gate, no drift): `ReactableResult` gains `commentable`,
`commentsAccepted` and `reactionsAccepted` (the owners' opt-outs, read in the same statement through the tracker join it
already has and one `EXISTS` over the members' JSON it already expands). Its comparison test against
`GetPuzzleResultDetail::byTimeId()` covers the new fields.

### What a viewer sees of a thread (one predicate, used by the thread, the counts, the preview and the bell)

A comment `c` on result `r` is shown to viewer `v` when:
1. the thread is shown at all: `r` commentable for display (as above, without the muted / rate rules), **or `v` is an
   owner or an admin and the only reason it is closed is that the time needs verification or the tracker went private**
   (an owner keeps reading and deleting then - nobody else sees it). **An owner's opt-out outranks this exception:** while
   any registered owner opted out, nobody sees the thread - not the co-member who did not opt out, not admins outside
   the report queue (the opt-out rules below);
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
  So, in effect, the blocked player cannot comment on the blocker's results, and cannot tell ([Q14](#open-questions)).
- **The commenter blocked the owner:** the commenter cannot open the owner's results (404) - no composer, no thread.
  Comments written before stay for everybody else (bilateral history is not rewritten; the owner can delete them).
- **Between commenters:** a viewer never sees comments of players they block (rule 3); replies of others under such a
  comment keep their place under "A comment you don't see".
- **Replies notify nobody across a block** in either direction (`GetUserBlocks::blockedEitherWay()` per receiver).
- **Pair/team owners:** "owners" = the tracker and every registered member; a block by any of them shadows the author.

### Private players

- **A private player's results** (the tracker private by own setting): not commentable ([Q2](#open-questions)) - no
  composer, no thread for anybody but the owners. A **private member of a public tracker's pair**: the result is
  commentable (the tracker made it public); the private member stays masked on the result as today.
- **A private player commenting on a public result** ([Q3](#open-questions)): allowed; to every viewer
  `PrivateProfileAccess` does not reveal them to, the comment shows as **"Private puzzler"** with the neutral avatar,
  no link, no code, no player id anywhere in the DOM (memory `project_masked_rows_leak_ids`); the viewer's own comments
  are never masked for themself. Report and "Block this puzzler" work by the **comment id** (the server finds the
  author), so a masked author can still be reported and blocked.
- The bell row and the push name only a commenter who is public to the reader (the push worker reveals nobody: a
  private commenter is never named in a push - "A puzzler commented: …").

### Text

- Plain text. Trimmed; control characters except `\n` removed; runs of 3+ blank lines collapsed to one; at most
  **1,000 characters** after that ([Q10](#open-questions)); empty after trimming = invalid (422 with the message). Stored
  as typed, rendered with Twig auto-escape + `nl2br` - **never `|raw`**; in the bell rows (which print their
  translations with `raw`) every value is escaped by hand (`|e`) - `HtmlEscapingCanaryTest`.
- No links turned into anchors, no mentions, no markdown ([Q13](#open-questions)): an URL stays text. (Anti-spam:
  nothing to click; can be revisited with the report numbers.)
- **No JSON-LD**: the result detail has no structured data and the thread adds none; the full-page detail stays
  `noindex, follow`. If a page ever puts a comment into JSON-LD it goes through the `json_ld` filter (CLAUDE.md).

### Rate limits (Redis, `config/packages/rate_limiter.php`, the reactions precedent)

- `comment_per_player`: 10 comments (new + replies) per 10 minutes, sliding; `comment_per_player_day`: 100 per 24 h.
- `comment_per_result_player`: 20 per result per player per 24 h (a two-person chat in someone's thread is not the
  place; the existing chat is).
- `comment_edit_per_player`: 30 edits per 10 minutes.
- Over a limit: 429, the composer keeps the text and says "You're commenting a lot - try again in a few minutes."
  (logged `info`, never Sentry).

### Edits and deletes

- **Edit window 15 minutes** from `created_at` (author only; not after a reply exists? - no: editing after a reply is
  allowed inside the window, "edited" shows). `edited_at` set; the notification text reads the live text.
- **Delete:** the author any time; any registered owner of the result; admins ("Remove", moderation action). A comment
  without replies is deleted (row gone); with replies it becomes a tombstone (`deleted_at`, `deleted_by`, text cleared)
  so the replies keep their context; the tombstone goes when its last reply goes.
- **Account deletion:** the player's comments go with the account (`player_id` FK `ON DELETE CASCADE`); replies to
  them lose their parent (`parent_id` FK `ON DELETE SET NULL`) and show as top-level comments. Content reports keep
  their text copy (no FK - content-reports.md).
- **The result deleted:** every comment goes with it (`solving_time_id` FK `ON DELETE CASCADE`; the repository's
  `delete()` path is unchanged - its grave snapshot does not need comments).
- **The result edited** (another puzzle, new time): the thread stays on the result. **Marked as needing verification
  later:** the thread disappears for everybody but owners and admins (rule 1) and takes no new comments; it returns
  when the time is verified.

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
  badge when no comment is left for the reader, when the reader or **any registered owner** opted out, or when the flag
  is off for them - one more
  arm in the shared fragment (`socialRowsShown()`), never a filter after the LIMIT. `COUNT(c.id)`, never `COUNT(*)`
  (the badge guard in `NotificationsControllerTest`).
- **Link:** the result detail at `#comments-<timeId>`.

### `ResultCommentReplies` - a reply in a sub-thread you are part of

- **Receivers:** the author of the parent comment and everybody who replied under it before, **minus** the replier,
  minus the result's owners (they get `ResultComments` for every comment anyway), each with the same checks and
  `feed_settings.notify_comment_replies` ([Q11](#open-questions)). Top-level comments never notify other top-level
  commenters (no "someone also commented" noise).
- **One row per (receiver, result)**, reopened per reply, no actor, text read live: "Anna replied to your comment on
  Petr's finish of London Postcard" / "Anna and 2 others replied on …" (the owner named by the same rules: a private
  owner not revealed to the reader → "a puzzler's finish of …"). A reader who opted out of comments, a result with an
  opted-out owner, or a sub-thread where the reader's comments are all gone: no row.

### Push (both types, `PushCategory::Comments`, default on)

- Title: the puzzle's name; body = the bell text built in the worker where nobody is revealed, plus the newest comment
  shortened ("Anna: Beautiful colours, how long…") - the chat push precedent (`forChatMessage()` carries text). A
  private commenter: "A puzzler: …". `PushOnNotificationCreated::namedPlayerIds()` gets the named commenter; the
  existing block check then drops the push across a block.
- `threadId` `comments-<timeId>` (the lock screen groups one result's comments). Path = the result detail at
  `#comments-<timeId>`, tab `home`.
- **Limits:** at most one push per (receiver, result) per 10 minutes (`push_comments_per_result` - the bell row carries
  the rest), at most 20 comment pushes per receiver per 24 h (`push_comments_per_player`), on top of `PushFanOut`'s
  existing burst limit. Comments on results older than 30 days **do** push ([Q12](#open-questions)) - unlike applause, a
  comment on an old result is a person talking to you.

## Data (migrations by `doctrine:migrations:diff` against a scratch DB `sp_hf4_test_migdiff`; never run `migrate`)

### New table `result_comment` (entity `ResultComment`)

| Column | Type | Notes |
|---|---|---|
| `id` | uuid | `Uuid::uuid7()` (sortable - the thread's tie-breaker) |
| `solving_time_id` | uuid, FK `puzzle_solving_time` **ON DELETE CASCADE** | the result is the post |
| `player_id` | uuid, FK `player` **ON DELETE CASCADE** | the author (account-deletion.md rule for columns referencing `player`) |
| `parent_id` | uuid null, FK `result_comment` **ON DELETE SET NULL** | a top-level comment's id for a reply; null = top level. Always a top-level id (one level) |
| `content` | text | ≤ 1,000 characters after normalisation (`ResultCommentText` value object); `''` on a tombstone |
| `created_at` | timestamp | |
| `edited_at` | timestamp null | |
| `deleted_at` | timestamp null | tombstone (only while it has replies) |
| `deleted_by` | varchar(10) null, enum `ResultCommentDeletedBy`: `author`, `owner`, `moderator` | audit |

- Index `(solving_time_id, created_at)` - the thread, the counts (`WHERE solving_time_id IN (…)`), the preview's
  newest; index `(player_id, created_at)` - rate checks, the data download, account deletion; index `(parent_id)` - the
  replies and `SET NULL`.
- `puzzle_solving_time` is not touched (no counter columns; the add-result path stays as it is).
- Expected size: a fraction of results get comments; even 2,000 comments a day is ~0.7 M rows a year - index lookups.
  No pruning.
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

## Write path

| Message | Handler | Notes |
|---|---|---|
| `AddResultComment(commentId, playerId, timeId, ?parentId, text)` | `AddResultCommentHandler` | `SerializedByLock` (`result-social:<timeId>`); re-checks the gate (`GetReactableResult` for the author + `commentable` + not muted + parent valid); writes the row; calls `CommentNotifications::commented()` |
| `EditResultComment(commentId, playerId, text)` | `EditResultCommentHandler` | author + window + comments still shown for them; `ResultComment::edit()` |
| `DeleteResultComment(commentId, playerId)` | `DeleteResultCommentHandler` | author or registered owner (the owner also while the thread is closed for needs-verification / private-tracker reasons - not while an owner opted out: then nobody sees it, rule 1); the author always may delete their own; delete or tombstone; tombstone cleanup when its last reply goes |
| `RemoveResultCommentByModerators(commentId, adminId, ?reportId)` | `RemoveResultCommentByModeratorsHandler` | admins; delete / tombstone with `deleted_by = moderator`; `ModerationActionType::ResultCommentRemoved` on the author's history; the report stays pending (Remove photo precedent) |
| - | `CommentNotifications` (service) | receivers for both types, settings, blocks, opt-outs, create or `happenedAgain()` |
| `EditFeaturesOptions` (changed) | `EditFeaturesOptionsHandler` | two new nullable bools (`commentsOptedOut`, `reactionsOptedOut`): `null` = not shown, keep |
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
  result detail - visible count per result + the newest visible top-level comment (author masked/unmasked, text) via
  `LATERAL … LIMIT 1`. Guests: count only (the preview columns are not selected).
- `GetReactableResult::forViewer()` (extended - see above).
- `GetExportableComments::ofPlayer(playerId)`: the data download.
- `GetNotifications`: two new arms in the solving-time branch + `socialRowsShown()` (renamed in spirit: the social
  rows' one fragment) for `ResultComments` / `ResultCommentReplies` and the reactions opt-out; `PlayerNotification`
  gains `commentCount`, `commentNamedPlayer…`, `commentText`, `commentOwnerName…` (replies).

Endpoints (single-action controllers in `src/Controller/ResultComments/`, localized paths under the result's
`/en/result/{timeId}` family, `X-Robots-Tag: noindex` on every one, `private, no-store`, 404 while
`CommentsVisibility::forViewer()` is false; own stateless CSRF id `result_comments` in `config/packages/csrf.php`):

| Route | Method | Answer |
|---|---|---|
| `result_comments_thread` | GET `?before=`, `?compose=1`, `?reply=` | the thread: the apps' sheet page (full page in the shell, composer pinned), the `Turbo-Frame` fragment for "Show earlier" and the detail's thread frame |
| `result_comments_replies` | GET `?offset=` | "Show N more replies" frame |
| `result_comments_add` | POST `text`, `parent` | Turbo Stream (append + counts + clear the composer + toast) with the stream `Accept`; otherwise **303** back to the page's `#comments-<timeId>` (`ReturnUrl`); invalid → **422** re-render of the composer with the error (a full-page form POST never answers 200 - CLAUDE.md Turbo rules) |
| `result_comments_edit` | GET (form) / POST `text` | the inline form / stream replacing the comment; 303 / 422 as above |
| `result_comments_delete` | POST | stream removing (or tombstoning) the comment + counts; 303 without the stream header |
| `result_comments_counts` | GET `?ids=` (≤ 30) | JSON counts for ids that pass the gate for the viewer (others silently left out) - the held-block refresh |
| `admin_remove_result_comment` | POST | admin only (`/admin`), from the thread ⋯ and the report queue; 303 back |

- Forms inside the site modal set an explicit `action:` (CLAUDE.md); stream answers are gated on the
  `Turbo-Frame: modal-frame` header or the stream `Accept`, never on the format alone.
- **`ResultCommentsGateTest`** reads every `result_comments_*` route from the router (a new one fails until listed):
  404 with the flag off for a non-admin, 404 for an opted-out viewer, the guest rules.
- **Fresh state:** `result_comments_controller.js` refreshes counts (and the detail's thread frame) on the phase 3
  hooks - `msp:page-refreshed` / shown again in the apps, a Turbo restoration visit, `pageshow` with `persisted` - in
  place, reserved count slot, no reflow. The result detail already has its `NativeSnapshotPolicy` refresh-when-shown.

## Read-side rules and canary tests

| Rule | How | Canary / guard |
|---|---|---|
| Blocked players never show | thread / summaries / replies: `HiddenPlayers` on authors (rule 3) + the owners' blocks shadow rule (rule 4); the gate uses the viewer's own blocks only; writers check `blockedEitherWay`; bell rows name only nameable commenters; push block check | `BlocklistCanaryTest`: blocker never sees the blocked author's comment (thread, preview, count, bell); **the blocked side posting on the blocker's result gets the same answer as anyone and sees their comment, a third viewer and the owner do not**; a comment from before the block disappears for others and returns on unblock; a reply from a blocked player notifies nobody across the block. `BlocklistQueryCoverageTest`: the new statements |
| Private players masked | masked authors: "Private puzzler", no id/code/name/avatar/link in the DOM, the JSON or the push; private trackers' results not commentable; bell names only revealed commenters | `PrivateProfileCanaryTest` (grep the private player's id and code in the thread, the preview, the counts JSON, the bell row, the push body, the report form); `PrivateProfileQueryCoverageTest` |
| Times that need verification | not commentable, thread hidden for non-owners, no entry on cards (the feed never shows them anyway) | `SuspiciousTimeQueryCoverageTest` (new statements), handler tests |
| Tracker-less results | no thread, no entry (no owner to talk to, nobody to notify) | `TrackerlessTimeCanaryTest` gets the result detail of an imported result (no composer) |
| Secret puzzles | not commentable (`PuzzleSecrecy` in the gate) | handler + gate tests (the routes take a time id) |
| Drafts / unapproved events | **no new surface prints an event or competition name** (thread, preview, bell rows, push) - if one ever does, `IsCompetitionPubliclyVisible` + `DraftCanaryTest` | stated in the rule file |
| Home's feed | the entry carries the time id only (`.rc-<timeId>`, `data-rc-time`) - never a player id, the preview's author masked like rows | `HomeFeedCanaryTest` (a pair with a private member; a private commenter as the preview) |
| Copy photos | none - comments have no pictures; avatars through the existing helpers | - |
| User text | auto-escape + `nl2br`; bell rows print translations with `raw`, so every name / puzzle / comment text is escaped by hand; report snapshot and e-mail auto-escaped + `nl2br` | `HtmlEscapingCanaryTest` (a `<script>` comment in the thread, the preview, the bell row, the report e-mail) |
| Members-only | none - comments are free for everybody (no `_benefits.html.twig` change) | - |
| Statement budgets | see below | `ResultCommentsQueryBudgetTest` + the existing budgets |

## Statement budget

Upper bounds; the flag-off numbers are today's exactly (pinned in the tests below, measured again in the build - the
phase 3 lesson: count the session's two statements, the layout's badges and transaction control).

| Page | Today | `FEED_COMMENTS` on (viewer not opted out) |
|---|---|---|
| Home, guest | ≤ 3 | ≤ 4 (+ summaries: counts only) |
| Home, signed in (`HomeFeedActionsTest` 11 + reactions' counts) | ≤ 12 | ≤ 13 (+ summaries) |
| `hub_feed_page` first page | 8 | 9 |
| Result detail modal, guest | 3 | 4 (+ summaries of every attempt) |
| Result detail, signed in | today | today + 2 (summaries of every attempt; the opened attempt's thread) |
| `result_comments_thread` (sheet / frame) | - | ≤ 5 (account, profile, gate, thread; the layout's two badges on a full page → ≤ 7) |
| `result_comments_add` POST | - | ≤ 22 incl. transaction control (account, profile, gate, re-check under the lock, rate checks are Redis, insert, receivers' players + blocks + settings, bell rows find/write per receiver type, the answer's summary) |
| `result_comments_counts` | - | ≤ 4 |
| Opt-outs | - | **0 extra** - the viewer's flags come with `PlayerProfile`; owners' flags inside the gate / counts statements; the bell's fragment reads `reader` once per row of those types |

New `ResultCommentsQueryBudgetTest`; `ResultSocialQueryBudgetTest` and `HomeFeedActionsTest` get the "comments on"
cases. **Plans on production sizes** (read-only `EXPLAIN`, `reference_production_access`, before the switch-on): the
summaries statement with 25 ids, the thread of a result with 200 comments, `socialRowsShown()` with the heaviest reader
(22k rows), the badge count (index-only scan check - the phase 3 TODO already asks for it).

## Caching

- Thread, summaries, counts, every POST: read live, `private, no-store`. The guest feed's 30-second row cache stays as
  it is; summaries are a separate statement, so cached rows never carry a viewer's comments.
- `CommentsFeature`, `CommentsVisibility`, `ReactionsVisibility` hold no state (worker mode safe - no `ResetInterface`
  needed); `GetFeedSettings` is memoized per request already.
- The result detail keeps `Vary: Turbo-Frame`.

## Feature flag (`FEED_COMMENTS`, docs/features/feature_flags.md)

The entry to add (the `FEED_REACTIONS` shape):
- **Feature:** comments on results (thread on the result detail, the feed card's entry, the apps' comments sheet), the
  `ResultComments` / `ResultCommentReplies` notifications and pushes, their settings, the "Hide comments" opt-out
  switch, the `result_comment` report type (docs/features/home-feed/phase-4-comments.md).
- **Flag:** env var `FEED_COMMENTS` → parameter `feedComments` (`config/services.php`, default `0` as an `env(...)`
  parameter - **no `.env` line**), bound as `$feedComments` → `CommentsFeature`; `CommentsVisibility` on top (opt-out).
  Twig `comments_shown()`.
- **Independent of `FEED_REACTIONS`:** either can be on alone. The applause opt-out ships with `FEED_REACTIONS`.
- **Default:** off. Every `result_comments_*` route 404s to everybody but admins (`ResultCommentsGateTest`); no entry,
  no thread, no new notification, no new setting.
- **Not gated:** nothing writes on its own - comments only come from people who see the composer (admins while dark).
- **Switch on:** Jan, after trying it as admin on production (web, iOS, Android) **and after approving the privacy
  policy lines and after they are live** (the D-legal precedent). Kill switch: `0` (rows stay; list and badge drop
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
- `src/Controller/ResultComments/*` (six controllers above) + `src/Controller/Admin/RemoveResultCommentController.php`.
- `src/Exceptions/ResultNotCommentable.php` (404, `WithHttpStatus`), `ResultCommentNotEditable.php`.
- `src/Twig/ResultCommentsTwigExtension.php` (`comments_shown()`, `reactions_shown()`, `result_comment_feed_summaries(cards)`).
- `templates/result_comments/`: `_feed_entry.html.twig`, `_thread.html.twig`, `_comment.html.twig`,
  `_composer.html.twig`, `_replies.html.twig`, `thread.html.twig` (apps' sheet / full page), `_add.stream.html.twig`,
  `_edit.stream.html.twig`, `_delete.stream.html.twig`; `notifications/` rows for the two types.
- `assets/controllers/result_comments_controller.js` (auto-grow, counter, Ctrl/Cmd+Enter on desktop, disable while
  posting, one request at a time per composer, draft in `sessionStorage`, refresh hooks); `assets/styles/_result-comments.scss`.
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
- `GetNotifications` (two arms + the shared fragment), `PlayerNotification`, `templates/notifications/_rows.html.twig`.
- `GetReactableResult` / `ReactableResult` (commentable, owners' opt-outs) and its comparison test.
- `GetResultReactions::countsFor()` + `ReactionCounts` (`ownersAccept`: no registered owner opted out of applause -
  read in the same statement over the tracker and the members' JSON), `GetResultReactions::applauders()` callers.
- `ReactionNotifications` (`ReactionsVisibility::forReceiver()`), `ReactToResultController`, `ResultReactionsController`,
  `ResultReactionCountsController` (opt-outs), `ResultSocialTwigExtension` (counts still run on the flag for Share).
- `templates/home_feed/cards/finish.html.twig` (reactions row on `reactions_shown()` + owners; include
  `result_comments/_feed_entry.html.twig` in the footer), `templates/home_feed/_cards.html.twig` (summaries once per page).
- `templates/puzzle_result/_body.html.twig` (reactions on `reactions_shown()`; Share out of the row's `if`; the thread
  under the opened attempt; "💬 N" on the others), `PuzzleResultDetailController` (summaries + thread while shown).
- `NativePathConfiguration` (`COMMENTS_SHEET_ROUTES` = `result_comments_thread`, medium on iOS, no pull-to-refresh) and
  its test - `exactPatternsFor()` ends its patterns in `(?:\?.*)?$`, so `?compose=1` / `?reply=` still match (checked
  2026-12-09).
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
  Cancel, Edit, Save, Delete, "Delete this comment?", "Remove this comment?", "edited", "Comment deleted", "A comment
  you don't see", "Private puzzler", "Show earlier comments (%count%)", "Show %count% more replies" (ICU), "Sign in to
  read and write comments", "You can't comment right now.", the 429 text, validation (empty, too long with
  `%max%`), toasts ("Comment posted", "Comment deleted", "That didn't work - try again"), aria labels ("Comments, %count%",
  "Read comments - newest by %name%").
- `notifications.comments.*` (owner: named / named + others (ICU) / nobody nameable) and `notifications.comment_replies.*`
  (the owner named / masked).
- `native_app.push.categories.comments.{label,help}`, `native_app.push.comment_body*`.
- `edit_profile.notify_comments`, `edit_profile.notify_comment_replies` (+ help), `comments_opt_out.{label,help}`,
  `reactions_opt_out.{label,help}`.
- `content_report.action.result_comment`, `content_report.type.result_comment`, admin queue strings,
  `moderation.action.result_comment_removed`, `blocklist.block_by_content.result_comment`.
- `privacy_policy` lines: **drafted only** (below, en here; the other five in the PR body), not added to the catalogues.

Words: neutral ("comment", "reply"), never race-first; "your finish of %puzzle%" as in phase 3 (relax solves have no
time); never "suspicious" (`.claude/rules/translations.md`). Plurals render for 0/1/2/5/21 in every locale (a test).

### Privacy policy lines (D-legal - drafted, NOT added; Jan approves)

- **en** (for `privacy_policy.content_v2`, section 23 next to "Applause and sharing your results"): Comments. When you
  comment on a result, we store your comment with that result, your account and the time, and the time of any edit.
  Anyone signed in who can see the result can read its comments; your name is shown with your comment only if your
  profile is public or you have let them see it - otherwise it shows as "Private puzzler". [For Jan: the shadow rule is
  left out on purpose - saying "a comment on the result of a player who has blocked you is shown to you only" would tell
  the blocked side how to find out; "we do not show comments to players who blocked their author" is the neutral form
  if a line is wanted.] The result's owner can delete comments on their result,
  and we can remove comments that break the rules. The owner of the result and the people you reply to get a
  notification, which you can switch off. You can edit a comment for 15 minutes and delete it at any time; your
  comments are part of your data download and are deleted with your account. You can hide comments and applause
  completely in your settings: you then see none, get no notifications about them, and nobody can comment on or applaud
  your results; nothing is deleted.
- cs, de, es, fr, ja: drafted in the build, in the PR body, for Jan's approval (the phase 3 precedent).

## Tests to add

- `ResultCommentsGateTest` (router-driven: every `result_comments_*` route - flag off non-admin 404, admin 200, opted-out
  viewer 404, guest rules).
- `ResultCommentsTest` (handlers end to end): add / reply (parent must be top-level of the same result) / edit inside and
  after the window / delete by author, by an owner, by a stranger (404) / tombstone with replies and its cleanup /
  muted player refused / rate limits / not commentable: needs verification, unfinished, relay, tracker-less, secret,
  private tracker, opted-out owner, pair with one opted-out member / commenter opted out / account deletion keeps
  replies as top level / a result marked suspicious later hides the thread for non-owners.
- `CommentNotificationsTest`: one row per receiver and result, reopened per comment; reply receivers (parent author +
  earlier repliers, minus owners and the replier); the switches; opt-outs (no row; existing rows gone from list and
  badge); blocks either way (no row, no reopen); the flag per receiver.
- **Opt-out per path** (`CommentsOptOutTest`, `ReactionsOptOutTest`): hidden UI on the feed card, the result detail,
  the counts endpoint, the who list, the settings page and the push page (each asserts the markup is absent);
  no notification written and existing rows hidden; POST refused on an opted-out owner's result (react and comment);
  the story Share and "faster" untouched by the applause switch; switching back restores counts, rows and threads.
- `GetResultCommentsTest`: the predicate rules 1-4 on every viewer kind (guest, owner, stranger, blocker, blocked author,
  revealed / not revealed to a private author, admin); counts equal the list; masked rows carry no id.
- `GetReactableResult` comparison test: the new fields for the five viewer kinds.
- Canaries: `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `HtmlEscapingCanaryTest`, `HomeFeedCanaryTest`,
  `TrackerlessTimeCanaryTest` (cases listed above) + `BlocklistQueryCoverageTest`, `PrivateProfileQueryCoverageTest`,
  `SuspiciousTimeQueryCoverageTest` entries.
- `ResultCommentsQueryBudgetTest` + the new cases in `ResultSocialQueryBudgetTest` / `HomeFeedActionsTest`.
- `PushComposerTest` (both types, named / masked / nobody, every locale), `PushNotificationsTest` (the category hidden
  keeps its value; hidden while opted out), push limiter tests.
- `ReportContentControllerTest` / handler test for `result_comment` (visibility before GET, snapshot, shadowed comment
  not reportable by others - they cannot see it), `ModerationDashboardControllerTest` (the section renders, Remove).
- `EditFeaturesOptionsHandlerTest`, `EditMessagingSettingsHandlerTest` (null = keep).
- `NativePathConfigurationTest` (the sheet route), export test (the `comments` section has no foreign id or text).
- ICU plural test for the new plural keys (0/1/2/5/21 × 6 locales).

## Build order (inside the phase)

0. **Measure** (read-only, production): comments do not exist yet - measure what they ride on: `EXPLAIN` of the
   extended `GetReactableResult` and the reactions counts with the owners' opt-out join on 25 ids; the badge count with
   the extra fragment arm. Record in "As built".
1. Data: entity, columns, migration (diff against `sp_hf4_test_migdiff`), value objects.
2. The decision services + the opt-out switches + every reactions call site in the table (smallest, ships the applause
   opt-out on its own) + their tests.
3. The gate extension, the write path, rate limits, the thread / summaries queries + their predicate tests.
4. Result detail thread (web), then the feed entry; **render at 320 / 390 px in all 6 locales and 1280 px before going
   on** (iframe wrapper, `sips -c H 390`; app user agents for iOS / Android).
5. The apps' sheet route + composer; walk in the preview with both user agents (keyboard behaviour is the shell's - the
   real check is on Jan's phones / the simulators, listed in the PR).
6. Notifications + push + settings.
7. Report / block / admin remove; data download.
8. Canaries, budgets, translations (6 locales), docs, privacy drafts in the PR body.

## Rollout

- Merge dark (`FEED_COMMENTS=0`): admins only. The applause opt-out is live wherever `FEED_REACTIONS` is (today the
  sandbox and admins on production).
- Sandbox first (`FEED_COMMENTS=1` in lily.srv for sandbox only, the phase 3 path), Jan tries it there.
- Production: after Jan's walk as admin on web, iOS and Android **and** after the privacy lines are approved and live.
- **No app build needed** - every surface is web; the `comments` Android channel joins the batched app build (until
  then the default channel).
- Watch after a week: comments per day, reports per comment, opt-out counts (both switches), push opt-outs, the 429s.

## Risks

- **Keyboard in the apps' sheet**: the composer pinned at the bottom of a medium-detent iOS sheet must rise with the
  keyboard (UIKit raises the sheet; the WebView must not double-pan). Android is solved by the shell
  (keyboard.md). Fallback if iOS misbehaves: the sheet at the large detent when `?compose=1` (a path property, no shell
  change). Checked in the build walk and listed for Jan's phone test.
- **Moderation load**: free text is what the README warned about. Mitigations: plain text, no links, rate limits, report
  + owner delete + block, admin remove, the e-mail on every report. The numbers decide whether community moderators
  get the queue ([Q5](#open-questions)).
- **The shadow rule is invisible by design** - a blocked player may keep writing into a void. Accepted (the alternative
  tells them they are blocked); the rate limits bound it. **Known tell, accepted:** the author's own signed-in count
  includes their shadowed comment, so it is one higher than what a guest or a second account sees for the same result
  (the blocklist doc's "signed out or on a second account" limit, player-blocklist.md "What it cannot do").
- **Per-viewer counts** cost a predicate per comment row per page (blocks of owners, the viewer's hidden list) - fine at
  expected sizes; the `EXPLAIN`s before switch-on confirm.
- **Pair results and opt-outs**: one member's switch closes comments for the pair ([Q7](#open-questions)) - may surprise
  the others; the help text says so.
- **Visual overlap with the reactions redesign**: the entry is one partial + one SCSS block; the redesign may move it.

## Open questions

Each has a recommended default; the build starts on the defaults.

1. **Thread depth.** The README and the proposal say "threaded one level deep"; the brief says keep v1 simple.
   *Recommended:* one level (comment + replies), a reply to a reply goes under the same top-level comment with "@Name"
   as plain text - it is what the master plan promised and what Instagram/Facebook do.
2. **Private players' results.** The brief: not commentable by others. The proposal: "private profiles only for their
   allowed people". *Recommended:* not commentable at all in v1 (no thread for anybody but the owners) - an allow list
   is about who may *see* a profile, not an invitation to talk on it.
3. **Private players commenting on public results.** *Recommended:* allowed, shown as "Private puzzler" (no name, link,
   avatar or id) to everyone not revealed by `PrivateProfileAccess`; report and block work by the comment. Alternative:
   private players cannot comment ("comments show your name - make your profile public").
4. **Guests.** *Recommended:* the 💬 count only and "Sign in to read and write comments" - no comment text or names for
   guests and crawlers (the phase 3 D-q11 reasoning for the who list).
5. **Who removes comments besides the owner.** *Recommended:* admins only in v1 (`/admin/moderation`, the report
   queue, ⋯ → Remove on the thread); community moderators are catalogue moderators today (`PuzzleModerationVoter`) -
   giving them comment removal changes their role, guide and pledge, so it waits for Jan.
6. **The feed entry.** *Recommended:* 💬 + count in the footer line **and** the newest top-level comment on one line
   (name whole, text clamped) - the proposal's "the feed card shows the counts and the latest comment". Alternative:
   the count only (Jan's density rule at its strictest).
7. **A pair/team where one registered member opted out.** *Recommended:* comments (and applause) off for the whole
   result - the post is theirs too and they could not see or delete what is said. Alternative: the tracker's switch
   alone decides.
8. **An opted-out owner's existing thread and applause.** *Recommended:* hidden for everybody (kept, back on switch-on)
   - not read-only, since the owner could not delete what stays visible on their post.
9. **An opted-out player's own earlier comments on other people's results.** *Recommended:* stay visible to others
   (they are part of other people's conversations); the player edits/deletes them after switching back on.
   Alternative: hide them too while opted out.
10. **Limits.** *Recommended:* 1,000 characters, edit window 15 minutes, 10 comments per 10 minutes / 100 a day / 20
    per result a day per player.
11. **Reply notifications.** *Recommended:* the parent's author and earlier repliers in that sub-thread (not all
    commenters of the result), with their own switch "Replies to my comments" (default on), one push category for both.
12. **Pushes for comments on old results.** *Recommended:* yes (unlike applause's 30-day cut) - a comment is a person
    talking to you; the per-result and per-day push limits still apply.
13. **Links in comments.** *Recommended:* plain text, nothing turned into a link in v1 (spam); revisit with the report
    numbers.
14. **The blocked side commenting on the blocker's result.** *Recommended:* accepted with the normal answer and shown to
    its author only (never to the owner or anybody else, no notification) - the only way to keep "they cannot comment
    on each other's results" without telling the blocked side (player-blocklist.md). Confirm this reading.
15. **Comment text in the bell row and the push.** *Recommended:* yes, the newest comment shortened (the chat push
    precedent) - a count alone makes people open the app to learn nothing.
16. **Order of a thread.** *Recommended:* oldest first (a conversation reads top down), the newest 20 top-level
    comments rendered with "Show earlier comments" above them.
17. **Does "Hide applause" also stop "Someone was faster than you"?** *Recommended:* no - it is not applause and has its
    own switch (Customize feed / Edit profile); the story Share also stays.
18. **Privacy policy lines** (legal, Jan's OK): the en draft above; the five other locales in the PR. `FEED_COMMENTS`
    goes on for everybody only after they are live.
19. **Does an opt-out close the player's own results to everybody else?** Jan said "completely hide for the user";
    closing their results to others is this plan's addition (recommended by the brief): it also hides, for everybody,
    the applause and comments others already gave on those results, until the player switches back. *Recommended:* yes
    - nothing should happen on a post its owner cannot see or moderate. Alternative: hide only for the player; others
    keep applauding / commenting and the player is simply never told.
