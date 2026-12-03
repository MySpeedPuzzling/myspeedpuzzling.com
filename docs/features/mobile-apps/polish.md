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
