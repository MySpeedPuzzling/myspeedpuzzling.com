# App polish before the release candidate (2026-12-02)

Fixes from testing the release build on the Android emulator against production, and a walk of the open
simulator/emulator items of the other streams. Progress: [STATUS.md](STATUS.md) "Stream: polish".

## What was broken and why

| Problem | Root cause | Fix |
|---|---|---|
| A puzzle link opened while the app runs gave a blank page, and the Puzzles tab stayed blank until a restart (Android) | The link went into the tab already in front. `selectTab()` on the selected tab fires the bottom bar's reselect listener, which pops the tab to its root (`Navigator.reselect` → `clearAll`). The link was routed in the same moment: the popped root's restore visit and the pushed page's visit shared the tab's one WebView, the pushed page never got its visit. The same path served pushes and widget taps | `MainActivity.openInTab()`: select the tab only when another one is in front (`IncomingRouting.needsTabSelection`), then the existing wait for a settled tab (`IncomingRouting.step`, JVM-tested). The link goes on top of what the tab shows - as on iOS, where a programmatic selection never resets a tab. A quick action into the Add tab still lands on a fresh form (its redirect replaces the form) |
| Community tab: an empty band above the World/country switch, parts not drawn while scrolling (Android) | Not the page: the emulator runs with `-gpu swiftshader_indirect` (software GL) and its WebView loses raster tiles after a late repaint (here the guessed country's flag, an SVG background added after the first paint - bisected by rewriting the HTML over the DevTools protocol). The same AVD and the same WebView (133.0.6943.137) show the band with `-gpu swiftshader_indirect` and draw the page correctly with `-gpu host`, with no change to the page. Leaderboards and a player profile showed the same artifact | None in code. Judge visuals on a `-gpu host` emulator or a phone (development.md) |
| Long titles cut off in the native top bar ("Speed Puzzling Competitions & E…") | The default native title is the web `<title>` before " – "; many titles are SEO-length or use " - " | A short `native_title` on about 30 pages: the menu's own label where it fits in all six languages, else `native_app.titles.*` (6 locales, copying the menu label per language where that one fits); the own Statistics / Activity calendar / Puzzle library / Export data pages by their section. `NativeTitlesTest` loads every tab root, every page the More page links and the static pages one tap further (Organizations, the events archive, Guides, Edit time), as a guest and as a member, in all six languages, and fails over 22 columns (a full-width character counts 2). Titles made of a name (puzzle, player, event) are left out on purpose |
| The guest avatar on Android showed an "n" | The page sends `initials: null`; Android's `JSONObject.optString()` returns the text "null" for a JSON null | `NavButtons.text()` treats null as absent (JVM test) |
| After signing in through someone else's e-mailed link (the guard's "Sign in as … instead") the other tabs kept the previous account's pages | `auth-state` reported only signed in / out, and an account switch is signed in on both sides | The page also sends `account` (the player's id); both shells start the other tabs over when the account differs (only when both reports name one - old pages send none). Old shells ignore the field |
| Closing the "Set a fresh password?" sheet after a sign-in link put it up again, again and again | Closing the sheet reloads the page under it - the link page. It submitted itself again and, within the link's reuse grace window, signed in again; the success handler sends legacy (Auth0-imported) accounts to that sheet | `SignInLinkCheckController`: a visitor already signed in to the link's own account is redirected to the profile, no second sign-in (`SignInLinkGuardTest`, web and both apps) |

## How it was walked

- Android: debug build against a local server on a fixtures copy (`./gradlew installDebug -Pmsp.baseUrl=…`), links
  with `am start -p <debug package> -a VIEW` (the emulator also has the release package, which claims the same
  links), pushes and widget taps as explicit intents with their extras (`path`/`tab`, `msp_tab`), quick actions with
  the `SHORTCUT` action. The page itself through Chrome DevTools: `adb forward tcp:9333
  localabstract:webview_devtools_remote_<pid>`, then the protocol over a WebSocket (a `Fetch` interception rewrote the
  HTML for the bisect).
- iOS: own simulator (iPhone 17e, iOS 27.2), an XCUITest walk driving the app (sign-in, real saves through the add
  form, the push prompt) - not committed. Universal links and quick actions cannot reach a simulator build, so a
  temporary scene hook (`<scheme>:/debug-link?u=…`, `/debug-shortcut?t=…`) fed `openIncoming` the same URLs - not
  committed either.
- WebView caches: assets are served `immutable`, so a changed CSS/JS file needs the app's cache cleared (Android
  `pm clear` / a `fetch(…, {cache: 'reload'})`, iOS reinstall) before it shows.

## Small things noticed, not changed

- A guest's Scan quick action lands on the Add tab's sign-in gate ("Add your puzzle times") pushed inside the Puzzles
  tab - the gate's text is about adding times.
- A quick action or link into a tab that already shows the same kind of page stacks one more page (Back returns to the
  previous one); iOS and Android behave the same.

## Left open here, done later

- The keyboard over the focused field of the sign-in sheet in landscape (STATUS.md polish, #531 c) was fixed by stream
  android-keyboard; the density-change crash is analysed there too: [keyboard.md](keyboard.md).

## Night 2026-12-04: native feel on the server side

Fixes from the night's reviews of the apps (iOS R1, Android R2, the walk R4), all on the server: every change sits
behind `is_native_app()`, an app-only template, `html.native-app` CSS rendered by the server or the path configuration,
so the website's HTML stays the same (checked by diffing the web pages before and after, guest and signed in).

| What | How |
|---|---|
| Pull-to-refresh lost work (R1-3, R2-4) | `NativePathConfiguration::NO_PULL_TO_REFRESH_EXACT_ROUTES`: the clocks and live pages (round stopwatch, compete, competitor page, live entry, studio, multiscan), the chat and new-conversation pages, and every form page the apps visit (the player's settings, library and marketplace forms, catalogue proposals, the event wizard and the organisers' editors, seating and display editors) - matched by the route's whole path (`exactPatternsFor`), so `/en/messages`, a puzzle page or a profile keep their refresh (`NativeEndpointsTest`). A form that only opens in `modal-frame` is never a visit and needs no entry. Android only: `native_feel_controller.js` puts `data-native-prevent-pull-to-refresh` on `<body>` once a POST form (or a text field outside a form) is touched - Hotwire Android skips the pull for touches inside it; Hotwire iOS 1.3.1 does not read the attribute, there the list is the only lever. Drag handles (the achievement sheet's top, the page-sections handles) carry the attribute in the apps |
| Long press (R1-1, R2-17) | `_native-app.scss`: no `-webkit-touch-callout` and no drag on any link or picture inside a link (no iOS link sheet, no Android drag shadow); only links that are the UI (list rows, card links, tab and nav links, the menu sheet's rows, player-card actions) do not select their label. Names, codes and times in headings, tables, paragraphs and detail pages stay selectable; photos outside links keep "Save image". **Since 2026-12-08** a shell advertising `link-menu` gets its own menu on links to pages instead (Open, Copy link, Share - iOS context menu, Android bottom sheet; the browser sheet and drag shadow stay off) - native-chrome.md "Link menu" |
| Press feedback (R2-5) | A quiet tint (`rgba(43,52,69,.07)`) on `:active` for list-group links, block/flex links, card links, row-link table rows (the cells' inset shadow, `--cz-table-accent-bg`) and a puzzle card while one of its links is pressed; instant on press, 0.15 s fade on release. Buttons keep their 0.7 opacity |
| Menu sheet (R1-5a, R4-11) | iOS opens ☰ at half height, dragged to full (path property `modal_style: medium` on `native_menu`, iOS only - Hotwire 1.3.1 applies it when the sheet is presented; a sign-in pushed inside it grows to full height with the keyboard; the sign-in sheet itself stays large). "Your account" rows now look like the other rows: the old CSS used `var(--bs-*)`, which the theme never defines (its custom properties are `--cz-*`), so borders and coral icons were missing - SCSS variables now, plus the chevron. Log out and Delete account sit right under "Your account" (Data deletion stays under Help); sentence case through `native_app.menu.rows.*` (the web keeps its labels); Explore's Achievements is "All achievements" next to the account's "My achievements" |
| ☰ menu: how Appearance is set (2026-12-29) | "Automatic", "Light" or "Dark" stands under the word where it does not fit beside it (`.menu-line-set`): narrow phones and large letters showed nothing there. From the server, no release |
| Haptics (R1-8) | `native_feel_controller.js` (shells with `haptic`, never on a page with the add-result form - not rendered on `TIME_FORM_ROUTES`: the add form, the stopwatch save, edit time; on other pages it ignores every event from inside `#modal-frame` - the edit-time modal - and from the time form itself): selection when a switch or `.btn-check` changes, error when a form answers 422, success after a sent chat message, and `data-native-haptic` on a tapped link/button (favourite: success, unfavourite: light; the wish-list heart) or a form (after a successful submit). Passive listeners, try/catch, fail open |
| QR Save (R2-8) | `puzzle_qr_code_image`, `ravensburger_puzzle_month_qr_code_image` (sessionless) and `competition_referees_qr_code` in `DOWNLOAD_ROUTES`; the puzzle QR modal's Save in an app with `share` is the native share sheet with the image (Save to Photos / Files). `NativeNoDeadTapsTest` now also finds controllers answering PNG / SVG / WebP |
| Two Back buttons (R4-5) | Hidden in the apps by one class, `web-back` (`_native-app.scss`), on the page's own link back - or on its wrapper, or on the arrow alone. First the chat header's back, the "Back to" chip (`_return_back_button.html.twig` and its copies), the small "← list" links above a heading and the player / rating cards' page back, found by a list of selectors; **since 2026-12-13** (Jan's "‹ Back to sign in" under the native ‹) the class, and with it the sign-in pages, the ‹ of the breadcrumbs row (the trail of parents stays), the account pages' "Back to profile settings", the import pages, the organisers' pages and the participants sheet, and the admin pages. Every sheet has its ✕ and every pushed page its ‹, also "Check your email" after a sign-in code was asked for (its "Change it" leads back to the address; walked on the iPhone 17e simulator). Steps of a flow, modals' inner steps, previews and "what next" buttons stay: the list with reasons is in `NativeBackLinkTest`, which fails on a new unmarked back link |
| Profile sub-tabs (R4-6) | On a sub-tab page (Statistics, Calendar, …) the tab links carry `data-turbo-action="replace"` in the apps: the stack stays profile → one sub-tab and Back returns to the profile. Both Hotwire versions turn a replace action into a replace presentation (iOS `pushOrReplace`, Android `NavigatorRule`); from the profile itself the first sub-tab is still pushed, so a tab's root is never replaced (Hotwire Android 1.4.1 blanks a replaced visible root). Tapping "Profile" from a sub-tab replaces it with the profile (one Back to the root profile on the Profile tab, whose root URL is the tab's start URL) |
| Copy and layout (R4-12, 13, 15, 17, 22) | Photo fields say "Take a photo or pick one from your phone" / "Choose a photo" (`native_app.forms.*`, text only - the add form's markup is unchanged); no Compare pill on the recap, Messages and Notifications; the notifications page's empty state with "Find puzzlers"; a dot instead of a message count on an unread conversation (the top bar counts conversations); the welcome page leads with tracking, the library and the community (`native_app.welcome.subline`) - all 6 locales |
| Password autofill (R2-16) | `/.well-known/assetlinks.json` adds `delegate_permission/common.get_login_creds`; the Android app points back with `asset_statements` (`res/values/asset_statements.xml` + one manifest line). iOS already had `webcredentials` in the AASA and the entitlements |

Walked on the iOS simulator (iPhone 17 Pro, iOS 27.2, the main build against a local server): the menu at half
height, Sign in from it growing to full with the keyboard, the sign-in sheet large; the restyled account rows and Log
out under them; the profile sub-tabs (Profile → Statistics pushed, → Calendar replaced, Back → the profile); the
unread dot in Messages; a real save from the Add tab's form (the phone wording on the photo field) to the recap, no
Compare pill there; the puzzle QR's Save → the share sheet with the PNG ("Save Image"). Web output: 19 pages as a
guest and signed in plus the QR, player-card and achievement frames rendered identical before and after. Not walked: Android (the shared emulator was taken by the
Android stream), haptics (no simulator has them), autofill across site and app (needs the Play-signed app).

## Horizontal strips and pull-to-refresh (Android, 2026-12-09)

A tester (real phone) and Jan (own Android) saw the strips stick: Trending and At events this week on the Puzzles tab,
Your events on the events page - the strip barely moved, jumped back to its snap point, cards drew over each other.
Only at the very top of a page: once the page was scrolled a little, the same swipe worked.

- **Why**: Hotwire Android wraps the WebView in a `SwipeRefreshLayout`, which takes any drag that moves a few pixels
  down while the page is at its top (its own check ignores the sideways part). Hotwire's touchstart listener
  (`core/assets/js/turbo.js` `elementTouchStart`, `document`, bubble phase) spares only vertically scrollable elements
  and anything inside `[data-native-prevent-pull-to-refresh]`. A sideways swipe always drifts down a little, so the
  layout took it and the WebView got a cancel.
- **Fix, server only** (every installed build gets it with the deploy): `assets/native_horizontal_scroll.js`, installed
  from `app.js` for `nativePlatform === 'android'`, listens to `touchstart` on `window` in the capture phase (before
  Hotwire's listener), finds the nearest ancestor with `scrollWidth > clientWidth` and a computed `overflow-x` of `auto`
  or `scroll` (never `<body>` / `<html>`) and puts `data-native-prevent-pull-to-refresh` on it. All strips, chip rows
  and tables that scroll sideways are covered without touching a template. A pull that starts outside a strip still
  refreshes. Passive and fail-open.
- **Verified** on the Pixel emulator: in the release app against production, a swipe drifting 120 px down at the top of
  the Puzzles tab left Trending unmoved, a flat swipe and the same swipe on the scrolled page worked; in the debug app
  with the module injected through the WebView's DevTools the same swipe on a test strip moved it (3 of 3, 0 of 3
  before), and a pull below the strip still refreshed. Tests: `NativeHorizontalScrollScriptTest` (jsdom,
  `tests/native-horizontal-scroll-harness.mjs`).
- **Trade-off**: a pull to refresh that starts on a strip does nothing (as on any vertical scroller already) - pull from
  the title or the space between sections. A native fix (a refresh layout that ignores mostly sideways drags) would keep
  that pull too, but needs a new build and an override of Hotwire's `hotwire_view.xml`; not needed for now.

## A hasty flick on a sheet (Android, 2026-12-28)

A flick on the handle of a card, with hardly any rest before the finger moves, sometimes did not close it on a page at its very
top: the page behind started its pull to refresh, the card stayed, and a white half circle stayed under the bar.

- **Why**: Hotwire Android keeps one flag, "no refresh from this touch". The page sets it by a message at `touchstart` and it is
  cleared at every `touchend` (`core/assets/js/turbo.js`). A finger that is some pixels down before the message has arrived
  belongs to the refresh already. `data-native-prevent-pull-to-refresh` on the sheet cannot help, it is only read at the touch.
  Measured on the emulator: closed 10 of 10 with 60 ms of rest, 7 of 10 with 20 ms, 5 of 20 with almost none.
- **Why the half circle stays**: the message still arrives, late, and with the flag set `SwipeRefreshLayout.onTouchEvent()`
  (1.1.0) drops the rest of the touch, the lifted finger too. So nobody puts the circle away.
- **Fix, server only**: `assets/native_refresh_hold.js`. As long as a card or a sheet is open (the player's and the puzzle's card,
  a window with `data-sheet`, the achievement, the filters, the list behind ⋯) the page keeps the flag set: when it opens, again
  after every `touchend`, and cleared when it is closed, when the page goes and when Turbo makes a copy of it. The attribute
  stands on the whole layer and on the dark beside the filters too, so a finger there starts no refresh either.
- **It cannot get stuck**: the next touch on the page asks anew, that is Hotwire's own listener.
- **Not** in the iPhone app and the browser, and on the pages of online events until March 2027. A window that no finger closes
  (a question, a form) was left out too until the next section.
- **Versions**: every version of the Android app so far (1.0.0 to 1.4.0) has Hotwire 1.4.1, where the page speaks through
  `TurboSessionChannel`. An unknown message is only written into the app's log; without the channel nothing is said.
  `NativeRefreshHoldScriptTest` fails when the library gets another version: look the names up again.
- **Seen on the Pixel emulator** (app 1.4.0, 2026-12-28): flicks of 110 ms without a rest, five each on the puzzle's card, the
  player's card, a result and the filters: 20 of 20 closed, the page not loaded, nothing left under the bar; a pull on the page
  afterwards loads it on all four. A pull that starts on the dark beside them does nothing (12 of 12). A real phone: docs/TODO.md.

## A window's head loaded the page again (2026-12-29)

Android app: a finger that pulled the head of an ordinary window down (its title, not its content) started the pull to refresh
of the page behind it. The page came anew, the window and everything typed in it were gone, without a question. Where the page
asks before unsent work is lost, the system asked "Confirm Navigation"; after "Stay on this page" the white circle kept turning.

- **Why**: only sheets a finger closes held the refresh (section above), and `native_feel_controller.js`, which holds it once a
  form is touched, leaves everything in `#modal-frame` alone.
- **Fix, server only**: `native_refresh_hold.js` holds it under everything that lies over the page: every `.modal.show`, on every
  width, a question (`dialog[open]`) and the photo viewer (`html.lg-on`), beside the cards, filters and lists it had.
- **Given back** whichever way it goes: ✕, Cancel, Back, a tap beside it, saved, the page changing under it, taken out of the page
  without a word (then by the next touch). With one over the other only the last one gives it back
  (`NativeRefreshHoldScriptTest`).
- **A page that was loaded before the release** keeps its old script, and so the old behaviour. The next page
  opened in that tab brings the new one (`data-turbo-track`), as does any reload.
- **As before**: pages of online events (until March 2027), full pages with a form.

## A pull on a window over the app's own sheet (2026-12-28)

Sign-in and sign-up are a native sheet in the iPhone app. A window of the page opens inside it (the terms over a half-filled
sign-up). A finger that moved down on the window's head or on the dimmed page pulled the **native** sheet away: window, page
and everything typed were gone. The window's text was safe: it scrolls, and `overscroll-behavior: contain` ends the pull there.

- **Fix, server only** (every installed build gets it with the deploy): `assets/native_window_pull.js`, installed from `app.js`
  for `nativePlatform === 'ios'`. While a Bootstrap window is open, a finger that lands where nothing scrolls up or down keeps
  to the page: its `touchmove` is prevented from the first move on. Ten pixels later is too late: a pull that began on the ×
  still took the sheet.
- **A tap whose finger slips:** iOS makes no click of a finger that was held, so up to 10 px the script taps itself, once (the
  touch's end is prevented first) and only where the finger is lifted on what it began on.
- **The swipe back** from the left edge is not held either (2026-12-29, `isSwipeBack()` in `sheet_pull.js`): it did nothing on a
  window's head, its handle and the dimmed page.
- **Left alone:** what scrolls, a strip that is moved sideways, two fingers, a field, and the online events' pages
  (`links-as-before`) until March 2027. It listens on the window itself, after everything inside it, and stops no event.
- **Tried on iOS 26.1 and 27.2** (simulator, three pulls each on the head, the dimmed page, the text and from the ×): with it
  12 of 12 held, without it 0 of 6 on the head and the dimmed page. `touch-action: none` alone (26.1): 0 of 6. A window that
  scrolls as a whole holds by itself.
- **Not covered:** a window that is a `<dialog>` and what is no Bootstrap window (the player card has a pull of its own).
- Test: `NativeWindowPullScriptTest` (jsdom).

## Sheets look like sheets (2026-12-09)

A tester sent a screenshot of "Suggest Puzzle Changes": "the pop-up for logging a time is not very pop-up like, the
tiny corners are a little odd". Every Bootstrap modal on a phone is a bottom sheet in the apps (`_native-app.scss`,
`.modal-dialog:not(.modal-fullscreen):not(.modal-dialog-scrollable)`, the `modal-frame` shell of `base.html.twig`
included). A tall one sat flush under the native top bar, which the page cannot dim, so only two slivers of the
dimmed page showed at its 16 px corners - it read as a page, not as a sheet.

- **Now** (Jan's pick "a" of three): the dialog keeps `padding-top: 3.5rem`, so a tall sheet opens below a strip of the
  dimmed page; the corners are 28 px (Material 3's sheet radius - iOS 26 sheets are as round), with a soft shadow above;
  the header gets more air inside the rounder corners (also inside `modal-frame`'s `turbo-frame > div`).
- **Unchanged on purpose**: the `.modal` keeps scrolling (not the sheet's content), so a tall sheet rises to the top as
  the player scrolls - an expanding sheet - and nothing inside is clipped (Tom Select dropdowns, the time form's
  pickers); the keyboard handling (keyboard.md, `KeyboardFocus`) scrolls the same box as before. No drag handle:
  Material shows one only on a sheet that can be dragged, and these close by ✕ / the backdrop / Back. (Since 2026-12-27 sheets
  that can be dragged come one after another, with a handle: `docs/design-system/windows.md` "The sheet in the apps".)
- **Walked** on the Android emulator (Suggest a change, the new style injected over DevTools: before / after / scrolled).
  iOS not walked - the same CSS.
- Not chosen: tall forms full screen (b), or these forms as the shells' native sheets (c - a new build, bigger).

- **Since 2026-12-23** the web on a phone has the same sheets (20 px corners there) and the rules live in
  `assets/styles/_window.scss`; windows whose content scrolls by itself (`modal-dialog-scrollable`) come from the bottom too.
  `_native-app.scss` keeps only what the iPhone's keyboard needs.

## Hover on touch (2026-12-11)

An Android tester saw event titles on the events page turn red while scrolling and wondered what made those events
special: a tap on a touch screen leaves `:hover` stuck on what was tapped until the next tap elsewhere. Touch has no
hover (Material, Apple HIG) - pressed feedback is `:active` (`_native-app.scss`). The build's PostCSS step
`assets/build/postcss-hover-only.js` (webpack.config.js) moves every rule whose selector names `:hover` - Bootstrap's,
the theme's and ours, 419 in `app.css` - into `@media (hover: hover)` (Tailwind's default since v4); a selector list is
split (`a:hover, a:focus` keeps its `:focus` half where it was, the cascade order stays). Left as written: a `:hover`
only inside `:not(…)`, rules already in a `(hover:)` / `(any-hover:)` query, `@keyframes`; a rule that must keep hover
on touch says `--hover-on-touch: 1;` (removed by the step). **The web too**: phones and tablets lose the stuck hover,
desktop is unchanged. Audited before: the theme's hover-opened navbar dropdowns also open on tap (`data-bs-toggle`);
the rest that hover reveals are tooltips and theme leftovers. Inline `<style>` in templates is not processed (live
results, sandbox gate - desktop screens). Pinned by `PostcssHoverOnlyScriptTest`.

**Chart tooltips** (2026-12-15): the same Android tester could not screenshot Insights "Your form over time" because
the tooltip of the tapped point never went away. Chart.js hides it only on the canvas' `mouseout`; on a phone that comes
from the mouse events the browser makes up after a plain tap elsewhere, and a scroll makes none - walked with real
touches in iOS Safari (simulator) and phone Chromium: a tap away closed it, scrolling the chart into place for the
screenshot left it on. `assets/chart_tooltip_dismiss.js` adds one `pointerdown` listener (capture) on the document: a
touch anywhere outside a chart, the start of a scroll included, closes that chart's tooltip and hover state
(`Chart.instances`, so every chart on the site - the ux-chartjs ones via `chartjs:init`,
`statistics_activity_controller.js` on its own import). A tap on the chart works as before; with nothing shown nothing
redraws. Web and both apps. Pinned by `ChartTooltipDismissScriptTest` (real Chart.js in jsdom).

## Night 2026-12-04: key flows in the apps (UX walk R4)

Branch `night-app-flows`. Fixes for the in-app findings of the night's UX walk (R4) in the key flows. Server side only,
no new binary. The apps-only parts sit behind `is_native_app()` in Twig and under `html.native-app` in
`assets/styles/_native-flows.scss`; the web output of those pages is unchanged. The parts that also reach the web are
marked **web too**.

| Finding | What changed |
|---|---|
| R4-1 chat: while typing, the composer jumped under the top bar and the messages blanked (iOS) | **Web too.** `chat_viewport_controller.js` pans back when the chat fits above the keyboard. It now measures the body, not the document: on iOS the document keeps its keyboard-less height, so the old test never passed. The pan back is `behavior: 'instant'`: a smooth scroll fired the handler on every frame and crawled back for seconds. Details in [keyboard.md](keyboard.md) "Night 2026-12-04" |
| R4-3 add form: the puzzle suggestions opened under the keyboard (Android) | `native_keyboard_fields_controller.js` (apps only, rendered at the end of `base.html.twig`): when a Tom Select picker is focused and its list does not fit above the keyboard, the picker is scrolled to the top of what is left and the list gets the room down to the keyboard. It never opens, selects or types; the add form's controllers are untouched. [keyboard.md](keyboard.md) |
| R4-8 global search | The bar stays at the top of the visible part (`--native-viewport-top`) and the results fill the room above the keyboard (`--native-viewport-height`) instead of the web's `100vh - 210px`. The keyboard on open (iOS needs a tap) needs a native search field: a new binary |
| R4-7 stopwatch after Stop | One column: "Completed! Add time" first, as the big primary button; Continue second (outline); Reset as a quiet text button that asks first (`stopwatch.delete_confirm`, the controller's `reset` takes an optional `confirm` param - the web's button has none). A phone on its side gets the three in one row. The mobile web had the old order (small "Add time" next to Reset) - the web has this one since 2026-12-06 ("Left over from R4") |
| R4-4 Edit profile | Name, photo, country, time zone first (`order-first`); the everyday settings next; the feature options at the end and the developer sections (tokens, connected and own applications) collapsed under "For Developers" |
| R4-9 puzzle list | Only the search field stays open; brand, artist, competition, list, pieces and difficulty sit behind one "Filters (n)" control - since F24 (2026-12-06) a bottom sheet (Bootstrap offcanvas, grab handle, "Show N puzzles") with Sort next to the button and the active filters as removable chips, the same as the web below `lg` (docs/features/puzzle-search-filters.md); before, an inline `<details>`. The whole card opens the puzzle (the name's link is stretched; the brand link, badges and ≡ menu stay above it) |
| R4-10 barcode reader in the add form | A full-screen modal instead of a bottom sheet between the bars; the picture keeps every scanner's 8:5 window, the hint and the light/zoom pill (44 px buttons) sit under it instead of over the barcode. Seen on the Android emulator's virtual camera; a real read after the change still needs a phone |
| R4-14 statistics | **Web too.** Without a period the page opens on the month of the newest result the statistics count (never a suspicious or unfinished one) when the current month has none yet (`GetPlayerSolvedPuzzles::getNewestResultDate()`, the player's own rows through the player_id and team GIN indexes, ≤ 5 ms for the busiest players on the dev DB); a month in the URL stays as asked. An empty period's button says "Add a time" to a player with results, "Log your first puzzle" only to one without |
| R4-16 form attributes | **Web too.** Facebook, Instagram, Twitch and the player code: no capitalising, correction or spell check; name `autocomplete=name`, city `address-level2`; the new e-mail `autocapitalize=none`; puzzle codes (EAN, brand code) no correction or spell check (EANs keep their number pad) |
| R4-21 library toolbar | Add puzzle + Scan as full-size buttons, the rest (What next, Create collection, My data, Import, Export) behind ⋯ |

Not done here (listed in `docs/TODO.md`): R4-2 (typing right after choosing a brand landed in Brand on a slow answer - done
2026-12-28, `docs/design-system/decisions/controls-and-forms.md` "The cursor after a brand"), R4-18 (World
twice on Community - the guest HTML is shared-cached and the guess runs in JS), R4-23 (the guest puzzle detail's
moderation badge), the camera "why" line before the first OS prompt (R4-10).

Walked on: the iOS simulator (iPhone 17, iOS 27.2, own Debug build against a local server, driven by a throwaway
XCUITest + `ios_webkit_debug_proxy` for the page), mobile Safari on the same simulator, the Android emulator
(Pixel 8, Android 16, debug build) and a headless Chrome at desktop and phone width (web add form, chat). Screenshots in the session's scratchpad
(`night/flows/`), not committed.

### Left over from R4, done 2026-12-06

| Finding | What changed |
|---|---|
| R4-7 on the mobile web | **Web too.** The web has the apps' order after Stop: "Completed! Add time" first and biggest, Continue second (outline), Reset a quiet text button - one markup for both (`stopwatch.html.twig`), one column of buttons (`components/_stopwatch.scss`, max 22rem, centred - desktop gets the same column), a phone on its side one row. Only the apps' Reset asks first (`stopwatch.delete_confirm`); the apps' buttons stay 3.25rem tall (`_native-flows.scss`) |
| R4-10 why the camera | Apps only: one line under the spinner while the camera opens - the phone's first camera prompt comes then - "The camera only reads the barcode on the box - no picture is saved or sent." (`scan.camera_why`, 6 locales; `_barcode_scanner_viewfinder.html.twig` behind `is_native_app()`, every scanner). Shown until a camera has started once on the device (`msp-scan-camera-started` in localStorage); a `granted` camera permission hides it sooner, an unknown one shows it. A shell with the native scanner (`barcode-scanner`) never shows it |
| R4-18 Community | **Web too.** "World" was on screen twice: the active chip and the select under it, which showed its selected option. The select picks *another* country now - it reads "Another country…" (`players.scope.another`, unused until now) and selects nothing, also when a country is the scope; the Directory's select is unchanged (`_country_select.html.twig` `placeholder`). The chips name a country the short way in the page's language (`CountryCode::localizedName()`: "United Kingdom" instead of "United Kingdom of Great Britain and Northern Ireland", the guest's guessed chip and the picker's list too - also the Directory's), 12rem before an ellipsis on a phone, the whole name in `title` |

## Reduced motion (2026-12-11)

Fredrik (Android tester) noticed the app ignores "Remove animations". The shell part (Material transitions that follow
the system's animation scale) comes with the Android drawer; the pages' part is this, for the web too:

- The WebView reports Android's "Remove animations" (and iOS "Reduce Motion", desktop settings) as
  `prefers-reduced-motion: reduce` - on Android only after the app restarts (checked on the emulator, research I).
- `assets/styles/_reduced-motion.scss`, imported last in `app.scss`: every element's transitions and animations take
  .01ms and run once. Not `none`: Bootstrap's modals and our controllers wait for `transitionend` / `animationend`.
- `assets/styles/_reduced-motion-first.scss`, imported before every style: `* { transition-property: none }`, which every declared
  `transition` overrides. Without it the .01ms made a transition of every style a script sets, and a script that measured right
  after found the old size (2026-12-30: a big list froze the page).
  Delays stay (some mean "only if it takes long"). Busy indicators keep turning - Bootstrap's spinners, the copy photo
  upload, the participants sheet's saving icon; a new spinner joins that list.
- Scripts: `assets/reduced_motion.js` - `scrollBehavior()` for every `scrollIntoView` / `scrollTo` (a jump instead of a
  glide), `prefersReducedMotion()` before a Web Animation; Chart.js charts get `animation: false` (`chartjs:init` in
  `app.js`). Controllers that already checked the media query keep their own check.
- Separate entries (`puzzled_story`, `compete`, `online_rounds`, `analytics_studio`, the displays) have their own guards.
- `ReducedMotionTest` pins the reset's place and values and refuses a literal `behavior: 'smooth'`.
- Visitors who did not ask for less motion see no change.
