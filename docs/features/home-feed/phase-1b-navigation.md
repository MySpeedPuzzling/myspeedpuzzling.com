# Phase 1b - Web navigation on the apps' places (Home · Puzzles · Add · Community · Me)

Part of the Home feed + Community project ([README](README.md)). Worktree `.claude/worktrees/web-nav`, branch
`web-nav-home-community` (cut from `origin/home-feed-p1-community`, PR #680 - rebase onto `main` once #680 is merged),
test databases `sp_nav1_test*`, preview on port 18092.

Status: **built 2026-12-09** (draft PR, waiting for Jan's phone test - "As built" at the end); planned 2026-12-08, reviewed (business + design) and decided 2026-12-09 - every open question is answered
in "Decisions" at the end; the few that touch money are built with the safe default and listed for Jan there.
No migration, no schema change, no backfill: this phase changes translations, templates, styles, JS controllers and
adds two routes (the web You page) - nothing to order around a deploy.

- Navigation proposal, round 2 (the design Jan picked from, with mockups and the 108-cell matrix):
  https://claude.ai/artifact/82qAb8RbGz9P89Q8wsW9d9 (source in the session scratchpad `web-nav/`, may be gone).
- Jan's picks of 2026-12-08 are binding and are not reopened here. Where the proposal page and the picks differ,
  **the picks win** - see "Where the proposal is overruled".
- Prior evidence: the October navigation rework (`docs/features/navigation/`, branch `origin/navigation-rework`, never
  merged). Jan did not like its result (a docked desktop sidebar, a complex phone design): its data may be reused,
  **its design is not**. This phase stays small and familiar: the apps' five places, the apps' words, fewer layers.


> **Changed 2026-12-09 after Jan's test on real phones:** the bar is always on screen in every browser. Hiding it
> together with Safari's folded toolbar (the `tab-bar-hidden` class, the viewport measuring and the scroll-direction
> fallback described below) jumped and, after a few scrolls, lost the bar, so it was removed. The bar only steps aside
> while a keyboard is open. **Never tie the bar to Safari's toolbar again.** The sections below keep the original
> reasoning for the record.
>
> **Changed again 2026-12-09 - the inner scroller (LinkedIn's mobile web, Jan's pick after comparing sites on his
> iPhone):** a fixed bar on a normally scrolling page still moved with Safari's folding toolbar, and the first tap after
> a scroll was swallowed by Safari. On phone web (< 992 px, `is_web()`, every page with the bar except the chat) the
> **document no longer scrolls**: `body` is the screen, the page scrolls inside `#page-scroller`, so Safari's toolbar
> never folds and the bars sit still above it. Back lands where you were (per history entry), a re-tap of the active
> tab glides to the top, the bar pads for the home indicator again. Jan: "pull-to-refresh and tap-the-clock are very
> important" - the box has its own pull-to-refresh, and `?navtap=1` tries the status-bar tap (a 1 px document). Modes
> for Jan to compare on his phones, one switch: **always** (default - header and bar always on screen), **hide** (they
> slide away on a scroll down, LinkedIn's Home; `home` = only on Home) and **page** (the document scrolls as before -
> Safari's own pull-to-refresh and status-bar tap, the first tap after a scroll swallowed). The losers are deleted once
> Jan picks. Details: "As built" → "Inner scroller".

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
   labels, items, groups and order.
5. Hub → Home in every label in 6 locales, URLs unchanged; every new string in all 6 locales.
6. Jan's phone-test checklist is in the PR body; he tests on a real iPhone (Safari) and Android (Chrome) over the LAN
   before merge.

Out of scope: the feed (Phase 2), any Swift/Kotlin change beyond the Spanish tab string (which ships with the next
batched app build - **no build is triggered**), item order and naming polish (Jan tunes later), a desktop sidebar, a
mega menu, dark mode.

## Where the proposal is overruled (Jan's picks of 2026-12-08 win; the last two rows are 2026-12-09 decisions)

| Proposal page says | Decided |
|---|---|
| The bottom bar ships with a kill switch `PHONE_TAB_BAR` (off = no bar, the five places as the ☰ sheet's first row) | **No kill switch, no fallback layout** ("risk and reward"). No flag in `feature_flags.md`; rollback = revert the PR |
| Avatar menu: recommended **A** (a short menu with 4 shortcuts + "Everything about you" → You page) | **C**: a two-column panel with every item. No "short mode", no shortcuts, no "Everything about you" key, no `nav_click` shortcut experiment |
| C's account links "shrink to small text in a footer line" | The **Account group is a proper group** (heading + items like the others), not a footer line |
| C "would need a different layout on phones, so the platforms no longer match" | Accepted on purpose: different layout, **the same items** ("people get familiar"), from one shared list |
| A coral dot on ☰ while any moderation queue holds items | No dot (Decisions 17): production queues are rarely empty, today's key icon has none; counts stay on the tiles |
| The "☰ open on the web" mockup shows the tab bar under the sheet | The backdrop covers the tab bar, as the apps' sheet does (Decisions 21) |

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
- **Active place = coral** like the apps: text `#C22B2F` (the apps' selected label colour, so the platforms match) with
  a 2 px underline; **hover = a quieter grey background pill** (`$gray-100`), never coral, so hover never reads as
  active; **`:focus-visible`** = a 2 px outline ring on every place link, tool icon and tab (keyboard users). Contrast
  is a computed pass criterion of the matrix (≥ 4.5:1 text, ≥ 3:1 icons/non-text), not an assumed number. Active place
  comes from one route → place map (below).
- **Labels**: the apps' words (`menu.hub` → "Home", `menu.puzzles_overview` → "Puzzles", `marketplace.title` instead of
  the hard-coded English "Marketplace", `menu.community`). **German bar label "Events"** via a new short key
  `menu.events_short` (de "Events", every other locale = its `menu.events` value); page titles keep "Veranstaltungen".
- **Utility row** (unchanged otherwise): Membership (+ Trial badge), Feature requests, FAQ (moved here from the bar,
  where it had a place), language, the moderators' key with queue counts. The feedback text link leaves it.
- **Send feedback icon** (the decided single speech bubble `bi-chat-left-text`; web Messages keeps the envelope):
  native `title` tooltip + `aria-label` "Send feedback" (Bootstrap's tooltip plugin is excluded from the build -
  `app.scss` - and stays excluded). It **keeps every behaviour of today's link** (`base.html.twig:235`), in the desktop
  bar, the phone top bar and the ☰ help links alike: `url` = the current page (the feedback's context) unless
  `no_analytics`, `data-turbo-frame="modal-frame"` for signed-in players, `rel="nofollow"`. One partial
  (`_feedback_link.html.twig`) draws all three so they cannot drift.
- **One-time hint** "Send feedback moved here" (a small bubble under the icon, our own markup + CSS, dismiss ×,
  **absolutely positioned** so it never shifts the layout - matters on the 320 px top bar): **only for signed-in
  players behind `is_web()`** (a first-time guest never saw the old link, so "moved" would confuse them), shown once per
  browser (`localStorage`, every access in try/catch; storage unavailable = never shown, so it can never nag), until
  the constant `FeedbackMovedHint::UNTIL` (set to deploy + 14 days at merge; the hint and the constant are removed in a
  follow-up listed in `docs/TODO.md`). Same hint at phone width under the top bar's icon.
- **Avatar panel = variant C** [same items as the phones so people learn one list - Jan]: a **540 px** panel (the
  proposal's mockup width)
  (`dropdown-menu-end`), header card (avatar with XP ring, name, `#CODE`, Member pill → own profile), then two columns:
  left **Your puzzling**; right **Your puzzles** and **Your data**; below them, full width, **Account** as a normal
  group (heading + items in a row/grid, same type size as the others), Log out the last row (danger style). Labels
  are the **same text as the You page tiles** (one label per item, see "The shared account list"). The card links to
  the **public profile** (as today's "My profile"). Fits a 768 px tall screen (check in the matrix; the panel gets
  `max-height: calc(100dvh - var(--header-height) - 1rem)` + scroll as the safety net).
- **Layout details**: at 992-1199 px the header is `container-fluid` while the content keeps `.container`, so the logo
  does not line up with the content's left edge - accepted (the full width is what makes the bar fit). The critical-CSS
  `--header-height` fallbacks get one value per layout (≥ 1400 with place icons, 992-1399, < 992 top bar only) so the
  sticky toolbars that use `top: var(--header-height)` never jump.
- **No ☰ and no tab bar** on desktop. Leaderboards, Events, Marketplace stay plain crawlable links in the bar at every
  desktop width (guests included).

### Web, phone and tablet (< 992 px) - variant A

- **Tablets (576-991 px) get the phone layout** [touch devices; the desktop bar needs 992 px in every locale]; the tab
  bar's five items are capped at 600 px and centred, the top bar spans the width. **iPad in landscape (≥ 992 px) gets
  the desktop bar on purpose** (a large screen, often with a keyboard and trackpad; the decided split is by width, not
  by device). An iPad is part of Jan's device test (portrait and landscape).
- **Top bar** (one row, the existing sticky header slimmed): logo (→ Home), then right-aligned search icon, Send
  feedback icon, Messages, Notifications, ☰. Guests: logo, search, feedback, `Sign in` (text button), ☰. The utility
  row is hidden < 992 px: Membership → Me → Account, Feature requests + FAQ → ☰ Learn, language → ☰ Language, the
  moderators' key → ☰ Moderation/Admin tiles **with their counts on the tiles** (as in the key menu and the apps'
  sheet). **No dot on ☰**: today's key icon carries no badge either, and production queues such as Puzzle Approvals
  are rarely empty, so a dot would always be on (Decisions).
- **Bottom tab bar** [the apps' structure; iOS HIG tab bars / Material 3 navigation bar]: Home · Puzzles · Add ·
  Community · Me with the apps' glyphs (Phosphor house/users/user-circle, Lucide puzzle, the apps' **coral Add tile** -
  a 44×30 rounded rectangle, radius 10 px, `#E5484D` (white on `$primary` #fe696a is below 3:1), the player's picture
  with a coral ring when Me is active; guests: user-circle) and the apps' labels (`native_app.titles.*` - the same keys
  as the shells' labels, so the words can never drift). Selected = the apps' colours (glyph `#E5484D`, label `#C22B2F`
  on a soft coral lozenge); idle `#4B566B`. **Add's active state** (on `puzzle_add`): the tile is coral anyway, so only
  the label turns `#C22B2F`. Labels at 10-11 px; at 320 px French "Communauté" gets label-sized slots instead of equal
  fifths (measured in the proposal). The Me picture is an `<img>` with fixed `width`/`height` on a tinted circle with
  the initials behind it, so a re-render on a Turbo visit never blanks the slot.
  - Home → `hub` (guests `homepage`); Puzzles → `puzzles`; Add → `puzzle_add`; Community → `players`; Me → the web
    You page. **Guests**: Add → `login` with `return` = `puzzle_add`, Me → `login` with `return` = the You page (today's
    guest + Add already goes to sign-in); the sign-in pages have no tab bar (Jan's exclusion), Back returns. No web
    sign-in gate page (Decisions).
  - Guest-facing links that lead to sign-in-only pages carry `rel="nofollow"`: Add, Me, Stopwatch, Send feedback (as
    today's `puzzle_add`/stopwatch links; robots.txt records an indexer that hammered /login and /feedback).
  - It is a `<nav aria-label>` with `aria-current="page"` on the active item; links, not buttons; every slot ≥ 44 px
    tall, `:hover` (pointer devices) and `:focus-visible` styles.
- **Text zoom and narrow viewports**: Safari's aA zoom and Chrome's page zoom narrow the CSS viewport (390 px at 150 %
  lays out at 260 px), Android's text scaling enlarges the labels. Labels **never clip**: they may wrap to two lines;
  below 300 px CSS width the bar shows icons only and keeps each label as `visually-hidden` text (the `aria-label`
  stays). Matrix cells at 280 px and at 200 % text size.
- **Landscape phones and short screens** (`(orientation: landscape) and (max-height: 500px)`): a **compact bar** like
  iOS - icon with the label beside it, about 40 px tall; both bars pad `env(safe-area-inset-left/right)` for the notch
  side (`viewport-fit=cover` is already set). Matrix cells: 844×390, and portrait 375×667 and 320×568 (iPhone SE class)
  for the add-result form, the ☰ dialog and the You page.
- **Behaviour per browser** (the iOS Safari "first tap swallowed" bug: while Safari's toolbar is folded, a tap in the
  bottom strip only unfolds the toolbar, and a fixed bar lags Safari's animation; **on an iPhone our bar is on screen
  only while Safari's toolbar is expanded**). Decided by **feature detection and viewport measurement, never by the user
  agent string** (iPadOS sends a Macintosh UA). The rows are checked top to bottom; the first match wins:

  | Situation | Bar |
  |---|---|
  | Standalone PWA (`display-mode: standalone`, iOS and Android) | **permanent** - wins over every row below |
  | Pointer device / narrow desktop window (not `(hover: none) and (pointer: coarse)`) | **permanent** |
  | **iPhone-class WebKit**: `CSS.supports('-webkit-touch-callout', 'none')` (iOS/iPadOS WebKit only - Safari, iOS Chrome/Firefox, in-app browsers) and a viewport < 744 px wide (iPads are wider) | **follows Safari's toolbar**: shown at load, near the top (< 1 bar height scrolled), at the end of the page and whenever the viewport is back at its smaller ("toolbar expanded") height; hidden while it is at its larger ("toolbar folded") height. **Fallback** when the height does not change on scroll although Safari folds (iOS 26 Compact runs the page under the floating glass toolbar): scroll direction - hidden on a scroll down (12 px hysteresis), shown after a scroll up of ≥ 48 px plus a 250 ms delay matching Safari's toolbar animation |
  | iPad (WebKit, ≥ 744 px; Safari's toolbar is at the top) | **permanent** |
  | Android Chrome, Samsung Internet, Firefox Android and every other touch browser | **permanent** - Chrome's safe-area pattern (task point 2); Chrome's toolbar scrolls off the top, so the bottom is free. With a **bottom address bar** (Chrome's setting, Samsung Internet) the bar stays permanent too; checklist item 8 tests it, and a swallowed tap there goes to Jan, not into a quiet redesign |

  Mechanics: `translateY(100%)` + `visibility: hidden` (after the transition) - compositor only, no layout;
  `visibility` keeps Safari 26 from tinting its toolbar from a hidden bar. Passive `scroll`/`visualViewport.resize`
  listeners, rAF-throttled, reading only `scrollY`/`innerHeight`/`visualViewport.height`. Safe area: `bottom: 0` +
  `padding-bottom: env(safe-area-max-inset-bottom, env(safe-area-inset-bottom, 0px))` (Chrome's documented
  edge-to-edge pattern for bottom bars; verify the exact form against the Chrome doc during the build).
  **The build implements both the measured signal and the fallback**; which one Safari needs is decided on Jan's
  iPhone in each Safari tab layout (Settings > Safari > Tabs: Compact, Bottom, Top) - checklist item 1 is a **merge
  gate**. If neither avoids the swallowed tap, the PR stops and Jan decides - no quiet redesign.
- **Turbo visits and bfcache**: a Turbo Drive visit is a pushState + body swap, so Safari's toolbar may stay folded.
  The bar's state on every `turbo:load` and on `pageshow` (restored from the back/forward cache) is **taken from the
  viewport** (current height vs the expanded height remembered at module level across visits), never defaulted to
  "shown". Checklist: scroll down, tap a link in the content, then tap a tab at once on the new page.
- **No padding band** under a hidden bar, **no inner scroll container** (the document scrolls). The page's last content
  (the footer) gets bottom padding = the bar's height so nothing sits under the bar at the end of the page - page
  content, never a band on the bar.
- **One mechanism for state** (no inline styles from JS): the server sets `has-web-tab-bar` on `<html>` (pages with
  the bar); the controller toggles only the class `tab-bar-hidden` on `<html>`. **CSS derives everything** from those
  classes:
  ```css
  html { --tab-bar-height: 0px; }
  @media (max-width: 991.98px) { html.has-web-tab-bar { --tab-bar-height: calc(56px + <safe-area inset>); } }
  html.tab-bar-hidden:not(:has(.web-tab-bar:focus-within)) { --tab-bar-height: 0px; }   /* scroll-hide never hides a focused bar */
  @media (pointer: coarse) {
    html:has(:is(input:not([type=checkbox],[type=radio],[type=range],[type=button],[type=submit],[type=reset],[type=file]),textarea,[contenteditable=true]):focus):not(.keyboard-closed) { --tab-bar-height: 0px; }
  }
  ```
  and the bar itself is hidden whenever `--tab-bar-height` is 0 by the same selectors. Static values live in critical
  CSS, so nothing jumps before JS.
- **Keyboard** [no bar floating above the keyboard - iOS and Android alike]: the bar hides while a text field is focused
  (the `:has()` rule above - Safari 15.4+, Chrome 105+; older browsers keep the bar, harmless). Scoped to
  `(pointer: coarse)` so a mouse focus in a narrow desktop window or an autofocused field without a keyboard (site
  search panel, multiscan tray, unlisted-puzzle form) does not hide it there; on iOS, where autofocus raises no
  keyboard, the matrix checks those pages show the bar at load anyway or accepts the hidden bar with the field focused.
  **The scroll-hide never hides the bar while focus is inside it** (keyboard and switch users; the
  `:focus-within` guard on `tab-bar-hidden` above). **Android Back closing the keyboard**
  can leave the field focused: when `visualViewport.height` grows back to the full height while a field still has
  focus, the controller adds `keyboard-closed` to `<html>`, which switches the `:has()` rule off (`:not(.keyboard-closed)`)
  and so restores the variable and the bar. The same check runs on every `focusin` and once at `connect()`: a focus
  with no keyboard on screen (an autofocused search field, a hardware keyboard) gets `keyboard-closed` at once, so the
  bar never disappears without a keyboard; a keyboard that opens later shrinks the visual viewport and the class goes
  again (an unzoomed viewport only). A `<select>` is not in the rule at all (it opens no keyboard; the bar would stay
  away after a pick). The field keeps its focus.
- **Lifting**: fixed elements move up with `transform: translateY(calc(-1 * var(--tab-bar-height, 0px)))` with the
  bar's duration and easing (compositor only; where an element already uses `transform`, the lift is composed into
  it); sticky bottom elements use `bottom: var(--tab-bar-height, 0px)` (a sticky offset, no animation needed). Static
  guard **`BottomAnchoredElementsTest`**: every `position: fixed|sticky` rule with a `bottom` - in SCSS (also when
  `bottom:` sits far from `position:` in the same rule) and in inline `style=""` in templates - must use
  `var(--tab-bar-height` or be on an allowlist with a reason (excluded route, modal-level z-index ≥ 1031, unused).
- **Elements lifted above the bar** (persistent bars only; inventory from the code, the guard test keeps it complete):

  | Element | Where |
  |---|---|
  | Comparison launcher | `_comparison-entry.scss` (`.comparison-launcher`, its spacer) |
  | Collection selection bar | `_collection-selection.scss` (`.collection-selection-bar`) |
  | Multiscan action bar + its sheet | `_multiscan.scss` (`.multiscan-action-bar`, the unknown-list sheet - the task names it) |
  | Toasts on phones | `app.scss` `.toast-container` (`bottom: 15px` < 768) |
  | Gallery selection bar (sticky) | `_galleries.scss` `.gallery-select-bar` |
  | Membership sticky CTA (sticky) | `_membership.scss` `.membership-sticky` |
  | Chat composer | `_conversation-page.scss` `.conversation-composer` (lifted, as decided; while its field has focus the variable is 0, so the composer sits on the keyboard, not one bar above it) |
  | Data import bars (inline styles) | `templates/data_import/add_list.html.twig` (`import-add-list-bar`), `_answer_said.html.twig`, `added_rows.html.twig:139` (`import-added-bar`, sticky, z-index 20) |
  | `.btn-scroll-top` | `_buttons.scss:165` - no template uses it today: allowlisted as unused |
  | Seating, participants sheet, analytics studio, compete, displays | own full-screen tools - excluded routes, no lift needed (checked in the build) |

  **Modal sheets cover the bar and are not lifted** [iOS sheets and Material modal bottom sheets sit over the
  navigation bar]: Bootstrap modals, the site-search overlay, the dynamic modal, the XP recap sheet (z 1045), the player
  card sheet (1045), the events filter sheet (`$zindex-modal + 5`) and the puzzle filter sheet (checked in the build:
  covered if its z-index is above the bar's 1030, lifted otherwise). While one is open the bar is covered, as in the
  apps. The proposal's **cookie banner** and **stopwatch pill** do not exist in the code - nothing to lift
  (Decisions); the guard test catches any future one.
- **Content under the bar**: `html { scroll-padding-bottom: var(--tab-bar-height) }` (focus moved into view, `#anchor`
  jumps, `scrollIntoView` - WCAG 2.4.11); below 992 px `.dropdown-menu` gets `z-index: 1035` (above the bar, below
  modals) so a Popper dropdown that opens downward near the bottom (row "…" menus, marketplace actions) is never under
  the bar; the phone top bar's notifications dropdown is checked at 320 px. Matrix: one page with an open dropdown
  near the bottom.
- **Excluded routes** (no tab bar; full-screen tools and sign-in): one mechanism - a page variable
  `{% set hide_tab_bar = true %}` at the template's top (like `hide_comparison_launcher`), plus pages that empty
  `block header` lose it automatically because the bar renders inside that block. Set in: `stopwatch.html.twig`
  (route `stopwatch`, the running clock), `round_stopwatch.html.twig`, `compete/page` + `compete/not_found`,
  `online_rounds/watch` + `watch_unavailable`, `participants_sheet/page`, `_auth_layout.html.twig` (all
  sign-in/up/reset pages). Not excluded:
  `finish_stopwatch` is `PuzzleAddController`'s add-result form (bar shown, Add active, hidden while a field has
  focus like on `puzzle_add`). Already without the header:
  `compete/*`, `online_rounds/watch*`, `participants_sheet/page`, `round_stopwatch`; own layouts: displays/overlays
  (`competition_display`), judge/live entry (`live_results/_layout`), analytics studio, print pages.
  `WebTabBarTest::testTheFullScreenAndSignInPagesHaveNoBar` renders login and register without the bar, requires
  `hide_tab_bar` in every template of `WebTabBarTest::EXCLUDED` (the list above) and in every template that empties
  `block header`.
- **☰ = the site menu sheet** [the apps' ☰; one list for both]: a `<dialog>` opened with `showModal()` (native focus
  trap, Esc, `::backdrop`), full height under the top bar on phones, a 420 px right panel on tablets, containing the
  **same partials as the apps' ☰ sheet**: main tiles (Events,
  Leaderboards, Marketplace, Stopwatch, Scanning, Compare, Partner finder, Latest times, All achievements, Puzzle
  artists, Brands, Improve puzzles, WJPC; What next? for guests), Moderation + Admin tiles for those who have them,
  Learn chips (Getting started, How progress works, Guides, FAQ, Difficulty & rating, Feature requests, For organizers,
  For artists, For developers; Import guide for guests), Language (links to **the current page** in each locale, the
  web switcher's `routeParams*`), help/legal links (Send feedback, Help and support, Privacy, Terms, Data deletion,
  Delete account for signed-in, Instagram, GitHub). No guest sign-in card (the top bar's Sign in and the Me tab are
  there already).
  - **Behaviour**: the backdrop **covers the tab bar** (the top layer of `showModal()`, as the apps' sheet does; the
    proposal mockup that shows the bar under the sheet is superseded). The ☰ button sits under the backdrop, so a
    **backdrop click closes** the dialog, and the dialog keeps its own ✕. `overscroll-behavior: contain` on the
    dialog and the page's scroll locked while it is open (no scroll chaining on iOS, no scroll-hide reaction).
  - **Android Back**: Chrome's CloseWatcher already closes a `showModal()` dialog on Back. The `popstate` guard (a
    pushed history entry) is used **only when `!('CloseWatcher' in window)`**; the entry is removed (`history.back()`
    or replaced) when the dialog closes by ✕/Esc/backdrop and before a link inside it is followed, so Back never needs
    two presses. The guard state carries no `turbo` key and a restoration visit never reopens the dialog.
  - **Server-rendered on every web page, desktop included** (the server cannot know the width; SEO point 7: crawlable
    links, not a lazy frame); closed = `display: none`, so it costs HTML bytes, not paint - bytes measured on a desktop
    and a phone page in the PR. For moderators the admin items render twice (utility key menu + dialog): ids and
    `data-testid`s get a per-container prefix, never duplicated. Moderation counts reuse the header's one
    `admin_queue_counts()` result (no second statement). Chips in the web dialog get a ≥ 44 px hit area (the apps'
    `.native-menu-chip` is 36 px tall; the web overrides it), tiles get `:hover`/`:focus-visible` styles (the app CSS
    has `:active` only).
- **Me = the You page** (point 3 below). The tab bar's Me item is the player's picture (as the apps).
- **Guests and SEO**: Leaderboards, Events, Marketplace are in the ☰ dialog's server-rendered markup and the footer on
  phones; on desktop in the bar. No crawlable link becomes footer-only (`SiteNavigationLinksTest`, per container).
- **Community leads to its sections**: the Community page (`/players`) already links Leaderboards (the spotlight's
  "Fastest in the world/country →", `components/Players/People.html.twig`) and Events (the facts' upcoming events,
  `Facts.html.twig`), so the Community tab lighting up on `ladder*`/`events` is honest; no new row is added.

### iOS app (Hotwire Native, `top-bar` shells and older)

- **No web tab bar, no new web header** - rendered only behind `is_web()` [the shells own the native UITabBar/
  Liquid Glass bar; a second bar would be a web page in a wrapper]. Older shells without `button` keep **today's slim
  header** byte-for-byte (moved into its own partial `native/_legacy_header.html.twig`, `NativeWebChromeTest`).
- **You page** (`native_you`, `top-bar` shells): the four group headings become visible (Your puzzling · Your puzzles
  · Your data · Account) [HIG grouped lists: short labelled sections read faster than one block of 14 tiles]; the items
  come from the shared list; the Getting started + How progress works chips **leave** the You page for the ☰ Learn
  chips; Membership sits in Account under the apps' D5 rules (status page for a member, store paywall only when the
  binary sells - `sells_membership()`); **Push notifications** joins Account as an apps-only item (the built
  `push_notification_settings` page, today linked only from edit-profile under `is_native_app()` and from the push
  card); Log out stays the page's `.native-menu-logout` row, now the last item of Account. Server-only change, reaches
  the store builds by deploy. Before/after renders of `/native/en/menu`, `/native/en/more` and `/native/en/you` (iOS and
  Android UAs, 320 and 390 px, en/de/ja) are diffed when the `.native-menu*` styles move (see "The web You page").
- **☰ sheet** (`native_menu`): the main tiles first, the "Explore" heading **visually hidden** (kept for VoiceOver),
  then Moderation and Admin, then Learn (+ Getting started, How progress works for signed-in players), Language,
  help/legal, version. Guests keep the sign-in card on top (a framed card separates itself).
- **`/more` of older builds** (`native_more`, no `top-bar`): the main list first, **above** the player card and "Your
  account" ("the site first, then you").
- **Spanish tab label** `Puzles` → `Puzzles` in `ios/MySpeedPuzzling/es.lproj/Localizable.strings` (ships with the next
  batched build; no build triggered here) and `native_app.titles.puzzles` (server, at once - the bar title says
  "Puzzles" while the tab label of today's binaries still says "Puzles" until that build; accepted - Decisions).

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
  web dropdown they preserved is replaced by the panel. (A PHP list was considered and rejected - Decisions.)
- **One label per item** (decided point 4: the same names): today the `tiles` mode prints an item's `short` label
  (de "Kalender", "Importieren"; en "Import"; ja "カレンダー") while a dropdown prints the full one ("Aktivitätskalender",
  "Import a spreadsheet"). From now on **every renderer prints the same label**: the tile label (the `short` one where an
  item has it), so the apps' You page keeps the words it shows today and the panel, under its group heading
  ("Your data → Import"), reads just as clearly. The `short`/full split disappears from the shared list (the frozen
  legacy dropdown keeps its own copy). `AccountMenuParityTest` compares the label text, not only the routes.
- **Groups and order** (the proposal's table; order and names tuned later by Jan):

  | Group (new keys) | Items |
  |---|---|
  | Your puzzling `account_menu.groups.puzzling` | Statistics, Insights*, Activity calendar, My achievements*, My XP history*, Favorite puzzlers, Pairs & teams |
  | Your puzzles `account_menu.groups.puzzles` | Puzzle library, My galleries, What next?, Unlisted puzzles* |
  | Your data `account_menu.groups.data` | My data, Import a spreadsheet, Export data |
  | Account `account_menu.groups.account` | Edit profile, Membership (web: always, with the Trial badge; apps: D5 rules - shown only when `activeMembership or sells_membership()`), Referral Program (web only), Push notifications (apps only, `is_native_app()`), Log out (the last row everywhere: the `.native-menu-logout` row on both You pages, the danger-styled last row of the panel) |
  | moves out | Getting started, How progress works → ☰ Learn chips (web ☰ + apps' ☰) and the desktop footer (already there) |

  `*` only when the feature is visible to the player (flags, opt-outs, as today). "My profile" is the card on top of
  the panel and the You page (web), the player row (apps).
- **Renderers of the one list**: `_account_menu_panel.html.twig` (desktop C), `you.html.twig` (tiles by group, shared
  by the web You page and `native_you`). **Older shells without `button`** keep today's slim header **unchanged**
  (decided: "App items in the collapse (older builds): unchanged"): the header markup moves as is into
  `native/_legacy_header.html.twig`, and its avatar dropdown keeps today's flat order and bytes through a frozen copy
  of today's dropdown partial (`native/_legacy_account_dropdown.html.twig`, pinned by `NativeWebChromeTest` against a
  golden file) - the new group order applies to the panel and both You pages. `tile()` / `chip()` macros stay.
- **Web-only items** on the You page ("tile forms" = tile variants of the web-only items): My profile via the card,
  Referral Program. **Log out is not web-only**: it is the `.native-menu-logout` row on both You pages (web and app)
  and the last row of the panel - the same `logout` link as today, nothing about how sign-out works changes.
  **Apps-only**: Push notifications. **Conditional in the apps**: Membership (D5).

## The web You page (point 3)

- **Route**: new `you` (`YouController`, single action), localized paths from the apps' tab words: en `/en/me`,
  es `/es/yo`, fr `/fr/moi`, de `/de/ich`, ja `/ja/マイページ`, and cs **`/muj-prehled`** (cs has no prefix and "já"
  would be `/ja`, the Japanese homepage) - decided. `LocalizedRoutesTest` proves no collision. Signed in:
  `you.html.twig`; guest: redirect to `login` with `return` = the You page. `noindex` (meta + `X-Robots-Tag`), disallowed
  in `public/robots.txt` like `my_profile` (`Disallow: /en/my-profile`, … - add the six You paths). Desktop: the same page (reached by URL only; the panel is the desktop's entry),
  laid out as a centred 4-column grid ≥ 992 px; at 576-991 px the tile grid is capped at 600 px and centred (like the
  tab bar), so two tiles never stretch across a tablet.
- **In the apps** the web route is never linked; if an app opens it (pasted link), it renders the same template
  (`native_you` stays the Me tab's start URL). `NativeSnapshotPolicy` classification is opt-in per route; `you` stays
  unclassified (never visited in the apps) unless the build finds a test that requires it.
- **Template**: `native/you.html.twig` moves to `you.html.twig` (shared), branching with `is_web()` only for the web-only
  tiles and Membership rules. `.native-menu*` styles are scoped under `html.native-app` in `_native-app.scss` (lines
  5-568) - the menu parts (`.native-menu`, `-me`, `-tiles`, `-tile`, `-chips`, `-chip`, `-languages`, `-links`,
  `-logout`, `-heading`) move to a new unscoped `_site-menu.scss` (same rules, the native-only bits stay), so the web You
  page and the web ☰ dialog share them; `native_menu_controller.js` (one-column fallback for long words / large text)
  runs on the web too. Unscoping lowers the rules' specificity, so app-only overrides under `html.native-app` (sheet
  paddings, `native-menu-slim`, `native-menu-page`, the tile press colour) are re-checked: **before/after renders** of
  `/native/en/menu`, `/native/en/more`, `/native/en/you` with the iOS and Android UAs at 320 and 390 px in de and ja are
  diffed (pixel diff; any change outside the decided order/headings is a bug).

## Naming (point 6)

| Key | en today → new | Notes |
|---|---|---|
| `menu.hub` | Hub → **Home** | cs Domů, de Start, es Inicio, fr Accueil, ja ホーム (= `native_app.titles.home`) |
| `homepage.hero.hub` | Go to your hub → **Go to Home** | all 6 |
| `hub.title` | Hub → **Home** | all 6 |
| `hub.meta.title` | Speed Puzzling Hub – Latest Results → **Home – Latest Speed Puzzling Results** | all 6 |
| `hub.meta.description` | "Speed puzzling hub with …" → reworded without "hub", without "player rankings, puzzle statistics" (they left Home in phase 1) and without "see who's solving fastest" (es "Ve quién resuelve más rápido", cs "Zjisti kdo skládá nejrychleji"): Track + community tone, e.g. "Catch up on what puzzlers around the world just finished." | all 6; `hub.html.twig` is `noindex, follow`, so title and description are SEO-neutral |
| `onboarding.guide.to_hub` | Go to my Hub → **Go to Home** | all 6 |
| `onboarding.guide.steps.favorites.text` | "… show up in your Hub" → **"… show up on Home"** | all 6 |
| `onboarding.guide.steps.*.where` | "Main menu → Leaderboard" / "Main menu → Community" | **"Main menu → Leaderboards"** (the bar on desktop, ☰ on phone web and in the apps - true on all three) and **"Community"** alone (a bar link on desktop, a tab on phones and in the apps) in all 6 |
| `ladder.link_to_hub` | "Looking for most solved puzzle or most active players? We moved it to the new Hub!" | **false since phase 1** (Most solved removed, Most active on Community) → delete the key and its line in `ladder.html.twig` (decided) |
| `menu.puzzles_overview` | Puzzle → **Puzzles** | cs Puzzle, de Puzzles, es Puzzles, fr Puzzles, ja パズル |
| `menu.puzzle_add` | es Agregar → **Añadir** | other locales unchanged |
| `menu.events_short` (new) | Events | de **Events**, cs Eventy, es Eventos, fr Événements, ja イベント |
| `marketplace.title` | (exists) | replaces the hard-coded "Marketplace" in the bar |
| `native_app.titles.puzzles` | es Puzles → **Puzzles** | the apps' bar titles |
| `account_menu.groups.{puzzling,puzzles,data,account}` (new) | Your puzzling · Your puzzles · Your data · Account | de: Dein Puzzeln, Deine Puzzles, Deine Daten, Konto; others drafted in the build |
| Push notifications item | (exists) `native_app.push.settings_link` | reused as the apps-only Account item's label |
| `feedback_hint.moved` (new) | Send feedback moved here | + `forms.close` for the × |
| `menu.messages` (new) | Messages | the badge's `aria-label` is hard-coded English today (`messaging/_unread_badge.html.twig`) |
| `menu.menu` (new) | Menu | the ☰ button's and dialog's label |

URLs stay (`/hub`, `/es/centro`, `/ja/ハブ`, …): no redirects, as in phase 1. **Spanish "Puzzles" everywhere is
decided** (Jan's round-2 pick, proposal Q5): every "puzles"/"Puzles" (any case; 44 lines in `messages.es.yml` besides
the tab title, 3 in `emails.es.yml` - recount in the build) becomes "puzzles"/"Puzzles" in this PR. Many are titles of
indexed brand pages: no URL changes, so the risk is low; a Search Console before/after for the es brand pages is
noted in the rollout. **Two pins**: `NavigationWordsTest` asserts in all 6 locales `menu.hub` == `native_app.titles.home`,
`menu.puzzles_overview` == `native_app.titles.puzzles`, `menu.puzzle_add` == `native_app.titles.add` (or the keys the
shells use), `menu.community` == `native_app.titles.community`; and that no translation value in any locale still says
"Hub"/"hub"/"ハブ" as a word (GitHub allowed; e.g. de `homepage.hero.hub` "Zum Hub", ja `…favorites.text` "ハブに表示されます")
and no es value says "puzles".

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
    route, `edit_profile`, `membership`, `affiliate_dashboard`, `push_notification_settings` (Messages and
    Notifications: no place - decided)
  - anything else: no active place. (Desktop marks the specific link - Marketplace, Leaderboards, Events - when the
    route is theirs.) `NavigationPlaceTest` pins the table.
- `src/Controller/YouController.php` + `templates/you.html.twig` (moved from `native/you.html.twig`).
- `src/Value/FeedbackMovedHint.php` (the `UNTIL` constant) + `templates/_feedback_link.html.twig` (one feedback link for
  the bar, the top bar and the ☰ help links).
- `templates/_site_header.html.twig` (the new web header: utility row, desktop bar, phone top bar - **one** set of
  Messages/Notifications elements for all widths, CSS decides placement: the count `#unread-badge-box`
  (`messaging/_unread_badge_box.html.twig`, inside `messaging/_messages_tool.html.twig`) is replaced by the Mercure
  stream by id and the notifications dropdown controller binds once, so they must not be rendered twice. As built
  (review fix): the stream replaces **only the count**, never the link - it is rendered in the sender's request or a
  worker, so a label in it would be in the sender's language; `#unread-badge-container` (`_unread_badge.html.twig`,
  main's bytes) stays for the older shells' frozen header only. `BlocklistCanaryTest` and `NativeChromeTest` moved to
  `#unread-badge-box .navbar-tool-label` in the same commit, `NativeChromeTest` also checks the stream's web part has
  no words and no link. No "0": the counts are `hidden` at 0),
  `_account_menu_panel.html.twig`, `_web_tab_bar.html.twig`, `_site_menu_dialog.html.twig`, `_tab_icon.html.twig`
  (inline SVGs: Phosphor house/users/user-circle regular+fill, Lucide puzzle via `_puzzle_icon.html.twig`), the
  Phosphor MIT notice in `assets/icons/phosphor/` (like `assets/icons/lucide/`).
- `native/_legacy_header.html.twig` + `native/_legacy_account_dropdown.html.twig` (today's header and dropdown markup
  for shells without `button`, unchanged output).
- Partials extracted from `native/more.html.twig`: `_site_menu/_main_tiles.html.twig`, `_moderation.html.twig`,
  `_learn_chips.html.twig`, `_language.html.twig`, `_help_links.html.twig` (each takes the target: `app` | `web`).
- `assets/controllers/web_tab_bar_controller.js` (toolbar-following hide by viewport measurement + the iPhone WebKit
  fallback; toggles only the `tab-bar-hidden` / `keyboard-closed` classes on `<html>`, never an inline style; state from
  the viewport on `turbo:load` and `pageshow`; passive listeners; no layout reads beyond
  `scrollY`/`innerHeight`/`visualViewport`), `site_menu_controller.js` (open/close the dialog, backdrop click, scroll
  lock, the CloseWatcher-aware Back guard, focus return), `feedback_hint_controller.js`.
- `tests/BottomAnchoredElementsTest.php`, `tests/NavigationWordsTest.php` (see "Tests").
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
  fallbacks (today 101/97 px; one value per layout) and the `--tab-bar-height` rules; `<html>` class `has-web-tab-bar`
  (server-side; JS only toggles `tab-bar-hidden`/`keyboard-closed`); `scroll-padding-bottom`; the footer bottom padding.
- `templates/native/more.html.twig`: order (main tiles first, Explore heading `visually-hidden`, Moderation/Admin, Learn
  + the two chips for signed-in, language, help); `/more`: main list above the player card; uses the new partials.
- `templates/native/you.html.twig` → `you.html.twig` (groups, headings, no Learn chips).
- `templates/_footer.html.twig`: keep Getting started / How progress works (already there), drop nothing crawlable.
  Getting started leaves the avatar menu, so on desktop it is reached through the footer, the Getting started card on
  Home, the FAQ, the statistics empty state and the registration welcome page (all link it today) - onboarding keeps
  its reach.
- `templates/messaging/_messages_tool.html.twig` + `_unread_badge_box.html.twig`: the web header's Messages, translated
  `aria-label`, the live count alone in the box (`_unread_badge.html.twig` stays main's, for the older shells).
- Bottom-anchored styles of the table above (incl. `data_import/added_rows.html.twig`); `stopwatch.html.twig`,
  `round_stopwatch.html.twig`, `_auth_layout.html.twig` (`hide_tab_bar`); `app.scss` (dropdown z-index < 992).
- Translations (table above), `ios/.../es.lproj/Localizable.strings`, `android/.../values-es/strings.xml`.
- `public/robots.txt` (disallow the six You paths).
- Docs: this file's "As built" (including the matrix's pass/fail table - the scratchpad is ephemeral), `README.md`
  status, `docs/features/mobile-apps/native-chrome.md` ("You page", "Menu sheet" sections), `docs/TODO.md` (the hint's
  removal on `FeedbackMovedHint::UNTIL`; the 2-week metrics check; the October navigation leftovers).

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
the unread counts stay the header's existing queries (already covered by `BlocklistCanaryTest:384` and
`NativeChromeTest:327/358` via `#unread-badge-box .navbar-tool-label`, see "Files to add").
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
- Turbo Drive: the tab bar re-renders with each page (active state changes); it is **not** `data-turbo-permanent`.
  A new page takes the bar's state **from the viewport** (shown only while the browser toolbar is expanded), on
  `turbo:load` and on `pageshow` from the bfcache - never "shown" by default. Snapshot cache stays off on the web.
- Service worker: no `CACHE_VERSION` bump (only content-hashed `/build` assets change).
- The apps' page cache (`NativeSnapshotPolicy`) unaffected except the new `you` route classification.

## Translations (all 6 locales: en, cs, de, es, fr, ja)

New keys: `account_menu.groups.*` (4), `menu.events_short`, `menu.messages`, `menu.menu`, `feedback_hint.moved`,
(Push notifications reuses `native_app.push.settings_link`), every es "puzles" → "puzzles" (decided),
(no "Everything about you" - variant C). Changed: `menu.hub`, `homepage.hero.hub`, `hub.title`, `hub.meta.*`,
`onboarding.guide.to_hub`, `onboarding.guide.steps.favorites.text`, the onboarding `where:` lines,
`menu.puzzles_overview`, es `menu.puzzle_add`, es `native_app.titles.puzzles`. Removed: `ladder.link_to_hub`.
Built and iterated in English first, then every locale before the PR (`missing-translations` skill; no locale falls
back to English). Words fixed on purpose (`.claude/rules/translations.md`) are respected.

## Tests to add or change

- **`WebTabBarTest`** (new): the bar renders on a web page with 5 items in order, labels per locale (6), the right item
  `aria-current` per route (table sample); guests' Me → login with return; **iOS and Android app user agents (with and
  without `button`, `top-bar`) render no `[data-testid="web-tab-bar"]` and no `_site_header`** (the "no second tab bar"
  guard); the `EXCLUDED` templates set `hide_tab_bar` (a source check; login/register rendered); guest Add/Me/Stopwatch/feedback links carry `rel="nofollow"`; **the
  add-result guards**: `puzzle_add` and `finish_stopwatch` render the bar with Add active and `<html>` carries
  `has-web-tab-bar`; the form's submit button is not inside any `position: fixed` container; the built CSS
  (`public/build/*.css`, or the SCSS source when the build is absent in CI) contains the `:has(…:focus)` keyboard rule
  under `(pointer: coarse)` and the footer padding equals the bar's height variable.
- **`WebSiteHeaderTest`** (new): desktop place links are plain `<a href>` for guests (Home, Puzzles, Marketplace,
  Community, Leaderboards, Events); German bar says "Events"; Marketplace translated in 6 locales; no guest bell;
  feedback icon present with `url` = the current page, `modal-frame` for signed-in, `rel="nofollow"`, no `url` under
  `no_analytics`; the utility row has no feedback link; the hint only for signed-in players; Stopwatch only signed in;
  Messages/Notifications exist once in the DOM; **no duplicate `id` or `data-testid` on any page** (moderator and admin
  included - the admin items render in the key menu and the ☰ dialog).
- **`SiteMenuDialogTest`** (new): the ☰ dialog's links are in the server HTML for guests (SEO), moderator/admin tiles
  only for them with their counts, no dot on ☰, language links point to the current page in other locales.
- **`SiteNavigationLinksTest`** (new, **per container and audience**, because one HTML serves every width and CSS
  hides the utility row < 992): for guest, player and moderator, every link the old web header had is reachable in
  the **phone set** (top bar, tab bar, ☰ dialog, You page, footer) **and** in the **desktop set** (bar, utility row,
  avatar panel, footer) - each container selected by its own `data-testid`, never "anywhere in the DOM" - or listed
  with a reason. No crawlable link (guests) is footer-only in either set.
- **`YouPageTest`** (new): web 200 signed in, guest → login, `noindex`, four group headings in order, web-only items
  present on the web and absent in the apps, Push notifications only in the apps.
- **`AccountMenuParityTest`** (rewrites `NativeAccountMenuParityTest`): desktop panel == web You page == apps' You page
  by **route, label text, group and order** (Log out included in all three, last), minus the documented sets
  `WEB_ONLY` = {My profile tile/card link, Referral Program}, `APP_ONLY` = {Push notifications}, and the documented
  conditional `APP_CONDITIONAL` = {Membership: present in the apps only when `activeMembership or sells_membership()`
  (D5) - asserted both ways with a binary that sells and one that does not}; `/more` of older shells == the list.
- **`BottomAnchoredElementsTest`** (new, static): every `position: fixed|sticky` rule with `bottom` in `assets/styles`
  (the whole rule block, wherever `bottom:` sits) and in inline `style=""` of templates uses `var(--tab-bar-height` or
  is on an allowlist with a reason (excluded route / modal-level z-index / unused).
- **`NavigationWordsTest`** (new): web bar words == the apps' tab words in 6 locales; no "Hub"/"hub"/"ハブ" word left in
  any locale's values (GitHub allowed); no es "puzles".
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
- **Add-result form with the bar** (CLAUDE memory: the form must never break): `puzzle_add` handlers untouched; the CI
  guards in `WebTabBarTest` (above); a headless render at 390 px, 375×667 and 320×568 with the time field focused (bar
  hidden, `--tab-bar-height` 0, nothing covering the submit button) and blurred (bar shown, submit reachable above it)
  in the matrix, **with the iOS Safari and the Android Chrome user agents** (touch emulation on, so `pointer: coarse`
  applies); the existing add-result tests stay green.

## Verification (point 8)

- Matrix on the **real implementation** (preview server, a scratch DB with fixtures): en cs de es fr ja × 320, 360,
  390, 430, 768, 992, 1024, 1280, 1440 px × signed in / guest = 108 cells (+ the You page, the ☰ dialog and the avatar
  panel per locale at 390 / 1280). Phone widths through the iframe wrapper (Chrome's minimum window width), crop with
  `sips`. A cell passes when: bar/top bar fit, every label whole, no overlap of places/tools/utility row, no horizontal
  scroll; measured by script (`getBoundingClientRect` overlaps, `scrollWidth`), screenshots + `result.json` in
  `scratchpad/home-feed/phase-1b/matrix/`; the pass/fail table is copied into this doc's "As built" and the PR body.
  Fix until 108/108. Also pass criteria: every tap target ≥ 44 px, a visible `:focus-visible` ring on the bar's and
  the tab bar's controls, contrast computed from the rendered colours (≥ 4.5:1 text, ≥ 3:1 icons).
- **"Signed in" = the worst case**: an admin with the key menu, the Trial badge, two-digit unread badges, and Insights,
  XP and Unlisted visible.
- **Desktop second pass, Windows-like**: the desktop cells (992, 1024, 1280, 1440) run again with a forced 17 px
  scrollbar (`html{overflow-y:scroll}` + `::-webkit-scrollbar{width:17px}`) and with Rubik blocked (the fonts are
  `font-display: optional`, so a first visit often renders in the system font). **Pre-approved fallback** if a cell
  fails: ja "マーケット" for Marketplace in the bar (proposal Q8, accepted by Jan); tighter gaps at 992-1099 px are a
  plain layout fix. Anything beyond that (hiding Stopwatch, moving the breakpoint) is not pre-approved: it goes to Jan
  with the failing screenshot.
- **Japanese at 992 px** (11 px spare with macOS Hiragino in the proposal): still a note for Jan to check one real
  Windows machine (Yu Gothic/Meiryo).
- **Extra cells**: 280 px and 200 % text size (labels wrap or icons only, never clipped); landscape 844×390; portrait
  375×667 and 320×568 (add-result form, ☰ dialog, You page); one page with an open dropdown near the bottom; the
  notifications dropdown at 320 px.
- App renders (iOS and Android user agents) of `/native/en/menu`, `/native/en/more`, `/native/en/you`: no web bar,
  new order, headings - plus the before/after pixel diff of the moved `.native-menu*` styles (320/390, de/ja).
- **Bytes**: the server-rendered ☰ dialog measured on a desktop page and a phone page (FAQ, guest and admin).

## Phone-test checklist for the PR body (point 9)

Jan tests from the worktree's preview over the LAN before merge (`-p 0.0.0.0:18092:8000`, plain http, scratch DB with
fixtures - started for the test session and stopped right after). Devices: iPhone (Safari), Android (Chrome), an iPad.
1. **First tap never swallowed**: scroll down, scroll up a little, tap Puzzles at once - in each Safari tab layout
   (Settings > Apps > Safari > Tabs: **Compact, Bottom, Top**). Safari's address bar and toolbar never fold while the
   page scrolls (inner scroller). **Merge gate.**
2. **Each tab layout with `?navdebug=1`**: a screenshot of the readout per layout (Compact, Bottom, Top) - in Compact
   the bar stands above the floating pill, never under it; in Top the home indicator sits below the labels, not on them.
3. **Back lands where you were**: scroll a long list (Puzzles, Community), open an item, go Back (button and swipe) -
   the list is where you left it with no jump to the top and back; a link forward starts at the top.
4. **Add-result form**: tap the time field → keyboard, the bar is gone (iOS and Android); type, pick a brand and a
   puzzle (the pickers open under their field and scroll with it), pick a date; close the keyboard (Android: with Back
   too) → the bar is back and the header is not cut off at the top; submit works, errors show; nothing covers the
   submit button.
5. **The modes** (URLs in the PR): `?navmode=page` (the document scrolls as before), `?navmode=always` (the box, bars
   always on screen - the default), `?navmode=hide` (the bars slide away on a scroll down, back on a short scroll up,
   at the top and the end), `?navmode=home` (that only on Home); each with `&navtap=1` / `&navtap=0` (the status-bar
   tap in the box). In the box: pull down at the top → our spinner, released past it → the page reloads; never
   mid-scroll, sideways, with ☰ or a sheet open, after typing in a form. Tap the clock → the box glides to the top
   (`navtap=1`) - and watch whether Safari's toolbar now folds again. Pick one (the others are deleted).
6. **Re-tap**: on a long page, tap the lit tab - the page glides to the top; tap it again at the top - the tab's page
   loads.
7. Bottom sheets and selection bars (library selection, multiscan, comparison launcher, toasts, chat composer) sit
   above the bar; modal sheets (filters, player card) cover it.
8. A "…" dropdown near the bottom of a list opens above the bar.
9. ☰ opens and closes (✕, backdrop, Android Back - one press, never two); language switch keeps the page.
10. **Android Chrome with the bottom address bar** (Settings > Address bar > Bottom) and **Samsung Internet**: the bar
    stays permanent and takes the first tap (no tap only unfolds the browser's toolbar); a failure goes to Jan.
11. **Landscape** on the phone: the compact bar, nothing under the notch.
12. **Text zoom 150 %** (Safari aA / Chrome zoom): labels whole or icons only, nothing clipped.
13. **iPad** portrait (phone layout, the bar permanent) and landscape (the desktop bar).
14. **VoiceOver / TalkBack** quick pass: every place is reachable through the top bar and ☰ (also in "hide" mode).
15. The apps (store builds): no second tab bar anywhere; the You page shows four headings and Push notifications in
    Account; ☰ starts with the main tiles.
16. Installed to the home screen (PWA): the bar stays put - **after the deploy** (http on the LAN has no service worker
    and no standalone mode), listed in `docs/TODO.md`.

## Rollout, success and revert criteria

- **No feature flag** (Jan: no kill switch, no fallback). `docs/features/feature_flags.md` gets no entry; this doc
  records the decision. Rollback = revert the merge commit.
- One draft PR from `web-nav-home-community`, based on #680's branch (merge order: #680 first, then rebase onto
  `main`). Web-visible: waits for Jan's OK. The apps get the server-side changes (You page, ☰ order, Home/Puzzles
  words) with the deploy; the Spanish tab string with the next batched app build (not triggered).
- **The revert stays clean**: Phase 2 (the feed) may be built and merged during the two-week watch, but it does not
  edit this phase's navigation files (`_site_header`, `_web_tab_bar`, `_site_menu_dialog`, `_account_menu_*`,
  `you.html.twig`, the navigation SCSS/JS, `NavigationPlace`); if it must, it waits until the watch ends.
- Deploy timing: outside the busy evening hours.
- **Baseline and watch** (owner: the Claude session that deploys, from production read-only data; reported to Jan in
  the PR thread on day 3, day 7 and day 14 after the deploy; a `docs/TODO.md` item holds the dates). Baseline = the
  same weekdays of the two weeks before the deploy:
  - feedback messages per day;
  - results added per day on the web, split phone vs desktop **by proxy**: activity analytics records only a per-day
    platform flag (`seen_web`/`seen_ios`/`seen_android`), not the viewport, so the phone-web split comes from request
    counts of `puzzle_add`/`finish_stopwatch` POSTs by mobile vs desktop UA in Tempo/Loki
    (`reference_tempo_request_counting`); web totals and `active_web` as the cross-check;
  - trial starts and Membership page views on the web (same mobile-UA proxy for the phone share);
  - guest registrations on the web (same proxy);
  - Sentry: new issues from the navigation controllers or on the add-result page.
- **Triggers**:
  - **Recommend a revert to Jan at once** (the session never pushes to main on its own; Jan, or the session on his
    OK, reverts the merge commit): a swallowed-tap or blocked add-result bug confirmed on a real device that cannot be
    fixed forward the same day; results added from phone web down more than 20 % against the baseline for 3 days in a
    row.
  - **Fix forward**: feedback per day down more than 30 % → the proposal's contingency, the word "Send feedback" next
    to the icon at ≥ 1400 px; a new Sentry issue → fixed in a follow-up.
  - **Ask Jan** (money): trial starts or Membership views from phone web down more than 20 %, or guest registrations
    from phones down more than 20 % → the data goes to Jan with the options (a dot on the Me tab while a trial is
    available, a Membership tile on the You page's top, or a revert); no change on our own.
- **Spanish SEO**: a Search Console snapshot of the es brand pages (clicks, impressions, position) before the deploy and
  after 14 days - the "puzles" → "puzzles" titles change, URLs do not.

## Build order (inside the phase)

1. Groups in `_account_menu_items.html.twig` (one label per item, Push notifications, Log out in Account) + the legacy
   header/dropdown copies + parity tests (red → green).
2. `NavigationPlace` + tests.
3. Before-renders of the apps' menu pages; `.native-menu*` styles out of `html.native-app`; ☰ partials; apps' ☰ order +
   You page headings (server-only app changes, `NativeMorePageTest` order); after-renders + diff.
4. Web header partial (desktop bar + utility row + phone top bar, the feedback partial, the hint), legacy header partial
   for old shells.
5. Tab bar + `--tab-bar-height` classes + lifted elements + `BottomAnchoredElementsTest` + exclusions + keyboard rule +
   landscape/zoom rules + dropdown/scroll-padding.
6. ☰ dialog on the web; web You page route.
7. Translations (Hub → Home, Puzzles everywhere in es, new keys) in 6 locales; native strings; `NavigationWordsTest`.
8. Matrix (incl. the Windows-like desktop pass and the extra cells) + add-form check + fixes; golden re-record; docs,
   rule file, CLAUDE.md row.
9. Quality gates (phpstan, cs-fix, paratest, schema:validate, cache:warmup), PR with the checklist and the matrix table.

## Risks

| Risk | Mitigation |
|---|---|
| iOS Safari swallows the first tap / the bar lags Safari's toolbar (the reason we avoided a bottom bar) | bar only while the toolbar is expanded (measured, plus the iPhone fallback); compositor-only transform; build step 0 on a device; Jan's real-device test before merge; no kill switch, so a revert is the fallback |
| The toolbar signal does not change in iOS 26 Compact | both the measured signal and the scroll-direction + delay fallback are built; Jan's iPhone test in the three tab layouts is a merge gate; if neither works, Jan decides |
| Android with a bottom address bar (Chrome setting, Samsung Internet) swallows taps on the permanent bar | checklist item 8; a failure goes to Jan |
| Turbo visit while Safari's toolbar is folded | the state comes from the viewport on `turbo:load`/`pageshow`, never "shown" by default; checklist item 2 |
| Safari 26's floating toolbar tints from fixed bottom content | `visibility: hidden` when hidden; solid white bar background with a hairline |
| A fixed bottom element missed in the inventory sits under the bar | `BottomAnchoredElementsTest` (static, SCSS + inline styles, allowlist with reasons) |
| Keyboard open but `--tab-bar-height` still full (lifted bars float above the keyboard) | one mechanism: classes on `<html>`, CSS derives the variable, the `:has()` focus rule zeroes it; no inline style from JS |
| The apps get a second bar or the new header | `is_web()` only, `WebTabBarTest` app UA cases, legacy header partial unchanged |
| Unscoped `.native-menu*` styles change the apps' sheets | before/after pixel diff of the apps' menu pages |
| Duplicate ids for Messages/Notifications or the admin items | one header, CSS placement; per-container prefixes; `WebSiteHeaderTest` checks for duplicate ids/testids |
| Header markup change breaks tests/goldens/canaries | ids and selectors the canaries use are kept; goldens re-recorded and named |
| Japanese/French labels overflow at 992 px on Windows | the Windows-like desktop pass; ja "マーケット" pre-approved; anything else to Jan |
| Membership/Trial and Register lose visibility on phones (utility row hidden) | baseline + day 3/7/14 comparison; money-related changes go to Jan |
| Page weight of the server-rendered ☰ dialog on every page | ~40 links, closed `<dialog>`; bytes measured on a desktop and a phone page |
| CLS from the bar or a changed header height | critical CSS skeleton + per-layout `--header-height` fallbacks; Lighthouse CLS on hub/puzzle detail before/after |

## Decisions (2026-12-09)

Decided like Jan's product lead: Jan's picks of 2026-12-08 and CLAUDE.md/memory first, then the platform-native, simpler
and reversible option. **Needs Jan** marks only what touches money (built with the safe default, listed for him).

| # | Question | Decision | Why | Needs Jan |
|---|---|---|---|---|
| 1 | Web URL of the You page | The apps' tab words: `/en/me`, `/de/ich`, `/es/yo`, `/fr/moi`, `/ja/マイページ`, cs `/muj-prehled` | Web words = the apps' words (Jan's pick); cs "já" would be `/ja`, the Japanese homepage; noindex, so low stakes and easy to change | no |
| 2 | Spanish "Puzzles" everywhere (and with the navigation or separately?) | Already decided by Jan (proposal Q5). All "puzles" in `messages.es.yml` (44 lines) and `emails.es.yml` (3) change in this PR, with a Search Console before/after for the es brand pages | One word across the site; titles change, URLs do not, so the SEO risk is low and a split would leave the site saying two words for weeks | no |
| 3 | The "Send feedback moved here" hint | `FeedbackMovedHint::UNTIL` = deploy + 14 days; removed by a `docs/TODO.md` follow-up; **signed-in players only**, `is_web()` only, absolutely positioned, once per browser | Proposal's two weeks; a first-time guest never saw the old link; no layout shift on the 320 px bar | no |
| 4 | Japanese Marketplace label / fallback when a 992 px cell fails | Full word first. A Windows-like desktop pass (17 px scrollbar, Rubik blocked) runs in the matrix; if a ja cell fails, "マーケット" (pre-approved in proposal Q8). Tighter gaps at 992-1099 are a plain layout fix. Hiding Stopwatch or moving the breakpoint is **not** pre-approved and goes to Jan with the screenshot | The full word is clearer; the short label is the only fallback Jan already accepted; moving the breakpoint would change his decided split | no |
| 5 | Cookie banner and stopwatch pill | Nothing to build: neither exists in the code. `BottomAnchoredElementsTest` lifts any future one | A running-stopwatch pill would be a new feature, out of scope | no |
| 6 | Active place outside the five | As proposed: marketplace → Puzzles; events, leaderboards, another player's profile → Community; the viewer's own pages → Me; Messages, Notifications → none | The proposal's "Where each thing lives", accepted by Jan; the Community page already links Leaderboards and Events (`People`/`Facts` components), so the lit tab is honest | no |
| 7 | Shared list's form | Keep `_account_menu_items.html.twig` with a group per item | As decided; a PHP service is a bigger change than decided | no |
| 8 | Apps' Spanish title vs tab label until the next build | Accept the short mismatch ("Puzzles" title, "Puzles" tab) | No build is triggered (Jan's rule); one cosmetic word for a few weeks | no |
| 9 | `ladder.link_to_hub` | Delete the key (6 locales) and its line | False since phase 1; the Community page links the ladder itself | no |
| 10 | Preview on the LAN over http | Yes: `-p 0.0.0.0:18092:8000` only for the test session, scratch DB with fixtures (no real data), stopped after; the PWA item is checked after the deploy | Jan asked for the LAN test; fixture data only; an https tunnel adds a moving part for one checklist item | no |
| 11 | Desktop panel card link | The public profile (as today's "My profile") | Familiar; the panel already holds the whole You list, so the You page needs no desktop link | no |
| 12 | Push notifications in the Account group | Add as an **apps-only** Account item (`is_native_app()`, `APP_ONLY` in the parity test) | It is in the proposal's Account row Jan accepted; the page is built (`push_notification_settings`), so CLAUDE.md's "never list unbuilt features" does not apply; web push does not exist | no |
| 13 | Guests tapping Add or Me (bar gone on sign-in pages; a web sign-in gate?) | Guests' Add and Me go straight to `login` with `return`; the sign-in pages keep no bar; no web gate page | Sign-in pages are on Jan's exclusion list; going to sign-in is the web convention and today's behaviour of + Add; a gate is a new route and template (fewer layers); can be added if Jan's phone test finds the jump jarring | no |
| 14 | Revert window vs Phase 2 | Phase 2 does not wait, but it must not edit this phase's navigation files during the two-week watch (or it waits) | "Go and build now"; keeps "revert the merge commit" clean | no |
| 15 | Who compares the baseline metrics, when, and what triggers a revert | The deploying Claude session, on day 3, 7 and 14, from production read-only data; revert on a confirmed swallowed-tap/add-result bug not fixable the same day or phone-web results −20 % for 3 days; feedback −30 % → the word next to the icon at ≥ 1400 px | A revert is the only fallback, so it needs named triggers; the feedback contingency is the proposal's own | no |
| 15b | Revenue/sign-up thresholds (trial starts, Membership views, guest registrations from phones) | Measured and reported; a drop of more than 20 % goes to Jan with options - no change on our own | Money: Jan decides | **yes** |
| 16 | Community page links Leaderboards and Events? | Yes, it already does (spotlight "fastest" → `ladder`/`ladder_country`; facts → upcoming `events`); no new row | Checked in the code | no |
| 17 | Moderators' dot on ☰ | **No dot**; the counts stay on the ☰ Moderation/Admin tiles | Today's key icon has no badge; production queues are rarely empty, so the dot would always be on; a "new since last open" dot needs new state - `docs/TODO.md` if moderators ask | no |
| 18 | iPad landscape gets the desktop bar | Intended (the split is by width); an iPad is in the device test (portrait + landscape); detection by media features, never by UA | iPadOS sends a Macintosh UA; Jan decided the width split | no |
| 19 | Feedback glyph vs the apps' Messages bubbles | Keep the decided single speech bubble `bi-chat-left-text`; web Messages keeps its envelope; tooltip, `aria-label` and the hint explain it; the feedback watch catches confusion | Jan picked "speech bubble"; one bubble with lines differs from the apps' two bubbles; changing glyphs is reversible later | no |
| 20 | Landscape phones | A compact bar (icon with the label beside it, ~40 px) under `(orientation: landscape) and (max-height: 500px)`, safe-area left/right padding | iOS HIG compacts tab bars in landscape; keeps the screen usable; CSS only | no |
| 21 | ☰ open: tab bar visible or covered | Covered by the backdrop (`showModal()` top layer, as the apps' sheet); backdrop click closes; ✕ kept; scroll locked, `overscroll-behavior: contain` | Platform-native modal sheet; the mockup is superseded | no |
| 22 | Trial badge visibility on phones (a dot on Me while a trial is available?) | **No dot** (as decided: Membership under Me → Account, with the badge); trial starts and Membership views from phone web are measured (15b) | Jan decided "Membership moves under Me on phones"; a dot is a money/UX call for him | **yes** |
| 23 | ja/fr at 992 px on Windows - which fallback is pre-approved | Only ja "マーケット" (see 4); nothing else without Jan | Only that one was in a proposal Jan accepted | no |
| 24 | Spanish brand titles with the navigation or separately | With the navigation (see 2), Search Console before/after | One word; low risk; no URL change | no |
| 25 | Short vs full labels (blocker) | One label per item = the tile label, in all three renderers; the parity test compares label text | "Exactly the same names" (Jan); keeps the apps' You page words unchanged | no |
| 26 | Keyboard rule vs `--tab-bar-height` (blocker) | One mechanism: classes on `<html>`, CSS derives the variable, the `:has(…:focus)` rule zeroes it under `(pointer: coarse)`, never while focus is in the bar; JS writes no inline style | A body-level rule cannot reset an inline variable on `<html>` | no |
| 27 | Sheets lifted or covering | Only persistent bars are lifted; modal sheets (XP recap, player card, events filter, puzzle filter if modal-level) cover the bar | iOS and Material modal sheets sit over the navigation bar | no |
| 28 | Browser detection | Feature detection + viewport measurement, never the UA string: the bar follows Safari's toolbar only on iPhone-class WebKit (`-webkit-touch-callout`, < 744 px); standalone PWA wins (permanent); iPad, Android (Chrome's safe-area pattern) and pointer devices: permanent | Task point 2 names three behaviours (hide with iOS Safari's toolbar, Android safe-area pattern, permanent PWA); iPadOS's Mac UA breaks UA rules; Android keeps a permanent bar as decided | no |
| 29 | Android browsers with a bottom address bar (Chrome setting, Samsung Internet) | Permanent bar as on every Android browser; tested in checklist item 8; a swallowed tap there goes to Jan | Keeps Jan's Android rule; real-device evidence first | no |
| 30 | Which iOS signal works (iOS 26 Compact may not change `innerHeight`) | The build ships both the measured signal and the scroll-direction fallback; Jan's iPhone test in Safari's Compact, Bottom and Top tab layouts is a **merge gate**; if neither avoids the swallowed tap, the PR stops for Jan | Cannot be verified headless; Jan already tests on real phones before merge | no |
| 31 | No-"Hub" guard | `NavigationWordsTest` matches translation **values** only (keys like `wjpc.hub` stay); today every "hub"/"ハブ" value is one of the keys this phase rewrites (grep 2026-12-09), so the allowlist is just "GitHub" | Pins the rename without false alarms | no |

## As built (2026-12-09)

As-built design doc: [`../navigation-web.md`](../navigation-web.md) (files, behaviour, the deviations decided in the build:
the bottom offset instead of a transform for bars that animate their own transform, no popstate Back guard, a one-column
fold per grid, a slimmer utility row). Rule summary: `.claude/rules/features/navigation.md`.

**Matrix** on the real implementation (the worktree's preview, fixture data, headless Chrome with device-metrics
emulation, touch on below 992 px): the FAQ page in each locale, guest / signed in as the admin fixture (key menu,
Insights, XP, Member, unread badges, the "moved here" hint). A cell passes when nothing scrolls sideways, no place, tool
or utility link overlaps another or leaves the viewport, no place or tab label is clipped (tab labels at most two
lines), every tab and header tool is ≥ 44 px tall, the hint stays on screen, the tab bar shows below 992 and never above.
Screenshots and `result.json` in the session scratchpad (`home-feed/phase-1b/matrix/`). Guest / signed in:

| Locale | 320 | 360 | 390 | 430 | 768 | 992 | 1024 | 1280 | 1440 |
|---|---|---|---|---|---|---|---|---|---|
| en | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass |
| cs | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass |
| de | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass |
| es | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass |
| fr | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass |
| ja | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass | pass / pass |

Windows-like desktop pass (992, 1024, 1280, 1440 with a 17 px scrollbar and Rubik replaced by Arial): 48/48 pass.

Extra checks: the add-result form at 390×844, 375×667 and 320×568 with the iOS Safari and Android Chrome user agents
(touch emulation, `pointer: coarse`): a focused text field hides the bar and sets `--tab-bar-height` to 0, blurred the
Save button scrolls clear above the bar. The apps' ☰ sheet, More page and You page rendered before and after with the
iOS and Android user agents at 320 / 390 in de and ja: differences only from the decided order, headings and the new
apps-only Push notifications item. Extra cells (en fr de ja, guest and signed in): 280 px (icons-only tab bar, the
feedback icon leaves the top bar), landscape 844×390 (the compact bar), a 200 % root font (the top bar and tab bar glyphs
are in pixels; the FAQ's long e-mail address overflows the page itself - not the navigation), the notifications dropdown
open at 320 px; the avatar panel fits a 1280×768 and a 992×768 screen. **Japanese at 992 px on a real Windows machine
is still for Jan to check.**

### Inner scroller (2026-12-09, Jan's pick after LinkedIn's mobile web)

**Why.** Jan compared sites on his iPhone and loved LinkedIn's: Safari's address bar and toolbar never fold there,
because the page scrolls inside its own box, not the document. With a static Safari toolbar the site's own bars sit
still above it, and no tap is swallowed by Safari "bringing the toolbar back". On LinkedIn's Home the header and the
tab bar slide away while scrolling down (smooth, since Safari's toolbar does not animate at the same time); on the other
tabs the bar simply stays.

**Layout** (phone web only: `is_web()`, < 992 px, a page with the bar - not the chat, which sizes itself; desktop,
tablets ≥ 992, the apps and the `hide_tab_bar` pages keep the document scroll, the wrapper is `display: contents`
there):
- `base.html.twig` opens `<div id="page-scroller" class="page-scroller" data-controller="page-scroller">` before the
  sandbox banner and closes it after the footer; the skip link stays first in `<body>`. Then the restore script
  (`_page_scroller_restore.html.twig`), then the tab bar (moved out of `_site_header.html.twig`). The apps' markup is
  unchanged (`NativeWebChromeTest` untouched) - only the shared critical `<style>` in `<head>` gained rules that never
  match there; the web goldens of the round results were rewritten.
- `body` = the screen (`100dvh`, `overflow: hidden`); the scroller fills it (`overflow-y: auto`, `overscroll-behavior-y:
  contain`, `position: relative` - the containing block of whatever is absolutely placed in the page, which otherwise
  stretched the document to 3051 px and would not scroll with the page), pads its end by the bar.
- **Deviation from the brief** ("header / scroller / bar as a flex column"): the scroller is as tall as the screen, the
  header stays `sticky` *inside* it and the bar sits *outside* it over its end, `position: absolute` in the body (the
  screen, which never scrolls). A scroller that starts below the header would offset every `top: var(--header-height)`
  / `scroll-margin-top` of the site (about 40 rules plus the JS of the data import, the events page and the compact
  bar) twice, and in "hide" mode a header or a bar that slides away from a flex column leaves a blank strip; here the
  content shows through where they were. Not `position: fixed` (iOS 26.0 drew bottom-fixed bars halfway up the screen
  with Reduce Motion + Prefer Cross-Fade Transitions - the research for Jan), not a flex item with a negative margin
  either (tried: the bar's real height - its 1 px border, landscape - never matched the margin, the scroller came out
  1-17 px short). Outside the scroller mode (desktop, the chat, `hide_tab_bar`) the bar stays fixed as before.
- **Nothing can scroll the document:** `html` and `body` are `overflow: hidden` at the screen's height (WebKit 240861: a
  vertical swipe starting on a sideways strip can still fold Safari's toolbar if there is any document scroll at all),
  and every sideways strip of the site's styles (`overflow-x: auto`, 19 files, plus Bootstrap's `.table-responsive`)
  got `overscroll-behavior-x: contain` - the x axis only: a y `contain` on a strip could keep a vertical swipe from
  reaching the page's scroller. These rules are in the shared stylesheet, so they reach desktop and the apps too: a
  trackpad back-swipe that starts on a table or a chip strip at its edge no longer navigates back (on purpose: no
  accidental Back while scrolling a table sideways). Only on screens (`@media screen`): a printed page is narrower than 992 px as well and
  prints whole (measured with print media emulation).
- Locks: `body.modal-open`, `body.global-search-shown`, `html.site-menu-open`, `html.ev-sheet-open` hold the scroller
  (`overflow-y: hidden`, which keeps its position). `scroll-behavior: smooth` like the document (app.scss).
- Measured in headless Chrome (iPhone/Android user agents, touch): document `scrollHeight` = viewport height at 320 and
  390 px on Home, Puzzles, Community, FAQ, sign-in, events, hub, You, the add form, messages; nothing sideways; the bar
  at the bottom, the header at the top; at 1280 and with the iOS / Android app user agents no scroller, the document
  scrolls; the stopwatch (`hide_tab_bar`) scrolls the document.

**Scroll code** goes through `assets/page_scroller.js`: `scrollRoot()` (the wrapper while it scrolls, else
`document.scrollingElement`, looked up per call - a Turbo visit replaces it), `pageScrollY()`, `scrollPageTo/By()`,
`onPageScroll()` (a capture listener on window, filtered to the page's own scroll). Switched: `events_page_controller`
(scroll position ×5, its listener, scrollTo), `comparison_table_controller` (listener), `toggle_filter_controller`,
`tabs_controller` (also `offsetTop` → rect + scroll), `auth_disclosure_controller`, `round_seating_controller` ×2,
`data_import_answers_controller` ×2, `data_import_times_frame_controller` ×2, `pwa_lifecycle_controller` (pull to
refresh of the installed app). Left alone on purpose: `scrollIntoView` everywhere and IntersectionObservers without a
root (both work through the scroller), the `capture: true` window listeners (`data_import_settle`,
`event_manage_menu`, `players_card` - they hear the scroller), `chat_viewport_controller` (undoes Safari's pan of the
document on the chat page, which has no scroller), `puzzle_load_more_controller`'s restore (apps only), the
`native_*` modules (apps), `live_results` / displays / participants sheet / analytics studio (own layouts, no bar).
Also: `#top` links ("Back to top" of the puzzle list - the document's top to a browser) scroll the scroller; an open
flatpickr calendar (appended to `<body>`) is placed again while the page scrolls (it stayed behind its field - measured
419 → 339 with the field 372 → 292). TomSelect dropdowns and Bootstrap/Popper menus sit in the page and follow.

**Back lands where you were.** A browser restores only the document's scroll. Each history entry gets a key in
`history.state.mspScrollKey` (merged into Turbo's state on connect and again on `turbo:load` - Turbo rewrites its state
on start and after a redirect); the controller writes the scroller's position under it to sessionStorage
(`msp-page-scroll`, the last 50 entries) while scrolling (150 ms), on `turbo:before-visit`, `turbo:before-render`,
`pagehide` and when the tab is hidden. app.js turns a Turbo Back/Forward into a full load, which wipes history.state:
`rememberBackTarget()` leaves the target entry's key and address in `msp-page-scroll-next` first. The inline script
right after the scroller (stylesheets are render-blocking, so the scroller is laid out) reads that key - or, after a
Back/Forward or a reload the browser did itself, the key still in `history.state` - and sets the position before the
first paint. Pictures and live components that grow in later are followed (ResizeObserver) until the position is
reached, the visitor touches the page, or 4 s pass. A Turbo forward visit starts at the top (a new body, the script
carries `data-turbo-eval="false"`); a bfcache restore keeps everything by itself. Measured: Puzzles at 1800 → a puzzle
→ Back = 1800; reload at 900 = 900; Puzzles 900 → Community (top) 400 → Back = 900 → Forward = 400.

**Modes, one switch** (until Jan picks; then the losers and the switch go): `?navmode=hide|home|page|always` on any
address stores the choice in localStorage `msp-navmode` (`always` forgets it); `_web_nav_mode.html.twig` puts
`navmode-hide` / `navmode-home` / `navmode-page` on `<html>` before the first paint.
- **always** (default): the box, header and bar always on screen.
- **hide**: on every page with the scroller, a scroll down of 16 px slides the header up and the bar down (`transform`
  only, 0.22 s, compositor; the scroller keeps its size, so nothing below moves) and, once out of sight, the bar gets
  `display: none` (`nav-chrome-gone`; iOS 26 Safari tints its toolbar from a wide element at the bottom even when it is
  moved away or transparent - taken off again, laid out below the screen, before it slides back); a scroll up of 40 px
  brings them back; always shown near the top, at the end, on focus inside them, after every visit; no motion under
  reduced motion. Not changed while hidden: `--tab-bar-height` (bars lifted above the tab bar keep their place, a gap
  below them) and the `top: var(--header-height)` of sticky sub-bars (they keep the header's room) - fine on Home,
  which has neither.
- **home**: the same, only on Home (`hub`, `homepage`; `data-page-scroller-home-value`) - LinkedIn's split.
- **page**: no box (every scroller rule carries `:not(.navmode-page)`; the wrapper is `display: contents`), the document
  scrolls as before this change: the bar fixed, always on screen, one height in a browser tab (no home-indicator room,
  it would change with Safari's folding toolbar; an installed app keeps it), the body pads its end. Safari's own
  pull-to-refresh and status-bar tap - and the swallowed first tap after a scroll Jan wanted gone. Measured: document
  3548 px, the bar fixed at 787-844 and the header at 0 after scrolling 1500, our pull-to-refresh never starts.

**Our pull-to-refresh in the box** (Jan: "very important"): the installed web app's (`pwa_lifecycle_controller.js` +
`assets/pull_to_refresh.js`, tested under node) now also runs on the phone web while the page scrolls in its box:
pulling down at the box's top shows the arrow/spinner below the header following the finger (damped, `transform`
only), released past about 100 px of finger travel (70 px damped - the installed app's own damping asks for ~255 px)
it reloads by a Turbo replace visit (the installed app keeps its full reload). Installed only where the page scrolls
in the box when it starts (not in "page" mode, not on the chat - measured: no indicator, no listener). Never while
the box is scrolled (start or during), sideways or diagonal, with a second finger, with a modal / sheet / ☰ / the
search open, on a page whose form was touched (`input`/`change` inside a form - the add-result form: like the apps'
`data-native-prevent-pull-to-refresh`) or is being typed in, under a running clock, in "page" mode, on the chat (no
box), above 991 px. Reduced motion: no glide, a slower spinner. Measured (signed in): Home, Community, a puzzle page
and Puzzles - an 80 px pull nothing, a 120 px pull one `replace` visit; at 500 px, with ☰ open, after typing in the
add form (text kept), in "page" mode → none.

**The status-bar tap (`?navtap=1|0`, localStorage `msp-navtap`, class `navtap`; experimental):** iOS scrolls only the
document to the top on a tap on the clock. With `navtap` the box mode keeps the document one pixel taller than the
screen (the body's 1 px top margin - the reboot forces a body's top padding to 0 below lg; `html` scrolls, `overflow:
auto`) and parked at `scrollY = 1` (the inline restore script before the first paint, the controller on load, resize
and after the keyboard). Swipes go to the box (`overscroll-behavior: contain`), so the document moves only by that tap:
`scrollY` 0 → the box glides to the top (a jump under reduced motion), the bars show, and 450 ms later (iOS's own glide
of the document is over) the document is parked at 1 again. A 0 that is no tap only parks again: with an overlay open
(☰, a modal, the search, a sheet - they also lock `html` then) or a field focused or left in the last 1.5 s (iOS
settling after the keyboard); the bar (outside the box) has `touch-action: none`, so a drag on it never moves the
document. Measured headless: parked at 1 of 845; a swipe moves the box (403), never the document (1); a drag on the
bar and a drag inside the open ☰ leave the document at 1; the document set to 0 → box 0, document 1 again; the same
right after a field was left → box kept at 900. **The risk Jan tests:** the 1 px of
document scroll may let Safari fold its toolbar again (and WebKit 240861's sideways-strip swipe has a document to
scroll); then `navtap` stays off.

**Re-tap** (the apps' F11): a tap on the lit tab with the page scrolled glides it to the top (a jump under reduced
motion); at the top the tab's link is followed as before.

**iOS 26 Safari's tab layouts** (Settings > Apps > Safari > Tabs - Compact pill, Bottom, Top): the document never
scrolls, so `env(safe-area-inset-bottom)` stays the same per layout and the bar pads for the home indicator again
(Top). What covers the layout viewport's bottom without a CSS unit saying so - the Compact pill, if the visual viewport
ends above it - is measured by `web_tab_bar_controller.js` on resize (never on scroll, never while a field may have
the keyboard, never zoomed, never more than 160 px) as `--viewport-bottom-gap`; the bar stands on it and
`--tab-bar-height` includes it. Which values Safari 26 really reports per layout is not known from here: **`?navdebug=1`**
shows a readout (innerHeight, visual viewport height/offsetTop/scale, safe areas, 100dvh/svh/lvh/vh in px, scrollHeight,
the gap, `--tab-bar-height`, the bar's box; kept for the tab, `?navdebug=0` ends it; `assets/nav_debug.js`, its own
chunk) for Jan's screenshots in each layout.

Research for Jan (2026-12-09): LinkedIn (`main#workspace`) and Threads (`div#scrollview`) scroll an inner box; on
iOS 26 `100dvh` ends above Safari's toolbar and `env(safe-area-inset-bottom)` is 0 while the toolbar covers the bottom
(so the body uses `100dvh` and the gap is expected to read 0 there); iOS 26 ignores `theme-color` and samples fixed or
sticky elements at the bottom for the toolbar's tint (our white bar = a white toolbar). **Not added:**
`interactive-widget=resizes-content` in the viewport meta (Android Chrome): it makes the keyboard shrink `innerHeight`
too, and the bar's keyboard rule tells the keyboard by the visual viewport being smaller than `innerHeight` - the bar
would stay on the keyboard. Chrome brings a focused field into view without it (the add form walk).

**Safari's own pull-to-refresh and status-bar tap** are gone in the box (the document never scrolls; LinkedIn has
neither). Given back: our pull-to-refresh (above), the re-tap of the lit tab, and - to be tried - `navtap`. "page" mode
keeps Safari's own.

**Not verifiable headless:** Safari's toolbar itself (also with `navtap`'s 1 px), the real status-bar tap, iOS's
keyboard pan (the controller takes a pan left after the keyboard closes back to 0, or 1 with `navtap` - checklist item
4), the Compact pill's numbers (item 2), the feel of our pull-to-refresh against Safari's.
