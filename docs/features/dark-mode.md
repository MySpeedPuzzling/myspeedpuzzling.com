# The dark look

What the website does (as built). The apps' own bars and screens: `docs/features/mobile-apps/dark-mode.md`. Open for everybody
since app 1.4.0 came out: `DARK_MODE` in [feature_flags.md](feature_flags.md).

Decided by Jan, 2026-12-27: dark blue; it follows the device by itself; the choice Automatic / Light / Dark is kept per phone
or browser, never on the account.

## Who decides

`Services\PageAppearance::look()` answers light, automatic or dark for every answer of the server. The first step that fits
wins:

1. **The page never turns** - online event pages, the displays with their editor, the Results desk and the participants sheet (`OnlineEventPages::staysLight()`,
   until March 2027) and the admin → light. Displays,
   prints, embeds, the Puzzled story, the studio and the organisers' guide have layouts of their own, without the dark sheet.
2. **Not open for this person** (`DARK_MODE`), or the build has no sheet `dark` → light.
3. **An app that cannot paint its bars dark** (no bridge component `appearance` in its user agent, 1.3 and older) → light.
4. **In an app that can** → always automatic: the page tells the shell the choice, the shell turns its web view, and the
   page follows without a new load.
5. **On the web** the browser's cookie: Light → light, Dark → dark, nothing or Automatic → automatic.

An error page asks about the address that was asked for, so an online event's error stays light too. With `admins` a page
not found is light for an admin as well: the site does not know yet who asks.

## What a page carries

`dark_sheet_media()` in `base.html.twig` is null (light: the page has not one byte more than before), the device's question
`(prefers-color-scheme: dark)`, or `all`. The same value stands on all of these, so they turn together:

- the link of the sheet `dark`, right after the site's own: **there or not there**, tracked by Turbo (`reload`). So going
  between a dark and a light page is a full load, and a light page never keeps the sheet. Never `disabled` and never an empty
  file: `_asset_self_heal.html.twig` would take it for a broken one and load the page again and again. A script may change the
  link only into exactly what the server sends for the look that is chosen now ("A page from before the choice"). Anything else
  there makes every later visit a full load, and a 422 answer loses the typed text;
- the colours before the sheets arrive (`_dark_look.html.twig`; `FirstPaintColoursTest` compares it with the light ones);
- `theme-color` and, for the scrollbars and the browser's own fields, `color-scheme`;
- the logo in the header and the footer (`_logo_by_look.html.twig`): a `<picture>` with `img/speedpuzzling-logo-dark.svg`, our logo with one
  clean pale edge (the apps use the same file). A light page has the plain `<img>`;
- our drawings (`_dark_drawing.html.twig`, the first `<source>` of a `<picture>`): the light files have a white ground, the dark ones
  (`…-dark.webp`) are the same drawings without it. `docs/design-system/dark-drawings/cut.py` makes them; run it again after a drawing
  has changed. The mascot has a see-through ground of its own and is the same file in both looks;
- a colour in a page's own `<style>`, once more for the dark: the viewer's row in a league (`league/_viewer_rows_style.html.twig`,
  `AppearanceTest`).

Scripts never ask for the look at the start: they ask `matchMedia()` with the link's own `media` and listen to its change.

## Pages with their own `<html>`

They have nothing of `base.html.twig`, so each includes the parts of `_dark_look.html.twig` itself: signing in from the apps
(`native/confirm_sign_in`, `native/auth_callback`, shown in the system browser, where the browser's cookie or the device decides, not
the app's choice), a third-party app's consent (`oauth2/consent`), the apps' side menu (`native/side_menu`). Two small pages have no
sheet of the site and take only the bars and the colours before the sheets: a one-time link used twice (`native/browser_ticket_used`)
and `asset-recovery`, which has to work without any of our files.
The three `native/…` pages of the system browser have no script, in the dark look too: they ask for the colours with
`with_script: false`, so "A page from before the choice" is not for them (`PrivateAddressCanaryTest`).

**Pages that stay light** on purpose - `DarkLookLayoutsTest` holds the same list with a reason for each, and a new layout is in it or
carries the look:

- printed: `collections/labels`, `collections/print`, `league_manage/puzzle_plan_print`, `live_results/competition_tags`, `live_results/name_tags`,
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
`public/404.html`, which the web server shows for a missing file in `/img`, `/build` and the like, works the same way.

## The choice

`POST choose_appearance`, field `look` = `auto`, `light` or `dark`, `return` = the page to go back to (`ReturnUrl`). It sets the
cookie `msp_look` (`Value\AppearanceCookie`): one word, a year, nothing about anybody. A missing or unknown word is automatic.
404 while the look is not open for this person. No CSRF token: a stranger could at most change a colour, and the token would
start a session for every guest.

### The page

"Appearance" (`settings_appearance`, `templates/settings/appearance.html.twig`): Automatic, Light, Dark, one under another with
a big mark. Each is a button that saves at once, also without a script; Turbo replaces the page, so Back never walks through the
choices. For everybody, the one page of the settings without an account: a guest gets it without the list of settings. 404 while
the look is not open for this person; search engines are told not to list it.

What leads there, all only while the look is open for the person:

- the foot of every page of the website, beside the language - not on a page that never turns, where it would seem to do nothing;
- the apps' menu, in a card of its own above "Language" (the new one and today's, which a 1.4.0 app still shows while
  `SIDE_MENU_*` is off), with the choice quietly before the arrow. The word is there whole or not at all;
- Settings, in the list and beside its pages.

The menu stays loaded behind the page and a page is kept for Back, so the choice shown there is read again from the cookie
whenever it comes in front (`chosen_look_controller.js`): on `pageshow` and `visibilitychange`, and in the apps' menu when the shell
says `msp:menu-opened`. That page is loaded and visible to itself all the time, and opening it moves no focus (iOS 27.2).

### A page from before the choice

The server draws each page for the choice of that moment. Some pages are shown again later without asking it: one the browser
kept whole for Back (Safari), one Back takes from the browser's own cache although it is out of date (Chrome, when it did not
keep the page), and a second tab. Until 2026-12-28 such a page came back in the old look: in Safari for up to a second, until it
was loaded again, in Chrome until somebody reloaded it. A form sent from such a tab with a mistake lost what was typed: the
answer had the other head, so Turbo loaded the page again.

- **From a page with the dark sheet it turns in place** (`_kept_look.html.twig`, a small script in the head, before the first
  paint): every part of the look has the same `media`. For Light all of them are taken out, for Dark and Automatic they get
  the `media` the server writes. Then the page is the one the server sends now, to the letter (`KeptLookTest` compares the two), so
  Turbo has nothing to load again and an answer with mistakes keeps the text. Turned off with `disabled` or `media="not all"`
  it would look right and still be another head to Turbo. It asks as the page is read, on `pageshow`, `focus`, `visibilitychange`
  and before Turbo looks at an answer - so the choice on the page Appearance needs no full load either. It drops Turbo's copies
  of other pages and says `msp:look-turned`, for the charts (`onLookTurned()`).
- **A light page has nothing to turn with** and nothing in its head for it. When by now it would be dark, it is loaded again
  (`pwa_lifecycle_controller.js`): when it comes in front, never over something typed or open, never under a running clock, never
  twice. The link "Appearance" at its foot tells that it can turn at all. Left: a light page with something typed stays light, and
  sent with a mistake it still loses the text.
- **Not in the apps:** their pages are always automatic, whatever the cookie says, and the shell turns the web view.
- Without cookies the script finds "automatic", which is what the server sent: nothing happens, nothing loads twice.

### The message

"Dark now follows your phone." + "Change" (`dark_notice_controller.js`): once per phone or browser, the first time a page is dark
because the device is. The server sends it only with a page that can turn and only while nobody has chosen here
(`PageAppearance::mayTellThatItFollows()`); never on the page Appearance or in a sheet of the apps. The script shows it once the
page has been in front for two seconds, nothing is open, nobody types and no other message is there; where an announcement
is on its way the next page tells. That it was told is kept in `localStorage` (`msp:dark-told`), not in a cookie: the server never
needs it. Where nothing can be kept it never comes.

"Phone" up to 575.98 px, "device" on everything wider.

### Shared caches

A guest's page may be stored for everybody (`AnonymousCacheHeadersSubscriber`). Automatic is the same page
for all; a request that carries `msp_look` is answered `private`. Today nothing in front of the site stores pages. Whoever
turns that on also has to keep requests with this cookie away from the stored pages ([seo/cloudflare.md](seo/cloudflare.md)).

## What the apps are told

- **Event `connect` of the bridge component `appearance`**, on every visit, Back and a kept copy included
  (`native/_appearance.html.twig`, `native_appearance_controller.js`): `setting` = `auto`, `light` or `dark`, `page` = `light` on
  a page that never turns, else empty. `setting` is read from the cookie at that moment, because a copy kept from before
  the choice would bring the old one back. The script is part of the main one (`StimulusControllerLoadingTest`): the apps wait
  1.5 s after Turbo has shown the page and then count a silent one as light, and as a file of its own the word came later than
  that after a deploy or on a slow network - page and bars white on a dark phone until it was there. The apps drop a
  word whose address is not the page's own any more, and some pages rewrite theirs right after loading (Compare): so it is said again
  when the browser reports a rewritten address (`currententrychange`), and once more after 0.7 s for a browser that does not.
- **The address:** `look: light` in the path configuration for the online event pages and for the layouts that never turn
  (`NativePathConfiguration::LIGHT_LAYOUT_ROUTES`), known before the page is asked for. Always whole addresses: the printed
  labels begin like every page of a collection.
- **A page that says nothing is light and makes the shell forget the setting** - so closing `DARK_MODE` reaches the apps. From
  1.5.0 on the shell first looks whether the word stands in the page's HTML (`NativeLookQuestionTest`; mobile-apps/dark-mode.md). An
  address with `look: light` does not. That is why every layout an app can open tells the shell, or its address says it, or it
  stands in the list of layouts no app opens (`AppearanceLayoutsTest`). The offline page tells nothing: the apps never show it.
