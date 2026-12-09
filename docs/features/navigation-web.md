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
| ☰ | `templates/_site_menu_dialog.html.twig`, `templates/_site_menu/*` (shared with `native/more.html.twig`), `assets/controllers/site_menu_controller.js`, `assets/styles/_site-menu.scss` |
| Account list | `templates/_account_menu_items.html.twig`, `_account_menu_macros.html.twig`, `_account_menu_panel.html.twig`, `templates/you.html.twig`, `src/Controller/YouController.php` |
| Active place | `src/Services/Navigation/NavigationPlace.php`, `src/Twig/NavigationTwigExtension.php` (`nav_place()`, `feedback_moved_hint()`) |

## How the tab bar behaves

- State only as classes on `<html>`: `has-web-tab-bar` (server; kept in step over Turbo visits by the controller),
  `tab-bar-hidden`, `keyboard-closed`. CSS derives `--tab-bar-height` - 0 while hidden, and on touch screens while a text
  field has focus (the keyboard) unless `keyboard-closed`.
- iPhone-class WebKit (`-webkit-touch-callout`, < 744 px, not standalone): visible only while Safari's toolbar is
  expanded (the smaller remembered viewport height), with a scroll-direction fallback (12 px down hides, 48 px up +
  250 ms shows). The measured signal wins everywhere, also at the top of a new page whose toolbar is still folded; only
  without a signal the bar shows near the top and at the end of a page, and a new page keeps the last state. A rotation
  starts the measuring again. Android, iPad, pointer devices, PWA: permanent.
- Lifted above it (`var(--tab-bar-height)`): comparison launcher, collection selection bar, multiscan action bar,
  toasts (< 768), gallery select bar, membership sticky CTA, chat page height, data-import bars. Modal sheets cover it.
  `BottomAnchoredElementsTest` keeps the list complete.
- Not on: the running stopwatch, the sign-in pages, and every page that empties `block header` (`hide_tab_bar`).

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
