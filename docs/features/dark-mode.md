# The dark look

What the website does (as built). The apps' own bars and screens: `docs/features/mobile-apps/dark-mode.md` (comes with their
part). Closed for everybody today: `DARK_MODE` in [feature_flags.md](feature_flags.md). The dark sheet itself, the page
"Appearance" and the first message are not built yet.

Decided by Jan, 2026-12-27: dark blue; it follows the device by itself; the choice Automatic / Light / Dark is kept per phone
or browser, never on the account.

## Who decides

`Services\PageAppearance::look()` answers light, automatic or dark for every answer of the server. The first step that fits
wins:

1. **The page never turns** - online event pages (`OnlineEventPages`, until March 2027) and the admin → light. Displays,
   prints, embeds, the Puzzled story, the studio and the organisers' guide have layouts of their own, without the dark sheet.
2. **Not open for this person** (`DARK_MODE`), or the build has no sheet `dark` → light.
3. **An app that cannot paint its bars dark** (no bridge component `appearance` in its user agent, 1.3 and older) → light.
4. **In an app that can** → always automatic: the page tells the shell the choice, the shell turns its web view, and the
   page follows without a new load.
5. **On the web** the browser's cookie: Light → light, Dark → dark, nothing or Automatic → automatic.

An error page asks about the address that was asked for, so an online event's error stays light too. While `admins`, a page
not found is light for an admin as well: the site does not know yet who asks.

## What a page carries

`dark_sheet_media()` in `base.html.twig` is null (light: the page has not one byte more than before), the device's question
`(prefers-color-scheme: dark)`, or `all`. The same value stands on all of these, so they turn together:

- the link of the sheet `dark`, right after the site's own: **there or not there**, tracked by Turbo (`reload`). So going
  between a dark and a light page is a full load, and a light page never keeps the sheet. Never `disabled` and never an empty
  file: `_asset_self_heal.html.twig` would take it for a broken one and load the page again and again. Never a script that
  changes the link: every later visit would be a full load and a 422 answer would lose the typed text;
- the colours before the sheets arrive (`_dark_look.html.twig`; `FirstPaintColoursTest` compares it with the light ones);
- `theme-color` and, for the scrollbars and the browser's own fields, `color-scheme`;
- the logo in the header and the footer (`_logo_by_look.html.twig`): a `<picture>` with `img/speedpuzzling-logo-dark.svg`, our logo with one
  clean pale edge (the apps use the same file). A light page has the plain `<img>`;
- a colour in a page's own `<style>`, once more for the dark: the viewer's row in a league (`league/_viewer_rows_style.html.twig`,
  `AppearanceTest`).

Scripts never ask for the look at the start: they ask `matchMedia()` with the link's own `media` and listen to its change.

## Pages with their own `<html>`

They have nothing of `base.html.twig`, so each includes the parts of `_dark_look.html.twig` itself: signing in from the apps
(`native/confirm_sign_in`, `native/auth_callback`, shown in the system browser, where the browser's cookie or the device decides, not
the app's choice), a third-party app's consent (`oauth2/consent`), the apps' side menu (`native/side_menu`). Two small pages have no
sheet of the site and take only the bars and the colours before the sheets: a one-time link used twice (`native/browser_ticket_used`)
and `asset-recovery`, which has to work without any of our files.

**Pages that stay light** on purpose - `DarkLookLayoutsTest` holds the same list with a reason for each, and a new layout is in it or
carries the look:

- printed: `collections/labels`, `league_manage/puzzle_plan_print`, `live_results/competition_tags`, `live_results/name_tags`,
  `online_rounds/links_qr_sheet`, `print_round_tables`, `seating/print`;
- venue screens and streams: `competition_display/display`, `competition_display/not_found`, `online_program/page`,
  `online_program/gone`, `online_broadcast_seat/page`, `online_broadcast_seat/gone`, `analytics_studio/layout`;
- frames on an organiser's website: `standing/embed`, `standing/embed_not_found`, `league/embed`, `league/embed_not_found`,
  `league/ranking/embed`;
- results entry at an event, as it is until March 2027: `live_results/_layout`;
- a design of their own: `puzzled/story`, `organizer_guide`;
- seen by nobody or only by us: `profile_link/preview` (meta tags for chat apps), `sandbox/gate`.

The offline page of the service worker (`public/offline.html`) is a fixed file that cannot ask the server. It follows the device
by itself and a small script in it reads the cookie. It does not know `DARK_MODE`, so it came together with `everybody`.

## The choice

`POST choose_appearance`, field `look` = `auto`, `light` or `dark`, `return` = the page to go back to (`ReturnUrl`). It sets the
cookie `msp_look` (`Value\AppearanceCookie`): one word, a year, nothing about anybody. A missing or unknown word is automatic.
404 while the look is not open for this person. No CSRF token: a stranger could at most change a colour, and the token would
start a session for every guest.

**Shared caches.** A guest's page may be stored for everybody (`AnonymousCacheHeadersSubscriber`). Automatic is the same page
for all; a request that carries `msp_look` is answered `private`. Today nothing in front of the site stores pages. Whoever
turns that on also has to keep requests with this cookie away from the stored pages ([seo/cloudflare.md](seo/cloudflare.md)).

## What the apps are told

- **Event `connect` of the bridge component `appearance`**, on every visit, Back and a kept copy included
  (`native/_appearance.html.twig`, `native_appearance_controller.js`): `setting` = `auto`, `light` or `dark`, `page` = `light` on
  a page that never turns, else empty. `setting` is read from the cookie at that moment, because a copy kept from before
  the choice would bring the old one back. It can come a moment after the page has loaded: the bridge is a file of its own.
- **The address:** `look: light` in the path configuration for the online event pages and for the layouts that never turn
  (`NativePathConfiguration::LIGHT_LAYOUT_ROUTES`), known before the page is asked for. Always whole addresses: the printed
  labels begin like every page of a collection.
- **A page that says nothing is light and makes the shell forget the setting** - so closing `DARK_MODE` reaches the apps. An
  address with `look: light` does not. That is why every layout an app can open tells the shell, or its address says it, or it
  stands in the list of layouts no app opens (`AppearanceLayoutsTest`). The offline page tells nothing: the apps never show it.
