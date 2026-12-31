# Phase 3 - Applause, the post's footer, the story share card and "Someone was faster than you" notifications

> **Changed after the feedback round (Jan 2026-12-09) - read ["As built: the post's footer"](#as-built-the-posts-footer-2026-12-09-round-2)
> first.** ♡ "Want it" is removed (both releases: the code, then the `puzzle_id` column), the 👏 emoji is the Phosphor
> clapping hands, and the reactions row became the post's footer (applause, comments entry, share, edit - evenly
> spaced; the timestamp stays in the name line). The ♡ rules, D-want, D-want-keep, D-q4, D-q7 and "The reactions row"
> below are history.

Part of the Home feed + Community project ([README](README.md), proposal https://claude.ai/artifact/VeHj5ddMbZZmbNs61JK3kp,
Part 3 "I'm leaving Instagram for this"). Worktree `.claude/worktrees/home-feed-p3`, branch `home-feed-p3-reactions`,
test databases `sp_hf3_test*`, preview on port 18097.

Status: **shipped - on for everybody since 2026-12-11, the `FEED_REACTIONS` flag removed the same day**
(`feature_flags.md` "Retired"; the flag, `ReactionsFeature` and `reactions_visible()` below are history). Planned and
decided 2026-12-09. Written from Jan's decisions (README, phase 2 Decisions, the phase brief of
2026-12-09) and the code on `main` at `68886bc26`, then reviewed (business, design, privacy) and every open question
decided - see [Decisions](#decisions). One item waits for Jan: the privacy policy lines ([D-legal](#decisions)) are drafted in the PR
but go into the live text only after his OK, and the flag goes on for everybody only after that. Nothing waits before
the build or the (dark) merge.

## Goal

The result is the post (README "Social"). This phase gives a post the two reactions the proposal promised and a way to
take it to Instagram:

1. **👏 Applause** on any result someone can see that is not their own. One per player per result. No self-applause.
2. **♡ Want it** on a result: the puzzle goes on the viewer's wishlist through the existing wishlist commands, and the
   result's owner learns how many people want it.
3. Both live on the **result** (`puzzle_solving_time`), never on a feed row. They show on the feed's finish card and on
   the result detail page. Each shows a count; "who applauded" opens a list that keeps the blocklist and private
   profiles.
4. **A batched bell notification** for the result's owner ("Anna and 3 others applauded your finish of London
   Postcard"), pushed through the existing pipeline, with its own off switch.
5. **"Someone was faster than you" as a notification** too (Jan 2026-12-08: "It's also a notification"): the same
   overtake rule as phase 2's in-feed card, checked again an hour after the finish, at most one per puzzle per day. Its
   off switch is the same one Customize feed shows.
6. **A story-sized share card** (1080×1920) of one result, drawn on the server, shared with the system share sheet in
   the apps and on phones (Web Share with the image file), downloaded on desktop. Only the owner can share it, and only
   for a public result.
7. **Its own switch, `FEED_REACTIONS`** (Jan, 2026-12-09: "keep different switch for the feed itself and for the
   reactions"), separate from the feed's `HOME_FEED`. Admins always see it; `1` = everybody.

Done when:
- Reactions, the "who" list, both notifications and the share card work on iOS, Android, phone web and desktop web.
- Either flag can be on while the other is off ([The two switches](#the-two-switches-home_feed-and-feed_reactions)),
  and both combinations give visible feedback for every tap.
  With `FEED_REACTIONS` off for a viewer: no reaction row, no Share action, no new notifications, nothing in the
  settings, no og tags on the result detail, no story link on the recap. With both off, every page is statement for
  statement what it is today.
- Every new read keeps the read-side rules and is in its canary test. The statement budgets are pinned.
- All six locales have every new key.

**Out of scope:** comments (phase 4), puzzle Q&A (phase 5), community posts, the smart ranking (separate work: this
phase does not change `FeedAssembler`'s ordering or budget), counts as status anywhere (no reaction totals on profiles,
no "most applauded" lists, no reactions in API v1), e-mails about reactions, Android notification channels and
"image + link" in the apps' share sheet (both need an app build, see [Rollout](#rollout)). The README's Phase 3 also
listed **record cards and new-puzzler cards**: the new-puzzler card ships with the smart ranking (Jan's pick B of
2026-12-09 includes "a new puzzler's first result card"); record cards get their own line in `docs/TODO.md` "Home
feed" and the README Status table ([D-q1](#decisions)).

**Reactions feed nothing else** ([D-no-reuse](#decisions)): no ranking, no feed ordering, no public statistics, no API
reads reaction counts until Jan decides otherwise. The smart ranking (pick B) does not use them.

## What changes against the master plan and the proposal

- **A second flag.** The README planned one switch for the whole project. Jan split it on 2026-12-09: reactions, the
  share card and the two new notifications sit behind `FEED_REACTIONS`, the feed behind `HOME_FEED`.
- **One notification for both reactions.** The proposal's "♡ … tells the owner how many want it" and the brief's
  batched 👏 notification are one row per result: "Anna and 3 others applauded your finish of London Postcard · 2 want
  this puzzle". A result with only ♡ reads "2 puzzlers want London Postcard after your finish". One type, one switch,
  one push category ([D-notify](#decisions)).
- **Nobody is named for ♡.** Wanting a puzzle is a wishlist entry, and wishlists are private by default
  (`player.wish_list_visibility` default `private`). The count is shown; the names are not ([D-q4](#decisions)).
- **A filled ♡ means "on your wishlist"**, the same as the heart on the puzzle page (`_wishlist_toggle.html.twig`), not
  "I reacted here" ([D-want](#decisions)).
- **Share opens our own share sheet first, on every platform** (Jan 2026-12-11, [The share sheet](#the-share-sheet)
  supersedes the next point): the card's preview, Square / Story, then Share, Copy image, Save image, Copy link.
- *(Before 2026-12-11)* **Share is one tap in the apps, two on the web.** The proposal: "One tap makes a story-sized card … and opens the
  system share sheet". The apps do exactly that (⋯ → Share hands the image to the `share` bridge; the system sheet shows
  its own preview). The web opens a share page first (⋯ → Share → Share): Safari only counts a Web Share call as the
  user's when the file is already fetched before the tap, and the page shows whose name and photo go out
  ([D-share-taps](#decisions)).
- **The share card links back only on the web.** Both shells' `share` component send the image *or* a link
  (`ShareComponent.swift` / `.kt`: the image wins), so a shared image from the apps carries no link. The card prints
  `myspeedpuzzling.com`. Sending both is a shell change for the batched app build ([D-q15](#decisions)).
- **The share card follows the proposal's mockup**: full-bleed photo, the time and pills over it on a dark scrim, the
  facts in the site's result-badge words ([docs/features/result-badges.md](../result-badges.md), [D-card-look](#decisions)).
- **The story Share is also on the recap page** after saving a time (a link next to today's Share; the 800×800 card and
  the add-result form are untouched) - the moment people want to share ([D-q9](#decisions)).
- **Shared links get a preview**: the result detail gets `og:title` / `og:image` for a public result while
  `FEED_REACTIONS` is on (the page stays `noindex`) ([D-og](#decisions)).

## The two switches (`HOME_FEED` and `FEED_REACTIONS`)

*(2026-12-09: `HOME_FEED` was removed - the feed is on for everybody, `HomeFeedFeature` is gone, and Customize
feed's beat help text always shows; `FEED_REACTIONS` is the only switch left. The table below is the plan as written.)*

One decision point per flag. `HomeFeedFeature` (existing) and a new `ReactionsFeature`:

| Method | Answers | Used by |
|---|---|---|
| `ReactionsFeature::isVisible()` | the session: `FEED_REACTIONS` on (guests included), or `ADMIN_ACCESS` | every page and route a person opens; Twig `reactions_visible()` |
| `ReactionsFeature::isOnFor(string $playerId, bool $isAdmin)` | a given player, no session: the flag on, or that player is an admin | the notification writers (the **receiver**), the story card image (its **owner** - the apps download it without cookies, like the Puzzled 2026 cards), the settings forms |

What each combination shows (for a viewer who is not an admin; admins always get the `on` column of both):

| | `FEED_REACTIONS` off | `FEED_REACTIONS` on |
|---|---|---|
| **`HOME_FEED` off** | Today's site: Home = the Recent activity tabs, result detail without reactions, no new notifications, no new settings. | Home = the Recent activity tabs (unchanged). **Result detail**: reaction rows, "who" list, Share for the owner, og tags. **Recap**: the story Share link. **Bell + push**: reactions and "faster than you". **Settings**: the two notification switches (Edit profile) and two push categories (the apps' push page). Feedback through the site-wide toast. |
| **`HOME_FEED` on** | The phase 2 feed as it is today: finish cards without reactions, no Share in ⋯, the in-feed beat card. | Everything: the feed's finish cards carry the reactions row, the own card's ⋯ has Share, the result detail as on the left. The "faster than you" switch is the same stored value in Customize feed and in Edit profile. |

Notes:
- **New routes are `result_social_*`, never `hub_feed_*`**: a `hub_feed_*` route 404s while `HOME_FEED` is off
  (`HomeFeedGateTest`), and reactions must work on the result detail without the feed. `ResultSocialGateTest` reads
  every `result_social_*` route from the router (a new one fails until listed). Own stateless CSRF id `result_social`
  (`config/packages/csrf.php`).
- **One feedback mechanism for every page**: the site-wide toast (`#toast-container` in `base.html.twig`, z-index 1060 -
  above Bootstrap's modal at 1055 - present on full pages, inside the site modal's page and on the apps' pages). Never
  the feed's own `_toast.html.twig`, so the feed-off case gets the same messages ([D-feedback](#decisions)).
- **The beat switch has a second home.** With `HOME_FEED` off, Customize feed cannot be reached, so the "Someone was
  faster than you" switch also sits in Edit profile → Messaging & notifications (both write
  `feed_settings.kinds.beat_your_time`; D2's default stays: off for players opted out of rankings). While
  `HOME_FEED` is visible to the viewer, its help text says "Off = no card on Home either.".
- **The writers ask about the receiver**, not the session: an admin who applauds a non-admin's result while the flag is
  off creates the reaction row (it shows once the flag is on) but no notification for that player.
- **Rollout order** ([D-rollout](#decisions)): switch `HOME_FEED` on for everybody first (or both together). With
  `FEED_REACTIONS` on and the feed off, reactions exist only on the result detail and few people find them; that state
  is supported (a quiet test, or the feed's kill switch) but a quiet launch there must not be read as "nobody wants
  reactions".
- **Kill switch** (`0` after being on): reactions stay stored, every row and Share disappear, no new notification is
  written, and the two new notification types are left out of a non-admin's bell list (`GetNotifications` branch) and
  push. The unread count may still include rows written while it was on; `feature_flags.md` carries the one-statement
  runbook that marks them read ([Risks](#risks)).

## Per platform

One set of Twig templates; markup branches on the server with `is_ios()`, `is_android()`, `is_web()`, never with the
JS `html.native-app` class. Hit areas ≥ 44×44 pt (iOS, web) and ≥ 48×48 dp (Android) **in both directions**. Colours:
`$primary` and its tint `rgba($primary, .12)` only, greys, the existing semantic colours (Jan 2026-12-09); white cards
keep `$box-shadow-sm`. The site has no dark mode (only `analytics_studio.scss` and `compete.scss` have
`prefers-color-scheme` rules), so nothing here needs a dark variant; the drawn card is an image.

### The reactions row (feed finish card and result detail)

Jan's density rule (2026-12-09): **icon + count, tap to toggle, tap the count to see who; no big buttons.**

**Placement on the finish card** ([D-row-place](#decisions)) - *superseded after review: the row is the card's own
footer line, see "As built"*: at the right end of the existing pieces · brand line
(`.hf-puzzle-meta`), the proposal mockup's `.line2` / `.kudos { margin-left: auto }` place - **zero extra height**. The
meta text shortens with an ellipsis first. Rendered at 320 and 390 px in all 6 locales in build step 4 **before** the
rest of the UI is built. **"Fits" means**: every target at its full 44/48 px width, no wrap, and at least the piece
count of the meta text still visible ("1000 pieces…"). If the row does not fit that way in some locale at 320 px, it
moves to its own footer line for every card (never smaller targets, never a per-locale layout); the measurement and the
choice go into "As built".

```
London Postcard                         38:41
1000 pieces · Ravensburger…     👏 12  ♡ Want it
```

- **👏** is the emoji ([D-q2](#decisions)). **Not applauded:** the emoji greyed (`filter: grayscale(1)`, opacity .6).
  **Applauded:** full colour in a tinted round (`rgba($primary, .12)`), the count in `$gray-900` semi-bold. The state
  change is colour vs grey + the round, plus `aria-pressed`, never the tint alone (WCAG 1.4.11).
- **♡** is `bi-heart` / `bi-heart-fill` in `$primary` - **filled = the puzzle is on your wishlist** (one meaning
  site-wide, [D-want](#decisions)). While its count is 0 and the heart is empty, the word "Want it" stands next to it
  (a bare heart reads as a "like"); with a count, ♡ + the count.
- **Count slot reserved** even at 0 (`min-width: 3ch`, `font-variant-numeric: tabular-nums`, the 0 not printed), so a
  count appearing or growing to 2-3 digits never moves the glyph under the finger - for the optimistic toggle and for
  the counts refresh alike.
- **Two targets per reaction, each ≥ 44×44 pt / 48×48 dp**: the glyph toggles; the count opens "who" (👏). For ♡ the
  count is plain text (nobody is named, [D-q4](#decisions)). The targets touch (no dead gap); the visible line stays
  ~22 px because the padding overlaps the card's padding. The whole row is `.hf-above` on **every** platform, so a near
  miss never opens the result detail behind it.
- **Own result:** counts only, as plain text (no hover tint, no pressed look - nothing to toggle: no self-applause, ♡ on
  your own result means nothing). The 👏 count still opens "who". **Both counts 0 → no row** on your own result.
- **Puzzle already in the viewer's collection:** no ♡ toggle (the ♡ count as text when > 0) - wanting a puzzle you own
  means nothing ([D-want](#decisions)). Solving it does not matter (borrowed, sold, re-bought).
- **Which cards:** the single-result finish card (`cards/finish.html.twig`) only. Group cards, a player's grouped rows,
  listings, round results and the beat card get no row ([D-q12](#decisions)) - their rows link to a result detail that
  has it.
- **Pair/team results:** one row for the result. Registered members are owners: counts only for them.
- **Results that never get a row:** needing verification (`suspicious`), unfinished (`pieces_placed`), relay legs,
  tracker-less imports (no owner), secret puzzles before their reveal (`PuzzleSecrecy`). Relax solves do get one
  ([D-q14](#decisions); D-relax: relax solves count as solves).
- **Feedback:** the toggle is optimistic (state and count change at once), the POST follows
  ([D-react-answer](#decisions)); ♡ answers with a toast ("Added to your wishlist" / "Removed from your wishlist ·
  Undo"); a failure reverts and toasts "That didn't work - try again"; 429 toasts "Too many taps - try again in a
  minute". The apps add a haptic on **on** only: 👏 `light`, ♡ `success` (it writes a wishlist entry) - `haptics.js` →
  `haptic` bridge (iOS impact / notification, Android `CONFIRM`). A 150 ms scale pop on the glyph, none under
  `prefers-reduced-motion`.
- **Guests** (flag on): counts as plain text; a tap on a glyph is a link (`rel="nofollow"`) to sign-in with `return` =
  the current page. The "who" list needs sign-in, so guests never get a count link ([D-q11](#decisions)).

### Result detail ([D-q7](#decisions))

- **👏 per attempt**: every attempt row shows 👏 (a toggle on every attempt that is not yours, its count when > 0; on
  your own attempts the count only, nothing at 0).
- **♡ once per page**, on the opened attempt's row (`aria-current`): every attempt is the same puzzle, so eight hearts
  would all mean "put this puzzle on my wishlist". The want reaction is recorded against the opened result.
- **Share** for the owner (public result, flag visible): its own **icon + text button** "Share" (≥ 44 px, the size of the
  feed's ⋯), on its own line under the owner's opened attempt - not inside the `text-nowrap` time span next to Edit.
  Checked at 320 px in de and fr.
- **"Who applauded"** expands inline under the row (a Turbo Frame of the same route) - no second modal on top of the
  site modal.

### iOS (Hotwire Native, `top-bar` shells)

- **Row:** as above; plain icon + count like Threads/Instagram, no button chrome [HIG: inline actions in content
  should be lightweight; feedback through haptics].
- **"Who applauded"** (from a feed card): a native modal sheet at the **medium detent** with a grabber, drag to large
  (`result_social_reactions` in a new `NativePathConfiguration::REACTIONS_SHEET_ROUTES`, `modal_style: medium`, like
  the Community scope sheet) [HIG: a sheet for a short, dismissible list]. The count link carries
  `data-turbo-frame="_top"`, so the shell proposes the visit and stacks its sheet. Rows: avatar, name (link to the
  profile, closes the sheet with a default-context visit), country flag; private reactors as one closing line ("and 3
  private puzzlers", [D-private-rows](#decisions)).
- **Share** (`bi-box-arrow-up`, the iOS share glyph): own finish card ⋯ → **Share**, the detail's Share button and the
  recap's link call the `share` bridge **directly** with the signed image URL (the ⋯ menu is web markup copied into the
  bottom sheet, so a Stimulus action can do it): the shell downloads the image and opens `UIActivityViewController`,
  which shows the image and offers Instagram "Stories" when installed [HIG: use the system share sheet, never a custom
  one]. One tap, no page in between ([D-share-taps](#decisions)).
- **Notifications:** bell rows and pushes as today; a tap opens the result detail.

### Android (Material 3 shell, solid bars, system Back closes overlays first)

- **Row:** M3 icon toggles without a container, 48×48 dp each, the state layer on press (`_native-app.scss`),
  ripple-free glyph swap [M3: icon buttons, toggle variant].
- **"Who applauded":** the shell's modal bottom sheet (`hotwire://fragment/web/modal/sheet`, the same route list -
  Android ignores `modal_style`; `data-turbo-frame="_top"` as on iOS); Back closes it first [M3 bottom sheets].
- **Share** (`bi-share`, the Android share glyph): as on iOS, straight to the `share` bridge → Android Sharesheet
  (`ACTION_SEND`, `image/jpeg`, its own image preview), where Instagram offers Stories [Android: use the Sharesheet].
- **Push:** the two new categories post into the default channel until the batched app build adds channels
  `reactions` and `faster` (`PushNotifications.kt`, an unknown category falls back today) ([Rollout](#rollout)).

### Web, phone (< 992 px)

- **Row:** as above.
- **"Who applauded":** the site modal (`modal-frame`); from inside the result detail modal, inline.
- **Share** (`bi-share`): ⋯ → Share, the detail's Share and the recap's link open the **share page** in the site modal.
  From inside the result detail modal it replaces the modal's content (`modal-frame`) and has a **Back** link to the
  detail. **Share** (`bi-share`) uses `navigator.share({files: [card], url})` where `navigator.canShare({files})` (iOS
  Safari, Android Chrome); the image is fetched when the page opens, so Safari still counts the tap as the user's (the
  Puzzled precedent). Without file sharing: **Save image** (`bi-download`, a `download` link) + **Copy link**
  (`bi-link-45deg`).

### Web, desktop (≥ 992 px)

- **Row:** as above, plus `:hover` (the tint) and a `title` on each glyph ("Applaud", "Want it - adds to your
  wishlist"). Keyboard: both are `<button>`s in the card's tab order, above the stretched link.
- **"Who applauded":** the site modal at `modal-sm`.
- **Share:** the same share page in the site modal; desktop browsers mostly lack file sharing, so **Save image**
  (`bi-download`) is the primary button and **Copy link** sits beside it (macOS Safari has `canShare({files})` and gets
  Share).

### The share sheet

Built 2026-12-11 from Jan's decisions in `docs/features/mobile-apps/research/J-share-options.md` (end). One route
(`result_social_share`, `ResultShareSheetController`), one body (`result_social/_share_sheet.html.twig`,
`result_share_controller.js`) on every platform: the site modal (`share_modal.html.twig`, on a phone from the bottom, as high as its content)
on the web, a page the apps present as their modal (`NativePathConfiguration::SHARE_SHEET_ROUTES`: Android bottom
sheet, iOS large detent - the preview needs the height) - every Share entry links to it (`_share_button.html.twig`,
`data-turbo-frame` `modal-frame` on the web, `_top` in the apps).

- **Who:** the result's own people (`SolvedPuzzleDetail::isOwnedBy()` - the tracker or a registered pair/team member,
  imported results included), 404 for everybody else. ⋯ on a feed row and the result detail: an owner gets "Share" (the
  sheet - it has Copy link), everybody else only "Share link". The profile's ☰ "Share" and the recap's link open it too;
  the recap's dead corner button is gone.
- **Cards:** the **square card first** (`/result-image/{id}?v=…&e=<editor key>` - the owners' card with their photo);
  the **story card** only where it was before (the tracker of a public result, `ReactableResult::canBeSharedBy`) - a
  private owner and a pair member who did not track it get the square card only, never a story with a private name.
  Square / Story is a segmented control (`btn-check`) shown only when both exist, with the "who sees" note under Story.
- **The last choice is remembered** in the cookie `msp_share_format` (`ResultShareFormat`, a year, `SameSite=Lax`), read
  by the server, so the sheet opens on it with no swap; a result without a story card opens on Square.
- **Actions** (rendered by the server per platform, nothing pops in):
  - web: Share (`navigator.share({files})`, shown when `canShare({files})`; the card is fetched when the sheet opens -
    Safari's gesture rule), Copy image (`ClipboardItem` with a PNG, only where `ClipboardItem.supports('image/png')`),
    Save image (a `download` link; primary when Share is missing), Copy link;
  - apps with the `image-actions` bridge ([native-chrome.md "Image actions"](../mobile-apps/native-chrome.md#image-actions)):
    Share (the `share` bridge, the system share sheet), Copy image, Save image (Photos add-only on iOS, Pictures on
    Android 10+; Android 9 answers `unsupported` and the button goes), Copy link;
  - **older app builds** (no `image-actions`): Share through today's `share` bridge + Copy link.
  Every image handed to a shell is a site path (`sitePathOf`); the shells download from the site only. The page says
  the answer in its own toast (`image_copied`, `image_saved`, `save_denied`, `action_failed`), except a copy Android
  13+ confirms itself (`confirmed: true`).
- **Room for later** (not built, Jan): a photo choice and Puzzled-like styles go under the format control.
- **Layout:** the preview box has a fixed height (`clamp(12rem, min(48vh, 100dvh - 22rem), 26rem)`), the card is
  contained in it (no jump between formats; the new card is decoded before the swap), a shimmer until it loads.
- **Tests:** `ResultShareSheetTest` (who, cards, remembered format, every owner's Share entry opens a sheet, the apps'
  buttons with/without `image-actions`), `ResultShareScriptTest` (the real controller in jsdom), `NativeContractTest`
  (`image-actions` messages), `PrivateProfileCanaryTest` (private owner: square only; friend and strangers 404).

### The share page (web, before 2026-12-11)

- The preview is sized by the height available: an `aspect-ratio: 9 / 16` box with
  `max-height: calc(100dvh - <header> - <footer>)` and a shimmer behind it (no jump when the image arrives); the
  actions sit in the fixed `.modal-footer` (as Customize feed). Below 576 px the buttons stack full width ("Enregistrer
  l'image" + "Copier le lien" do not fit side by side at 320 px). Checked on 320×568, 390×844 and a 1280×720 desktop.

### Settings (every platform)

- **Edit profile → Messaging & notifications** (web and apps), only when `reactions_visible()`: two switches under a
  small "In MySpeedPuzzling" heading:
  - "Reactions to my results" (bell + push of `ResultReactions`; new `feed_settings.notify_reactions`, default on);
  - "Someone was faster than me" (the feed card **and** the notification; the existing
    `feed_settings.kinds.beat_your_time`, default on, off for players opted out of rankings - D2). Help text "Also
    hides the card on Home" while `home_feed_visible()`.
- **Push notifications page** (apps; reachable on the web): two new categories, listed only when
  `reactions_visible()`: `reactions` (default **on**) and `faster` (default **off**, [D-faster-push](#decisions)).
  **Saving the page keeps the stored value of every category it did not show** - today the controller writes `false`
  for any category missing from the POST, which would switch a hidden category off.
- **Customize feed** (`HOME_FEED` on): the beat switch's help text adds "Also as a notification" while
  `reactions_visible()`.

### Accessibility (all platforms)

- Glyph buttons: `aria-pressed`, `aria-label` "Applaud" / "Want it - add to your wishlist" (the count is read with
  them: "Applaud, 12"). Count buttons: "See who applauded (12)". The ♡ count is text in the label ("3 want this
  puzzle").
- The toast is the site's (`role="status"` region in `#toast-container`); it stays 6 s when it carries Undo, has a close
  button, and never takes focus - the pressed button keeps it (the answer morphs the row in place,
  [D-react-answer](#decisions)). Undo is a real `<button>` reachable by keyboard.
- The share page's preview `<img>` has an `alt` saying what the card says ("Your finish of London Postcard: 38:41,
  personal best, 12th of 214"; relax: "Your finish of London Postcard, relax").

## Reactions: the rules

**Who may react** (checked on the server, the client's buttons are only a mirror):
- signed in, `ReactionsFeature::isVisible()`;
- the result is one the reactor can open (`GetReactableResult`: **exactly the result detail's visibility** - the
  viewer's own blocks only (`HiddenPlayers`, one-way, as `GetPuzzleResultDetail`), a private tracker only through
  `PrivateProfileAccess`, a pair/team visible when any member is - and the "never" list above: not suspicious, not
  unfinished, not a relay leg, not tracker-less, puzzle not secret);
- not an owner (the tracker or a registered member).

Otherwise the POST answers 404 (same as a result one cannot see).

**When the owner blocked the reactor** (a self block or an admin block, [D-blocked](#decisions)): the reactor can see
the result (blocks are one-way), so the reaction is **accepted and answered exactly like anyone else's** - same
response, same count change, same wishlist write. It never creates, bumps or reopens the owner's notification row
(`GetUserBlocks::blockedEitherWay()` in `ReactionNotifications`), and it never appears in the owner's "who" list (the
owner's `HiddenPlayers`). The blocked side cannot tell (docs/features/player-blocklist.md).

**👏 Applause:** one row per (result, player). On = insert if missing; off = delete. Idempotent: the POST carries the
wanted state (`on=1|0`), never "toggle", so a double tap or a retried request cannot flip it twice.

**♡ Want it** ([D-want](#decisions)): the heart shows and changes **the viewer's wishlist**, like the puzzle page's
heart; the reaction is what the owner hears about.
- **On** (heart empty → filled): `AddPuzzleToWishList` (existing command, `removeOnCollectionAdd: true` - "I want it"
  ends once you have it, [D-want-keep](#decisions)) and a `want` reaction on this result with its `puzzle_id`. Toast
  "Added to your wishlist".
- **Already on the wishlist** (from anywhere): the heart is filled, so there is nothing to turn on; the owner's count
  does not change (the viewer did not want it because of this result).
- **Off** (filled → empty): `RemovePuzzleFromWishList` for the result's puzzle (the heart said "on your wishlist", so
  that is what goes) and the viewer's `want` reaction on this result, if any, is deleted. Toast "Removed from your
  wishlist" with **Undo**, which re-adds the entry with the `removeOnCollectionAdd` value it had (carried in the Undo
  form) and the reaction if there was one. A wishlist entry holds nothing else (`WishListItem`: player, puzzle,
  `removeOnCollectionAdd`, `addedAt`); only `addedAt` becomes the time of the Undo.
- A `want` reaction on another result of the same puzzle stays ("I wanted it after X" stays true for X's owner).
- **Counts** count `want` rows whose `puzzle_id` is the result's current puzzle, so a result edited to another puzzle
  does not carry the old puzzle's wants. A puzzle merge rewrites `result_reaction.puzzle_id` to the surviving puzzle
  in `ApprovePuzzleMergeRequestHandler`'s bulk rewrite (the results move there too).
- A secret puzzle refuses the wishlist add (`SecretPuzzleAccess`) - such results have no row anyway.

**Counts** are aggregates: unfiltered, like every count on the site (rules table, README). A count includes reactors
the viewer blocks and private reactors; the "who" list does not show the first and masks the second.

**"Who applauded"** (👏 only; **anyone, guests too** since 2026-12-11 - Jan: "anyone should be able to see"; a guest reveals no private player and hides nobody): newest first, 50 a page with "Show more"; players the **viewer** blocks
(`HiddenPlayers` only - one-way: listing who blocked the viewer would need a new query, and a gap between the count and
the names would be a hint) left out; private players not revealed by `PrivateProfileAccess` are **not listed one by
one** - one closing line "and 3 private puzzlers" on the last page, no name, code, avatar, link or id in the DOM
([D-private-rows](#decisions)). The list never says how many are hidden by blocks.

**No engagement bait** (README "Never build"): no reaction totals on profiles or player cards, no "most applauded"
anywhere, no streaks, no "X liked this" feed rows, no reaction-based ordering ([D-no-reuse](#decisions)). No per-player
switch to turn reactions off on one's own results in v1 ([D-optout](#decisions)).

**Rate limit:** 120 reaction changes per player per 10 minutes (sliding window, the `online_rate_limiter` Redis factory
precedent); over it the POST answers 429 and the row reverts with "Too many taps - try again in a minute".

## Notifications

### `ResultReactions` (👏 and ♡ on your result)

- **Receivers:** the tracker and every registered member of a pair/team result ([D-q8](#decisions)), but never the
  reactor; each only when `ReactionsFeature::isOnFor(receiver)`, `feed_settings.notify_reactions` is not off, and the
  receiver does not block the reactor either way (`GetUserBlocks::blockedEitherWay()` - async handlers' rule).
- **One row per (receiver, result), ever** ([D-one-row](#decisions)): `target_solving_time_id` = the result; **no
  `actor_player_id`** (`GetNotifications::notHidden()` drops a row whose actor the reader blocks, which would hide every
  later reaction too). A reaction while the row exists calls `Notification::happenedAgain(DateTimeImmutable)`: it moves
  `notifiedAt` to now and, if the row was read, sets `readAt` back to null - the row returns to the top of the bell
  as unread. So the bell never shows two lines about one result. A reaction that only withdraws (off) never touches the
  row. **One reactor reopens or bumps the row at most once per result per 24 h** (Redis limiter
  `reaction_notify_per_reactor`, key reactor + result), so toggling on/off/on cannot keep re-marking the owner's bell
  unread; the counts in the text are read live anyway.
- **Concurrent reactions:** `SetResultReaction` implements `SerializedByLock` with key `result-social:<timeId>`
  (`LockUntilCommittedMiddleware`), so two reactions at once see each other's notification row.
- **The text is built when it is read** (`GetNotifications` branch, reading `FROM page notification`): the 👏 and ♡
  counts on the result now, and the newest applauder the **receiver** may see (not hidden, public or revealed by
  `PrivateProfileAccess`). Neutral words for every kind of result, relax included ([D-words](#decisions)): "Anna and 3
  others applauded your finish of London Postcard" · "Anna applauded your finish of …" · "4 puzzlers applauded your
  finish of …" (nobody nameable) · "+ · 2 want this puzzle" · ♡ only: "2 puzzlers want London Postcard after your
  finish". A row whose counts fell to 0 (all withdrawn) is left out of the list.
- **Link:** the result detail (`puzzle_result_detail`, the opened time = this result).
- **Push** ([D-push-batch](#decisions)): `PushCategory::Reactions` (default on). Title by content: "Applause" when the
  result has 👏, else "Want it". Body = the bell text built **in the worker, where nobody is revealed**: the named
  applauder is the newest one who is public and not blocked either way by the receiver
  (`GetUserBlocks::blockedEitherWay()`); a private applauder is **never** named in a push.
  `PushOnNotificationCreated::namedPlayerIds()` gets `reactionNamedPlayerId`. Path = the result detail. **One note for all
  applause** (2026-12-31): `threadId` is always `reactions`, so a new note replaces the one before, and with several finishes
  applauded since the reader last looked it tells of all of them (of the reader's own month, as the bell's newest row): "Anna, Petr and 3 others applauded 4 of your finishes"
  (`GetNotifications::unreadApplause()`, `PushComposer::forApplause()`), opening the notifications. When a push goes:
  - on the row's creation and on each reopen/bump, **at most once per receiver in 3 hours** (limiter
    `push_reactions_per_player`; before: once per result in 6 hours and 8 a day, so ten applauded finishes were eight notes
    side by side); what falls between is in the bell and in the next note. On top of the existing `push_per_player` burst limit in `PushFanOut` (20 per 10 minutes, `config/packages/rate_limiter.php`);
  - **only for results tracked in the last 30 days**; applause on an older result (from a profile, months later) goes
    to the bell only.

### `FasterThanYou` ("Someone was faster than you")

- **Rule = phase 2's overtake rule (D2):** a solo timed finish (not relax, not unfinished, not needing verification,
  not a relay leg, puzzle not secret) by a **public** player not opted out of rankings, faster than the receiver's
  solo timed best on that puzzle (logged before the finish, not needing verification), where the finisher's previous
  best (`prev_best_seconds` fact) was none or not faster than the receiver's best. Private finishers never notify (a
  push names them; revealed-to-some is not worth the complexity).
- **Sent an hour later, checked again then** ([D-faster-delay](#decisions)): `NotifyFasterThanYou(timeId, seconds,
  puzzleId)` - the message carries the time and puzzle **as finished**, because the edit refresh rewrites the feed row -
  is dispatched with a `DelayStamp` of **60 minutes**. The handler re-reads the **live result row**: it still exists,
  its seconds and puzzle equal the message's, it is not `suspicious`, it has **no pending `SuspiciousTimeCase`**, the
  **scan's own classifier does not raise it** (`SingleTimeSuspicionCheck::forEntry()`, the pace check the add form and
  the twice-daily scan at 04:19 / 16:19 use - against the finisher's own times, or the range's 99.9th-percentile pace
  `SuspiciousTimeReference::p999Ppm` for a player without times; it fails open: a range without a reference row is not
  stopped by it), and the finisher is still public and not opted out. The receivers, their bests and the caps are
  computed at that moment too. Anything else → nothing is sent. A typo like 3:41 for 38:41 is either fixed within the
  hour or raised by the classifier. The pace check is a send-time gate **outside** the parity test below.
- **Receivers also need:** `ReactionsFeature::isOnFor(receiver)`; the beat switch on (stored, else on unless opted out
  of rankings - `FeedCardKind::BeatYourTime->enabledByDefault()`); the finisher not in the receiver's feed mutes
  (`feed_settings.hidden_player_ids`); no block either way.
- **Caps (applied at send time)** ([D-q5](#decisions)): per finish at most **10** receivers - players who follow the
  finisher first, then the nearest best; per receiver at most **one per puzzle per 24 h** (Jan) and at most **3 per
  24 h** overall (the feed card's daily cap). Build step 0 measures the fan-out; N may go down from 10, never up
  without Jan.
- **Written by** an async handler hooked on the feed writer, never on the add-result handlers: `RecordResultInFeedHandler`
  (live writes only) calls `FeedEvent::recordedLive()`, which records `ResultRecordedInFeed`; its sync listener
  dispatches the delayed `NotifyFasterThanYou` (routed `async`). The backfill and the edit refresh never notify (an
  edit is not news; 30 days of backfill would be a flood).
- **One statement** finds the receivers (`GetOvertakenPlayers::byFinish()`), with the same predicates as
  `GetBeatYourTime` from the receiver's side; `GetOvertakenPlayersParityTest` pins, **for public finishers, at send
  time and before the caps**, that a viewer is a receiver of finish F exactly when `GetBeatYourTime::forViewer(viewer)`
  lists F at that moment (no dismissals, no mutes, inside the window). The one deviation from "the same rule": the card
  also shows a private finisher who reveals themself to the viewer; the notification never does. Then one
  `Notification` per receiver (`target_solving_time_id` = the finisher's result, `actor_player_id` = the finisher -
  here `notHidden()` dropping it after a later block is right).
- **Bell row:** "Anna was faster than you on London Postcard · 38:41" (+ " vs your 41:12" while the receiver's best is
  still slower). Never "beat you" / "defeated" (`.claude/rules/translations.md`). **Shown only while it is still true**
  ([D-faster-row](#decisions)): the finisher's current time is still faster than the receiver's best among the times
  logged before the finish (one indexed subquery), it does not need verification, and the finisher is public. A later
  receiver PB keeps the row without the "vs your" part. Link: the finisher's result detail.
- **Push:** `PushCategory::Faster`, **default off** ([D-faster-push](#decisions)); a player turns it on in the push
  page. Neutral words, never race-first (Jan's tone rule): title = the puzzle's name, body "Anna finished in 38:41 -
  ahead of your best 41:12". `threadId` `faster-<puzzleId>`.
- The in-feed beat card stays as it is; dismissing a card does not touch the notification, "Stop showing these" turns
  both off (one switch).

## The story share card

**What it shows** (1080×1920 JPEG; only background inside Instagram's bars - `SAFE_TOP` 250 / `SAFE_BOTTOM` 340 px,
the Puzzled values), the proposal mockup's layout ([D-card-look](#decisions)):
- **full bleed**: the **finish photo** of this result when it has one (the owner shares it themself - drawn for the
  owner like the existing `?e=` card, [D-q10](#decisions)), else the puzzle's box image. **Source sizes:** cover-crop
  only when the source is at least 1080 px wide and not wider than 4:5; otherwise the image is drawn whole (contain),
  framed with a soft shadow, over a blurred and darkened copy of itself - never upscaled into a blur;
- a **dark scrim** over the lower ~45 % (text ≥ 4.5:1 on any photo); on it:
- the **puzzle name** (two lines at most, then shortened at a word), "1000 pieces · Ravensburger";
- the **time** big (Rubik Bold, tabular figures) - "Relax" for a relax solve;
- the **pills and facts** as white chips in the result-badge words and inks: 1st try (`#0f65bd`), Unboxed (`#aa4d0e`),
  then "Personal best" and the rank ("12th of 214" - only when this attempt *is* the subject's best);
- the **player**: the avatar (circle) and the display name; a pair/team: "with Petr" / the team name, private members
  left out;
- the **footer**: the hand-made mascot `public/img/puzzlie-1.png` **as is** (scaled only - never redrawn, recoloured or
  generated), the MySpeedPuzzling logo and `myspeedpuzzling.com`.

**The rank per locale** (`share_card.rank`, each locale's own pattern, no translated suffix): en "12th of 214" (ICU
`selectordinal`), cs "12. z 214", de "Platz 12 von 214", fr "12e sur 214", es "12.º de 214", ja "214人中12位".

**The facts are the public ones**: computed with **no viewer** (`GetPuzzleResultDetail::standing(..., viewerPlayerId:
null)`), so the owner's own blocks never close up positions on a card others see, and the preview and the downloaded
image agree.

The texts are drawn in the owner's language (the URL's locale) with `PuzzledCardFonts` (Rubik, then Noto Sans JP, then
Droid fallback, never a tofu box). Reference images include ja and de (a long German puzzle name with "Persönliche
Bestzeit").

**"Public result"** (who gets a Share at all): the tracker's profile is public; the result is not suspicious, not
unfinished, not a relay leg, not tracker-less; the puzzle is not secret and its image not held back. A private owner
gets no Share ([D-q16](#decisions)); a result that becomes non-public later stops being served at once.

**Who may share:** the **tracker** ([D-q13](#decisions)); the card shows the tracker's name and avatar, and the gate
`ReactionsFeature::isOnFor()` asks about the tracker.

**Signed URL** (the apps' `share` bridge downloads without cookies) ([D-card-url](#decisions)):
`result_social_story_card`, `/{_locale}/result/{timeId}/story/{signature}.jpg`, the signature an HMAC-SHA256 with the
kernel secret over `result-story|<timeId>|<locale>`, cut to 128 bits (`ResultStorySignature`, the
`PuzzledCardSignature` pattern). **No version in the URL**: it can be printed on a feed render without computing facts
(one HMAC), and a rank that moves between opening and sharing never breaks the share. Per request: signature → result
→ "public" now → `ReactionsFeature::isOnFor(owner)` → the public facts → the card version (a `CardVersion`-style hash of
everything drawn: time, puzzle name, brand, pieces, photo path, facts, name, avatar, locale,
`ResultStoryCardRenderer::VERSION`) → the kept file for that version, or drawn. Privacy, suspicious, secret, the owner's
name and avatar are checked live on every request and 404 at once. In `NativePathConfiguration::DOWNLOAD_ROUTES` (never
a WebView visit).

**Kept:** `CardCache` kind `result-story` (`cards/result-story/<timeId>/<version>.jpg`, 48 h, pruned by the hourly
`myspeedpuzzling:prune-result-images`). Headers: `Cache-Control: private, no-cache` (the URL is stable, so no shared
cache may keep an old card; serving the kept file costs ≤ 4 statements), `X-Robots-Tag: noindex`; while dark for the
owner a 404.

**Drawn** by `ResultStoryCardRenderer` (Imagick, `ResultImageJpeg` progressive q88 sRGB, `ImageMetadata::strip()` - no
EXIF/GPS from the photo), with Sentry spans `result_story` (photo read, draw, encode). Only when a share is asked for
(the share page opens, or the apps' bridge downloads) - never on a feed render. A reference image test like
`GetResultImageTest` guards the drawing.

**The share page** (superseded 2026-12-11 by [The share sheet](#the-share-sheet); `result_social_share`, GET, owner + public result only, 404 otherwise; the web's way in): the
preview (the very signed JPEG), the platform's buttons ([Per platform](#per-platform)), Copy link (the result detail's
full-page URL, public for a public result). The shared text: "My finish of %puzzle% - MySpeedPuzzling".
`story_share_controller.js` follows `puzzled_share_controller.js` (native bridge first; else `canShare({files})`; else
the download link) without the Puzzled-only parts (styles, copy image). In the apps the same controller sits on the ⋯
item, the detail's button and the recap's link and calls the bridge directly.

**The recap page** (`added_time_recap.html.twig`, shown after the save): a "Share to story" link next to today's Share
(owner, public result, flag visible). The 800×800 `result_image` card, the recap's other parts, the add-result form and
its handlers are untouched; the recap is part of the browser walk ([D-q9](#decisions)).

**og tags on the result detail** ([D-og](#decisions)): while `reactions_visible()` (guests too once the flag is on) and
the result is public by the **tracker's own setting**, `detail.html.twig` adds `og:title` ("%name%: %time% on
%puzzle%", relax without the time), `og:image` = the existing 800×800 `result_image` (public view, never the `e=`
editor key) and `og:url`. The page stays `noindex, follow`. A private tracker's result gets none.

## Data

### New table `result_reaction` (entity `ResultReaction`; migration by `doctrine:migrations:diff` against a scratch DB)

| Column | Type | Notes |
|---|---|---|
| `id` | uuid | `Uuid::uuid7()` |
| `solving_time_id` | uuid, FK `puzzle_solving_time` **ON DELETE CASCADE** | the result is the post |
| `player_id` | uuid, FK `player` **ON DELETE CASCADE** | the reactor (account deletion: account-deletion.md rule for columns referencing `player`) |
| `kind` | varchar(10), `ReactionKind` enum: `applause`, `want` | |
| `puzzle_id` | uuid null, FK `puzzle` **ON DELETE CASCADE** | `want` only: the puzzle that was wanted; counts compare it with the result's puzzle; the merge rewrites it |
| `created_at` | timestamp | |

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
#288). `Notification::happenedAgain()` moves `notifiedAt` and clears `readAt` (both already mutable). Possibly one
hand-written partial index for the "faster" caps, `custom_notification_faster` on `(player_id, notified_at) WHERE
type = 'FasterThanYou'` - only if the EXPLAIN on production sizes asks for it (database.md naming).

### Deploy and migration risk

- **Additive only:** one new table, one boolean column with a constant default (a metadata-only default in PG 18, no
  table rewrite of `feed_settings`), no backfill. The FK from `result_reaction` to `puzzle_solving_time` changes
  nothing on an insert into `puzzle_solving_time`.
- **Blue-green:** `Notification::$type` is a Doctrine enum column, so old code hydrating a row of a new type would throw
  a `ValueError`; `PlayerNotification` reads the type with `tryFrom()` and the old `GetNotifications` has no branch for
  the new types (the rows simply don't show). The writers write only for receivers with the flag on - admins while
  dark - and `FEED_REACTIONS=1` is switched only after the deploy has finished, so only an admin's row could meet an
  old worker during the switch-over (a failed push, retried). Accepted.

## Write path

| Message | Handler | Notes |
|---|---|---|
| `SetResultReaction(playerId, timeId, kind, on, ?keepRemoveOnCollectionAdd)` | `SetResultReactionHandler` | `SerializedByLock` (`result-social:<timeId>`); checks reactable + not owner; writes/deletes the row; ♡ dispatches `AddPuzzleToWishList` / `RemovePuzzleFromWishList` (nested, same transaction - the `AddPuzzleSolvingTimeHandler` precedent); calls `ReactionNotifications::reacted()` on "on" |
| - | `ReactionNotifications` (service) | receivers, settings, blocks (a blocked reactor: nothing), create or `happenedAgain()` |
| `NotifyFasterThanYou(timeId, seconds, puzzleId)` (async, `DelayStamp` 60 min) | `NotifyFasterThanYouHandler` | the live re-checks, `GetOvertakenPlayers::byFinish()`, caps, one `Notification` each |
| event `ResultRecordedInFeed` | `QueueFasterThanYouWhenRecorded` (sync listener → dispatch) | recorded only by `RecordResultInFeedHandler` through `FeedEvent::recordedLive()` |
| `EditMessagingSettings` (changed) | `EditMessagingSettingsHandler` | two new nullable bools (`notifyReactions`, `notifyFaster`): `null` = not shown, leave as is |
| `EditPushSettings` (changed via the controller) | - | the controller fills categories it did not show from the stored settings |
| (merge) | `ApprovePuzzleMergeRequestHandler` | one more line in its bulk rewrite: `result_reaction.puzzle_id` to the surviving puzzle |

The add-result handlers are untouched (`RecordResultInFeedHandler` runs async after them, phase 2).

## Read model and endpoints

Queries (`src/Query`, every statement with its read-side fragments):
- `GetResultReactions::countsFor(list<timeId>, ?viewerId)`: one grouped statement - 👏 count, ♡ count (`want` rows on the
  result's current puzzle), the viewer's applause flag, "the puzzle is on the viewer's wishlist" and "in the viewer's
  collection" per result (EXISTS on the indexed wishlist / collection tables). Aggregates (unfiltered):
  `BlocklistQueryCoverageTest` entry "aggregate".
- `GetResultReactions::applauders(timeId, offset)`: the "who" list with `HiddenPlayers::sqlExclude('r.player_id')` and
  `PrivateProfileAccess::sqlIsPrivate('p')`; masked reactors are only counted for the closing line, never selected as
  rows.
- `GetReactableResult::forViewer(list<timeId>)`: may the viewer see each result (the result detail's visibility
  fragments - one-way blocks), owners' ids, reactable, puzzle id, "public result" for the share card. A test compares it
  with `GetPuzzleResultDetail::byTimeId()` on every fixture time for five kinds of viewer (guest, stranger, blocker,
  blocked, revealed).
- `GetOvertakenPlayers::byFinish(timeId, limit)`: the delayed handler's statement above.
- `GetNotifications`: two new UNION branches; `PlayerNotification` gets `reactionApplause`, `reactionWant`,
  `reactionNamedPlayer` (name/code/avatar or null), `fasterSeconds`, `fasterYourSeconds`.

Endpoints (single-action controllers in `src/Controller/ResultSocial/`; localized paths under the result's
`/en/result/{timeId}` family; all `noindex` (`X-Robots-Tag` on every one); 404 when `ReactionsFeature` hides them):

| Route | Method | Answer |
|---|---|---|
| `result_social_react` | POST `kind`, `on`, `seq` | Turbo Stream ([D-react-answer](#decisions)): `replace` with `method="morph"` of every `.rx-<timeId>` (the feed card and an open detail modal at once), plus a `_toast_stream` for ♡ / errors; without the stream header a 303 back (`ReturnUrl`) |
| `result_social_reactions` | GET `?offset=` (signed in) | the "who" list: native sheet page, site modal, or the inline frame (`Turbo-Frame` header) |
| `result_social_counts` | GET `?ids=` (≤ 30) | JSON counts + own flags for the ids that pass `GetReactableResult` for the viewer; other ids are silently left out; `private, no-store` |
| `result_social_share` | GET | the share sheet (the result's own people; the story card only for the tracker of a public result) |
| `result_social_story_card` | GET | the image (owner-based gate, see above) |

### The react answer and stale state

- `reactions_controller.js` sends the POST with `fetch`, numbering requests per row (`seq`). An answer is rendered
  (`Turbo.renderStreamMessage`) only when it belongs to the newest request of that row; older answers are dropped, so a
  fast on → off → on never flashes a state the user has left.
- The morph updates the count text and `aria-pressed` in place: the pressed button keeps keyboard focus and screen
  readers do not re-announce the row.

### Fresh counts (apps' held block, web Back, bfcache)

Home's list in the apps is the held block (`data-live-ignore`, never morphed). A toggle on the card itself updates it in
place. A toggle inside the result detail **modal** (the site's `modal-frame` in the WebView - the card's link carries
`data-turbo-frame="modal-frame"`; **verify in the build walk** that both shells keep it in the page) is the same
document: the stream's `targets=".rx-<timeId>"` updates the card too. A toggle on a **pushed page** (a result opened from
a notification) or someone else's applause is not in the held copy. So `reactions_controller.js` asks
`result_social_counts` for the rows in and near the viewport and updates count and state **in place** (reserved slot,
no reflow) on:
- `msp:page-refreshed` and "shown again" (the hooks phase 2 uses for "↑ N new") in the apps;
- a Turbo **restoration visit** (`turbo:load` after Back on the web, e.g. from a full-page result detail or a profile
  reached through "who");
- `pageshow` with `event.persisted` (bfcache).

The result detail page gets a `NativeSnapshotPolicy` entry that refreshes it when shown again, so a reacted state never
comes back stale.

## Read-side rules and canary tests

| Rule | How | Canary / guard |
|---|---|---|
| Blocked players never show | the react gate and `result_social_counts` use the viewer's own blocks only (the result detail's rule); the "who" list filters `HiddenPlayers`; a reaction from a player the receiver blocks (either way) creates or bumps no notification; the bell row and the push name only a nameable applauder; "faster" checks blocks either way when sent and `notHidden()` (actor) when read | `BlocklistCanaryTest`: the who list (feed sheet + detail inline), the counts endpoint (a blocked owner's result id left out), **the blocked side reacting to the blocker's result gets the same response as anyone else** and writes no row for the blocker, the bell row of `ResultReactions` (a blocked applauder never named, no new row or reopen from them), a `FasterThanYou` row from a later-blocked finisher gone. `BlocklistQueryCoverageTest`: the new statements |
| Private players masked | private reactors only in the closing count line, no name/code/avatar/link/id; the bell row names a private applauder only when `PrivateProfileAccess` reveals them to the owner; **the push never names a private applauder** (the worker reveals nobody); "faster" never from a private finisher; no story card and no og tags for a private owner (her own share sheet offers the square card only); a private member never on a pair's card; `result_social_counts` leaves out a private player's result the viewer may not see | `PrivateProfileCanaryTest` (grep the private player's id and code in the who list, bell row, push body, share page, card URL, counts JSON; memory `project_masked_rows_leak_ids`); `PrivateProfileQueryCoverageTest` |
| Times that need verification | no reactions row, no reacting, no card, no og tags; "faster" ignores them on both sides, waits an hour and re-checks (`suspicious`, a pending case, the scan's classifier), and its bell row disappears when the finisher's time is marked later | `SuspiciousTimeQueryCoverageTest` (new statements), handler tests |
| Tracker-less results | no row, no reacting (no owner) | `TrackerlessTimeCanaryTest` adds the result detail of an imported result |
| Secret puzzles | no row, no Want it (`SecretPuzzleAccess`), no card, no "faster" | `SecretPuzzleRouteCanaryTest` gets the `result_social_*` routes |
| Drafts / unapproved events | **none of the new surfaces prints an event or competition name**: not the reactions row, the who list, the bell rows, the pushes, the share page or the drawn card. If one ever gains an event tag (the feed card already has one, phase 2), it goes through `IsCompetitionPubliclyVisible` and into `DraftCanaryTest` | stated in the rule file |
| Home's feed | the reactions row carries the time id only (`.rx-<timeId>`, form fields) - never a player id | `HomeFeedCanaryTest` (the reactions row on a finish card of a pair with a private member) |
| Copy photos | the card draws only the result's finish photo or the box (`ResultCardPhoto`), never `copy_photo` | `CopyPhotosPrivacyCanaryTest` gets the card |
| User text | names on the card are drawn, not HTML; the bell rows print their translations with `raw` (`notifications/_event.html.twig`), so the new rows escape every name and puzzle name by hand (`e`) and join `HtmlEscapingCanaryTest`; og tags escape with `e('html_attr')` | `HtmlEscapingCanaryTest` |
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
| Recap page | today | today (the public check rides on what it reads) - else + 1, pinned |
| `result_social_react` POST | - | ≤ 12 (profile, reactable, lock, row, wishlist check/write, receivers' settings, notification check/write) |
| `result_social_reactions` | - | ≤ 3 |
| `result_social_counts` | - | ≤ 4 (profile, remember-me check, reactable, counts) |
| `result_social_share` | - | ≤ 5 |
| `result_social_story_card` (kept file) | - | ≤ 4 (result, owner, standing, photo path) |

New `ResultSocialQueryBudgetTest` pins the new routes; the existing budget tests get the "flag on" cases.

**Plans on production sizes** (read-only EXPLAIN, `reference_production_access`): the counts statement (≤ 25 ids),
`GetOvertakenPlayers::byFinish()` on London Postcard (5,044 solo times, 1,718 players) and on the most-solved puzzle,
the two notification branches with the heaviest reader (22k rows), the "faster" caps' lookup. Recorded in "As built".

## Caching

- Counts: read live (index lookups over ≤ 25 ids). The guest feed's 30-second row cache stays as it is; counts are a
  separate statement so the cached rows never carry stale counts or a viewer's own flags.
- The story card: `CardCache` 48 h, `private, no-cache` as above.
- `result_social_counts`, the react POST, the who list: `private, no-store`.
- `ReactionsFeature` holds no state (worker mode safe); `GetFeedSettings` is already memoized per request.

## Feature flag (`FEED_REACTIONS`, docs/features/feature_flags.md)

The entry to add (the `HOME_FEED` shape):
- **Feature:** reactions on results (👏, ♡ Want it), the "who applauded" list, the story share card (share page, recap
  link), og tags on the result detail, the `ResultReactions` and `FasterThanYou` notifications and pushes, their
  settings (docs/features/home-feed/phase-3-reactions-share.md).
- **Flag:** env var `FEED_REACTIONS` → parameter `feedReactions` (`config/services.php`, default `0` as an `env(...)`
  parameter - **no `.env` line**), bound as `$feedReactions` → `ReactionsFeature` (`src/Services/ResultSocial/`), the
  single decision point: `isVisible()` (session: `ADMIN_ACCESS`, or the flag on - guests included), `isOnFor()` (a
  receiver or a card's owner: the flag on, or that player is an admin). Twig `reactions_visible()`.
- **Independent of `HOME_FEED`:** either can be on alone (the table in the phase doc). Recommended order: `HOME_FEED`
  first, or both together.
- **Default:** off. Every `result_social_*` route 404s to everybody but admins (`ResultSocialGateTest`); no row, no
  Share, no og tags, no recap link, no new notification, no new setting.
- **Not gated:** nothing writes on its own - reactions only come from people who see the buttons (admins while dark).
- **Gated files:** `src/Controller/ResultSocial/*`, `templates/result_social/*`, the reaction branches in
  `templates/home_feed/cards/finish.html.twig`, `templates/home_feed/_menu.html.twig`,
  `templates/puzzle_result/_body.html.twig`, `templates/puzzle_result/detail.html.twig` (og), `added_time_recap.html.twig`
  (the link), the settings blocks, the two `GetNotifications` branches, the writers' receiver checks.
- **Switch on:** Jan, after trying it as admin on production (web, iOS, Android) **and after approving the privacy policy
  lines and after they are live** ([D-legal](#decisions)). Kill switch: `0`.
- **Kill switch runbook** (production write - only with Jan's OK in chat, as every production write): mark the two
  types read for non-admins so the bell badge matches the empty list:
  `UPDATE notification SET read_at = now() WHERE read_at IS NULL AND type IN ('ResultReactions', 'FasterThanYou') AND player_id NOT IN (<admin player ids>);`
  (column names checked against the entity when the entry is written).
- **Remove when:** a few weeks after it is on for everybody; then `ReactionsFeature`, the Twig function and the
  branches go, and this section moves to "Retired".

## Code: add, change

### Add

- `src/Services/ResultSocial/`: `ReactionsFeature`, `ReactionNotifications`, `ResultStoryCard` (facts + version),
  `ResultStoryCardRenderer`, `ResultStorySignature`, `ResultStoryUrls` (the owner's signed URL, Twig).
- `src/Twig/ResultSocialTwigExtension.php`: `reactions_visible()`, `result_story_share_url(timeId)` and
  `result_story_card_url(timeId)` (null unless the viewer may share).
- `src/Entity/ResultReaction.php`, `src/Repository/ResultReactionRepository.php` (plain `readonly`, `persist` only),
  `src/Value/ReactionKind.php`.
- `src/Message/SetResultReaction.php`, `src/Message/NotifyFasterThanYou.php`, handlers `SetResultReactionHandler`,
  `NotifyFasterThanYouHandler`, listener `QueueFasterThanYouWhenRecorded`, event `src/Events/ResultRecordedInFeed.php`.
- `src/Query/GetResultReactions.php`, `GetReactableResult.php`, `GetOvertakenPlayers.php`; results
  `src/Results/ResultSocial/ReactionCounts.php`, `Reactor.php`, `ReactableResult.php`.
- `src/Controller/ResultSocial/`: `ReactToResultController`, `ResultReactionsController`,
  `ResultReactionCountsController`, `ResultShareSheetController` (was `ResultStoryShareController`), `ResultStoryCardController`.
- `templates/result_social/`: `_reactions.html.twig` (the row), `reactions.html.twig` + `_reactors.html.twig` (who),
  `share.html.twig` + `_share_buttons.html.twig`, `_react.stream.html.twig`, `_share_button.html.twig` (detail, recap).
- `assets/controllers/reactions_controller.js`, `assets/controllers/result_share_controller.js` (was `story_share_controller.js`),
  `assets/styles/_result-social.scss`.
- Rate limiters `result_social_react`, `reaction_notify_per_reactor` (1 / 24 h per reactor + result),
  `push_reactions_per_player` (1 / 3 h).
- The migration (diff): `result_reaction`, `feed_settings.notify_reactions`.

### Change

- `NotificationType` (+ `ResultReactions`, `FasterThanYou`), `PushCategory` (+ `Reactions` default on, `Faster` default
  off, `tab()` = `home`, `ofNotificationType()`), `PushComposer` (two arms, the title by content), `GetNotifications` +
  `PlayerNotification` + `templates/notifications/_event.html.twig`, `Notification::happenedAgain()`.
- `PushOnNotificationCreated::namedPlayerIds()` (+ the named applauder, public and not blocked either way) and the two
  reaction push limiters.
- `PushNotificationSettingsController` + `templates/push/settings.html.twig` (categories by visibility, keep hidden
  ones), `MessagingSettingsFormType` + `EditMessagingSettings(Handler)` + `templates/edit-profile.html.twig`.
- `templates/_toast_stream.html.twig`: an optional POST action (Undo) besides the link.
- `FeedEvent::recordedLive()` + `RecordResultInFeedHandler` (one call; the backfill handler unchanged).
- `ApprovePuzzleMergeRequestHandler` (the `result_reaction.puzzle_id` rewrite, with its "why bulk" comment).
- `templates/home_feed/cards/finish.html.twig` (the row on the meta line), `templates/home_feed/_menu.html.twig` (Share
  on own cards), `HomeFeedReader` / `HomeFeedView` (counts for the page's finish cards), `templates/home_feed/settings*`
  (help text).
- `PuzzleResultDetailController` + `templates/puzzle_result/_body.html.twig` (👏 per attempt, ♡ on the opened one, the
  Share button) + `detail.html.twig` (og tags).
- `added_time_recap.html.twig` (the story link; nothing else on the page).
- `NativePathConfiguration` (`REACTIONS_SHEET_ROUTES` medium; `SHARE_SHEET_ROUTES` large, no pull-to-refresh - the
  share page when the web opens it inside the apps' WebView by a typed URL; `result_social_story_card` in
  `DOWNLOAD_ROUTES`) + the bundled path configurations regenerated (no app build) + `NativeSnapshotPolicy` entries
  (the result detail refreshes when shown again).
- `config/services.php` (flag), `config/packages/csrf.php` (`result_social`), `config/packages/rate_limiter.php` (+ test
  config).
- `PuzzlerDataExporter`: a `reactions` section (the player's own: puzzle, kind, date - no other player's id).
- Privacy policy: **draft** lines on reactions in 6 locales in the PR body and in this file's "As built" - **not** in
  `privacy_policy.content_v2` (live on production) until Jan approves them; then a follow-up commit
  ([D-legal](#decisions)).
- Docs: `feature_flags.md`, `notifications.md`, `mobile-apps/push-notifications.md` (categories table),
  `result-share-image.md` (the story card beside it), `puzzle-result-detail.md`, `data-export.md`, `docs/TODO.md`
  (record cards; the apps' image + link; Android channels), README (Status table: record cards as their own item;
  new-puzzler card with the smart ranking) + this file's "As built", `.claude/rules/features/home-feed.md` (summary +
  `paths:` for `src/**/ResultSocial/**`, `templates/result_social/**`, `assets/**/reactions*`,
  `assets/**/result_share*`, `src/**/*Reaction*`, `src/Query/GetOvertakenPlayers.php`).

## Translations (all 6: en, cs, de, es, fr, ja - none may fall back to English)

Wording rules: never "beat you" / "defeated" (cs "byl/a rychlejší než ty"), never "rival", never "suspicious", never
"your time" for a reaction (relax solves have none: "your finish of"). Avoid gendered past tense for a named applauder
in cs/fr/es (use the present or a noun: cs "Potlesk od Anny a 3 dalších"; names are not declined - "Potlesk: Anna a 3
další"). ICU plurals render for 0, 1, 2, 5, 21 in every locale (a test like `OnlinePluralMessagesTest`).

| Block | Keys (en) |
|---|---|
| `reactions.*` | `applaud` Applaud · `applauded` You applauded · `want` Want it · `want_help` Want it - adds the puzzle to your wishlist · `count_applause` ICU "{count} applause" · `count_want` ICU "{count} want this puzzle" · `who_title` Applause · `who_more` Show more · `private_more` ICU "and {count} private puzzlers" · `added_wishlist` Added to your wishlist · `removed_wishlist` Removed from your wishlist · `undo` Undo · `failed` That didn't work - try again · `too_many` Too many taps - try again in a minute · `sign_in` Sign in to applaud |
| `share_card.*` (page) | `title` Share your result · `share` Share (also the recap link's label since 2026-12-11 - `share_story` "Share to story" removed) · `save` Save image · `copy_link` Copy link · `copied` Link copied · `back` Back · `preview_alt` "Your finish of %puzzle%: %facts%" · `text` My finish of %puzzle% - MySpeedPuzzling · `failed` Sharing didn't work - try Save image · since the share sheet (2026-12-11; `story_image` removed): `format_label` Card format · `square` Square · `story` Story · `square_alt` Your result card of %puzzle% · `copy_image` Copy image · `image_copied` Image copied · `image_saved` Image saved · `save_denied` Saving needs access to your photos - allow it in Settings · `action_failed` That didn't work - please try again |
| `share_card.*` (drawn) | `pieces` %count% pieces · `personal_best` Personal best · `rank` each locale's own pattern (see the card section) · `relax` Relax · `with` with %names% · `site` myspeedpuzzling.com (1st try / Unboxed reuse `first_attempt` / `unboxed`) |
| `og.*` | `result_title` "%name%: %time% on %puzzle%" · `result_title_relax` "%name% finished %puzzle%" |
| `notifications.reactions.*` | `applause_named` ICU "%name% and {others} others applauded your finish of %puzzle%" (0 others → "%name% applauded your finish of %puzzle%") · `applause_anonymous` ICU "{count} puzzlers applauded your finish of %puzzle%" · `and_want` ICU " · {count} want this puzzle" · `want_only` ICU "{count} puzzlers want %puzzle% after your finish" |
| `notifications.faster.*` | `text` %name% was faster than you on %puzzle% · `times` %time% vs your %yours% |
| `native_app.push.*` | `title.reactions` Applause · `title.want` Want it · `faster_body` %name% finished in %time% - ahead of your best %yours% (title = the puzzle name) · `categories.reactions.label` Reactions · `.help` Applause and "want it" on your results · `categories.faster.label` Someone was faster than you · `.help` A puzzler finished a puzzle you solved faster than your best |
| `edit_profile.*` | `in_app_notifications` In MySpeedPuzzling · `notify_reactions` Reactions to my results · `notify_faster` Someone was faster than me · `notify_faster_feed_help` Off = no card on Home either. |
| `home_feed.*` | `menu.share` Share (key exists, unused) · `settings.kind.beat_your_time_help_notification` Also as a notification |
| privacy policy V2 | the reactions lines - drafted in the PR, added to `privacy_policy.content_v2` only after Jan's OK ([D-legal](#decisions)) |

## Tests to add

- `ResultSocialGateTest` - every `result_social_*` route as guest / player / admin, flag off and on; the card image
  decided by its owner, never the session (while dark an admin's own card serves, a non-admin's signed card 404s - the
  Puzzled rule); og tags and the recap link only with the flag visible.
- `SetResultReactionHandlerTest` - on/off idempotent; no self/member applause; not visible → refused; suspicious,
  unfinished, relay, tracker-less, secret → refused; **the owner blocks the reactor → accepted, same result, no
  notification created or reopened**; ♡ on adds the wishlist entry (`removeOnCollectionAdd: true`) and the reaction
  with `puzzle_id`; ♡ off removes the entry and the reaction; Undo restores the entry's own `removeOnCollectionAdd`;
  already on the wishlist → no reaction; **result moved to another puzzle → its old wants leave the count, ♡ off acts
  on the shown puzzle**; merge rewrites `puzzle_id`.
- `ReactionNotificationsTest` - one row per (receiver, result) ever: **two reactions with a read in between → the same
  row, unread, at the top, no second row**; **one reactor toggling on/off/on reopens it once a day at most**; no actor stored; blocked reactor → nothing (no create, no bump, no reopen);
  setting off → nothing; flag off for the receiver → nothing (admin receiver → yes); team members each; concurrent
  reactions (lock) one row; pushes: one per receiver in 3 hours for everything unread (since 2026-12-31), none for a result older than 30 days;
  a push never names a blocked applauder **nor a private one** (worker side).
- `GetOvertakenPlayersTest` + `GetOvertakenPlayersParityTest` (against `GetBeatYourTime`, at send time, before caps).
- `NotifyFasterThanYouTest` - live only (backfill and edit refresh write none); the 60-minute `DelayStamp`; **edited
  within the delay → nothing; deleted → nothing; edited slower than the receiver's best → nothing; marked suspicious or
  a pending case → nothing; raised by `SingleTimeSuspicionCheck` → nothing; no reference row → sent (fails open); finisher went private → nothing**; the caps at send
  time (10 per finish, followed first then nearest; 1 per puzzle per 24 h; 3 a day); mutes, opted-out default, private
  finisher, blocks, flag per receiver.
- `GetNotificationsReactionsTest` - the texts (named / anonymous / private applauder revealed or not / want only /
  withdrawn to 0 → left out, relax result wording); `FasterThanYou` row gone after the finisher's time is marked, the
  finisher goes private, or **the finisher's time was edited to slower than the receiver's best before the finish**;
  a later receiver PB keeps the row without "vs your".
- `PushComposerTest` - the two types in 6 locales, the title by content (applause / want only), **a relax result**;
  `PushNotificationSettingsControllerTest` - a hidden category keeps its stored value, `faster` defaults off; Edit
  profile keeps both switches when hidden.
- `ResultStoryCardTest` - reference images (`tests/fixtures/result-story/…`, regenerate command in the test): a photo,
  a small box image (contain over blur), Japanese, German long name + Persönliche Bestzeit, a 2-line puzzle name,
  relax, pair with a private member; `ResultStoryCardControllerTest` - signature, a rank change between two requests
  (still 200, new image), private owner, suspicious, secret, headers.
- `ResultSocialQueryBudgetTest` + the flag-on cases in `HomeFeedActionsTest`, the result detail and the recap budgets.
- Canary additions listed above (including `result_social_counts` in both `BlocklistCanaryTest` and
  `PrivateProfileCanaryTest`).
- `ReactionsScriptTest` (node harness like the other `*ScriptTest`): optimistic toggle, revert on failure, **stale
  answers dropped (on → off → on with the answers out of order)**, focus kept after the morph, counts refresh in place
  without layout change (also on a restoration visit and `pageshow` persisted), guest tap → sign-in.
- `StoryShareScriptTest`: bridge first, `canShare({files})`, download fallback.

## Build order (inside the phase)

0. **Measure on production, read-only** (before pinning the "faster" caps): over the 7 days before the build, for every
   live finish, the number of receivers by the overtake rule (distribution: median, p90, p99, max), how many of them
   follow the finisher, the receivers per day per player before and after the caps (10 per finish, 1 per puzzle per
   day, 3 a day), how many finishes the classifier check would stop, and the share of receivers with the app. Into
   "As built"; N may go down from 10.
1. Flag: `ReactionsFeature`, Twig, `ResultSocialGateTest`, CSRF id.
2. Data: entity, repository, enum, migration (diff on a scratch DB, never `migrate` on dev).
3. Reactions write path: message, handler, wishlist, lock, rate limit, notifications (`ResultReactions`).
4. **Row placement first:** the row partial on the meta line, rendered at 320 and 390 px in all 6 locales (iOS,
   Android, web user agents) - fits, or the footer-line fallback; recorded. Then read: counts, who list,
   `reactions_controller.js`, feed card, result detail rows, the counts endpoint, the toast with Undo.
5. Notifications read side: `GetNotifications` branches, rows, `PushCategory`, `PushComposer`, limiters, settings pages.
6. "Faster than you": event, listener, delayed async handler and its re-checks, `GetOvertakenPlayers` + parity.
7. Story card: renderer, signature, controller, share page, `story_share_controller.js`, ⋯ Share, detail Share, recap
   link, og tags.
8. Canary + budget tests, translations ×6, privacy policy lines ×6 drafted (PR body, not the live text), docs, rule file, `feature_flags.md`,
   `docs/TODO.md`, README Status.
9. Browser walk on the preview (port 18097): iOS and Android user agents at 390 px through the iframe wrapper, phone
   web 390 and 320 (also 320×568 for the share page), desktop 1280×720 and 1440; toggles, the toast and Undo **on the
   result detail with `HOME_FEED` off and `FEED_REACTIONS` on** (site modal and full page), the who sheet, the share
   page, the recap link, the drawn card in all 6 locales, Back to Home after a toggle. Screenshots in the PR.

## Rollout

1. Merge dark (`FEED_REACTIONS` unset = 0). Nothing changes for non-admins; admins see everything.
2. Jan tries it as admin on production (web, iOS, Android): applaud between admin accounts, share a card to Instagram
   Stories from both apps.
3. Jan approves the drafted privacy policy lines; a follow-up commit adds them to `privacy_policy.content_v2` (the merge
   never publishes legal text he has not seen).
4. `HOME_FEED=1` for everybody first (or together with step 5).
5. `FEED_REACTIONS=1`.
6. After a week on: read the reaction and notification numbers, the "faster" fan-out against step 0, push opt-outs,
   how many turned the `faster` push on.
7. **Batched app build later** (not this phase - no Swift/Kotlin change here): Android channels `reactions` and
   `faster` in `PushNotifications.kt`; the `share` component sending image **and** link. In `docs/TODO.md`.

## Risks

1. **"Faster than you" fan-out and tone.** One fast first solve of a popular puzzle overtakes everyone slower (London
   Postcard: 1,718 solo players). Mitigation: 10 per finish (followed first), 1 per puzzle per day, 3 a day, the hour's
   delay and live re-check, the scan's classifier at send time, the push off by default, neutral push words.
2. **Push noise turns people off pushes altogether.** Mitigation: one row per result, a push at most every 6 h per
   result and 8 a day, none for old results, lock-screen threads that replace, two separate categories.
3. **Engagement-bait drift.** Counts invite comparison. Mitigation: counts only on the result itself, never totals,
   never a ranking by reactions, nothing else reads them ([D-no-reuse](#decisions)).
4. **Wishlist side effects.** ♡ writes a real wishlist entry. Mitigation: the heart means exactly what the puzzle page's
   heart means; the toast confirms each change with Undo; owned puzzles get no toggle.
5. **Stale counts.** Mitigation: refresh in place on "shown again", restoration visits and bfcache; stale POST answers
   dropped.
6. **Card drawing cost** (a 1080×1920 card with a photo: expect ~150-300 ms, the 800 px card takes ~110 ms). Drawn
   only when a share is asked for, kept 48 h, served from disk after that.
7. **A shared card outlives a privacy switch.** The per-request check 404s the URL at once and no shared cache keeps
   it; an image already posted to Instagram cannot be recalled (that is what sharing means - the share page and the
   system sheet show whose name and photo are on it before Share).
8. **Kill switch leaves unread rows in the bell's count** (`countUnreadForPlayer()` is an index-only count without
   type filter). The runbook statement in `feature_flags.md` marks them read; otherwise the count drops when the bell
   is opened.
9. **Concurrency on the batched row.** Covered by the lock; a test runs two reactions on one result.
10. **Card typography** (Japanese, Czech diacritics, long German names) - reused `PuzzledCardFonts`, a reference image
    per case.
11. **Blue-green** - see [Deploy and migration risk](#deploy-and-migration-risk).

## Decisions

Decided 2026-12-09 from Jan's decisions (README, memory `project_home_feed_and_community`, the brief), CLAUDE.md and
the reviews. Each is reversible. **Needs Jan** marks the one item that touches legal text; it is built with the safest
default and listed in the PR.

### The planner's questions

- **D-q1 (record cards, new-puzzler cards):** not in this phase. The new-puzzler card ships with the smart ranking (Jan's
  pick B includes it); record cards (country, piece count) get their own item in `docs/TODO.md` "Home feed" and the
  README Status table, so they don't fall out of every plan. *Why:* they are feed cards that change what the assembler
  picks, and this run's brief left them out.
- **D-q2 (👏 emoji or drawn icon):** the emoji, as in the proposal's mockup, greyed when not applauded and full colour in
  the tinted round when applauded. *Why:* native on each platform, no new artwork; greyscale vs colour makes the state
  readable (WCAG 1.4.11), which the tint alone did not. A one-colour drawn clap icon is the fallback if the walk shows
  the emoji clashing with ♡.
- **D-q3 / D-want (♡ per result, what it means):** a filled ♡ means "on your wishlist", as on the puzzle page. On =
  add to the wishlist + a `want` reaction on this result; off = remove from the wishlist + the viewer's reaction on this
  result; Undo restores both. Already on the wishlist → filled, no new reaction. *Why:* one glyph, one meaning
  site-wide; the planner's "remove only what the reaction added" let the same heart say opposite things on two pages.
- **D-want-keep (`removeOnCollectionAdd`):** `true` for entries ♡ adds. *Why:* the gesture has no form to ask, and "I
  want it" ends once you own it; the puzzle page keeps its own default.
- **D-q4 (who wants it):** count only, for everybody including the owner. *Why:* wishlists are private by default.
- **D-q5 ("faster" caps):** 10 per finish (followers of the finisher first, then the nearest best), 1 per puzzle per
  24 h, 3 per receiver per 24 h, applied when the notification is sent. Step 0 may lower N, never raise it without Jan.
  *Why:* the review is right that 50 strangers' pushes is race-first; 10 still tells the people it concerns most.
- **D-q6 / D-faster-push (push defaults):** `reactions` on; `faster` **off** (the bell row stays on for everybody).
  *Why:* Jan's "it's also a notification" is kept by the bell; Jan's tone rule (track and community first, never race
  first) argues against buzzing phones about being slower by default. A player who wants it turns it on.
- **D-q7 (result detail density):** 👏 per attempt, ♡ once on the opened attempt. *Why:* every attempt is the same
  puzzle; eight hearts would mean one thing eight times.
- **D-q8 (pairs/teams):** every registered member is notified. *Why:* the result is theirs too
  (`GroupSolvingTimeEdited` precedent).
- **D-q9 (recap page):** a "Share to story" link on the recap next to today's Share; the 800×800 card and the add-result
  form stay untouched. *Why:* right after saving is when people share; the recap is a page shown after the save, so the
  link touches neither the form nor its handlers. Browser-walked.
- **D-q10 (finish photo on the card):** yes, even when the result doesn't show photos to others. *Why:* the owner shares
  it themself and sees it in the preview, as with today's `?e=` card.
- **D-q11 (guests):** counts as plain text; a glyph tap goes to sign-in (`rel="nofollow"`); no who list for guests.
  *Why:* social proof without exposing names to crawlers; it also removes the crawl path into dark routes.
- **D-q12 (beat card, group rows):** no reactions in v1, finish cards only.
- **D-q13 (who may share):** the tracker only this phase. *Why:* the card's name, avatar and gate are the tracker's.
- **D-q14 (relax, unfinished):** relax yes (with neutral "your finish" words), unfinished no.
- **D-q15 (image + link from the apps):** image only now; both in the batched app build (`docs/TODO.md`).
- **D-q16 (private owners):** no Share. *Why:* Jan's "public results only".
- **D-q17 (API v1):** no reaction counts in the API.

### The reviewers' questions

- **D-blocked (owner blocked the reactor, admin blocks included):** the reaction is accepted silently, counted, never
  notified and never named to the owner; the result does not disappear for the blocked side. *Why:* blocks are one-way
  site-wide (the result detail shows the result), and the blocked side must never be able to tell
  (player-blocklist.md).
- **D-faster-delay:** 60 minutes, then the live re-checks: still exists, same time, not suspicious, no pending
  `SuspiciousTimeCase`, not raised by the scan's classifier (`SingleTimeSuspicionCheck`), finisher still public; the
  message carries the seconds and puzzle as finished. *Why:* the scan runs only at 04:19 and 16:19, so waiting for it is
  not possible; the hour catches typo fixes and deletes, the classifier catches what the scan would raise.
- **D-want (♡ when the puzzle is owned, solved or already wished):** owned (in the viewer's collection) → no toggle;
  solved → no difference; already on the wishlist → the heart is filled. *Why:* wanting something you own means
  nothing; solving does not mean owning.
- **D-optout (reactions off on one's own results, hidden counts):** not in v1; the notification switch exists, counts
  never appear on profiles. Revisit together with phase 4's "allow comments" setting.
- **D-push-batch (old results, owners who never open the bell):** a push on creation and on each bump, at most once per
  result per 6 h and 8 per receiver per day (since 2026-12-31 one note for all, once in 3 hours); results older than 30 days go to the bell only. *Why:* the batched text
  reaches the lock screen without one push per reaction.
- **D-rollout (which flag first):** `HOME_FEED` first, or both together. `FEED_REACTIONS` alone is a supported state
  (a quiet test, the feed's kill switch), not the launch order.
- **D-no-reuse (do reaction counts feed anything):** no - not the smart ranking, not the feed's ordering, not public
  statistics, not the API, until Jan decides.
- **D-share-taps (apps straight to the share bridge):** yes in the apps - ⋯ → Share hands the signed image to the
  bridge, and the system sheet shows its own preview (one tap, as the proposal says; no web sheet stacked under the
  system sheet). The web keeps the share page (Safari's gesture rule needs the file fetched before the tap). *Why:* the
  platform-native way on each.
- **D-row-place (footer line or the meta line):** the meta line's right end, as the proposal mockup's `.line2`, zero
  height; measured at 320 / 390 px in 6 locales in step 4 before anything else, the footer line only as the fallback.
  *Why:* Jan's compact rule; a footer line adds ~15 % to every card.
- **D-q2 again (👏 contrast):** see D-q2 - greyed when off.
- **D-card-look (full-bleed photo or photo over a white panel):** full bleed with a dark scrim, the proposal's mockup;
  small or wide box images drawn whole over a blurred copy. *Why:* it is what Jan approved in the proposal; the scrim
  keeps text readable on busy photos; renders in the PR.
- **D-beat-wording (Edit profile wording):** "Someone was faster than me" plus the help text "Also hides
  the card on Home" when the feed is visible to the viewer; the push category has its own label on the push page.
- **D-legal (privacy policy) - needs Jan:** reactions make a new piece of personal data visible (who applauded, to the
  owner and to others who can see the result; private players masked) and store wants and reactions (in the data
  download, deleted with the account). Lines for the V2 privacy policy (`privacy_policy.content_v2`, in force since
  2026-12-03) are drafted in 6 locales in the PR (the galleries / year-of-birth precedent) but added to the live text
  only in a follow-up commit after Jan approves them, so the autonomous (dark) merge never publishes legal text. The
  flag goes on for everybody only after they are live.

### Fixes the reviews asked for (now in the body)

- **D-blocked-gate:** the react gate and the counts endpoint use the viewer's own blocks only (the result detail's
  rule); the who list filters `HiddenPlayers` only; the blocked side gets the same response (canary).
- **D-feedback:** one feedback mechanism on every page - the site-wide toast with Undo (6 s, close button, keyboard
  reachable, focus kept), so the feed-off case shows every message.
- **D-react-answer:** the POST answers a morph stream; stale answers are dropped by a per-row sequence number; focus
  stays on the pressed button.
- **D-one-row:** one bell row per (receiver, result) ever, reopened by a new reaction (one reactor at most once a day
  per result) - no repeated lines, no nagging.
- **D-faster-row:** a "faster" bell row shows only while it is still true.
- **D-words:** "your finish of %puzzle%" everywhere a reaction is described (relax solves have no time).
- **D-og:** og tags on the result detail for a public result while the flag is visible (`noindex` stays).
- **D-card-url:** a stable signed URL without a version; public facts with no viewer; live privacy checks; no shared
  caching.
- **D-private-rows:** private reactors as one closing line "and N private puzzlers".
- Unchanged from the first draft: **D-notify** (one type for both reactions, no actor), **D-routes**
  (`result_social_*`, own CSRF id, own gate test), **D-push-keep** (hidden push categories keep their value),
  **D-counts** (unfiltered aggregates, filtered names), **D-live-only** ("faster" from live writes only).

## As built (2026-12-09, PR #706)

Built as planned, dark behind `FEED_REACTIONS`. Where the build differs from the body above:

- **Feed counts** come from a Twig function, `result_reaction_feed_counts(cards)` in `templates/home_feed/_cards.html.twig`
  (one statement per rendered page of cards, nothing while the feature is hidden), not from `HomeFeedReader` /
  `HomeFeedView`: the reader and the guest row cache stay untouched, so cached rows never carry counts or a viewer's
  own flags.
- **"Faster" dispatch** sits in `RecordResultInFeedHandler` itself (after the row is saved), not in an event +
  listener (`ResultRecordedInFeed` / `QueueFasterThanYouWhenRecorded` were not needed): the handler runs for live
  finishes only (`QueueFeedEventWhenPuzzleSolved`), and the dedupe key stops a second run, so the backfill and the edit
  refresh never notify. `FeedEvent::recordedLive()` was therefore not added.
- **Row placement** (D-row-place, changed after review): the reactions row is the card's **footer line**
  (`<footer class="hf-card-foot has-reactions">`), left-aligned under the text column with 👏 first - about 22 px more
  per card, overlapping the card's bottom padding. On the pieces · brand line it cut the piece count at 320 px ("50…"
  for 500 pièces, "1.00…" for 1.000 Teile on Android) and the brand at 375-390 px, and its right alignment made the 👏
  wander between cards. Measured after the change (preview, 320 px all 6 locales web + Android de, 390 px web + iOS,
  1280 px): no pieces · brand line is cut, no page overflow, the 👏 sits at the same x on every card (105 px at 320/390,
  372 px on desktop) - measured again after the rebase onto main's card that wraps instead of cutting (40dbefcd8: the
  meta as icon items, `_meta.html.twig`): no page overflow, the 👏 at the same x on every card; the meta wraps by
  design, so the row cannot squeeze it any more. The emoji is pulled onto the text's edge (`margin-left: -8px`, Android -10px); the result
  detail's row does the same.
- **"Want it" word**: only on the result detail (`inline: true`, left-aligned with room). On the feed row the ♡ is
  icon + count (Jan's density rule); the word going after the first tap made the right-aligned row jump under the
  finger. The heart's label and title carry "Want it - adds the puzzle to your wishlist", the toast confirms.
- **Browser walk** (preview, player2): 👏 on an older attempt and on a feed card update in place and persist; ♡ on →
  "Added to your wishlist"; ♡ off → "Removed from your wishlist · Undo", Undo restores the entry and the reaction; the
  👏 count opens "who applauded" inline in the result detail. The result detail with `HOME_FEED` off is covered by
  `ResultSocialGateTest` (no screenshot).
- **Fixed during the walk**: ♡ showed on every attempt of the result detail (`with_want|default(true)` - Twig's
  `default()` replaces `false`; now `??`, `testWantItOnlyOnTheOpenedAttempt`); a private player saw her own applause
  as "1 private puzzler" (the viewer's own row is never masked, `testAPrivateApplauderSeesHerOwnRow`).
- **The recap's "Share to story"** (labelled just "Share" since 2026-12-11: an Android tester asked whether it meant an Instagram story or a MySpeedPuzzling one) sits under the 800×800 card, not next to today's Share (that button floats on the
  card's corner and covered the link at 390 px). The share page's preview is sized by its width (9:16 kept in a narrow
  column).
- **Statement budgets measured** (`ResultSocialQueryBudgetTest`; the plan's numbers did not count the session's two
  statements, the layout's two badges or transaction control):
  Home signed in ≤ 12 (11 + counts); guest ≤ 3; the feed endpoint's first page 8 (7 with the flag off + counts);
  result detail modal, guest 3 (2 + counts); `result_social_react` POST 20 = 14 statements (account, profile, the
  gate's reactable read and the handler's re-check under the lock, the reaction, the receiver's player, blocks,
  settings, the bell row's find and write, the answer's counts) + 6 of transaction control; who applauded 4 as the
  modal/sheet, 6 as a full page; share page 7 (5 + the layout's badges).
- **Bell counts** read `COUNT(rr.id)`, not `COUNT(*)`: `NotificationsControllerTest`'s badge guard counts statements
  that contain both `FROM notification` and `COUNT(*)`.
- **Tests written**: `ResultSocialGateTest`, `ResultReactionsTest` (write rules, one bell row, wishlist, privacy and
  blocks end to end), `NotifyFasterThanYouHandlerTest` (receivers, the live re-checks, blocks / beat switch / mutes,
  the flag per receiver, the caps, parity with `GetBeatYourTime`), `ResultStoryCardControllerTest` (1080×1920, per
  locale signature, suspicious / secret / private owner), `ResultSocialQueryBudgetTest`, `PushComposerTest` (both types,
  every variant, 6 locales), `PushNotificationsTest` (a hidden category keeps its value), canaries in
  `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `HtmlEscapingCanaryTest`, and the coverage lists.
- **Not done in the build** (docs/TODO.md "Home feed phase 3"): build step 0 (production measurement of the "faster"
  fan-out and the `EXPLAIN`s - read-only, before the switch-on, N stays 10 until then), the drawn card's reference
  images, the node harness tests `ReactionsScriptTest` / `StoryShareScriptTest`, the Android channels and the share
  bridge sending image + link (batched app build). Cases of "Tests to add" without a test of their own: Undo
  restoring the entry's own `removeOnCollectionAdd`, a result moved to another puzzle (its old wants leave the
  count), the push limiters (6 h per result, 8 a day, none after 30 days), the ICU plurals for
  0/1/2/5/21 in every locale, `CopyPhotosPrivacyCanaryTest` for the card (it draws only `ResultCardPhoto`), the
  `SecretPuzzleRouteCanaryTest` entry (the routes take a time id, not a puzzle id - secret puzzles are covered by
  `ResultStoryCardControllerTest` and the reactable rule).

### Privacy policy lines - the PR's draft (D-legal); the live text is in "Follow-ups" below

- **en**: Reactions. When you applaud a result or tap “Want it” on it, we store your reaction with that result and its
  date. Anyone who can see the result sees how many reactions it has; your name is shown in “who applauded” and in the
  owner's notification only if your profile is public or you have let them see it, and never to a player who has
  blocked you. “Want it” also adds the puzzle to your wishlist – who wants a puzzle is shown to nobody, only
  the number. You can take a reaction back at any time; your reactions are part of your data download and are deleted
  with your account. When you finish a puzzle faster than other puzzlers' best time, up to ten of them can get a
  notification with your name and time – only if your profile is public and you have not opted out of rankings. The
  story image of your result is made only for your own public results, only you can share it, and it is kept on our
  servers for at most 48 hours.
- **cs**: Reakce. Když výsledku zatleskáš nebo u něj klepneš na „Chci ji“, uložíme tvou reakci k tomuto výsledku i s
  datem. Kdo výsledek vidí, vidí i počet reakcí; tvé jméno se v seznamu „Kdo tleskal“ a v upozornění majiteli výsledku
  zobrazí jen tehdy, když máš veřejný profil nebo jsi mu dovolil(a) tě vidět, a nikdy hráči, který tě
  zablokoval. „Chci ji“ zároveň přidá puzzle do tvého seznamu přání – kdo puzzle chce, nevidí nikdo, jen počet.
  Reakci můžeš kdykoli vzít zpět; tvé reakce jsou součástí stažení tvých dat a smažou se se zrušením účtu. Když
  složíš puzzle rychleji, než je nejlepší čas jiných puzzlerů, až deset z nich může dostat upozornění s tvým jménem
  a časem – jen pokud máš veřejný profil a nevyřadil(a) ses z žebříčků. Obrázek tvého výsledku do příběhu vzniká jen
  pro tvé vlastní veřejné výsledky, sdílet ho můžeš jen ty a na našich serverech je uložen nejvýše 48 hodin.
- **de**: Reaktionen. Wenn du einem Ergebnis applaudierst oder bei ihm auf „Will ich haben“ tippst, speichern wir deine
  Reaktion mit diesem Ergebnis und dem Datum. Wer das Ergebnis sehen kann, sieht, wie viele Reaktionen es hat; dein
  Name erscheint unter „Wer applaudiert hat“ und in der Benachrichtigung an den Besitzer nur, wenn dein Profil
  öffentlich ist oder du ihm erlaubt hast, dich zu sehen – und nie einem Spieler, der dich blockiert hat. „Will ich haben“ setzt das Puzzle außerdem auf deine Wunschliste – wer ein Puzzle haben will, sieht niemand,
  nur die Anzahl. Du kannst eine Reaktion jederzeit zurücknehmen; deine Reaktionen sind Teil deines Datendownloads und
  werden mit deinem Konto gelöscht. Wenn du ein Puzzle schneller legst als die Bestzeit anderer Puzzler, können bis zu
  zehn von ihnen eine Benachrichtigung mit deinem Namen und deiner Zeit bekommen – nur wenn dein Profil öffentlich ist
  und du dich nicht von den Ranglisten abgemeldet hast. Das Story-Bild deines Ergebnisses entsteht nur für deine
  eigenen öffentlichen Ergebnisse, nur du kannst es teilen, und es bleibt höchstens 48 Stunden auf unseren Servern.
- **es**: Reacciones. Cuando aplaudes un resultado o pulsas «Lo quiero» en él, guardamos tu reacción con ese resultado
  y su fecha. Quien puede ver el resultado ve cuántas reacciones tiene; tu nombre aparece en «Quién aplaudió» y en la
  notificación al propietario solo si tu perfil es público o le has permitido verte, y nunca a un jugador que te haya
  bloqueado. «Lo quiero» también añade el puzzle a tu lista de deseos: nadie ve quién quiere un puzzle, solo el
  número. Puedes retirar una reacción en cualquier momento; tus reacciones forman parte de la descarga de tus datos y
  se eliminan con tu cuenta. Cuando terminas un puzzle más rápido que el mejor tiempo de otros puzzlers, hasta diez de
  ellos pueden recibir una notificación con tu nombre y tu tiempo, solo si tu perfil es público y no te has excluido de
  las clasificaciones. La imagen para historias de tu resultado se crea solo para tus propios resultados públicos, solo
  tú puedes compartirla y se guarda en nuestros servidores como máximo 48 horas.
- **fr**: Réactions. Quand vous applaudissez un résultat ou touchez « Je le veux », nous enregistrons votre réaction
  avec ce résultat et sa date. Toute personne qui peut voir le résultat voit combien de réactions il a ; votre nom
  apparaît dans « Qui a applaudi » et dans la notification au propriétaire seulement si votre profil est public ou si
  vous lui avez permis de vous voir, et jamais à un joueur qui vous a bloqué. « Je le veux » ajoute aussi le puzzle
  à votre liste d'envies : personne ne voit qui veut un puzzle, seulement le nombre. Vous pouvez retirer une réaction à
  tout moment ; vos réactions font partie du téléchargement de vos données et sont supprimées avec votre compte. Quand
  vous terminez un puzzle plus vite que le meilleur temps d'autres puzzlers, jusqu'à dix d'entre eux peuvent recevoir
  une notification avec votre nom et votre temps – seulement si votre profil est public et que vous ne vous êtes pas
  retiré des classements. L'image « story » de votre résultat n'est créée que pour vos propres résultats publics, vous
  seul pouvez la partager, et elle reste au plus 48 heures sur nos serveurs.
- **ja**: リアクション。記録に拍手したり「欲しい」をタップしたりすると、そのリアクションを記録と日付とともに保存します。記録を見られる人は
  リアクションの数を見られます。あなたの名前が「拍手した人」や記録の持ち主への通知に表示されるのは、プロフィールが公開されているか、
  その人に表示を許可している場合だけで、あなたをブロックしたプレイヤーには表示されません。「欲しい」はパズルをあなたの
  ほしいものリストにも追加します。誰がパズルを欲しがっているかは誰にも表示されず、数だけが表示されます。リアクションはいつでも
  取り消せます。リアクションはデータのダウンロードに含まれ、アカウントの削除とともに削除されます。他のパズラーのベストタイムより
  速くパズルを完成させると、最大10人にあなたの名前とタイムを含む通知が届くことがあります（プロフィールが公開で、ランキングから
  除外していない場合のみ）。記録のストーリー画像はあなた自身の公開された記録にだけ作成され、共有できるのはあなただけで、
  サーバーには最長48時間保存されます。

### Review fixes (2026-12-09)

- **Bell rows, one rule**: `GetNotifications::socialRowsShown()` decides which `ResultReactions` / `FasterThanYou` rows
  exist for the reader - the flag (or an admin), "some reaction is still there", "faster still true" (finisher public
  by their own setting via `PrivateProfileAccess::sqlPublicByOwnSetting()`, **not opted out of rankings** - the feed
  card's rule, not needing verification, still faster) - and the page CTE, `countUnreadForPlayer()` and
  `getOldestUnreadNotifiedAtForPlayer()` all use it. Before, the badge counted rows the list dropped, and rows dropped
  after the LIMIT cost "Show more". The badge count is no longer index-only (reads `type` of ≤ 100 unread rows) - to
  measure on production with the other EXPLAINs (docs/TODO.md). The kill switch needs no data write any more.
- **A withdrawn last reaction** leaves the bell row in place (one row per receiver and result, ever - a later reaction
  reuses it) but out of the list and the badge.
- **A want left on a moved result's old puzzle** is re-pointed by `ResultReaction::wantedAgain()` when the viewer taps
  ♡ again (a delete + insert would hit the unique constraint), and the owner hears about it.
- **Taps run in order**: `reactions_controller.js` chains the POSTs of one result, so the server ends in the state of
  the last tap. After ♡ every heart of the same puzzle on the page follows (`data-rx-puzzle`). Fresh counts: every row
  in chunks of 30, a count dropping to 0 is cleared, own and guest rows hook the refresh too
  (`reactions_refresh_controller.js`). The client-built toast's close label is translated (a `close` Stimulus value on
  the reactions row and the share controller - never on `base.html.twig`'s container, which every page and the round
  pages' golden files share).
- **Guest sign-in** from a feed card returns to Home (`return_url`), never to a feed fragment (`hub_feed_page`,
  `hub_feed_new_items`).
- **Story card** (VERSION 2): laid out from the bottom first (`layout()`), the contained picture fits between the top
  bar and 40 px above the name (`pictureBox()`, `ResultStoryCardRendererTest`); the scrim fades from ~35 % (at least
  480 px above the text) to 0.6 black at the name and darkens the blurred copy only; without a picture the text block
  sits in the middle over a soft primary glow.
- **Share page**: the title centred; Save image is primary until Share shows (file Web Share). The ⋯ item reads
  "Share to story". Edit profile's "Reactions to my results" has a help line.
- **Tests added**: FasterThanYou bell row in `BlocklistCanaryTest` and `PrivateProfileCanaryTest` (private, opted out),
  the per-puzzle cap with a second finisher and followers first at the limit (`NotifyFasterThanYouHandlerTest`), Edit
  profile's switches (`EditMessagingSettingsHandlerTest`, `ResultSocialGateTest`), the kill switch on list and badge,
  a withdrawn last reaction, pair members (`ResultReactionsTest`), a private pair member on the story card
  (`GetResultStoryFactsTest`).

### Follow-ups after the merge (2026-12-09, straight to main)

- **Privacy policy (D-legal, Jan approved):** section 23 of `privacy_policy.content_v2` (in force, `LEGAL_TEXTS_V2`)
  has "Applause and sharing your results" in 6 locales, before "Checking results and rankings": what applause stores
  (the result, the account, when), who sees it (the count for anyone who sees the result, the names for signed-in
  viewers only by the privacy rules, never to a player who blocked you), the owner's notification and push with their
  switches, withdrawal, the data download and deletion, the "faster" notification, the story image (made when shared,
  own public results only, kept ≤ 48 h). **Applause only** - Jan decided after the feedback round that ♡ "Want it"
  goes away (its code goes with the reactions redesign), so the policy never mentions it. "Last updated" 9 December
  2026. Pinned by `ContactControllerTest::testThePrivacyPolicyInForceCarriesTheReactionLines`.
- **Bell + push:** the applause sentence only - the wants are no longer mentioned (it was "… · 2 want this puzzle";
  `notifications.reactions.and_want` removed). `PushComposerTest`, `HtmlEscapingCanaryTest`.
- **Story card** (VERSION 3): the pieces and the brand with a 44 px gap, never a " · " (the feed's rule); the pieces
  whole, a long brand ends in "…".
- **The reactions row's layout** is left as it is: a design agent reworks the reaction icon and placement.

## As built: the post's footer (2026-12-09, round 2)

Jan's picks after the design round (proposal artifact https://claude.ai/artifact/KF9NJ4wQNFZzEz3fb27HEn): a footer of
actions like Instagram's ("the share would be kept next to the applause, and maybe even edit when it is your own time"),
one compact timestamp, and Want it removed. His feedback on the first live version (the same evening) changed three
things: "put the 'ago' time back up, it looks weird" (the timestamp in the footer's right end), "the gap between icons
is weird, there should be the same spacing" (an empty count slot at 0) and "use the rectangle with arrow" (the share
glyph). This section is the state after that.

**The footer** (`result_social/_post_footer.html.twig`, used by the feed post and the result detail's attempts alike):
one row of actions under the text column - applause + count (`_reactions.html.twig`), comments
(`_comments_entry.html.twig`), edit (your own result); share is in ⋯ (below). **The same 20 px between every
icon**: a count sits 4 px after its icon only when there is one - no empty reserved slot (`.rx-count:empty` is an 8 px
spacer that keeps the 20 px). Every target is 44 × 44 px (48 dp on Android, `is-android`) and comes from padding that hangs
into the row (negative margins), never from visible space: an icon action is 12 px of padding around its 20 px icon with
-2 px margins (12 - 2 - 2 + 12 = 20); the hands put their padding on the left (20 + icon + 4), so the count's own target
(the who list, 12 px after the number) starts right after them. The visible row stays 20 px. Only while
`reactions_visible()`: with reactions hidden the post and the detail have no footer.

**Feed post** (`home_feed/cards/finish.html.twig`): the timestamp stays in the name line before ⋯ (`home_feed/_when.html.twig`
- every feed card): `FeedTimeWords::stamp()` (Twig `home_feed_stamp()`) - "now" / "12 min" / "2 h" under 24 hours
(counted up by `relative_time_controller.js`, frozen at 24 hours by `data-relative-max`), then the weekday ("Tue")
within the week, then a short date ("8 Dec", "8 Dec 2025" in another year - `ResultDateFormatter::STYLE_COMPACT`, ICU
skeletons `dMMM` / `yMMMd`), the full date and time in `title`. The solve day stays in the meta ("Finished Tue") only when
it differs from the logging day. The name line is a flex row (the float that reserved the width of "12 min ⋯" on every
post is gone): the people take the width left of "2 h ⋯" and wrap there, so a short name stays beside its avatar on the
first line at 320 px (the float pushed it under). Share left ⋯ for the footer; **Edit** (the existing edit form in the
site modal, `edit_time` with `context: puzzle-detail` - the form and its handlers untouched; the modal answer closes and
refreshes the page) is in the footer at every width - without the timestamp there, four icons and their counts take
~175 of the 212 px the text column has at 320 px.

**Result detail** (until 2026-12-24; since then the hands at the end of an attempt's line, the word "Applaud" as a button
with one attempt, Share / Edit / Photo as buttons: `docs/features/puzzle-result-detail.md` "Layout") (`puzzle_result/_body.html.twig`): every attempt that gets applause has the footer under its pills -
applause, and on the opened attempt also comments (the hook renders nothing on the detail until phase 4: there is no
thread to open), share and edit. The date stays on the attempt's first line as before (the same reason as the feed's
time). The opened attempt's ✎ is in its footer; older attempts keep their inline ✎. The separate "Share" button is gone.

**Share** (Jan, after the second look: "move the share under the 3 dots"; since 2026-12-11 an owner's ⋯ has only
"Share", the share sheet - [The share sheet](#the-share-sheet)) - in ⋯, as menu items
(`result_social/_share_menu_items.html.twig`): "Share link" for everybody (`_share_link_button.html.twig`: the system share
sheet, the apps' `share` bridge, else the link is copied) and "Story image" for the tracker of a public result (the
existing story share: the share page on the web, the bridge with the image in the apps). A feed post's ⋯ is the one in
its name line (`home_feed/_menu.html.twig`); the result detail's opened attempt gets a ⋯ at its footer's right end. The
glyph is the box with the arrow up (`bi-box-arrow-up`) on every platform, the recap's and the share page's too.

**Icons**: `_applause_icon.html.twig` (Phosphor `hands-clapping` regular + fill, both inline, the CSS swaps them on
`.is-on`) and `_comment_icon.html.twig` (`comment` of our own set since 2026-12-25), `assets/icons/phosphor/` with the MIT licence - the
16 / 256 line weighs as the Lucide puzzle piece and Bootstrap Icons. 2 px bigger than the site's 1.25 rem glyphs, the
pencil too (Jan: "slightly bigger, like 2 px" - `--post-icon`), the row 1 px further from the text above ("an extra
1 px margin top"); the 20 px between icons and the 44 px targets stay. Idle `$gray-700`, applauded `$primary`; a 280 ms
scale pop (`cubic-bezier(.2, 1.6, .4, 1)`, none under reduced motion), a `light` haptic in the apps. The hands' accessible
name is "Applaud Anna's finish" (`reactions.applaud_finish`, the names that are public to the viewer; "Applaud"
otherwise); the react answer gets it back from the POST (`label`) so the morph keeps it. The bell row's 👏 is the filled
icon.

**The phase-4 hook - comments.** `result_social/_comments_entry.html.twig` is THE comments entry of a footer; phase 4
replaces its body (count + tap) and nothing else. Its inputs: `time_id`, `url` (the feed passes the result detail; the
detail passes null), `count` (null until phase 4 reads it - hidden at 0), `in_modal`. Today: the chat bubble without a
count on a feed post (it opens the result detail), nothing on the detail. Switch `FEED_REACTIONS` on for everybody
together with phase 4 (docs/TODO.md).

**Who applauded** (`GetResultReactions::applauders()`, `ResultReactionsController`): "You" first (the word, not the
name), then the people the viewer follows (their favourites, ★ `reactions.who_followed`), then newest; avatar, name
(never cut - it wraps), flag; private players one closing line, blocked players never; guests the count only. The header
carries the number ("128 puzzlers", the unfiltered total - in the same statement as the rows). Phones: the site modal as
a sheet (web), the native sheet (apps, `REACTIONS_SHEET_ROUTES`); desktop web (fine pointer, ≥ 992 px): a popover
under the count (`reactions_who_controller.js`, `?popover=1` + `Turbo-Frame: rx-popover`, 8 rows + "See all N" = the
site modal; Escape, an outside click and a visit close it); the result detail: inline under the attempt. 50 a page with
"Show more".

**Want it, removed in two releases.** Release 1 (code): `ReactionKind::Want`, the wishlist path of
`SetResultReactionHandler`, the want fields of `ReactionCounts` / `GetResultReactions` / `SetResultReaction` / the react
controller and its Undo toast (the toast's action button went with it), `reaction_want` (17 branches of
`GetNotifications`), `want_only` and the push title `want`, the heart sync of `reactions_controller.js`, its styles and
translations; every reader asks for `kind = 'applause'`; a POST with `kind=want` is a 404. Release 2: production and
the sandbox held no want rows (production had no reactions at all), so no delete - the migration
`Version20261209211239` drops `result_reaction.puzzle_id` with its FK and index, and the entity's `puzzle`, the bulk
rewrite in `ApprovePuzzleMergeRequestHandler` and its `PuzzleMergeForeignKeyCoverageTest` entry went with it.

**Measured** (preview on the fixtures + 12 synthetic posts, 2026-12-09, after Jan's feedback): see the delivery
report's screenshots - the feed post as tall as before the footer existed plus the 24 px row (the time back in the name
line), the 20 px between every pair of icons, every target 44 px (48 dp).

### "Faster than you" only from players you follow (2026-12-10)

Measured read-only on production over 7 days (5,966 finishes) before the switch-on: a finish overtakes 7 players at the
median, 150 at p90 and 579 at p99; with the caps (10 per finish, 1 per puzzle and 3 per receiver per 24 h) that is about
18,100 bell rows a week to 3,500 people, 16 a week for the top 10 %. Jan worried about being overwhelmed, so
`GetOvertakenPlayers::byFinish()` now tells only receivers who follow the finisher: about 2,100 rows a week to 676 people
(p90 7). The overtake rule itself (`receiversOf()`, Home's "Beat your time" card) is unchanged - strangers who pass you
are still on Home. Android got its own channels `reactions`, `faster` (silent) and `comments` (sound, no heads-up);
before them these pushes fell into the manifest's default `messages` channel.

### On the profile (2026-12-10)

Superseded 2026-12-23: Recent activity's rows are the row of every list of results (`docs/features/result-row.md`) and carry the
compact control ("Everywhere" below, surface `activity`), not THE footer.

Jan, looking at a player's profile: "on player profile i would add comments and applause here too". **Recent activity**
(the profile's `RecentActivity` Live Component, `isOnProfile` only - the global Recent activity page is unchanged) gives
each row THE footer (`result_social/_recent_activity_footer.html.twig` → `_post_footer.html.twig`, the feed post's
inputs: applause + count, 💬 + count to the result detail at `?focus=comments`, no edit - the row's ⋯ has it), under the row's pills, only while `reactions_visible()`, never empty (a viewer who hid both
features gets none on somebody else's result) and only for a result that may be applauded at all: `ReactionCounts::$reactable`, read in the counts statement by `GetReactableResult::sqlReactable()` -
the gate's rule as SQL, pinned to `forViewer()` by `GetReactableResultAgreementTest` (the list cannot ask the gate per
row). The wrapper is `data-live-ignore` (a Live re-render neither undoes an applause the stream answer morphed in nor
keeps a node it added twice) and `data-row-link-ignore`; a guest's sign-in returns to the profile, never to the
component's endpoint. **Solved puzzles** (`_player_solvings.html.twig`; superseded 2026-12-11 by the compact control -
"Everywhere" below - as is "nothing on the puzzle page or the leaderboards") shows counts only: the applause and comment icons
with a number as quiet `.result-fact` items after the row's pills, only above 0, summed over the row's attempts (the
ones its result detail lists), no controls. Statements: Recent activity `result_reaction_counts()` +
`result_comment_summaries()`, Solved puzzles `result_applause_totals()` (`GetResultReactions::applauseTotals()`,
reactable results only) + `result_comment_totals()` (`GetResultComments::shownTotals()`) - one each per list and no id
cap ("Show more" grows the list by 50): the profile costs + 4 with both flags on (guest 14 → 18, signed-in other 19 →
23), + 1 for a viewer who hid both, + 0 with the flags off (the markup byte-identical). Nothing on the puzzle page or the
leaderboards. Guards: `ProfileSocialTest` (per viewer kind, opt-outs, flags off, Live re-render and "Show more", no
player id in the new markup, the budget), `BlocklistCanaryTest` / `PrivateProfileCanaryTest` (the profile counts).

### Everywhere (2026-12-11)

Jan, looking at a busy feed card ("Charlène finished 40 puzzles", rows of relax solves that show nothing - the
counts-only group hid at 0, so nobody could applaud a grouped finish from the feed): "I would do it everywhere i think,
lets try it", and on another player's Solved puzzles: "on player profile neither solved puzzle i still cant see it
there". No switch of its own ("you do not need to add the switch, do it for everyone"): it follows `reactions_shown()` /
`comments_shown()` (the live `FEED_REACTIONS` / `FEED_COMMENTS` flags and the viewer's opt-outs) and the gate.

- **The compact control** `result_social/_compact_social.html.twig`: applause + count and 💬 + count on one quiet line
  after a list row's pills - THE footer's own parts, unchanged (`_reactions.html.twig` keeps its `rx-<time>.rx-sheet`
  classes, so the react answer morphs every copy on the page; `_comments_entry.html.twig` keeps `rc-entry-n-` /
  `rc-entry-unread-` and the "N new" pill), only smaller by the wrapper `.social-compact` (`_result-social.scss`: icons
  1 rem, numbers .75 rem grey, applauded = the primary fill; 44 px / 48 dp targets from padding hanging around the 16 px
  line - the hands' extra padding hangs left so the icon starts on the wrapper's edge). The rules are the footer's: a
  signed-in viewer on somebody else's result gets the toggle and the bubble at 0 too; a guest each only above 0 (the
  hands sign in, the count opens who applauded); the viewer's own result counts only, nothing at 0; nothing for a result
  `ReactionCounts::$reactable` refuses (needs verification, unfinished, relay, tracker-less, secret puzzle) and nothing on
  a masked row - the partial takes the row's `people` and derives own, the hands' label ("Applaud Anna's finish" - names
  shown to the viewer only) and masked (nobody of them shown). The wrapper has `data-row-link-ignore`
  and the id `sc-<surface>-<time>`, the element inside it `data-live-ignore` - on the wrapper itself Live would never
  remove it, and a row that shows another attempt kept both controls (2026-12-24); every caller passes
  the page as the guest's return address (never a component's or a fragment's endpoint). Carries the time id only.
- **Data**: `result_social_for(timeIds)` (`ResultSocialTwigExtension::listSocial()`) = `GetResultReactions::countsFor()`
  + `GetResultComments::summariesFor(…, max: null)` - one statement each per list, no id cap (the counts endpoint keeps
  `MAX_IDS`); none while neither applause nor comments are shown to the viewer, the comments one only while comments
  are. `applauseTotals()` / `shownTotals()`, `result_applause_totals()` / `result_comment_totals()` and
  `_count_group.html.twig` are gone.
- **Surfaces**: the feed's group rows (puzzle group, busy, more; inline from `_cards.html.twig`, a lazily opened group
  from `group_frame.html.twig`); the puzzle page's leaderboard and "Solved in relax mode" (`PuzzleTimes::getSocialTimeIds()`
  = the rows on screen, one read per render for both tables); the Times boards on Records (`LadderTable`) and each
  "Show more" / gap answer (`LadderRowsController`'s stream); the profile's Solved puzzles (`PlayerSolvedPuzzles`, Solo /
  Pair / Team, "Show more"); Recent activity, the page and the profile's
  (since 2026-12-23, before that THE footer; return = `/recent-activity` or the profile). Skipped: the MSP Rating and XP / AP / Karma
  boards (their rows are players, not results) and the result detail (has the full footer).
- **One result per row, its own counts** (never summed): a "×N" feed row carries the control of its best time, a Solved
  puzzles row the one of the result it opens (its first attempt) - the react answer and the refresh hooks write that one
  result's numbers, so a sum would jump after a tap. Applause or comments on a row's other attempts show on the result
  detail, no longer on the row.
- **Statements** (both flags on): puzzle page + 2 when it has results (guest 13 → 15, player 21 → 23, member 23 → 25;
  a puzzle without results + 0), a Times board + 2 and each added-rows answer + 2, the Recent activity page + 2, a lazily
  opened group + 2, Solved puzzles + 2 as before (the profile still + 4); + 0 with the flags off (no control in the
  markup). Guards: `PuzzleDetailQueryBudgetTest`, `ListSocialQueryBudgetTest`, `ProfileSocialTest`,
  `HomeFeedGroupSocialTest`, `PuzzleTimesSocialTest` (a tab switch keeps every control on its row), the canaries
  (`BlocklistCanaryTest` page and added-rows cases with the flags on, `PrivateProfileCanaryTest`
  `testTheListControlsNameHerForTheFriendOnly`, `TrackerlessTimeCanaryTest`, `HomeFeedCanaryTest`).

### Applauded by (2026-12-12)

A social-proof line under each result detail attempt's footer that has applause: **"Applauded by Anna and Petr"**,
**"Applauded by Anna, Petr and 3 others"**, **"Applauded by you, Anna and 2 others"**. It is the start of "who applauded"
written out as a sentence, and a tap on it opens that list inline under the attempt (the count's own frame
`rx-who-<time>`, so it works the same on every platform).

- **Who is named**: at most two people, in the list's order (`GetResultReactions::applauders()`). The viewer comes first
  as "you" (when they applauded) and takes one of the two slots, then the people they follow, then the newest. Names go
  through `player_display_name()`, so a player with no name shows as `#CODE`.
- **The list's rules, the same fragments** (`ApplaudedBy`, folded into `countsFor(..., withNames: true)` with
  `sqlFollowed()` shared with the list):
  - players the viewer blocks are neither named nor counted. Blocks count **one way**, as in the list: the brief asked
    for both ways, but a player who blocked the viewer is still named in the list. Leaving them out of the line alone
    would let the blocked side work out the block, and player-blocklist.md says the blocked side must never be able to
    tell;
  - private players hidden from the viewer are counted in "others" and never named (`PrivateProfileAccess`, the allow
    list reveals them);
  - so named + "others" = the list's rows + its "and N private puzzlers" line. Because blocked players are left out,
    the sentence can be smaller than the count next to the hands;
  - guests see the public names, as in the list since 2026-12-11;
  - the viewer's "Hide applause" hides the line along with the rest of applause;
  - applauders who opted out are named, as in the list (an opt-out only hides the feature from that player).
- **Shown only when somebody other than the viewer can be named.** "Applauded by you" on its own would only repeat the
  filled hands. With this rule the viewer's own tap never makes the line appear or disappear: it only adds or removes
  "you" inside the line, so the layout never jumps. The wrapper `.rx-by-<time>` (`data-rx-by`, time id only) is always
  rendered while the attempt shows applause, and is `display: none` while empty.
- **Live**: the react POST sends `by=1` only when the page has the line (`reactions_controller.js`). Its answer then
  morphs `.rx-by-<time>` with the same statement (feed cards and lists send nothing and pay nothing). The counts refresh
  (`result_social_counts?by=1`: Back, bfcache, the apps' shown-again) returns the line's markup, which replaces the
  wrapper's content in place.
- **Look** (`_result-social.scss` `.rx-by*`): a single line of muted `.8125rem` text on the text's edge. The names part
  ends in "…" (`min-width: 0`). The words around the names ("Applauded by", "and 3 others") never shrink, so the count
  always stays readable. No `|raw`: the sentence is split around a marker and every part is printed escaped. The line
  sits 10 px under the footer, below the footer's hanging 44 px targets. Its own target grows downwards through padding
  that hangs into the space after it: 32 px, or 40 dp on Android. Plain text and no avatars, because the attempt has no
  avatar stack to match. Hover underlines the names (hover-only build step); reduced motion needs nothing because
  nothing moves.
- **Translations**: `reactions.applauded_by.*` in 6 locales (`names`, `with_others`, `pair`, `separator`, `name`,
  `you`), written so that names stay in the nominative and nothing has to agree with "you". Czech uses "Potlesk: ty,
  Anna a 2 další"; German uses "Applaus von dir, …"; Japanese puts さん after each name but never after あなた. The
  catalogue's pipe plurals are used: the project has no `+intl-icu` catalogues, so the brief's ICU plurals were not
  used. Czech uses explicit intervals (`[0,1]|[2,4]|[5,Inf[`, a form for every count - `PluralMessagesTest`): Symfony strips a leading "Word:" from a bare plural form
  as its label, so "Potlesk: …" lost its first word (`ApplaudedByPluralsTest` pins the words before the names).
- **Statements**: + 0. Two LATERALs ride on the detail's counts statement (`ResultSocialQueryBudgetTest::testApplaudedByCostsNoStatement`:
  guest modal 4, signed-in modal 8, the same number as for the same viewer with applause hidden; the react POST
  unchanged at 21).
- **Guards**: `ApplaudedByTest` covers order, followed first, "you" first, one name and many, private counted,
  only-private gives no line, blocks one way, guest, both opt-outs, escaping and `#CODE`, and all 6 locales.
  `ApplaudedByPluralsTest` checks the marker and the plurals. The canaries are
  `BlocklistCanaryTest::testApplaudedByNeverNamesNorCountsABlockedPlayer` and
  `PrivateProfileCanaryTest::testApplaudedByNamesHerToHerFriendOnly`; both check the page, the react answer and the
  counts markup, and look for name, id and code.
- **Not checked in a browser**: a worktree has no preview server. The 320 / 390 px fit rests on the CSS structure (one
  line, the names part shrinks first) and on the per-locale text test, not on screenshots.
