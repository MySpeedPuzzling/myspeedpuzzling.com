# Web navigation (as built, phase 1b of Home feed + Community)

Design, decisions, risks and the verification matrix: [home-feed/phase-1b-navigation.md](home-feed/phase-1b-navigation.md).
Rule summary for sessions: `.claude/rules/features/navigation.md`. The October 2026 design in
[navigation/](navigation/) was never merged and is replaced by this one.

## What the web has

| Width | Chrome |
|---|---|
| ≥ 992 px | Utility row (moderators' key, Membership + Trial badge, Feature requests, FAQ, language) + one bar: logo, `Home \| Puzzles · Marketplace \| Community · Leaderboards · Events`, search, + Add, Stopwatch (signed in), Send feedback, Messages, Notifications, avatar → panel (variant C). Guests: Sign in (+ Register ≥ 1200). Place icons and the search field ≥ 1400; full width and tighter at 992-1199 |
| < 992 px | Top bar: logo, search, Send feedback, Messages, Notifications, ☰ (guests: logo, search, feedback, Sign in, ☰) + the apps' tab bar Home · Puzzles · Add · Community · Me (tablets: 600 px, centred) |

- **Me** on the web = the You page (`/en/me`, cs `/muj-prehled`, de `/ich`, es `/yo`, fr `/moi`, ja `/マイページ`;
  noindex, robots.txt anchored with `$`). The desktop panel shows the same items, groups, labels and order.
- **☰** = the apps' site menu as a `<dialog>`: main tiles, Moderation/Admin (counts on the tiles), Learn chips (with
  Getting started and How progress works), the language of the current page, help and legal links.
- **The apps** keep their native bars; their You page shows the four group headings, their ☰ sheet starts with the main
  tiles, `/more` of older builds puts the main tiles above the player card. Older shells keep the old header byte for
  byte (`native/_legacy_header.html.twig`).

## Files

| Part | Files |
|---|---|
| Header | `templates/_site_header.html.twig`, `assets/styles/_site-header.scss`, `templates/_feedback_link.html.twig`, `assets/controllers/feedback_hint_controller.js`, `src/Value/FeedbackMovedHint.php` |
| Tab bar | `templates/_web_tab_bar.html.twig`, `templates/_tab_icon.html.twig` (Phosphor, MIT - `assets/icons/phosphor/`), `assets/styles/_web-tab-bar.scss`, `assets/controllers/web_tab_bar_controller.js` |
| Page scroller (phone web) | `templates/base.html.twig` (`#page-scroller`), `templates/_page_scroller_restore.html.twig`, `templates/_web_nav_mode.html.twig`, `assets/page_scroller.js`, `assets/controllers/page_scroller_controller.js`, `assets/nav_debug.js` (`?navdebug=1`, removable) |
| ☰ | `templates/_site_menu_dialog.html.twig`, `templates/_site_menu/*` (shared with `native/more.html.twig`), `assets/controllers/site_menu_controller.js`, `assets/styles/_site-menu.scss` |
| Account list | `templates/_account_menu_items.html.twig`, `_account_menu_macros.html.twig`, `_account_menu_panel.html.twig`, `templates/you.html.twig`, `src/Controller/YouController.php` |
| Active place | `src/Services/Navigation/NavigationPlace.php`, `src/Twig/NavigationTwigExtension.php` (`nav_place()`, `feedback_moved_hint()`) |

## How the tab bar behaves

- State only as classes on `<html>`: `has-web-tab-bar` (server; kept in step over Turbo visits by the controller),
  `keyboard-closed`; in "hide" mode `nav-chrome-away`. CSS derives `--tab-bar-height` - 0 on touch screens while a
  text field has focus (the keyboard) unless `keyboard-closed`. The one style written by JS: `--viewport-bottom-gap`
  (below).
- **Always on screen** in every browser, except under the keyboard (Jan 2026-12-09: hiding it with Safari's folding
  toolbar jumped and lost the bar - never tie it to Safari's toolbar again).
- **The phone web's page scrolls in its own box** (`#page-scroller`, < 992 px, every page with the bar except the chat):
  the document never scrolls, so Safari's address bar and toolbar never fold, the bars never move with them, and no tap
  is swallowed (LinkedIn's mobile web). The header stays sticky inside the scroller, the bar sits outside it
  (`position: absolute` in the non-scrolling body; fixed elsewhere). Code reads the page's scroll through `assets/page_scroller.js` (`scrollRoot()`, `pageScrollY()`,
  `scrollPageTo/By()`, `onPageScroll()`), never `window.scrollY`. Back lands where you were (a key per history entry,
  sessionStorage, restored before the first paint); a re-tap of the lit tab glides to the top; `#top` links and open
  flatpickr calendars follow the scroller. Design, audit and measurements: `home-feed/phase-1b-navigation.md` "As built"
  → "Inner scroller".
- **Modes until Jan picks** (`?navmode=hide|home|page|always`, localStorage): always (default) / the header and the bar
  slide away on a scroll down and back on a scroll up (every page / only Home) / page = the document scrolls as before.
  In the box: our pull-to-refresh (`pwa_lifecycle_controller.js`) and, with `?navtap=1`, the status-bar tap (a 1 px
  document parked at 1).
- **Room at the bottom**: `env(safe-area-inset-bottom)` (constant now that Safari's toolbar never folds - iOS 26's Top
  layout) + `--viewport-bottom-gap` (iOS 26's Compact pill, measured on resize from the visual viewport). `?navdebug=1`
  shows what the browser reports.
- Lifted above it (`var(--tab-bar-height)`): comparison launcher, collection selection bar, multiscan action bar,
  toasts (< 768), gallery select bar, membership sticky CTA, chat page height, data-import bars. Modal sheets cover it.
  `BottomAnchoredElementsTest` keeps the list complete.
- Not on: the running stopwatch and every page that empties `block header` (`hide_tab_bar`) - they keep the document
  scroll. The sign-in pages keep the bar (Me lit).

## Deviations from the plan, decided in the build

- **Lifting uses the `bottom` offset**, not a transform, for the fixed bars that already animate their own transform
  (selection bar, comparison launcher, multiscan): composing transforms would have fought their entry animations. They
  get `transition: bottom .25s` instead.
- **No `popstate` Back guard** for the ☰ dialog in browsers without CloseWatcher: popping a pushed entry is a Turbo
  restoration visit, which `app.js` turns into a full page reload. Chrome and Samsung Internet close the dialog on
  Android Back by themselves; iOS has no Back button.
- **One-column fold per grid** (`is-one-column`) instead of the whole menu: the apps' new "Push-Benachrichtigungen"
  folded the whole German You page into one column.
- The utility row is slimmer (32 px) so the desktop header stays at the old height (≈ 96 px).
- The "moved here" hint is remembered the moment it shows (once per browser means one page view), not only on its ×.
- The web chrome uses no `<h2>` (the panel's and the ☰ dialog's headings are `role="heading"`): pages and tests take
  the first `h2` as the page's own.
