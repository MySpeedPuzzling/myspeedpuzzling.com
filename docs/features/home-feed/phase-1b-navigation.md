# Phase 1b - Web navigation on the apps' places (Home · Puzzles · Add · Community · Me)

Part of the Home feed + Community project ([README](README.md)). Worktree `.claude/worktrees/web-nav`, branch
`web-nav-home-community` (cut from `origin/home-feed-p1-community`, PR #680 - rebase onto `main` once #680 is merged),
test databases `sp_nav1_test*`, preview on port 18092.

Status: **planned 2026-12-08, waiting for review** (business + design) and for the open questions at the end.

- Navigation proposal, round 2 (the design Jan picked from, with mockups and the 108-cell matrix):
  https://claude.ai/artifact/82qAb8RbGz9P89Q8wsW9d9 (source in the session scratchpad `web-nav/`, may be gone).
- Jan's picks of 2026-12-08 are binding and are not reopened here. Where the proposal page and the picks differ,
  **the picks win** - see "Where the proposal is overruled".
- Prior evidence: the October navigation rework (`docs/features/navigation/`, branch `origin/navigation-rework`, never
  merged). Jan did not like its result (a docked desktop sidebar, a complex phone design): its data may be reused,
  **its design is not**. This phase stays small and familiar: the apps' five places, the apps' words, fewer layers.

## Goal

The website gets the navigation of the apps:

1. **Desktop (≥ 992 px)**: one top bar `Home | Puzzles · Marketplace | Community · Leaderboards · Events`, then
   search, + Add, Stopwatch (signed in), Send feedback (speech bubble), Messages, Notifications, avatar. The utility row
   above stays (Membership + Trial badge, Feature requests, FAQ, language, the moderators' key) without its feedback
   text link. The avatar opens a **two-column panel** (variant C) with exactly the items, groups, names and order of
   the You page.
2. **Phone and tablet web (< 992 px)**: the apps' bottom tab bar `Home · Puzzles · Add · Community · Me`, a slim top bar
   (logo, search, feedback, Messages, Notifications, ☰ - guests: logo, search, feedback, Sign in, ☰), the ☰ opens the
   same site menu as the apps' ☰ sheet, Me opens the You page.
3. **The apps**: their You page gets the four group headings; their ☰ sheet puts the main tiles first; "Hub" becomes
   "Home" everywhere; Spanish says "Puzzles". **Nothing of the web navigation reaches an app screen** (`is_web()` only).

Done when:
1. Every cell of the matrix (6 locales × 9 widths × signed in / guest) passes on the real implementation, with
   screenshots in `scratchpad/home-feed/phase-1b/matrix/` (section "Verification").
2. The apps render no web tab bar and no new web header (tests for iOS and Android user agents, old and new shells).
3. The add-result form works with the tab bar at phone width, the keyboard open (a text field focused) included.
4. The desktop panel, the web You page and the apps' You page render one shared list, and parity tests prove the same
   items, groups and order.
5. Hub → Home in every label in 6 locales, URLs unchanged; every new string in all 6 locales.
6. Jan's phone-test checklist is in the PR body; he tests on a real iPhone (Safari) and Android (Chrome) over the LAN
   before merge.

Out of scope: the feed (Phase 2), any Swift/Kotlin change beyond the Spanish tab string (which ships with the next
batched app build - **no build is triggered**), item order and naming polish (Jan tunes later), a desktop sidebar, a
mega menu, dark mode.

## Where the proposal is overruled (Jan's picks of 2026-12-08 win)

| Proposal page says | Decided |
|---|---|
| The bottom bar ships with a kill switch `PHONE_TAB_BAR` (off = no bar, the five places as the ☰ sheet's first row) | **No kill switch, no fallback layout** ("risk and reward"). No flag in `feature_flags.md`; rollback = revert the PR |
| Avatar menu: recommended **A** (a short menu with 4 shortcuts + "Everything about you" → You page) | **C**: a two-column panel with every item. No "short mode", no shortcuts, no "Everything about you" key, no `nav_click` shortcut experiment |
| C's account links "shrink to small text in a footer line" | The **Account group is a proper group** (heading + items like the others), not a footer line |
| C "would need a different layout on phones, so the platforms no longer match" | Accepted on purpose: different layout, **the same items** ("people get familiar"), from one shared list |

## Per platform

The guideline behind each choice in brackets. Every new control keeps a ≥ 44 px hit area (Apple HIG; Material's
48 dp on Android web is met by the tab bar's 56 px slots).

### Web, desktop (≥ 992 px) - variant 1

- **One bar, one surface** [familiar website pattern; Jan: "desktop needs its own top navbar, no sidebar"]: logo (→ Home),
  the places as plain links in three groups separated by a thin divider - `Home` | `Puzzles · Marketplace` |
  `Community · Leaderboards · Events` - then the tools right-aligned: search, `+ Add` (coral button), Stopwatch icon
  (signed in only; the page needs sign-in), Send feedback (speech bubble `bi-chat-left-text`), Messages (envelope,
  unread badge), Notifications (bell + dropdown, unchanged), avatar (XP ring, unchanged). Guests: search, `+ Add`,
  feedback, `Sign in` + `Register` (≥ 1200 px; only `Sign in` below). **The guest bell showing "0" is removed** (it
  needs sign-in).
- **Width rules** (measured in the proposal's matrix; this phase re-measures on the real page):
  - **≥ 1400**: icons above/next to the place labels, the search **field** (`/` shortcut hint).
  - **1200-1399**: no place icons, search as an icon button.
  - **992-1199**: the header spans the full width (`container-fluid`), a 32 px logo, tighter padding, the avatar without
    its caret, guests get one `Sign in` button.
- **Active place = coral** like the apps (text `$primary`-shaded for 4.5:1 on white, a 2 px underline); **hover = a
  quieter grey background pill** (`$gray-100`), never coral, so hover never reads as active. Active place comes from
  one route → place map (below).
- **Labels**: the apps' words (`menu.hub` → "Home", `menu.puzzles_overview` → "Puzzles", `marketplace.title` instead of
  the hard-coded English "Marketplace", `menu.community`). **German bar label "Events"** via a new short key
  `menu.events_short` (de "Events", every other locale = its `menu.events` value); page titles keep "Veranstaltungen".
- **Utility row** (unchanged otherwise): Membership (+ Trial badge), Feature requests, FAQ (moved here from the bar,
  where it had a place), language, the moderators' key with queue counts. The feedback text link leaves it.
- **Send feedback icon**: native `title` tooltip + `aria-label` "Send feedback" (Bootstrap's tooltip plugin is excluded
  from the build - `app.scss` - and stays excluded). A **one-time hint** "Send feedback moved here" (a small popover-like
  bubble under the icon, our own markup + CSS, dismiss ×) for two weeks after the deploy: shown once per browser
  (`localStorage`, every access in try/catch; when storage is unavailable the hint is not shown at all, so it can
  never nag on every page), date window from a constant `FeedbackMovedHint::UNTIL` (set to deploy + 14 days at merge;
  removed in a follow-up listed in `docs/TODO.md` - open question 3). Same hint at phone width under the top bar's icon.
- **Avatar panel = variant C** [same items as the phones so people learn one list - Jan]: a ~560 px panel
  (`dropdown-menu-end`), header card (avatar with XP ring, name, `#CODE`, Member pill → own profile), then two columns:
  left **Your puzzling**; right **Your puzzles** and **Your data**; below them, full width, **Account** as a normal
  group (heading + items in a row/grid, same type size as the others), Log out last (danger style). Fits a 768 px tall
  screen (check in the matrix; the panel gets `max-height: calc(100dvh - var(--header-height) - 1rem)` + scroll as the
  safety net).
- **No ☰ and no tab bar** on desktop. Leaderboards, Events, Marketplace stay plain crawlable links in the bar at every
  desktop width (guests included).

### Web, phone and tablet (< 992 px) - variant A

- **Tablets (576-991 px) get the phone layout** [touch devices; the desktop bar needs 992 px in every locale]; the tab
  bar's five items are capped at 600 px and centred, the top bar spans the width.
- **Top bar** (one row, the existing sticky header slimmed): logo (→ Home), then right-aligned search icon, Send
  feedback icon, Messages, Notifications, ☰. Guests: logo, search, feedback, `Sign in` (text button), ☰. The utility
  row is hidden < 992 px: Membership → Me → Account, Feature requests + FAQ → ☰ Learn, language → ☰ Language, the
  moderators' key → ☰ Moderation/Admin tiles, with **a coral dot on ☰** while any queue holds items.
- **Bottom tab bar** [the apps' structure; iOS HIG tab bars / Material 3 navigation bar]: Home · Puzzles · Add ·
  Community · Me with the apps' glyphs (Phosphor house/users/user-circle, Lucide puzzle, the coral Add disc, the
  player's picture with a coral ring when Me is active; guests: user-circle) and the apps' labels
  (`native_app.titles.*` - the same keys as the shells' labels, so the words can never drift). Selected = the apps'
  colours (glyph `#E5484D`, label `#C22B2F` on a soft coral lozenge); idle `#4B566B`. Labels at 10-11 px; at 320 px
  French "Communauté" gets label-sized slots instead of equal fifths (measured in the proposal).
  - Home → `hub` (guests `homepage`); Puzzles → `puzzles`; Add → `puzzle_add`; Community → `players`; Me → the web
    You page (guests → `login` with `return` to the You page).
  - It is an `<nav aria-label>` with `aria-current="page"` on the active item; links, not buttons.
- **Behaviour per browser** (the iOS Safari "first tap swallowed" bug: while Safari's toolbar is folded, a tap in the
  bottom strip only unfolds the toolbar, and a fixed bar lags Safari's animation; our bar is on screen only while
  Safari's toolbar is expanded):

  | Browser | Bar | How it decides |
  |---|---|---|
  | iOS Safari (tab) | shown at load, near the top (< 1 bar height scrolled), at the end of the page, and after a scroll **up** once the toolbar is expanded; hidden on a scroll **down** | `translateY(100%)` + `visibility: hidden` (after the transition) - compositor only, no layout; visibility keeps Safari 26 from tinting its toolbar from a hidden bar. Scroll direction from `scroll` events (passive, rAF-throttled, a 12 px hysteresis); "toolbar expanded" = `window.innerHeight` (or `visualViewport.height`) back at its smaller value |
  | iOS Chrome/Firefox/in-app browsers (all WebKit) | same rule as Safari | same code (they fold their toolbars the same way) |
  | Android Chrome | permanent (Chrome's toolbar scrolls off the top, the bottom is free) | `bottom: 0` + `padding-bottom: env(safe-area-max-inset-bottom, env(safe-area-inset-bottom, 0px))` - Chrome's documented edge-to-edge pattern for bottom bars (no resize jank when the gesture bar changes); verify the exact form against the Chrome doc during the build |
  | Samsung Internet / Firefox Android | permanent | same CSS as Chrome; safe-area fallback |
  | Standalone PWA (iOS and Android) | **permanent** (no browser toolbar) | `@media (display-mode: standalone)` turns the scroll-hide off; safe-area inset padding |
  | Narrow desktop window (< 992 px, mouse) | permanent | the scroll-hide runs only for `(hover: none) and (pointer: coarse)` on WebKit-iOS |

  **No padding band** under a hidden bar, **no inner scroll container** (the document scrolls). The page's last content
  (the footer) gets bottom padding = the bar's height so nothing sits under the bar at the end of the page - page
  content, never a band on the bar.
- **Keyboard** [no bar floating above the keyboard - iOS and Android alike]: the bar hides while a text field is focused,
  in CSS: `body:has(:is(input:not([type=checkbox],[type=radio],[type=range],[type=button],[type=submit],[type=reset],[type=file]),textarea,select,[contenteditable=true]):focus)`
  → hidden (`:has` - Safari 15.4+, Chrome 105+; older browsers keep the bar, harmless). No JS, no blip.
- **`--tab-bar-height`**: a custom property on `<html>`: the bar's height + its safe-area inset while the bar is **shown**,
  **0 while it is hidden** (scroll-hide, keyboard, excluded route, desktop). Every bottom-anchored element adds it to
  its `bottom` with a short transition matching the bar's, so it rides down with the bar instead of leaving a gap.
  Static fallback in critical CSS (`0px` on ≥ 992, the bar's height below) so nothing jumps before JS.
- **Elements lifted above the bar** (inventory from the code; each gets `bottom: calc(<today's value> + var(--tab-bar-height, 0px))`):

  | Element | Where |
  |---|---|
  | Comparison launcher | `_comparison-entry.scss` (`.comparison-launcher`, its spacer) |
  | Collection selection bar | `_collection-selection.scss` (`.collection-selection-bar`) |
  | Multiscan action bar + sheet | `_multiscan.scss` (`.multiscan-action-bar`, the unknown-list sheet) |
  | Toasts on phones | `app.scss` `.toast-container` (`bottom: 15px` < 768) |
  | Gallery selection bar (sticky) | `_galleries.scss` `.gallery-select-bar` |
  | Membership sticky CTA (sticky) | `_membership.scss` `.membership-sticky` |
  | Chat composer | `_conversation-page.scss` `.conversation-composer` (lifted, as decided; the bar hides while its field has focus, so typing gets the full height) |
  | Data import bars (inline styles) | `templates/data_import/add_list.html.twig` (`import-add-list-bar`), `_answer_said.html.twig` |
  | XP recap sheet | `_xp-recap.scss` `.recap-sheet` |
  | Player card sheet (phones) | `players/_card.scss` `.is-sheet` |
  | Events filter sheet | `_events-page.scss` `.ev-sheet-panel` |
  | Puzzle filter sheet | `_puzzle-search.scss` (`--puzzle-filters-keyboard`) |
  | Seating, participants sheet, analytics studio, compete, displays | own full-screen tools - excluded routes, no lift needed (checked in the build) |

  Bottom **sheets and modals** (Bootstrap modals, the site-search overlay, the dynamic modal) sit above the bar
  (z-index ≥ 1050 > the bar's 1030) and are not lifted; while one is open the bar is covered, as in the apps.
  The proposal also named a **cookie banner** and a **stopwatch pill**: the code has **neither** today (grep:
  no cookie banner in `base.html.twig`, no running-stopwatch indicator outside the stopwatch pages) - open question 5.
- **Excluded routes** (no tab bar; full-screen tools and sign-in): one mechanism - a page variable
  `{% set hide_tab_bar = true %}` at the template's top (like `hide_comparison_launcher`), plus pages that empty
  `block header` lose it automatically because the bar renders inside that block. Set in: `stopwatch.html.twig`
  (route `stopwatch`, the running clock), `_auth_layout.html.twig` (all sign-in/up/reset pages). Not excluded:
  `finish_stopwatch` is `PuzzleAddController`'s add-result form (bar shown, Add active, hidden while a field has
  focus like on `puzzle_add`). Already without the header:
  `compete/*`, `online_rounds/watch*`, `participants_sheet/page`, `round_stopwatch`; own layouts: displays/overlays
  (`competition_display`), judge/live entry (`live_results/_layout`), analytics studio, print pages. A test lists them
  (`WebTabBarTest::EXCLUDED`).
- **☰ = the site menu sheet** [the apps' ☰; one list for both]: a `<dialog>` opened with `showModal()` (native focus
  trap, Esc, `::backdrop`; Android's Back closes it via a `popstate` guard), full height under the top bar on phones,
  a 420 px right panel on tablets, containing the **same partials as the apps' ☰ sheet**: main tiles (Events,
  Leaderboards, Marketplace, Stopwatch, Scanning, Compare, Partner finder, Latest times, All achievements, Puzzle
  artists, Brands, Improve puzzles, WJPC; What next? for guests), Moderation + Admin tiles for those who have them,
  Learn chips (Getting started, How progress works, Guides, FAQ, Difficulty & rating, Feature requests, For organizers,
  For artists, For developers; Import guide for guests), Language (links to **the current page** in each locale, the
  web switcher's `routeParams*`), help/legal links (Send feedback, Help and support, Privacy, Terms, Data deletion,
  Delete account for signed-in, Instagram, GitHub). The dialog's markup is **server-rendered in every phone page** (SEO
  point 7: crawlable links, not a lazy frame); the dialog is closed (`display: none` until opened), so it costs HTML
  bytes, not paint. Moderation counts reuse the header's one `admin_queue_counts()` result (no second statement).
- **Me = the You page** (point 3 below). The tab bar's Me item is the player's picture (as the apps).
- **Guests and SEO**: Leaderboards, Events, Marketplace are in the ☰ dialog's server-rendered markup and the footer on
  phones; on desktop in the bar. No crawlable link becomes footer-only (`SiteNavigationLinksTest`).

### iOS app (Hotwire Native, `top-bar` shells and older)

- **No web tab bar, no new web header** - rendered only behind `is_web()` [the shells own the native UITabBar/
  Liquid Glass bar; a second bar would be a web page in a wrapper]. Older shells without `button` keep **today's slim
  header** byte-for-byte (moved into its own partial `native/_legacy_header.html.twig`, `NativeWebChromeTest`).
- **You page** (`native_you`, `top-bar` shells): the four group headings become visible (Your puzzling · Your puzzles
  · Your data · Account) [HIG grouped lists: short labelled sections read faster than one block of 14 tiles]; the items
  come from the shared list; the Getting started + How progress works chips **leave** the You page for the ☰ Learn
  chips; Membership sits in Account under the apps' D5 rules (status page for a member, store paywall only when the
  binary sells - `sells_membership()`); Log out stays the page's own button. Server-only change, reaches the store
  builds by deploy.
- **☰ sheet** (`native_menu`): the main tiles first, the "Explore" heading **visually hidden** (kept for VoiceOver),
  then Moderation and Admin, then Learn (+ Getting started, How progress works for signed-in players), Language,
  help/legal, version. Guests keep the sign-in card on top (a framed card separates itself).
- **`/more` of older builds** (`native_more`, no `top-bar`): the main list first, **above** the player card and "Your
  account" ("the site first, then you").
- **Spanish tab label** `Puzles` → `Puzzles` in `ios/MySpeedPuzzling/es.lproj/Localizable.strings` (ships with the next
  batched build; no build triggered here) and `native_app.titles.puzzles` (server, at once - the bar title says
  "Puzzles" while the tab label of today's binaries still says "Puzles" until that build; accepted, open question 8).

### Android app (Material 3 shell)

- Same as iOS: no web tab bar or header (`is_web()`), You page with four group headings [M3 lists with subheaders],
  ☰ sheet order as above, `/more` main list first, Spanish `tab_puzzles` → "Puzzles" in
  `android/app/src/main/res/values-es/strings.xml` (next batched build).
- System Back keeps closing overlays first (`native-overlay`) - nothing changes there.

## The shared account list (point 4)

Today `_account_menu_items.html.twig` renders the web dropdown **byte-for-byte as it was before 2026-12-04** through
whitespace-reproducing macro flags (`nested`, `spacer`, `rel_first`, …) so the web HTML did not change. This phase
changes the web on purpose, so **that byte rule retires** (the rule text in `.claude/rules/features/mobile-apps.md`
and the macro docblock are rewritten in the same change).

- **One source: `_account_menu_items.html.twig`** (as decided): every item call gains `group` (`puzzling`, `puzzles`,
  `data`, `account`), the list is reordered into the four groups, and each renderer draws one group at a time
  (`account_menu_group: 'puzzling'` …) in its own mode: `panel` (desktop C), `tiles` (the web and the apps' You page),
  `dropdown` (the older shells' header, below). The conditions stay where they are today (`insights_visible()`,
  `xp_system_visible()`, achievement/XP opt-outs, `viewer_unlisted.hasAny`, `is_web()`, membership /
  `sells_membership()` for the apps). The whitespace-reproducing flags (`nested`, `spacer`, `rel_first`, …) go - the
  web dropdown they preserved is replaced by the panel. (A PHP list instead of the partial is open question 7 - not
  assumed here.)
- **Groups and order** (the proposal's table; order and names tuned later by Jan):

  | Group (new keys) | Items |
  |---|---|
  | Your puzzling `account_menu.groups.puzzling` | Statistics, Insights*, Activity calendar, My achievements*, My XP history*, Favorite puzzlers, Pairs & teams |
  | Your puzzles `account_menu.groups.puzzles` | Puzzle library, My galleries, What next?, Unlisted puzzles* |
  | Your data `account_menu.groups.data` | My data, Import a spreadsheet, Export data |
  | Account `account_menu.groups.account` | Edit profile, Membership (web: always, with the Trial badge; apps: D5 rules), Referral Program (web only), Log out (web You page + desktop panel; the apps' You page keeps its own button) |
  | moves out | Getting started, How progress works → ☰ Learn chips (web ☰ + apps' ☰) and the desktop footer (already there) |

  `*` only when the feature is visible to the player (flags, opt-outs, as today). "My profile" is the card on top of
  the panel and the You page (web), the player row (apps).
- **Renderers of the one list**: `_account_menu_panel.html.twig` (desktop C), `you.html.twig` (tiles by group, shared
  by the web You page and `native_you`). **Older shells without `button`** keep today's slim header **unchanged**
  (decided: "App items in the collapse (older builds): unchanged"): the header markup moves as is into
  `native/_legacy_header.html.twig`, and its avatar dropdown keeps today's flat order and bytes through a frozen copy
  of today's dropdown partial (`native/_legacy_account_dropdown.html.twig`, pinned by `NativeWebChromeTest` against a
  golden file) - the new group order applies to the panel and both You pages. `tile()` / `chip()` macros stay.
- **Web-only tiles** on the You page ("tile forms" = tile variants of the web-only items): My profile via the card,
  Referral Program, Log out (the same `logout` link as today, drawn as the page's danger-outlined Log out row like the
  apps' button - nothing about how sign-out works changes).

## The web You page (point 3)

- **Route**: new `you` (`YouController`, single action), localized paths like every web route - proposal: en `/en/me`,
  es `/es/yo`, fr `/fr/moi`, de `/de/ich`, ja `/ja/マイページ`, cs without a prefix like the other Czech routes - but
  cs `/ja` would collide with the Japanese homepage `/ja`, so cs needs another word (open question 1). Signed in:
  `you.html.twig`; guest: redirect to `login` with `return` = the You page. `noindex` (meta + `X-Robots-Tag`), disallowed
  in `public/robots.txt` like `my_profile` (`Disallow: /en/my-profile`, … - add the six You paths). Desktop: the same page (reached by URL only; the panel is the desktop's entry),
  laid out as a centred 4-column grid ≥ 992 px.
- **In the apps** the web route is never linked; if an app opens it (pasted link), it renders the same template
  (`native_you` stays the Me tab's start URL). `NativeSnapshotPolicy` classification is opt-in per route; `you` stays
  unclassified (never visited in the apps) unless the build finds a test that requires it.
- **Template**: `native/you.html.twig` moves to `you.html.twig` (shared), branching with `is_web()` only for the web-only
  tiles and Membership rules. `.native-menu*` styles are scoped under `html.native-app` in `_native-app.scss` (lines
  5-568) - the menu parts (`.native-menu`, `-me`, `-tiles`, `-tile`, `-chips`, `-chip`, `-languages`, `-links`,
  `-logout`, `-heading`) move to a new unscoped `_site-menu.scss` (same rules, the native-only bits stay), so the web You
  page and the web ☰ dialog share them; `native_menu_controller.js` (one-column fallback for long words / large text)
  runs on the web too.

## Naming (point 6)

| Key | en today → new | Notes |
|---|---|---|
| `menu.hub` | Hub → **Home** | cs Domů, de Start, es Inicio, fr Accueil, ja ホーム (= `native_app.titles.home`) |
| `homepage.hero.hub` | Go to your hub → **Go to Home** | all 6 |
| `hub.title` | Hub → **Home** | all 6 |
| `hub.meta.title` | Speed Puzzling Hub – Latest Results → **Home – Latest Speed Puzzling Results** | all 6, keep the search words ("latest results") |
| `hub.meta.description` | "Speed puzzling hub with …" → reworded without "hub", and without "player rankings, puzzle statistics" (they left Home in phase 1) | all 6 |
| `onboarding.guide.to_hub` | Go to my Hub → **Go to Home** | all 6 |
| `onboarding.guide.steps.favorites.text` | "… show up in your Hub" → **"… show up on Home"** | all 6 |
| `onboarding.guide.steps.*.where` | "Main menu → Leaderboard / Community" | reworded to the new places ("Community tab → Leaderboards" / "Community") in all 6 |
| `ladder.link_to_hub` | "Looking for most solved puzzle or most active players? We moved it to the new Hub!" | **false since phase 1** (Most solved removed, Most active on Community) → delete the key and its line in `ladder.html.twig` (open question 9) |
| `menu.puzzles_overview` | Puzzle → **Puzzles** | cs Puzzle, de Puzzles, es Puzzles, fr Puzzles, ja パズル |
| `menu.puzzle_add` | es Agregar → **Añadir** | other locales unchanged |
| `menu.events_short` (new) | Events | de **Events**, cs Eventy, es Eventos, fr Événements, ja イベント |
| `marketplace.title` | (exists) | replaces the hard-coded "Marketplace" in the bar |
| `native_app.titles.puzzles` | es Puzles → **Puzzles** | the apps' bar titles |
| `account_menu.groups.{puzzling,puzzles,data,account}` (new) | Your puzzling · Your puzzles · Your data · Account | de: Dein Puzzeln, Deine Puzzles, Deine Daten, Konto; others drafted in the build |
| `feedback_hint.moved` (new) | Send feedback moved here | + `forms.close` for the × |
| `menu.messages` (new) | Messages | the badge's `aria-label` is hard-coded English today (`messaging/_unread_badge.html.twig`) |
| `menu.menu` (new) | Menu | the ☰ button's and dialog's label |

URLs stay (`/hub`, `/es/centro`, `/ja/ハブ`, …): no redirects, as in phase 1. Spanish body text: 48 other "puzles"
(any case) in `messages.es.yml` besides the tab title, + 3 in `emails.es.yml` - open question 2.

## Files to add or change

### Add
- `src/Twig/NavigationExtension.php` (`nav_place()`).
- `src/Services/Navigation/NavigationPlace.php` - **route → place map** (enum `home|puzzles|add|community|me`), the
  single source for the desktop active link and the phone tab bar's active tab:
  - home: `hub`, `homepage`
  - puzzles: `puzzles`, `puzzle_detail`, `puzzle_result_detail`, `puzzle_brands`, `brand_*`, `pieces_*`, `artists`,
    `artist_*`, `puzzles_needing_improvement`, `puzzle_picker` (guests), `marketplace*`
  - add: `puzzle_add`, `stopwatch`, `multiscan`, `edit_time`
  - community: `players`, `players_per_country`, `player_profile` (another player), `ladder*`, `events`, `event_*`,
    `recent_activity`, `comparison`, `partner_finder`, `badges_overview`, `wjpc_hub`
  - me: `you`, `player_profile` / `player_statistics` / `activity_calendar` / … **of the viewer**, every account-list
    route, `edit_profile`, `membership`, `affiliate_dashboard` (Messages and Notifications: no place - open question 6)
  - anything else: no active place. (Desktop marks the specific link - Marketplace, Leaderboards, Events - when the
    route is theirs.) `NavigationPlaceTest` pins the table.
- `src/Controller/YouController.php` + `templates/you.html.twig` (moved from `native/you.html.twig`).
- `templates/_site_header.html.twig` (the new web header: utility row, desktop bar, phone top bar - **one** set of
  Messages/Notifications elements for all widths, CSS decides placement: `#unread-badge-container` is replaced by the
  Mercure stream by id and the notifications dropdown controller binds once, so they must not be rendered twice),
  `_account_menu_panel.html.twig`, `_web_tab_bar.html.twig`, `_site_menu_dialog.html.twig`, `_tab_icon.html.twig`
  (inline SVGs: Phosphor house/users/user-circle regular+fill, Lucide puzzle via `_puzzle_icon.html.twig`), the
  Phosphor MIT notice in `assets/icons/phosphor/` (like `assets/icons/lucide/`).
- `native/_legacy_header.html.twig` + `native/_legacy_account_dropdown.html.twig` (today's header and dropdown markup
  for shells without `button`, unchanged output).
- Partials extracted from `native/more.html.twig`: `_site_menu/_main_tiles.html.twig`, `_moderation.html.twig`,
  `_learn_chips.html.twig`, `_language.html.twig`, `_help_links.html.twig` (each takes the target: `app` | `web`).
- `assets/controllers/web_tab_bar_controller.js` (scroll-hide on iOS WebKit only, sets `--tab-bar-height`, ends at
  `turbo:before-render`; passive listeners; no layout reads in the scroll handler beyond `scrollY`/`innerHeight`),
  `site_menu_controller.js` (open/close the dialog, Back closes it, focus return), `feedback_hint_controller.js`.
- `assets/styles/_site-header.scss`, `_web-tab-bar.scss`, `_site-menu.scss` (moved `.native-menu*` parts).
- `.claude/rules/features/navigation.md` with `paths:` (base header partials, the navigation services, the tab bar and
  menu templates/controllers/styles, this doc) - `mobile-apps.md` is at 34,991 characters, at the 35,000 budget of
  `ClaudeInstructionsTest`, so nothing more goes there (and the lines about the dropdown bytes move out of it); a row
  in CLAUDE.md's "Where knowledge lives" table.
- `docs/features/navigation-web.md` (as-built design doc; the October `docs/features/navigation/` stays as history with
  a note at its top that the 2026-12 design replaced it).

### Change
- `templates/base.html.twig`: `{% block header %}` → `is_web()` ? `_site_header` + `_web_tab_bar` (unless
  `hide_tab_bar`) : today's app branches (`native/_legacy_header`, none for `button` shells/modal pages); critical
  inline CSS: the new header skeleton, the tab bar skeleton (fixed, height, hidden ≥ 992), the new `--header-height`
  fallbacks (today 101/97 px) and `--tab-bar-height`; `body` class `has-web-tab-bar` (server-side, never the JS class);
  the footer bottom padding.
- `templates/native/more.html.twig`: order (main tiles first, Explore heading `visually-hidden`, Moderation/Admin, Learn
  + the two chips for signed-in, language, help); `/more`: main list above the player card; uses the new partials.
- `templates/native/you.html.twig` → `you.html.twig` (groups, headings, no Learn chips).
- `templates/_footer.html.twig`: keep Getting started / How progress works (already there), drop nothing crawlable.
- `templates/messaging/_unread_badge.html.twig`: translated `aria-label`.
- Bottom-anchored styles of the table above; `stopwatch.html.twig`, `round_stopwatch.html.twig`, `_auth_layout.html.twig`
  (`hide_tab_bar`).
- Translations (table above), `ios/.../es.lproj/Localizable.strings`, `android/.../values-es/strings.xml`.
- `public/robots.txt` (disallow the six You paths).
- Docs: this file's "As built", `README.md` status, `docs/features/mobile-apps/native-chrome.md` ("You page", "Menu
  sheet" sections), `docs/TODO.md` (the hint's removal; the October navigation leftovers).

### Delete
- The whitespace flags and the web `dropdown` branch of `_account_menu_macros.html.twig` (the legacy copy keeps its
  own), the old web `navbar-collapse` list, the topbar feedback link, the guest bell, `ladder.link_to_hub` (+ its line), the
  Learn chips' `group: 'learn'` mechanism of the account list.

## Data rules and canary tests

No new query lists players, results, events or puzzles: the header, panel, You page, ☰ dialog and tab bar show **only
the viewer's own data** (picture, name, code, membership, unread counts) and static site links. So **no canary test
gains a surface**: every rule in `.claude/rules/queries.md` (blocked players, private players, times that need
verification, tracker-less results, series picks, drafts, custom values, shared collections and galleries, copy
photos) is about statements returning other players' or events' data, and these surfaces run none;
the unread counts stay the header's existing queries (already covered by `BlocklistCanaryTest` via the badge counts).
The rules that do apply:
- `NativeAppPurchaseCanaryTest` / D5: nothing priced or purchasable reaches an app (Membership in the apps' Account
  group = D5 rules; Referral Program web only); the web You page may show the Trial badge and link Membership.
- `#[NotInNativeApp]` routes stay unlinked in app screens (`NativeMorePageTest`).
- Masked rows carry no player id: not applicable (no other players rendered).

## Query budget

- Today's header per page: unread messages count, unread notifications count, moderators' `admin_queue_counts()`
  (one statement), the viewer's profile (already loaded). **The new header adds no statement**: the ☰ dialog and the
  utility row's key menu share one `queue_counts` variable computed once at the top of `_site_header`; the account
  panel uses the loaded profile + session-cached `viewer_unlisted`.
- `HeaderQueryBudgetTest`: counts statements for a guest, a player, a moderator, an admin on a simple page (FAQ) and
  asserts they equal today's numbers (taken before the change).
- The web You page: 0 statements beyond the layout.

## Caching

- No HTTP or app-level cache changes. Guest pages stay session-free (no `app.session` read in the header - the hint and
  the scroll state live in the browser).
- Turbo Drive: the tab bar re-renders with each page (active state changes); it is **not** `data-turbo-permanent`. A
  new page starts with the bar shown. Snapshot cache stays off on the web.
- Service worker: no `CACHE_VERSION` bump (only content-hashed `/build` assets change).
- The apps' page cache (`NativeSnapshotPolicy`) unaffected except the new `you` route classification.

## Translations (all 6 locales: en, cs, de, es, fr, ja)

New keys: `account_menu.groups.*` (4), `menu.events_short`, `menu.messages`, `menu.menu`, `feedback_hint.moved`,
(no "Everything about you" - variant C). Changed: `menu.hub`, `homepage.hero.hub`, `hub.title`, `hub.meta.*`,
`onboarding.guide.to_hub`, `onboarding.guide.steps.favorites.text`, the onboarding `where:` lines,
`menu.puzzles_overview`, es `menu.puzzle_add`, es `native_app.titles.puzzles`. Removed: `ladder.link_to_hub`.
Built and iterated in English first, then every locale before the PR (`missing-translations` skill; no locale falls
back to English). Words fixed on purpose (`.claude/rules/translations.md`) are respected.

## Tests to add or change

- **`WebTabBarTest`** (new): the bar renders on a web page with 5 items in order, labels per locale (6), the right item
  `aria-current` per route (table sample); guests' Me → login with return; **iOS and Android app user agents (with and
  without `button`, `top-bar`) render no `[data-testid="web-tab-bar"]` and no `_site_header`** (the "no second tab bar"
  guard); `EXCLUDED` routes render no bar; the add-result page renders the bar and the keyboard-hide hook.
- **`WebSiteHeaderTest`** (new): desktop place links are plain `<a href>` for guests (Home, Puzzles, Marketplace,
  Community, Leaderboards, Events); German bar says "Events"; Marketplace translated in 6 locales; no guest bell;
  feedback icon present, the utility row has no feedback link; Stopwatch only signed in; Messages/Notifications exist
  once in the DOM (no duplicate ids).
- **`SiteMenuDialogTest`** (new): the ☰ dialog's links are in the server HTML for guests (SEO), moderator/admin tiles
  only for them, the dot only with items in a queue, language links point to the current page in other locales.
- **`SiteNavigationLinksTest`** (new): every link the old web header had is in the new bar, the ☰ dialog, the You page
  or the footer - or listed with a reason (the October `NativeMorePageTest` style).
- **`YouPageTest`** (new): web 200 signed in, guest → login, `noindex`, four group headings in order, web-only items
  present on the web and absent in the apps.
- **`AccountMenuParityTest`** (rewrites `NativeAccountMenuParityTest`): desktop panel == web You page == apps' You page
  (minus documented `WEB_ONLY`: Referral, Log out tile; `APP_ONLY`: none now that Membership is in both), same
  groups, same order; `/more` of older shells == the list.
- **`NativeMorePageTest`**: order assertions (sheet: main tiles before Moderation before Admin before Learn; the
  Explore heading is `visually-hidden`; `/more`: main list before the player card; Learn has Getting started + How
  progress works for a signed-in slim sheet); `NOT_ON_THE_MORE_PAGE` updated (`you`).
- `NavigationPlaceTest`, `HeaderQueryBudgetTest`, `NativeTitlesTest` (es "Puzzles"), `NativeWebChromeTest` (legacy
  header unchanged), route-enumerating tests for `you` (`LocalizedRoutesTest`, `RobotsTxtTest`,
  `NativeSnapshotPolicyTest`, `NativeNoDeadTapsTest`, `NativeSnapshotCacheTest`, `StateChangingGetRoutesTest`,
  `NativeAppLinksTest` - the You URL must not become an app link), `PlainListMarkersTest` (header lists),
  `CssCustomPropertyPrefixTest`, `ClaudeInstructionsTest`.
- **Golden files that hold a whole page** (`tests/Controller/golden/round-results-*.html` contain the navbar) are
  re-recorded with `UPDATE_GOLDEN=1`, the diff checked to be header-only, and named in the PR.
- Existing tests that read the header (`PlayerHeaderTest`, `SiteFooterTest`, `StartFreeTrialControllerTest`,
  `ContactControllerTest`, `TimeVerificationControllerTest`, `ConversationBringToEventTest`,
  `PlayerSolvedPuzzlesPlacingTest`) are updated where they select old header markup - never weakened.
- **Add-result form with the bar** (CLAUDE memory: the form must never break): `puzzle_add` handlers untouched; a
  headless render at 390 px with the time field focused (bar hidden, nothing covering the submit button) and blurred
  (bar shown, submit reachable above it) in the matrix; the existing add-result tests stay green.

## Verification (point 8)

- Matrix on the **real implementation** (preview server, a scratch DB with fixtures): en cs de es fr ja × 320, 360,
  390, 430, 768, 992, 1024, 1280, 1440 px × signed in / guest = 108 cells (+ the You page, the ☰ dialog and the avatar
  panel per locale at 390 / 1280). Phone widths through the iframe wrapper (Chrome's minimum window width), crop with
  `sips`. A cell passes when: bar/top bar fit, every label whole, no overlap of places/tools/utility row, no horizontal
  scroll; measured by script (`getBoundingClientRect` overlaps, `scrollWidth`), screenshots + `result.json` in
  `scratchpad/home-feed/phase-1b/matrix/`. Fix until 108/108.
- **Japanese at 992 px** (11 px spare with macOS Hiragino in the proposal): note for Jan to check one Windows machine
  (Yu Gothic/Meiryo are wider); fallback "マーケット" for Marketplace in the bar (open question 4).
- App renders (iOS and Android user agents) of `/native/en/menu`, `/native/en/more`, `/native/en/you`: no web bar,
  new order, headings.

## Phone-test checklist for the PR body (point 9)

Jan tests from the worktree's preview over the LAN before merge (iPhone Safari, Android Chrome):
1. The first tap on a tab is never swallowed (scroll down, scroll up a little, tap Puzzles at once).
2. The bar slides away with Safari's folding toolbar and comes back with it; no grey band, no flicker.
3. Add-result form: tap the time field → keyboard, the bar is gone; dismiss → the bar is back; submit works.
4. Bottom sheets and selection bars (library selection, multiscan, comparison launcher, toasts) sit above the bar.
5. ☰ opens and closes (✕, backdrop, Android Back); language switch keeps the page.
6. The apps (store builds): no second tab bar anywhere; the You page shows four headings; ☰ starts with the main tiles.
7. Installed to the home screen (PWA): the bar stays put.

## Rollout and feature flag

- **No feature flag** (Jan: no kill switch, no fallback). `docs/features/feature_flags.md` gets no entry; this doc
  records the decision. Rollback = revert the merge commit.
- One draft PR from `web-nav-home-community`, based on #680's branch (merge order: #680 first, then rebase onto
  `main`). Web-visible: waits for Jan's OK. The apps get the server-side changes (You page, ☰ order, Home/Puzzles
  words) with the deploy; the Spanish tab string with the next batched app build (not triggered).
- Deploy timing: outside the busy evening hours; watch Sentry and the feedback count for two weeks (the moved feedback
  icon).

## Build order (inside the phase)

1. Groups in `_account_menu_items.html.twig` + the legacy header/dropdown copies + parity tests (red → green).
2. `NavigationPlace` + tests.
3. `.native-menu*` styles out of `html.native-app`; ☰ partials; apps' ☰ order + You page headings (server-only app
   changes, `NativeMorePageTest` order).
4. Web header partial (desktop bar + utility row + phone top bar), legacy header partial for old shells.
5. Tab bar + `--tab-bar-height` + lifted elements + exclusions + keyboard rule.
6. ☰ dialog on the web; web You page route.
7. Translations (Hub → Home, Puzzles, new keys) in 6 locales; native strings.
8. Matrix + add-form check + fixes; golden re-record; docs, rule file, CLAUDE.md row.
9. Quality gates (phpstan, cs-fix, paratest, schema:validate, cache:warmup), PR with the checklist.

## Risks

| Risk | Mitigation |
|---|---|
| iOS Safari swallows the first tap / the bar lags Safari's toolbar (the reason we avoided a bottom bar) | bar only while the toolbar is expanded; compositor-only transform; Jan's real-device test before merge; no kill switch, so a revert is the fallback |
| Safari 26's floating toolbar tints from fixed bottom content | `visibility: hidden` when hidden; solid white bar background with a hairline |
| A fixed bottom element missed in the inventory sits under the bar | the inventory above + a matrix pass over pages with bottom bars; `--tab-bar-height` is one variable to add |
| The apps get a second bar or the new header | `is_web()` only, `WebTabBarTest` app UA cases, legacy header partial unchanged |
| Duplicate ids for Messages/Notifications if desktop and phone headers are separate markup | one header, CSS placement; `WebSiteHeaderTest` checks one of each |
| Header markup change breaks tests/goldens | update with intent; goldens re-recorded and named |
| Japanese/German labels overflow at 992 px on Windows fonts | short keys; Windows check by Jan; "マーケット" fallback |
| Page weight of the server-rendered ☰ dialog on every page | ~40 links, closed `<dialog>`; measured in the PR (bytes before/after on FAQ) |
| CLS from the bar or a changed header height | critical CSS skeleton + fallbacks; Lighthouse CLS on hub/puzzle detail before/after |
| Turbo Drive and the scroll-hide state | the controller resets on `turbo:load`; a new page starts shown |

## Open questions

Everything below is outside Jan's picks of 2026-12-08; each has a recommendation the build follows unless he says
otherwise.

1. **The You page's web URL**: the apps' tab words - `/en/me`, `/de/ich`, `/es/yo`, `/fr/moi`, `/ja/マイページ` - and
   for Czech (no prefix, and `/ja` is the Japanese homepage) e.g. `/muj-prehled`; or `/en/you` everywhere like
   `native_you`? Recommendation: the tab words, Czech `/muj-prehled`.
2. **Spanish "Puzzles" everywhere**: besides the nav and the native titles there are 48 more "puzles" in
   `messages.es.yml` and 3 in `emails.es.yml` (brand pages' titles, `puzzles_shown`, …). Change all of them now
   (one wording across the site; the brand titles are SEO titles - no URL changes)? Recommendation: yes, all.
3. **Feedback hint window**: a server date constant (deploy + 14 days) that stops showing it, removed by a follow-up
   (`docs/TODO.md`)? Recommendation: yes.
4. **Japanese Marketplace label**: the short "マーケット" in the bar from the start, or only if Jan's Windows check shows
   an overflow at 992 px? Recommendation: wait for the check (the full word is clearer).
5. **Cookie banner and stopwatch pill**: the task lists both among the lifted elements, but the code has neither (no
   cookie banner, no running-stopwatch indicator outside the stopwatch pages). Nothing to do in this phase, or is a
   running-stopwatch pill wanted (a new feature)? Recommendation: nothing to do.
6. **Active place for pages outside the five** (event detail, marketplace, a puzzle page, Messages, Notifications):
   the map under "Files to add" follows the proposal's "Where each thing lives" (marketplace → Puzzles; events and
   leaderboards → Community; Messages and Notifications → none; the viewer's own profile pages → Me, another player's
   → Community). OK?
7. **The shared list's form**: keep `_account_menu_items.html.twig` as the one source with a group per item (the
   plan, as decided), or move the list into a PHP service (`AccountMenu` + value objects, a Twig function) that the
   panel and both You pages loop over? The PHP list makes the parity tests trivial and drops the macro tricks, but it
   is a bigger change than decided. Recommendation: the partial (as decided).
8. **Apps' Spanish title vs tab label**: `native_app.titles.puzzles` changes at deploy (bar title "Puzzles"), today's
   binaries keep the tab label "Puzles" until the next batched build. Accept the short mismatch? Recommendation: yes.
9. **`ladder.link_to_hub`** ("Looking for most solved puzzle or most active players? We moved it to the new Hub!") is
   false since phase 1. Delete it (recommended), or point it at Community?
10. **Preview on the LAN**: Jan's phone test needs the preview bound to the Mac's LAN address
    (`-p 0.0.0.0:18092:8000`, reachable by anyone on that network during the test) over plain http, where the service
    worker and "Add to Home Screen" as a standalone app do not work - checklist item 7 (PWA) can only be checked after
    the deploy or through an https tunnel. OK?
11. **The desktop panel's card**: link to the public profile (as today's "My profile", recommended) or to the web You
    page? The You page then has no desktop link of its own (reached by URL, and on phones by Me).
