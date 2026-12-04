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
| Long press (R1-1, R2-17) | `_native-app.scss`: no `-webkit-touch-callout` and no drag on any link or picture inside a link (no iOS link sheet, no Android drag shadow); only links that are the UI (list rows, card links, tab and nav links, the menu sheet's rows, player-card actions) do not select their label. Names, codes and times in headings, tables, paragraphs and detail pages stay selectable; photos outside links keep "Save image" |
| Press feedback (R2-5) | A quiet tint (`rgba(43,52,69,.07)`) on `:active` for list-group links, block/flex links, card links, row-link table rows (the cells' inset shadow, `--cz-table-accent-bg`) and a puzzle card while one of its links is pressed; instant on press, 0.15 s fade on release. Buttons keep their 0.7 opacity |
| Menu sheet (R1-5a, R4-11) | iOS opens ☰ at half height, dragged to full (path property `modal_style: medium` on `native_menu`, iOS only - Hotwire 1.3.1 applies it when the sheet is presented; a sign-in pushed inside it grows to full height with the keyboard; the sign-in sheet itself stays large). "Your account" rows now look like the other rows: the old CSS used `var(--bs-*)`, which the theme never defines (its custom properties are `--cz-*`), so borders and coral icons were missing - SCSS variables now, plus the chevron. Log out and Delete account sit right under "Your account" (Data deletion stays under Help); sentence case through `native_app.menu.rows.*` (the web keeps its labels); Explore's Achievements is "All achievements" next to the account's "My achievements" |
| Haptics (R1-8) | `native_feel_controller.js` (shells with `haptic`, never on a page with the add-result form - not rendered on `TIME_FORM_ROUTES`: the add form, the stopwatch save, edit time; on other pages it ignores every event from inside `#modal-frame` - the edit-time modal - and from the time form itself): selection when a switch or `.btn-check` changes, error when a form answers 422, success after a sent chat message, and `data-native-haptic` on a tapped link/button (favourite: success, unfavourite: light; the wish-list heart) or a form (after a successful submit). Passive listeners, try/catch, fail open |
| QR Save (R2-8) | `puzzle_qr_code_image`, `ravensburger_puzzle_month_qr_code_image` (sessionless) and `competition_referees_qr_code` in `DOWNLOAD_ROUTES`; the puzzle QR modal's Save in an app with `share` is the native share sheet with the image (Save to Photos / Files). `NativeNoDeadTapsTest` now also finds controllers answering PNG / SVG / WebP |
| Two Back buttons (R4-5) | Hidden in the apps by CSS: the chat header's back, the "Back to" chip (`_return_back_button.html.twig` and its copies - a wrapper holding only that link), the small "← list" links above a heading, the player / rating cards' page back. Step links of a flow stay |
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
