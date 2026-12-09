# Phase 3 - Reactions (👏, ♡ Want it), the story share card and "Someone was faster than you" notifications

Part of the Home feed + Community project ([README](README.md), proposal https://claude.ai/artifact/VeHj5ddMbZZmbNs61JK3kp,
Part 3 "I'm leaving Instagram for this"). Worktree `.claude/worktrees/home-feed-p3`, branch `home-feed-p3-reactions`,
test databases `sp_hf3_test*`, preview on port 18097.

Status: **plan, 2026-12-09.** Written from Jan's decisions (README, phase 2 Decisions, the phase brief of 2026-12-09) and
the code on `main` at `68886bc26`. Nothing is built yet. The [open questions](#open-questions) at the end need an answer
(or the default stated there) before the build.

## Goal

The result is the post (README "Social"). This phase gives a post the two reactions the proposal promised and a way to
take it to Instagram:

1. **👏 Applause** on any result someone can see that is not their own. One per player per result. No self-applause.
2. **♡ Want it** on a result: it puts the puzzle on the viewer's wishlist through the existing wishlist commands, and
   the owner learns how many people want it.
3. Both live on the **result** (`puzzle_solving_time`), never on a feed row. They show on the feed's finish card and on
   the result detail page. Each shows a count; "who applauded" opens a list that keeps the blocklist and private
   profiles.
4. **A batched bell notification** for the result's owner ("Anna and 3 others applauded your time on London Postcard"),
   pushed through the existing pipeline, with its own off switch.
5. **"Someone was faster than you" as a notification** too: the same overtake rule as phase 2's in-feed card, at most
   one per puzzle per day. Its off switch is the same one Customize feed shows.
6. **A story-sized share card** (1080×1920) of one result, drawn on the server, shared with the system share sheet in
   the apps and on phones (Web Share with the image file), downloaded on desktop. Only the owner can share it, and only
   for a public result.
7. **Its own switch, `FEED_REACTIONS`** (Jan, 2026-12-09: "keep different switch for the feed itself and for the
   reactions"), separate from the feed's `HOME_FEED`. Admins always see it; `1` = everybody.

Done when:
- Reactions, the "who" list, both notifications and the share card work on iOS, Android, phone web and desktop web.
- Either flag can be on while the other is off ([The two switches](#the-two-switches-home_feed-and-feed_reactions)).
  With `FEED_REACTIONS` off for a viewer: no reaction row, no Share action, no new notifications, nothing in the
  settings. With both off, every page is statement for statement what it is today.
- Every new read keeps the read-side rules and is in its canary test. The statement budgets are pinned.
- All six locales have every new key.

**Out of scope:** comments (phase 4), puzzle Q&A (phase 5), community posts, the smart ranking (separate work: this
phase does not change `FeedAssembler`'s ordering or budget), counts as status anywhere (no reaction totals on profiles,
no "most applauded" lists, no reactions in API v1), e-mails about reactions, Android notification channels and
"image + link" in the apps' share sheet (both need an app build, see [Rollout](#rollout)). The README's Phase 3 also
listed **record cards and new-puzzler cards**: the brief for this run leaves them out ([Q1](#open-questions)).

## What changes against the master plan and the proposal

- **A second flag.** The README planned one switch for the whole project. Jan split it on 2026-12-09: reactions, the
  share card and the two new notifications sit behind `FEED_REACTIONS`, the feed behind `HOME_FEED`.
- **One notification for both reactions.** The proposal's "♡ … tells the owner how many want it" and the brief's
  batched 👏 notification are one row per result: "Anna and 3 others applauded your time on London Postcard · 2 want
  this puzzle". A result with only ♡ reads "2 puzzlers want London Postcard after your finish". One type, one switch,
  one push category: fewer things to turn off. See [D-notify](#decisions-taken-in-this-plan).
- **Nobody is named for ♡.** Wanting a puzzle is a wishlist entry, and wishlists are private by default
  (`player.wish_list_visibility` default `private`). Naming who wants it would publish part of a private wishlist. The
  count is shown; the names are not ([Q4](#open-questions)).
- **The share card links back only on the web.** Both shells' `share` component send the image *or* a link
  (`ShareComponent.swift` / `.kt`: the image wins), so a shared image from the apps carries no link. The card prints
  `myspeedpuzzling.com`. Sending both is a shell change for the batched app build ([Q15](#open-questions)).
- **The proposal's mockup draws the share card over the finish photo with the rank on it.** Kept, with the facts in
  the site's result-badge words ([docs/features/result-badges.md](../result-badges.md)).

## The two switches (`HOME_FEED` and `FEED_REACTIONS`)

One decision point per flag. `HomeFeedFeature` (existing) and a new `ReactionsFeature`:

| Method | Answers | Used by |
|---|---|---|
| `ReactionsFeature::isVisible()` | the session: `FEED_REACTIONS` on (guests included), or `ADMIN_ACCESS` | every page and route a person opens; Twig `reactions_visible()` |
| `ReactionsFeature::isOnFor(string $playerId, bool $isAdmin)` | a given player, no session: the flag on, or that player is an admin | the notification writers (the **receiver**), the story card image (its **owner** - the apps download it without cookies, the `PuzzledFeature::isOwnCardServed()` precedent), the settings forms |

What each combination shows (for a viewer who is not an admin; admins always get the `on` column of both):

| | `FEED_REACTIONS` off | `FEED_REACTIONS` on |
|---|---|---|
| **`HOME_FEED` off** | Today's site: Home = the Recent activity tabs, result detail without reactions, no new notifications, no new settings. | Home = the Recent activity tabs (unchanged). **Result detail**: reaction rows, "who" list, Share for the owner. **Bell + push**: reactions and "faster than you". **Settings**: the two notification switches (Edit profile) and two push categories (the apps' push page). |
| **`HOME_FEED` on** | The phase 2 feed as it is today: finish cards with an empty footer, no Share in ⋯, the in-feed beat card. | Everything: the feed's finish cards carry the reactions row, the own card's ⋯ has Share, the result detail as on the left. The "faster than you" switch is the same stored value in Customize feed and in Edit profile. |

Notes:
- **New routes are `result_social_*`, never `hub_feed_*`**: a `hub_feed_*` route 404s while `HOME_FEED` is off
  (`HomeFeedGateTest`), and reactions must work on the result detail without the feed. `ResultSocialGateTest` reads
  every `result_social_*` route from the router (a new one fails until listed). Own stateless CSRF id `result_social`
  (`config/packages/csrf.php`).
- **The beat switch has a second home.** With `HOME_FEED` off, Customize feed cannot be reached, so the "Someone was
  faster than you" switch also sits in Edit profile → Messaging & notifications (both write
  `feed_settings.kinds.beat_your_time`; D2's default stays: off for players opted out of rankings).
- **The writers ask about the receiver**, not the session: an admin who applauds a non-admin's result while the flag is
  off creates the reaction row (it shows once the flag is on) but no notification for that player.
- **Kill switch** (`0` after being on): reactions stay stored, every row and Share disappear, no new notification is
  written, and the two new notification types are left out of a non-admin's bell list (`GetNotifications` branch) and
  push. The unread count may still include rows written while it was on until they are read or pruned
  ([Risks](#risks)).

## Per platform

One set of Twig templates; markup branches on the server with `is_ios()`, `is_android()`, `is_web()`, never with the
JS `html.native-app` class. Hit areas ≥ 44 pt (iOS, web) and ≥ 48 dp (Android). Colours: `$primary` and its tint
`rgba($primary, .12)` only, greys, the existing semantic colours (Jan 2026-12-09); white cards keep `$box-shadow-sm`.

### The reactions row (feed finish card and result detail)

Jan's density rule (2026-12-09): **icon + count, tap to toggle, tap the count to see who; no big buttons.** One line,
the same on every platform, in the finish card's existing empty `<footer class="hf-card-foot">`:

```
👏 12   ♡ 3
```

- **👏** is the emoji ([Q2](#open-questions): Bootstrap Icons 1.11.3 has no clapping hands; the emoji renders natively on
  each platform, as in the proposal's mockup). **♡** is `bi-heart` / `bi-heart-fill`.
- **Not reacted:** the glyph at full colour, the count in `$gray-700`. **Reacted:** the glyph in a tinted round
  (`rgba($primary, .12)`), `bi-heart-fill` in `$primary`, the count in `$gray-900` semi-bold. Colour never carries the
  state alone: `aria-pressed` + the filled heart.
- **Count 0:** the glyph alone, no "0". A guest's row with both counts 0 is not rendered (nothing to say, nothing to
  tap).
- **Two hit targets per reaction:** the glyph toggles; the count opens "who" (👏) - for ♡ the count is plain text
  (nobody is named, [Q4](#open-questions)). Each target is 44/48 px tall through padding that overlaps the card's
  padding, so the visible line stays ~22 px and the card grows by one compact line (measured in the browser walk,
  recorded in "As built"; Jan's "compact" rule is the bar).
- **Own result:** counts only, never a toggle (no self-applause; ♡ on your own puzzle means nothing). The count still
  opens "who".
- **Which cards:** the single-result finish card (`cards/finish.html.twig`) only. Group cards, a player's grouped rows,
  listings, round results and the beat card get no row ([Q12](#open-questions)) - their rows link to a result detail
  that has it.
- **Pair/team results:** one row for the result. Registered members are owners: counts only for them.
- **Results that never get a row:** needing verification (`suspicious`), unfinished (`pieces_placed`), relay legs,
  tracker-less imports (no owner), secret puzzles before their reveal (`PuzzleSecrecy`). Relax solves do get one
  ([Q14](#open-questions); D-relax: relax solves count as solves).
- **Feedback:** the toggle is optimistic (state and count change at once), the POST follows; a failure reverts and
  shows the feed's toast. The apps add a light haptic on 👏 on (`haptics.js` → `haptic` bridge component: iOS impact
  light, Android `CONFIRM`). A 150 ms scale pop on the glyph, none under `prefers-reduced-motion`.
- **Guests** (flag on): counts are shown; a tap on a glyph goes to sign-in with `return` = the current page
  ([Q11](#open-questions)).

### iOS (Hotwire Native, `top-bar` shells)

- **Row:** as above; plain icon + count like Threads/Instagram, no button chrome [HIG: inline actions in content
  should be lightweight; feedback through haptics].
- **"Who applauded":** a native modal sheet at the **medium detent** with a grabber, drag to large
  (`result_social_reactions` in a new `NativePathConfiguration::REACTIONS_SHEET_ROUTES`, `modal_style: medium`, like
  the Community scope sheet) [HIG: a sheet for a short, dismissible list]. Rows: avatar, name (link to the profile,
  closes the sheet with a default-context visit), country flag. A private reactor is "Private puzzler" with the
  neutral avatar and no link.
- **From inside the result detail** (the site's modal in the WebView, `modal-frame`): no second modal - the count
  expands the list inline under the row (a Turbo Frame of the same route).
- **Share:** own finish card ⋯ → **Share** (`bi-box-arrow-up`, the iOS share glyph), and a Share button beside Edit on
  the owner's attempts in the result detail. Both open the **share sheet page** (`result_social_share`, native modal at
  the **large** detent - it shows a 9:16 preview): the card preview, one primary **Share** (the `share` bridge: the
  shell downloads the signed image and opens `UIActivityViewController`; Instagram's "Stories" target is in that sheet
  when Instagram is installed), and **Copy link** [HIG: use the system share sheet, never a custom one].
- **Notifications:** bell rows and pushes as today; a tap opens the result detail.

### Android (Material 3 shell, solid bars, system Back closes overlays first)

- **Row:** M3 icon toggles without a container, 48 dp, the state layer on press (`_native-app.scss`), ripple-free
  glyph swap [M3: icon buttons, toggle variant].
- **"Who applauded":** the shell's modal bottom sheet (`hotwire://fragment/web/modal/sheet`, the same route list -
  Android ignores `modal_style`); Back closes it first [M3 bottom sheets].
- **Share:** ⋯ → **Share** (`bi-share`, the Android share glyph) and the result detail's Share open the same share
  sheet page as a full modal; Share hands the signed image to the `share` bridge → Android Sharesheet
  (`ACTION_SEND`, `image/jpeg`), where Instagram offers Stories [Android: use the Sharesheet].
- **Push:** the two new categories post into the default channel until the batched app build adds channels
  `reactions` and `faster` (`PushNotifications.kt`, an unknown category falls back today) ([Rollout](#rollout)).

### Web, phone (< 992 px)

- **Row:** as above.
- **"Who applauded":** the site modal (`modal-frame`); from inside the result detail modal, inline (as iOS).
- **Share:** the share sheet page in the site modal. **Share** uses `navigator.share({files: [card], url})` where
  `navigator.canShare({files})` (iOS Safari, Android Chrome); the image is fetched when the sheet opens, so Safari still
  counts the tap as the user's (the Puzzled precedent). Without file sharing: **Save image** (a `download` link) +
  **Copy link**.

### Web, desktop (≥ 992 px)

- **Row:** as above, plus `:hover` (the tint) and a `title` on each glyph ("Applaud", "Want it - adds to your
  wishlist"). Keyboard: both are `<button>`s in the card's tab order, above the stretched link (`.hf-above`).
- **"Who applauded":** the site modal at `modal-sm`.
- **Share:** the same share sheet in the site modal; desktop browsers mostly lack file sharing, so **Save image** is
  the primary button and **Copy link** sits beside it (macOS Safari has `canShare({files})` and gets Share).

### Settings (every platform)

- **Edit profile → Messaging & notifications** (web and apps), only when `reactions_visible()`: two switches under a
  small "In MySpeedPuzzling" heading:
  - "Reactions to my results" (bell + push of `ResultReactions`; new `feed_settings.notify_reactions`, default on);
  - "Someone was faster than me" (the feed card **and** the notification; the existing
    `feed_settings.kinds.beat_your_time`, default on, off for players opted out of rankings - D2).
- **Push notifications page** (apps; reachable on the web): two new categories, `reactions` and `faster`, listed only
  when `reactions_visible()`. **Saving the page keeps the stored value of every category it did not show** - today the
  controller writes `false` for any category missing from the POST, which would switch a hidden category off.
- **Customize feed** (`HOME_FEED` on): the beat switch's help text adds "Also as a notification" while
  `reactions_visible()`.

### Accessibility (all platforms)

- Glyph buttons: `aria-pressed`, `aria-label` "Applaud" / "Want it - add to your wishlist" (the count is read with
  them: "Applaud, 12"). Count buttons: "See who applauded (12)". The ♡ count is text in the label ("3 want this
  puzzle").
- After a toggle a `role="status"` region (the feed's toast region, or a visually hidden one on the detail page) says
  "Added to your wishlist" / "Removed from your wishlist" for ♡; 👏 is announced by `aria-pressed` alone.
- The share sheet's preview `<img>` has an `alt` saying what the card says ("Your time 38:41 on London Postcard,
  personal best, 12th of 214").

## Reactions: the rules

**Who may react** (checked on the server, the client's buttons are only a mirror):
- signed in, `ReactionsFeature::isVisible()`;
- the result is one the reactor can open (`GetReactableResult`: the result detail's visibility - not blocked either
  way through `HiddenPlayers`, a private tracker only through `PrivateProfileAccess`, a pair/team visible when any
  member is - and the "never" list above: not suspicious, not unfinished, not a relay leg, not tracker-less, puzzle not
  secret);
- not an owner (the tracker or a registered member).

Otherwise the POST answers 404 (same as a result one cannot see).

**👏 Applause:** one row per (result, player). On = insert if missing; off = delete. Idempotent: the POST carries the
wanted state (`on=1|0`), never "toggle", so a double tap or a retried request cannot flip it twice.

**♡ Want it (D-want, Jan asked for a decision):**
- **On:** the reaction row is written. When the puzzle is **not** on the viewer's wishlist, `AddPuzzleToWishList`
  (existing command, `removeOnCollectionAdd: false`, the puzzle page's default) is dispatched and the reaction
  remembers `added_to_wishlist = true`. When it **is** there already, the wishlist is not touched (the command would
  overwrite the entry's own "remove when added to the collection" choice) and `added_to_wishlist = false`. The toast
  says "Added to your wishlist" / "Already on your wishlist".
- **Off:** the reaction row is deleted. **The wishlist entry is removed only when this reaction added it**
  (`added_to_wishlist = true`) **and it is still there** (`RemovePuzzleFromWishList`). The toast says "Removed from your
  wishlist" with **Undo** (sets ♡ on again).
- *Why:* ♡ reads as one gesture "I want this puzzle"; undoing it should undo what it did, and only that. An entry the
  player made elsewhere (from the puzzle page, an import, a scan) is theirs and survives. Removing the puzzle from the
  wishlist elsewhere leaves the reaction ("I wanted it" stays true for the owner's count).
- A secret puzzle refuses the wishlist add (`SecretPuzzleAccess`) - such results have no row anyway.

**Counts** are aggregates: unfiltered, like every count on the site (rules table, README). A count includes reactors
the viewer blocks and private reactors; the "who" list does not show the first and masks the second.

**"Who applauded"** (👏 only): newest first, 50 a page with "Show more"; blocked players (either way, `HiddenPlayers`)
left out; private players masked as "Private puzzler" - no name, code, avatar, link or id in the DOM - unless
`PrivateProfileAccess` reveals them to the viewer. The list never says how many are hidden.

**No engagement bait** (README "Never build"): no reaction totals on profiles or player cards, no "most applauded"
anywhere, no streaks, no "X liked this" feed rows, no reaction-based ordering (the smart ranking may read them later -
that is its own decision).

**Rate limit:** 120 reaction changes per player per 10 minutes (sliding window, the `online_rate_limiter` Redis factory
precedent); over it the POST answers 429 and the row reverts with "Too many taps - try again in a minute".

## Notifications

### `ResultReactions` (👏 and ♡ on your result)

- **Receivers:** the tracker and every registered member of a pair/team result ([Q8](#open-questions)), but never the
  reactor; each only when `ReactionsFeature::isOnFor(receiver)`, `feed_settings.notify_reactions` is not off, and the
  receiver does not block the reactor either way (`GetUserBlocks::blockedEitherWay()` - async handlers' rule).
- **One unread row per (receiver, result)** (`target_solving_time_id` = the result; **no `actor_player_id`**:
  `GetNotifications::notHidden()` drops a row whose actor the reader blocks, which would hide every later reaction
  too). A reaction while an unread row exists **moves that row's `notified_at` to now** (named method
  `Notification::happenedAgain(DateTimeImmutable)`; the row goes back to the top of the bell) and creates no second
  row and **no second push**. Once read, the next reaction writes a new row and a new push - at most one new row per
  (receiver, result) per hour (an un-toggle/re-toggle storm cannot spam).
- **Concurrent reactions:** `SetResultReaction` implements `SerializedByLock` with key `result-social:<timeId>`
  (`LockUntilCommittedMiddleware`), so two reactions at once see each other's notification row.
- **The text is built when it is read** (`GetNotifications` branch, reading `FROM page notification`): the 👏 and ♡
  counts on the result now, and the newest applauder the **receiver** may see (not hidden, public or revealed by
  `PrivateProfileAccess`). **The push is read in the worker, where nobody is hidden**: there the named applauder is
  picked with the receiver's blocks applied (`GetUserBlocks::blockedEitherWay()` over the newest applauders), and
  `PushOnNotificationCreated::namedPlayerIds()` gets `reactionNamedPlayerId`, so a push never names a blocked player. "Anna and 3 others applauded your time on London Postcard" · "Anna applauded …" · "4
  puzzlers applauded …" (nobody nameable) · "+ · 2 want this puzzle" · ♡ only: "2 puzzlers want London Postcard after
  your finish". A row whose counts fell to 0 (all withdrawn) is left out of the list.
- **Link:** the result detail (`puzzle_result_detail`, the opened time = this result).
- **Push:** `PushCategory::Reactions` (default on), title "Applause", body = the bell text, path = the result detail,
  `threadId` `reactions-<timeId>` (the lock screen replaces, never stacks). The push is sent once per row
  (`NotificationCreated`), so a batch is one push.

### `FasterThanYou` ("Someone was faster than you")

- **Rule = phase 2's overtake rule (D2), computed when the finish is written:** a new solo timed finish (not relax,
  not unfinished, not needing verification, not a relay leg, puzzle not secret) by a **public** player not opted out of
  rankings, faster than the receiver's solo timed best on that puzzle (logged before the finish, not needing
  verification), where the finisher's previous best (`prev_best_seconds` fact) was none or not faster than the
  receiver's best. Private finishers never notify (a push names them; revealed-to-some is not worth the complexity).
- **Receivers also need:** `ReactionsFeature::isOnFor(receiver)`; the beat switch on (stored, else on unless opted out
  of rankings - `FeedCardKind::BeatYourTime->enabledByDefault()`); the finisher not in the receiver's feed mutes
  (`feed_settings.hidden_player_ids`); no block either way.
- **Caps (per receiver):** at most **one per puzzle per 24 h** (Jan) and at most **3 per 24 h** overall (the feed
  card's daily cap); and **per finish** at most N receivers, nearest best first ([Q5](#open-questions); N is set from
  build step 0).
- **Written by** an async handler hooked on the feed writer, never on the add-result handlers: `RecordResultInFeedHandler`
  (live writes only) calls `FeedEvent::recordedLive()`, which records `ResultRecordedInFeed`; its sync listener
  dispatches `NotifyFasterThanYou` (routed `async`). The backfill and the edit refresh never notify (an edit is not
  news; 30 days of backfill would be a flood).
- **One statement** finds the receivers (`GetOvertakenPlayers::byFinish()`), with the same predicates as
  `GetBeatYourTime` from the receiver's side; `GetOvertakenPlayersParityTest` pins, **for public finishers and before
  the caps**, that a viewer is a receiver of finish F exactly when `GetBeatYourTime::forViewer(viewer)` lists F (no
  dismissals, no mutes, inside the window). The one deviation from "the same rule": the card also shows a private
  finisher who reveals themself to the viewer; the notification never does. Then one
  `Notification` per receiver (`target_solving_time_id` = the finisher's result, `actor_player_id` = the finisher -
  here `notHidden()` dropping it after a later block is right).
- **Bell row:** "Anna was faster than you on London Postcard · 38:41" (+ " vs your 41:12" while the receiver's best
  is still slower). Never "beat you" / "defeated" (`.claude/rules/translations.md`). Left out when the finisher's
  result now needs verification or the finisher went private. Link: the finisher's result detail.
- **Push:** `PushCategory::Faster` (default on, [Q6](#open-questions)), `threadId` `faster-<puzzleId>`.
- The in-feed beat card stays as it is; dismissing a card does not touch the notification, "Stop showing these" turns
  both off (one switch).

## The story share card

**What it shows** (1080×1920 JPEG; only background inside Instagram's bars - `SAFE_TOP` 250 / `SAFE_BOTTOM` 340 px,
the Puzzled values):
- the upper ~55 %: the **finish photo** of this result when it has one (the owner shares it themself - drawn for the
  owner like the existing `?e=` card, [Q10](#open-questions)), else the puzzle's box image, cover-cropped, fading into
  a white lower panel;
- the **time** big (Rubik Bold, tabular figures) - "Relax" for a relax solve;
- the **puzzle name** (two lines at most, then shortened at a word), "1000 pieces · Ravensburger";
- the **pills and facts** in the result-badge words and inks: 1st try (`#0f65bd` on its tint), Unboxed (`#aa4d0e`),
  then "Personal best" and "12th of 214" (the rank the result detail shows now - the standing of the subject's best,
  only when this attempt *is* the best; a coral icon on a win, as on the site);
- the **player**: the avatar (circle) and the display name; a pair/team: "with Petr" / the team name, private members
  left out;
- the **footer**: the hand-made mascot `public/img/puzzlie-1.png` **as is** (scaled only - never redrawn, recoloured or
  generated), the MySpeedPuzzling logo and `myspeedpuzzling.com`.

The texts are drawn in the owner's language (the URL's locale) with `PuzzledCardFonts` (Rubik, then Noto Sans JP, then
Droid fallback, never a tofu box), at ≥ 4.5:1 contrast. A Story only - no og variant (the result detail page is
`noindex` and has no og:image today).

**"Public result"** (who gets a Share at all): the tracker's profile is public; the result is not suspicious, not
unfinished, not a relay leg, not tracker-less; the puzzle is not secret and its image not held back. A private owner
gets no Share ([Q16](#open-questions)); a result that becomes non-public later stops being served.

**Who may share:** the **tracker** (the brief's "the result's owner"); the card shows the tracker's name and avatar,
and the gate `ReactionsFeature::isOnFor()` asks about the tracker. Registered members sharing too would need the card
to know whose card it is (the member in the token) - [Q13](#open-questions).

**Signed URL** (the apps' `share` bridge downloads without cookies): `result_social_story_card`,
`/{_locale}/result/{timeId}/story/{token}.jpg`, `token` = `<card version, 16 hex>-<signature, 32 hex>`, the signature an
HMAC-SHA256 with the kernel secret over `result-story|<timeId>|<locale>|<card version>`, cut to 128 bits
(`ResultStorySignature`, the `PuzzledCardSignature` pattern). Per request: signature → result → "public" now →
`ReactionsFeature::isOnFor(owner)` → facts → version compared (an outdated URL is a 404 even while its file is kept) →
the kept file or drawn. **Card version** = `CardVersion`-style hash of everything drawn (time, puzzle name, brand,
pieces, photo path, facts, name, avatar, locale, `ResultStoryCardRenderer::VERSION`). In
`NativePathConfiguration::DOWNLOAD_ROUTES` (never a WebView visit).

**Kept:** `CardCache` kind `result-story` (`cards/result-story/<timeId>/<version>.jpg`, 48 h, pruned by the hourly
`myspeedpuzzling:prune-result-images`). Headers: flag on for the owner - `public, max-age=3600` (a shared cache keeps
an old card at most an hour after the owner went private; never `immutable`); while dark - `private, no-store`.

**Drawn** by `ResultStoryCardRenderer` (Imagick, `ResultImageJpeg` progressive q88 sRGB, `ImageMetadata::strip()` - no
EXIF/GPS from the photo), with Sentry spans `result_story` (photo read, draw, encode). Only when the share sheet opens
(never on a feed render). A reference image test like `GetResultImageTest` guards the drawing.

**The share sheet page** (`result_social_share`, GET, owner only, 404 otherwise): the preview (the very signed JPEG,
9:16, sized to the sheet, a shimmer behind it - no layout jump), the platform's buttons ([Per platform](#per-platform)),
Copy link (the result detail's full-page URL, public for a public result). The shared text: "My time on %puzzle% -
MySpeedPuzzling". `story_share_controller.js` follows `puzzled_share_controller.js` (native bridge first; else
`canShare({files})`; else the download link) without the Puzzled-only parts (styles, copy image).

**The 800×800 card stays** (`result_image`: the recap page after saving a time and the ☰ menu of own results). This
phase does not touch the recap (it is the add-result flow's last step) - [Q9](#open-questions).

## Data

### New table `result_reaction` (entity `ResultReaction`; migration by `doctrine:migrations:diff` against a scratch DB)

| Column | Type | Notes |
|---|---|---|
| `id` | uuid | `Uuid::uuid7()` |
| `solving_time_id` | uuid, FK `puzzle_solving_time` **ON DELETE CASCADE** | the result is the post |
| `player_id` | uuid, FK `player` **ON DELETE CASCADE** | the reactor (account deletion: account-deletion.md rule for columns referencing `player`) |
| `kind` | varchar(10), `ReactionKind` enum: `applause`, `want` | |
| `created_at` | timestamp | |
| `added_to_wishlist` | bool, default false | `want` only: this reaction put the puzzle on the wishlist |

- Unique `(solving_time_id, player_id, kind)` - also serves the counts (`WHERE solving_time_id IN (…)`) and the "who"
  list. Index `(player_id, created_at)` for the data download and the rate limit.
- **`puzzle_solving_time` is not touched** (no counter columns): the add-result path and its hot table stay as they are.
  Counts are read with one grouped statement per page.
- Expected size: ~1,200 results a day; even at one reaction per result it is ~0.5 M rows a year - an index lookup per
  page. No pruning.

### `feed_settings`: one new column

`notify_reactions` boolean, default true (the "Reactions to my results" switch). No row = defaults, as today. The beat
switch is the existing `kinds.beat_your_time`.

### `notification`: no new column

Both types use `target_solving_time_id` (a new `target_*` column would plan badly for weeks: notifications.md, #286 /
#288). `Notification::happenedAgain()` moves `notified_at` (the field is already mutable). Possibly one hand-written
partial index for the "faster" caps, `custom_notification_faster` on `(player_id, notified_at) WHERE type =
'FasterThanYou'` - only if the EXPLAIN on production sizes asks for it (database.md naming).

## Write path

| Message | Handler | Notes |
|---|---|---|
| `SetResultReaction(playerId, timeId, kind, on)` | `SetResultReactionHandler` | `SerializedByLock` (`result-social:<timeId>`); checks reactable + not owner; writes/deletes the row; ♡ dispatches `AddPuzzleToWishList` / `RemovePuzzleFromWishList` (nested, same transaction - the `AddPuzzleSolvingTimeHandler` precedent); calls `ReactionNotifications::reacted()` on "on" |
| - | `ReactionNotifications` (service) | receivers, settings, blocks, create or `happenedAgain()`, the 1-hour rule |
| `NotifyFasterThanYou(feedEventId)` (async) | `NotifyFasterThanYouHandler` | `GetOvertakenPlayers::byFinish()`, caps, one `Notification` each |
| event `ResultRecordedInFeed` | `QueueFasterThanYouWhenRecorded` (sync listener → dispatch) | recorded only by `RecordResultInFeedHandler` through `FeedEvent::recordedLive()` |
| `EditMessagingSettings` (changed) | `EditMessagingSettingsHandler` | two new nullable bools (`notifyReactions`, `notifyFaster`): `null` = not shown, leave as is |
| `EditPushSettings` (changed via the controller) | - | the controller fills categories it did not show from the stored settings |

The add-result handlers are untouched (`RecordResultInFeedHandler` runs async after them, phase 2).

## Read model and endpoints

Queries (`src/Query`, every statement with its read-side fragments):
- `GetResultReactions::countsFor(list<timeId>, ?viewerId)`: one grouped statement - 👏 count, ♡ count, and the
  viewer's own two flags per result. Aggregates (unfiltered): `BlocklistQueryCoverageTest` entry "aggregate".
- `GetResultReactions::applauders(timeId, offset)`: the "who" list with `HiddenPlayers::sqlExclude('r.player_id')` and
  `PrivateProfileAccess::sqlIsPrivate('p')` (masked rows carry no id).
- `GetReactableResult::forViewer(timeId)`: one row - may the viewer see it, owners' ids, reactable, puzzle id, "public
  result" for the share card. Built from the result detail's visibility fragments (a test compares it with
  `GetPuzzleResultDetail::byTimeId()` on every fixture time for five kinds of viewer).
- `GetOvertakenPlayers::byFinish(feedEventId, limit)`: the async statement above.
- `GetNotifications`: two new UNION branches; `PlayerNotification` gets `reactionApplause`, `reactionWant`,
  `reactionNamedPlayer` (name/code/avatar or null), `fasterSeconds`, `fasterYourSeconds`.

Endpoints (single-action controllers in `src/Controller/ResultSocial/`; localized paths under the result's
`/en/result/{timeId}` family; all `noindex`; 404 when `ReactionsFeature` hides them):

| Route | Method | Answer |
|---|---|---|
| `result_social_react` | POST `kind`, `on` | Turbo Stream replacing every `.rx-<timeId>` on the page (the feed card and an open detail modal at once); without the stream header a 303 back (`ReturnUrl`) |
| `result_social_reactions` | GET `?offset=` | the "who" list: native sheet page, site modal, or the inline frame (`Turbo-Frame` header) |
| `result_social_counts` | GET `?ids=` (≤ 30) | JSON counts + own flags - the apps' held block refresh (below); `private, no-store` |
| `result_social_share` | GET | the share sheet page (owner + public result only) |
| `result_social_story_card` | GET | the image (owner-based gate, see above) |

### Apps: fresh counts in the held block

Home's list is the held block (`data-live-ignore`, never morphed). A toggle on the card itself updates it in place. A
toggle inside the result detail **modal** (the site's `modal-frame` in the WebView - the card's link carries `data-turbo-frame="modal-frame"`;
**verify in the build walk** that both shells keep it in the page) is the same document: the Turbo Stream's `targets=".rx-<timeId>"` updates the
card too. A toggle on a **pushed page** (a result opened from a notification) or someone else's applause is not in the
held copy: on `msp:page-refreshed` and "shown again" (the hooks phase 2 uses for "↑ N new") `reactions_controller.js`
asks `result_social_counts` for the cards in and near the viewport and updates count and state **in place** (fixed-width
slot, no reflow). Never a jump, never a stale own state.

## Read-side rules and canary tests

| Rule | How | Canary / guard |
|---|---|---|
| Blocked players never show | the "who" list filters `HiddenPlayers`; a reaction from a player the receiver blocks (either way) writes no notification; the bell row names only a nameable applauder; "faster" checks blocks either way when written and `notHidden()` (actor) when read | `BlocklistCanaryTest`: the who list (feed sheet + detail inline), the bell row of `ResultReactions` (a blocked applauder never named, and no new row from them), a `FasterThanYou` row from a later-blocked finisher gone. `BlocklistQueryCoverageTest`: the new statements |
| Private players masked | "Private puzzler" rows without name/code/avatar/link/id; the bell row names a private applauder only when `PrivateProfileAccess` reveals them to the owner; "faster" never from a private finisher; no Share and no card for a private owner; a private member never on a pair's card | `PrivateProfileCanaryTest` (grep the private player's id and code in the who list, bell row, share sheet, card URL; memory `project_masked_rows_leak_ids`); `PrivateProfileQueryCoverageTest` |
| Times that need verification | no reactions row, no reacting, no card; "faster" ignores them on both sides, and its bell row disappears when the finisher's time is marked later | `SuspiciousTimeQueryCoverageTest` (new statements), a handler test |
| Tracker-less results | no row, no reacting (no owner) | `TrackerlessTimeCanaryTest` adds the result detail of an imported result |
| Secret puzzles | no row, no Want it (`SecretPuzzleAccess`), no card, no "faster" | `SecretPuzzleRouteCanaryTest` gets the `result_social_*` routes |
| Home's feed | the reactions row carries the time id only (`.rx-<timeId>`, form fields) - never a player id | `HomeFeedCanaryTest` (the reactions row on a finish card of a pair with a private member) |
| Copy photos | the card draws only the result's finish photo or the box (`ResultCardPhoto`), never `copy_photo` | `CopyPhotosPrivacyCanaryTest` gets the card |
| User text | names on the card are drawn, not HTML; the bell rows print their translations with `raw` (`notifications/_rows.html.twig`), so the new rows escape every name and puzzle name by hand (`e`) and join `HtmlEscapingCanaryTest` | `HtmlEscapingCanaryTest` |
| Members-only | none: reactions and sharing are free for everybody (no `_benefits.html.twig` change) | - |

## Statement budget

Pinned in the tests below after the first build (upper bounds; the flag-off numbers are today's, exactly):

| Page | Today | Flag on |
|---|---|---|
| Home, guest (`HomeFeedActionsTest`) | ≤ 2 | ≤ 3 (+ counts) |
| Home, signed in | ≤ 14 | ≤ 15 (+ counts) |
| `hub_feed_page`, `hub_feed_new_items` | ≤ 4 | ≤ 5 |
| Result detail modal, guest (`testModalCostsTwoQueries`) | 2 | 3 (+ counts for all attempts in one statement) |
| Result detail, signed in | today | today + 1 |
| `result_social_react` POST | - | ≤ 12 (profile, reactable, lock, row, wishlist check/write, receivers' settings, notification check/write) |
| `result_social_reactions` | - | ≤ 3 |
| `result_social_counts` | - | ≤ 3 (profile, remember-me check, counts) |
| `result_social_share` | - | ≤ 5 |
| `result_social_story_card` (kept file) | - | ≤ 4 (result, owner, standing, photo path) |

New `ResultSocialQueryBudgetTest` pins the new routes; the existing budget tests get the "flag on" cases.

**Plans on production sizes** (read-only EXPLAIN, `reference_production_access`): the counts statement (≤ 25 ids),
`GetOvertakenPlayers::byFinish()` on London Postcard (5,044 solo times, 1,718 players) and on the most-solved puzzle,
the two notification branches with the heaviest reader (22k rows), the "faster" caps' lookup. Recorded in "As built".

## Caching

- Counts: read live (index lookups over ≤ 25 ids). The guest feed's 30-second row cache stays as it is; counts are a
  separate statement so the cached rows never carry stale counts or a viewer's own flags.
- The story card: `CardCache` 48 h + `public, max-age=3600` (flag on) as above.
- `result_social_counts`, the react POST, the who list for signed-in viewers: `private, no-store`.
- `ReactionsFeature` holds no state (worker mode safe); `GetFeedSettings` is already memoized per request.

## Feature flag (`FEED_REACTIONS`, docs/features/feature_flags.md)

The entry to add (the `HOME_FEED` shape):
- **Feature:** reactions on results (👏, ♡ Want it), the "who applauded" list, the story share card, the
  `ResultReactions` and `FasterThanYou` notifications and pushes, their settings
  (docs/features/home-feed/phase-3-reactions-share.md).
- **Flag:** env var `FEED_REACTIONS` → parameter `feedReactions` (`config/services.php`, default `0` as an `env(...)`
  parameter - **no `.env` line**), bound as `$feedReactions` → `ReactionsFeature` (`src/Services/ResultSocial/`), the
  single decision point: `isVisible()` (session: `ADMIN_ACCESS`, or the flag on - guests included), `isOnFor()` (a
  receiver or a card's owner: the flag on, or that player is an admin). Twig `reactions_visible()`.
- **Independent of `HOME_FEED`:** either can be on alone (the table in the phase doc).
- **Default:** off. Every `result_social_*` route 404s to everybody but admins (`ResultSocialGateTest`); no row, no
  Share, no new notification, no new setting.
- **Not gated:** nothing writes on its own - reactions only come from people who see the buttons (admins while dark).
- **Gated files:** `src/Controller/ResultSocial/*`, `templates/result_social/*`, the reaction branches in
  `templates/home_feed/cards/finish.html.twig`, `templates/home_feed/_menu.html.twig`,
  `templates/puzzle_result/_body.html.twig`, the settings blocks, the two `GetNotifications` branches, the writers'
  receiver checks.
- **Switch on:** Jan, after trying it as admin on production (web, iOS, Android). Kill switch: `0`.
- **Remove when:** a few weeks after it is on for everybody; then `ReactionsFeature`, the Twig function and the
  branches go, and this section moves to "Retired".

## Code: add, change

### Add

- `src/Services/ResultSocial/`: `ReactionsFeature`, `ReactionNotifications`, `ResultStoryCard` (facts + version),
  `ResultStoryCardRenderer`, `ResultStorySignature`, `ResultStoryUrls` (the owner's signed URL, Twig).
- `src/Twig/ResultSocialTwigExtension.php`: `reactions_visible()`, `result_story_share_url(timeId)` (null unless the
  viewer may share).
- `src/Entity/ResultReaction.php`, `src/Repository/ResultReactionRepository.php` (plain `readonly`, `persist` only),
  `src/Value/ReactionKind.php`.
- `src/Message/SetResultReaction.php`, `src/Message/NotifyFasterThanYou.php`, handlers `SetResultReactionHandler`,
  `NotifyFasterThanYouHandler`, listener `QueueFasterThanYouWhenRecorded`, event `src/Events/ResultRecordedInFeed.php`.
- `src/Query/GetResultReactions.php`, `GetReactableResult.php`, `GetOvertakenPlayers.php`; results
  `src/Results/ResultSocial/ReactionCounts.php`, `Reactor.php`, `ReactableResult.php`.
- `src/Controller/ResultSocial/`: `ReactToResultController`, `ResultReactionsController`,
  `ResultReactionCountsController`, `ResultStoryShareController`, `ResultStoryCardController`.
- `templates/result_social/`: `_reactions.html.twig` (the row), `reactions.html.twig` + `_reactors.html.twig` (who),
  `share.html.twig` + `_share_buttons.html.twig`, `_react.stream.html.twig`.
- `assets/controllers/reactions_controller.js`, `assets/controllers/story_share_controller.js`,
  `assets/styles/_result-social.scss`.
- The migration (diff): `result_reaction`, `feed_settings.notify_reactions`.

### Change

- `NotificationType` (+ `ResultReactions`, `FasterThanYou`), `PushCategory` (+ `Reactions`, `Faster`, both
  `enabledByDefault`, `tab()` = `home`, `ofNotificationType()`), `PushComposer` (two arms), `GetNotifications` +
  `PlayerNotification` + `templates/notifications/_rows.html.twig`, `Notification::happenedAgain()`.
- `PushOnNotificationCreated::namedPlayerIds()` (+ the named applauder, picked with the receiver's blocks).
- `PushNotificationSettingsController` + `templates/push/settings.html.twig` (categories by visibility, keep hidden
  ones), `MessagingSettingsFormType` + `EditMessagingSettings(Handler)` + `templates/edit-profile.html.twig`.
- `FeedEvent::recordedLive()` + `RecordResultInFeedHandler` (one call; the backfill handler unchanged).
- `templates/home_feed/cards/finish.html.twig` (the footer), `templates/home_feed/_menu.html.twig` (Share on own
  cards), `HomeFeedReader` / `HomeFeedView` (counts for the page's finish cards), `templates/home_feed/settings*` (help
  text).
- `PuzzleResultDetailController` + `templates/puzzle_result/_body.html.twig` (a row per attempt, Share beside Edit).
- `NativePathConfiguration` (`REACTIONS_SHEET_ROUTES` medium; `SHARE_SHEET_ROUTES` large, no pull-to-refresh;
  `result_social_story_card` in `DOWNLOAD_ROUTES`) + the bundled path configurations regenerated (no app build) +
  `NativeSnapshotPolicy` audit entries.
- `config/services.php` (flag), `config/packages/csrf.php` (`result_social`), the rate limiter factory.
- `PuzzlerDataExporter`: a `reactions` section (the player's own: puzzle, kind, date - no other player's id).
- Docs: `feature_flags.md`, `notifications.md`, `mobile-apps/push-notifications.md` (categories table),
  `result-share-image.md` (the story card beside it), `puzzle-result-detail.md`, `data-export.md`, `docs/TODO.md`,
  README + this file's "As built", `.claude/rules/features/home-feed.md` (summary + `paths:` for
  `src/**/ResultSocial/**`, `templates/result_social/**`, `assets/**/reactions*`, `assets/**/story_share*`,
  `src/**/*Reaction*`, `src/Query/GetOvertakenPlayers.php`).

## Translations (all 6: en, cs, de, es, fr, ja - none may fall back to English)

Wording rules: never "beat you" / "defeated" (cs "byl/a rychlejší než ty"), never "rival", never "suspicious". Avoid
gendered past tense for a named applauder in cs/fr/es (use the present or a noun: cs "Potlesk od Anny a 3 dalších";
names are not declined - "Potlesk: Anna a 3 další"). ICU plurals render for 0, 1, 2, 5, 21 in every locale (a test like
`OnlinePluralMessagesTest`).

| Block | Keys (en) |
|---|---|
| `reactions.*` | `applaud` Applaud · `applauded` You applauded · `want` Want it · `want_help` Want it - adds the puzzle to your wishlist · `count_applause` ICU "{count} applause" · `count_want` ICU "{count} want this puzzle" · `who_title` Applause · `who_more` Show more · `private_puzzler` Private puzzler · `added_wishlist` Added to your wishlist · `already_wishlist` Already on your wishlist · `removed_wishlist` Removed from your wishlist · `undo` Undo · `too_many` Too many taps - try again in a minute · `sign_in` Sign in to applaud |
| `share_card.*` (page) | `title` Share your result · `share` Share · `save` Save image · `copy_link` Copy link · `copied` Link copied · `preview_alt` "Your time %time% on %puzzle%, %facts%" · `text` My time on %puzzle% - MySpeedPuzzling · `failed` Sharing didn't work - try Save image |
| `share_card.*` (drawn) | `pieces` %count% pieces · `personal_best` Personal best · `rank` ICU ordinal "{rank}th of {of}" · `relax` Relax · `with` with %names% · `site` myspeedpuzzling.com (1st try / Unboxed reuse `first_attempt` / `unboxed`) |
| `notifications.reactions.*` | `applause_named` ICU "%name% and {others} others applauded your time on %puzzle%" (0 others → "%name% applauded …") · `applause_anonymous` ICU "{count} puzzlers applauded your time on %puzzle%" · `and_want` ICU " · {count} want this puzzle" · `want_only` ICU "{count} puzzlers want %puzzle% after your finish" |
| `notifications.faster.*` | `text` %name% was faster than you on %puzzle% · `times` %time% vs your %yours% |
| `native_app.push.*` | `title.reactions` Applause · `title.faster` Faster than you · `categories.reactions.label` Reactions · `.help` Applause and "want it" on your results · `categories.faster.label` Someone was faster than you · `.help` A puzzler was faster than your best on a puzzle you solved |
| `edit_profile.*` | `in_app_notifications` In MySpeedPuzzling · `notify_reactions` Reactions to my results · `notify_faster` Someone was faster than me |
| `home_feed.*` | `menu.share` Share (key exists, unused) · `settings.kind.beat_your_time_help_notification` Also as a notification |

## Tests to add

- `ResultSocialGateTest` - every `result_social_*` route as guest / player / admin, flag off and on; the card image
  decided by its owner, never the session (while dark an admin's own card serves, a non-admin's signed card 404s - the
  Puzzled rule).
- `SetResultReactionHandlerTest` - on/off idempotent; no self/member applause; not visible → refused; suspicious,
  unfinished, relay, tracker-less, secret → refused; ♡ adds and removes the wishlist entry only when it added it; an
  existing entry and its `removeOnCollectionAdd` untouched; Undo.
- `ReactionNotificationsTest` - one unread row per (receiver, result), `happenedAgain()`, one push per row, the 1-hour
  rule after read, no actor stored, blocked reactor → nothing, a push never names a blocked applauder (worker side), setting off → nothing, flag off for the receiver →
  nothing (admin receiver → yes), team members each, concurrent reactions (lock) one row.
- `GetOvertakenPlayersTest` + `GetOvertakenPlayersParityTest` (against `GetBeatYourTime`).
- `NotifyFasterThanYouTest` - live only (backfill and edit refresh write none), the caps (per puzzle per 24 h, 3 a
  day, N per finish nearest first), mutes, opted-out default, private finisher, blocks, flag per receiver.
- `GetNotificationsReactionsTest` - the texts (named / anonymous / private applauder revealed or not / want only /
  withdrawn to 0 → left out), `FasterThanYou` row gone after the finisher's time is marked or the finisher goes private.
- `PushComposerTest` - the two types in 6 locales; `PushNotificationSettingsControllerTest` - a hidden category keeps
  its stored value; Edit profile keeps both switches when hidden.
- `ResultStoryCardTest` - reference image (`tests/fixtures/result-story/…`, regenerate command in the test), a
  Japanese name, a 2-line puzzle name, relax, pair with a private member, no photo → box; `ResultStoryCardControllerTest`
  - signature, outdated version, private owner, suspicious, secret, headers dark / on.
- `ResultSocialQueryBudgetTest` + the flag-on cases in `HomeFeedActionsTest` and the result detail budget.
- Canary additions listed above.
- `ReactionsScriptTest` (node harness like the other `*ScriptTest`): optimistic toggle, revert on failure, counts
  refresh in place without layout change, guest tap → sign-in.
- `StoryShareScriptTest`: bridge first, `canShare({files})`, download fallback.

## Build order (inside the phase)

0. **Measure on production, read-only** (before pinning the "faster" caps): over the 7 days before the build, for every
   live finish, the number of receivers by the overtake rule (distribution: median, p90, p99, max), the receivers per
   day per player before and after the caps (1 per puzzle per day, 3 a day), and the share of receivers with the app.
   The numbers go into "As built" and decide N ([Q5](#open-questions)).
1. Flag: `ReactionsFeature`, Twig, `ResultSocialGateTest`, CSRF id.
2. Data: entity, repository, enum, migration (diff on a scratch DB, never `migrate` on dev).
3. Reactions write path: message, handler, wishlist, lock, rate limit, notifications (`ResultReactions`).
4. Read: counts, who list, the row partial + `reactions_controller.js`, feed footer, result detail rows, the counts
   endpoint for the held block.
5. Notifications read side: `GetNotifications` branches, rows, `PushCategory`, `PushComposer`, settings pages.
6. "Faster than you": event, listener, async handler, `GetOvertakenPlayers` + parity.
7. Story card: renderer, signature, controller, share page, `story_share_controller.js`, ⋯ Share and detail Share.
8. Canary + budget tests, translations ×6, docs, rule file, `feature_flags.md`, `docs/TODO.md`.
9. Browser walk on the preview (port 18097): iOS and Android user agents at 390 px through the iframe wrapper, phone
   web 390 and 320, desktop 1280 and 1440; toggles, the who sheet, the share page, the drawn card in all 6 locales; the
   card height change measured. Screenshots in the PR.

## Rollout

1. Merge dark (`FEED_REACTIONS` unset = 0). Nothing changes for non-admins; admins see everything.
2. Jan tries it as admin on production (web, iOS, Android): applaud between admin accounts, share a card to Instagram
   Stories from both apps.
3. Jan switches `FEED_REACTIONS=1` - independently of `HOME_FEED` (the result detail and the notifications work without
   the feed).
4. After a week on: read the reaction and notification numbers, the "faster" fan-out against step 0, push opt-outs.
5. **Batched app build later** (not this phase - no Swift/Kotlin change here): Android channels `reactions` and
   `faster` in `PushNotifications.kt`; the `share` component sending image **and** link. In `docs/TODO.md`.

## Risks

1. **"Faster than you" fan-out.** One fast first solve of a popular puzzle overtakes everyone slower (London Postcard:
   1,718 solo players). Without a ceiling that is hundreds of pushes from one result. Mitigation: step 0 numbers, the
   per-finish ceiling, 1 per puzzle per day, 3 a day, the receiver's switch, push category of its own.
2. **Push noise turns people off pushes altogether.** Mitigation: one row and one push per result while unread,
   lock-screen threads that replace, the 1-hour rule, two separate categories.
3. **Engagement-bait drift.** Counts invite comparison. Mitigation: counts only on the result itself, never totals,
   never a ranking by reactions (README "Never build").
4. **Wishlist side effects.** ♡ writes a real wishlist entry. Mitigation: never touch an existing entry; remove only
   what the reaction added; Undo in the toast.
5. **Stale counts in the apps' held block.** Mitigation: the counts refresh on "shown again" / `msp:page-refreshed`,
   in place.
6. **Card drawing cost** (a 1080×1920 card with a photo: expect ~150-300 ms, the 800 px card takes ~110 ms). Drawn
   only when the share page opens, kept 48 h, served from disk after that.
7. **A shared card outlives a privacy switch.** The per-request check 404s the URL at once; a shared cache keeps it at
   most an hour; an image already posted to Instagram cannot be recalled (that is what sharing means - the page says
   whose name and photo are on it before Share).
8. **Kill switch leaves unread rows in the bell's count** (`countUnreadForPlayer()` is an index-only count without
   type filter). Accepted: rows are hidden from the list, and the count drops when the bell is opened (open marks all
   read). Only matters if the flag is turned off after being on.
9. **Concurrency on the batched row.** Covered by the lock; a test runs two reactions on one result.
10. **Card typography** (Japanese, Czech diacritics, long names) - reused `PuzzledCardFonts`, a reference image per
    case.

## Decisions taken in this plan

Taken where Jan's brief asked for a decision or the code leaves one choice; each is reversible.

- **D-want (un-toggling ♡):** withdraws the reaction; removes the wishlist entry only if that reaction added it and it
  is still there; Undo in the toast. An existing entry is never touched (the command would overwrite its
  `removeOnCollectionAdd`). *Why:* undo what the gesture did, never more.
- **D-notify (one type for both reactions):** `ResultReactions`, one row per result while unread, no actor, text read
  live. *Why:* one switch and one push per result; no actor keeps one block from hiding everything.
- **D-routes (`result_social_*`, own CSRF id, own gate test):** reactions must work with `HOME_FEED` off.
- **D-beat-home (the beat switch in Edit profile too):** the same stored value as Customize feed.
- **D-push-keep (hidden categories keep their value):** fixes a latent overwrite before adding categories.
- **D-counts (unfiltered aggregates, filtered names):** the site's rule for aggregates.
- **D-live-only ("faster" from live writes only):** no notifications from backfills or edits.
- **D-card-route (signed, owner-gated, `public` 1 h when on):** the Puzzled card precedent, needed for the apps'
  cookie-less download.
- **D-no-og:** the story card is not an og:image (the result detail page stays `noindex` with no preview image).

## Open questions

Each has a recommendation; the build uses the **default** unless Jan answers otherwise.

1. **Record cards (country, piece count) and new-puzzler cards** - still in the README's Phase 3, not in this run's
   brief. *Recommendation:* move them to a later feed step together with the smart ranking (they are feed cards and
   change what the assembler picks). *Default:* moved; README updated.
2. **👏 as the emoji or a drawn icon** (Bootstrap Icons has no clapping hands; a drawn one would be a new SVG in the
   primary colour). *Recommendation:* the emoji - native on each platform, as in the proposal; state shown by the tint.
   *Default:* emoji.
3. **Want it on the result vs on the puzzle.** ♡ is per result (it tells this owner). If the puzzle is already on the
   viewer's wishlist, ♡ on another result of the same puzzle only records the reaction. *Recommendation:* as planned.
   *Default:* as planned.
4. **Who wants it** - names shown to anybody (the owner?) or count only. *Recommendation:* count only, for everybody,
   the owner included: wishlists are private by default. *Default:* count only.
5. **"Faster than you" caps:** 1 per puzzle per 24 h (Jan), 3 per receiver per 24 h, and at most N receivers per
   finish, nearest best first. *Recommendation:* N = 50 unless step 0 shows the p99 is lower. *Default:* 50 / 3 / 1.
6. **Push defaults:** `reactions` on; `faster` on or off? *Recommendation:* both on (the bell switch already defaults
   off for players opted out of rankings, and the caps hold). *Default:* on / on.
7. **Result detail density:** a reactions row on every attempt, or only on the opened one? *Recommendation:* every
   attempt (each is a result with its own reactions; the row is one compact line). *Default:* every attempt.
8. **Pair/team results:** notify the tracker only, or every registered member? *Recommendation:* every member (the
   result is theirs too; `GroupSolvingTimeEdited` precedent). *Default:* every member.
9. **The 800×800 card** (recap page + ☰ Share of own results): keep it, or switch those to the story sheet?
   *Recommendation:* keep it in this phase (the recap is the add flow's last step - "the add-result form must never
   break"); revisit after Jan has seen the story card. *Default:* untouched.
10. **The finish photo on the card even when the result does not show photos to others.** *Recommendation:* yes - the
    owner shares it themself, as with today's `?e=` card. *Default:* yes.
11. **Guests:** see counts (tap → sign-in) or nothing? *Recommendation:* counts, read-only. *Default:* counts.
12. **Reactions on the beat card and on group rows.** *Recommendation:* not in v1 (finish cards only; the beat card is
    about you, group rows are summaries). *Default:* no.
13. **Who may share:** the tracker only, or any registered member? *Recommendation:* the tracker in this phase (one
    owner per card: the name, the avatar and the gate are the tracker's); members later with the member in the signed
    token. *Default:* tracker only.
14. **Relax solves and unfinished results.** *Recommendation:* relax yes (D-relax), unfinished no. *Default:* as
    recommended.
15. **Image + link from the apps** needs a shell change (both `ShareComponent`s send the image or the link).
    *Recommendation:* image only now; both in the batched app build. *Default:* image only.
16. **Private owners:** no Share (Jan: public results only), or a nameless card like today's 800 px one?
    *Recommendation:* follow Jan - no Share. *Default:* no Share.
17. **API v1:** expose reaction counts? *Recommendation:* not now (no counts-as-status). *Default:* no.
