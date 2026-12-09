---
paths:
  - "templates/_site_header.html.twig"
  - "templates/_web_tab_bar.html.twig"
  - "templates/_site_menu_dialog.html.twig"
  - "templates/_site_menu/**"
  - "templates/_account_menu_*.html.twig"
  - "templates/_feedback_link.html.twig"
  - "templates/_tab_icon.html.twig"
  - "templates/you.html.twig"
  - "templates/native/_legacy_*.html.twig"
  - "src/Services/Navigation/**"
  - "src/Twig/NavigationTwigExtension.php"
  - "src/Controller/YouController.php"
  - "src/Value/FeedbackMovedHint.php"
  - "assets/controllers/web_tab_bar_controller.js"
  - "assets/controllers/page_scroller_controller.js"
  - "assets/page_scroller.js"
  - "assets/nav_debug.js"
  - "templates/_page_scroller_restore.html.twig"
  - "templates/_web_nav_mode.html.twig"
  - "assets/controllers/site_menu_controller.js"
  - "assets/controllers/feedback_hint_controller.js"
  - "assets/styles/_site-header.scss"
  - "assets/styles/_web-tab-bar.scss"
  - "assets/styles/_site-menu.scss"
  - "docs/features/navigation-web.md"
  - "docs/features/home-feed/phase-1b-navigation.md"
---

# Web navigation (phase 1b of Home feed + Community, Jan's picks 2026-12-08)

As built: `docs/features/navigation-web.md`; design, decisions and the matrix: `docs/features/home-feed/phase-1b-navigation.md`.
The web navigates like the apps: **Home · Puzzles · Add · Community · Me**, in the apps' words. Keep it simple - Jan
disliked the October sidebar rework; item order and naming are tuned by Jan later.

- **One header for every width** (`_site_header.html.twig`, web only via `is_web()` in `base.html.twig`): ≥ 992 the
  utility row (key menu, Membership + Trial badge, Feature requests, FAQ, language) and one bar `Home | Puzzles ·
  Marketplace | Community · Leaderboards · Events` + search, + Add, Stopwatch (signed in), Send feedback, Messages,
  Notifications, avatar; < 992 a slim top bar (logo, search, feedback, Messages, Notifications / Sign in, ☰). CSS
  decides what shows - **never render Messages or Notifications twice** (the Mercure stream replaces the count `#unread-badge-box` by id
  - only the count: it is rendered in the sender's request, so the link and its label stay in the page's language;
  `#unread-badge-container` is the older shells' header only; `BlocklistCanaryTest`/`NativeChromeTest` select the box).
  No "0" on Messages or the bell (the count is `hidden`). No id or test id twice in the chrome
  (`WebSiteHeaderTest`). Width rules: ≥ 1400 place icons + search field; 1200-1399 neither; 992-1199 full width,
  tighter (the overrides sit last in `_site-header.scss`). Active place = coral `#c22b2f`, hover = grey pill.
- **Active place** = `nav_place()` → `NavigationPlace::forRoute()` (one route → place map; marketplace → Puzzles,
  events (+ archive, series, organisers, leagues)/leaderboards/another player → Community, the viewer's own pages →
  Me, Messages/Notifications → none); the desktop link inside a place = `nav_sub_place()` →
  `NavigationPlace::subPlaceForRoute()` (marketplace | ladder | events) - the template never re-derives either.
  `NavigationPlaceRoutesTest`: every listed route name/prefix exists.
- **Tab bar** (`_web_tab_bar.html.twig`, < 992, tablets capped at 600 px): the apps' glyphs (`_tab_icon.html.twig` =
  the Android drawables' Phosphor paths) and `native_app.titles.*` labels. **State = classes on `<html>` only**:
  the server sets `has-web-tab-bar`, `web_tab_bar_controller.js` keeps it in step over Turbo visits and toggles
  `keyboard-closed`; `_web-tab-bar.scss` derives `--tab-bar-height` (0 only while a text field has focus on a touch
  screen and the visual viewport shows a keyboard - never for a `<select>`, never for an autofocus without a keyboard).
  **Always on screen otherwise, every browser** (Jan 2026-12-09 on real phones: hiding it together with Safari's folded
  toolbar jumped and lost the bar after a few scrolls - **never tie the bar to Safari's toolbar again**). The home-indicator
  room `env(safe-area-inset-bottom)` is back (constant: the document never scrolls) + `--viewport-bottom-gap` (iOS 26's
  Compact pill, measured on resize only); `?navdebug=1` = readout of what the browser reports (`nav_debug.js`, removable).
- **Phone web scrolls in `#page-scroller`, never the document** (LinkedIn's mobile web, Jan 2026-12-09; phase-1b doc
  "As built" → "Inner scroller"): < 992, `is_web()`, every page with the bar except the chat (`display: contents`
  everywhere else - desktop, apps, `hide_tab_bar`; screens only, print scrolls whole). The header is sticky inside it,
  the bar `position: absolute` in the body outside it (never fixed there: iOS 26.0); it is `position: relative` and must
  never get a transform/filter/contain/will-change. `html` + `body` never scroll (`overflow: hidden`); a new sideways
  strip (`overflow-x: auto`) gets `overscroll-behavior-x: contain`. **Read and move the page's scroll only
  through `assets/page_scroller.js`** (`scrollRoot()`, `pageScrollY()`, `scrollPageTo/By()`, `onPageScroll()`) -
  `window.scrollY`/`scrollTo` do nothing there; `scrollIntoView` and root-less IntersectionObservers just work.
  A new overlay that locks the page also locks the scroller (`_web-tab-bar.scss`). Back restores the position per
  history entry (`history.state.mspScrollKey`, sessionStorage, inline `_page_scroller_restore.html.twig`; app.js
  hands the key to its Back reload). Re-tap of the lit tab = to the top. Pull-to-refresh in the box =
  `pwa_lifecycle_controller.js` (never after a form was touched). Modes until Jan picks (then delete the losers):
  `?navmode=always` (default) / `hide` / `home` / `page` (no box - every scroller rule `:not(.navmode-page)`), `?navtap=1`
  (status-bar tap: 1 px document parked at 1) - `_web_nav_mode.html.twig`, `nav-chrome-away`/`-gone`.
- **Anything fixed/sticky at the bottom must use `var(--tab-bar-height`** or be allowlisted with a reason
  (`BottomAnchoredElementsTest`, SCSS + inline styles). Modal sheets cover the bar instead.
- **No bar** on pages with `{% set hide_tab_bar = true %}` (running stopwatch and **every page that
  empties `block header`** - `WebTabBarTest`). The apps never get the bar, the new header or the ☰ dialog.
- **☰ = the apps' site menu** (`_site_menu_dialog.html.twig`, a `<dialog>` + `showModal()`, `site_menu_controller.js`
  on `<body>`): the same parts as `native/more.html.twig` (`templates/_site_menu/*`: main tiles, Moderation/Admin with
  prefixed count test ids, Learn chips incl. Getting started + How progress works, language = the current page,
  help/legal). Server-rendered on every web page (crawlable; `SiteNavigationLinksTest`). No popstate Back guard: Chrome's
  CloseWatcher closes it on Android Back; a pushed entry would be a Turbo restore = a full reload (app.js).
- **One account list** `_account_menu_items.html.twig`: a group per item (puzzling / puzzles / data / account), one label
  per item, drawn by the desktop panel (`_account_menu_panel.html.twig`, variant C), the web and the apps' You page
  (`you.html.twig`, routes `you` and `native_you`) and `/more` of older shells - **same items, groups, labels, order**
  (`AccountMenuParityTest`; web only: Referral; apps only: Push notifications; apps' Membership under D5). The older
  shells' header and dropdown are frozen copies (`native/_legacy_*`, golden files in `NativeWebChromeTest`).
- **`.native-menu*` styles** live in `_site-menu.scss` under `:is(html.native-app, html)` (the old specificity, imported
  at the old place) - web overrides need three classes. `native_menu_controller.js` folds only the grid whose word does
  not fit (`is-one-column`).
- **Send feedback** = `_feedback_link.html.twig` everywhere (current page as `url` unless `no_analytics`, the modal for a
  player, nofollow); the "moved here" hint for signed-in players until `FeedbackMovedHint::UNTIL` (remove after).
- Statements: the header adds none (`HeaderQueryBudgetTest`; one `queue_counts` for key menu + ☰).
