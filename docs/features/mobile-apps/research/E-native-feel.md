# E. Native feel: what to build natively for v1, and what later

Research date: 2026-12-02. Question: how do the iOS and Android apps feel like good native apps, and not "a website in a
frame", while staying one web codebase with the least extra work? Jan's bar: "the first version does not need to be
perfect but it must not feel clumsy or buggy". Everything on the website stays available in the apps.

Method: Hotwire Native iOS **1.3.1** and Android **1.4.1** sources read at their release tags (cloned, not docs only), the
free bridge-component library read through `gh api`, the App Review Guidelines fetched raw ("Last Updated: October 16,
2026"), Google Play policy pages, MDN browser-compat-data for WebView API support, our own code on branch `mobile-apps`
(including the other agents' uncommitted work of 2026-12-02), and Jan's Android screenshots of 2026-12-02, taken before
the UX agent's current header work. Numbered sources are at the end. Tags as in B and V: **[inference]** = my
conclusion, no source states it; **[unverified]** = needs a device or a source I could not load; **[snippet]** = seen in
a search result only, not on a fetched page.

Out of scope here, because other agents own them: guest gate pages and their sign-in follow-up across tabs
(`native_auth_gate_controller.js`, `NativeSignInGateController`, `NativeHistoricalLocationController`), top-bar clutter,
hiding social login (UX agent); social sign-in through the system browser (D8 agent); store listings, icons and
screenshots (research D).

## Summary

**The ten things to build, in order** (effort = implementation by an agent plus tests, without Jan's device walk):

| # | What | List | Effort |
|---|---|---|---|
| 1 | Bridge foundation + **native nav-bar buttons replace the web header** in the apps | must | 2-2.5 d |
| 2 | **"More" page** replaces the hamburger menu and the footer (privacy policy, delete account, language, feedback, app version) | must | 1 d |
| 3 | Native basics: **forced light appearance**, brand-tinted bars, white launch screen with the logo, Google Analytics off in the apps | must | 2-3 h |
| 4 | **Localized, friendly native error/offline screen** and localized alert/confirm buttons (both are English-only today) | must | 0.5 d |
| 5 | **Crash and permission hardening**: microphone usage string (the add-result photo inputs have no `accept`), no double camera prompt on iOS | must | 2-3 h |
| 6 | **No dead taps, no hangs**: native download handling for exports/CSV/images; the 11 Turbo-less standalone pages (displays, print sheets, embeds) open in the browser instead of hanging | must | 1.5-2 d |
| 7 | **App-only CSS layer**: no tap flash, no text selection on chrome, no iOS link previews, Bootstrap modals and menus as bottom sheets, no duplicate page title | must | 1 d |
| 8 | **Share on Android** (links and the result image; Android WebView has no `navigator.share`) | must | 1 d |
| 9 | **Sentry in both shells** + fresh pages when the app returns from the background (stale reload, Mercure reconnect, other tabs after sign-out) | must | 1 d |
| 10 | **Universal links / App Links + Home Screen quick actions** (Add time, Stopwatch, Scan a puzzle, Search) | should | 2 d |

Right behind them (v1-should): haptics, keep-screen-awake for the stopwatch if the web Wake Lock fails, an "Open in
browser" path for offline judging, and **push notifications (4-6 d), strongly recommended before the App Store
submission**. PWA verdict (§10): **the service worker stays off in both apps for v1**.

**Review risk (judgement, see §6):** as the apps are today (web header under a native title, web hamburger menu,
English-only error screens, no privacy link outside the sign-up form, no device features beyond the tab bar), **iOS 4.2 risk
is medium-high**. Google Play risk is **low** for "webview spam", because we own the site, but **medium for "broken
functionality"** (dead download taps, pages that hang into an error screen, a possible crash on the photo picker). After
the v1-must list plus push, quick actions, universal links, share and haptics, the risk is **medium-low on iOS and low on
Play**. No source promises approval: 4.2 is enforced inconsistently.

## 1. Where the apps are today

From the screenshots and the code on `mobile-apps` (2026-12-02):

- **The app reads as a website inside a frame**: native title bar ("Welcome – MySpeedPuzzling"), then the web topbar
  ("Send feedback", language), then the web header (logo, search, register, sign-in, add, bell, hamburger), then the
  page's own H1 repeating the title. The UX agent is slimming the header now (`templates/base.html.twig`,
  `templates/native/_menu_items.html.twig`), and the native title already drops the site name (`native_title` block).
  The slim header is still a web header, though, and the hamburger is still a web menu.
- The native bars follow Material You defaults (lilac tint on Android), not the brand. `themes.xml` uses
  `Theme.Material3.DayNight`, and `Info.plist` has no `UIUserInterfaceStyle`, so a phone in dark mode gets dark native bars
  around a light-only website.
- One screenshot shows Hotwire's default error screen: "Error loading page / Turbo Not Present", English and technical.
  The cause on that build was not traced. The same screen is what a visit to any page without Turbo produces (the
  library waits ~30 s on iOS, ~4 s on Android, per `judge-offline.md` C3), and 11 of our pages have their own layout
  without Turbo (§8.8).
- iOS launch screen = `AccentColor` (flat colour), then a white page: a colour flash at every cold start.
- No bridge component exists yet: `@hotwired/hotwire-native-bridge` is not in `package.json`, and neither shell
  registers a component. `assets/native_bridge.js` and the scanner's `barcode-scanner` hook are ready for one.

## 2. What makes hybrid apps feel native (findings)

**The 37signals rule: web by default, native where it pays.** Hotwire Native's own docs: build native screens only
"when neither web-based content nor bridge components are enough", for "maximum fidelity or interaction with native SDKs
and APIs"; each native screen costs a version per platform and store review [3]. 37signals made the Card Table native
only because drag-and-drop across columns "fell short" on the web, and they cut scope for 1.0 [4]. The Hotwire Native book
says HEY and Basecamp now open on fully native home screens **[snippet]** [5]. That is a team with native developers.
For a single developer, the native layer is **navigation, chrome and device APIs**, not screens.

**The chrome gives it away first.** Masilotti's App Store tips (2023, older but still quoted) name three things that
"go a long way in making it feel way more native": a native tab bar, push notifications, and a native menu (`UIMenu`)
instead of the web hamburger [6]. His Dec 2025 piece says the biggest UX wins "come from the smallest changes"
**[snippet, paywalled]** [7]. **[inference]** For us that means: what a user sees above and below the page (bars,
buttons, menus, error screens, alerts, launch screen) must be native and consistent. The page content can stay web.

**Bridge components are the tool.** A bridge component is a Stimulus controller (`BridgeComponent`) plus one Swift and one
Kotlin class. The shell advertises its components in the user agent, `this.enabled` is false on shells without it, and
the web version stays as the fallback [8]. That keeps D3's rule ("native features only through bridge components").

**Ready-made components (joemasilotti/bridge-components v0.14.0, 2026-07-10, MIT for the free ones)** [9][10]:

| Component | Tier | Use for us |
|---|---|---|
| Button | free | native nav-bar button (text or SF Symbol / Material Symbol), one per side (`data-bridge-side="left"`), clicks the HTML element under it |
| Menu | free | native `UIMenu` / Android `DropdownMenu` built from HTML links, for the "≡" action menus |
| Share | free | native share sheet for a **URL** (not files) |
| Haptic | free | success/warning/error haptics (Android 11+) |
| Alert, Toast, Form, Search, Theme, Review Prompt | free | Alert/Form not needed in v1 (§3, §8.6); Review Prompt later |
| Barcode Scanner, Notification Token, Location, Permissions, Biometrics, Document Scanner, NFC | **PRO** | **cannot be used here**: the PRO licence forbids uploading the software "to any public code repository" [11], and this repo is public. Write our own scanner and notification-token components (small, §7 and §8.2) |

Requirements: Hotwire Native iOS 1.2+ / Android 1.2+, Kotlin 2.2.0+ (we have 2.3.0), `KotlinXJsonConverter` on
Android [10].

## 3. What we inherit from Hotwire Native 1.3.1 / 1.4.1 (read in the sources)

| Behaviour | iOS 1.3.1 | Android 1.4.1 | Consequence |
|---|---|---|---|
| WebView content process killed (memory) | `webViewWebContentProcessDidTerminate` → `reloadIfPermitted` (`Navigator.swift:244`) | `onRenderProcessGone` → new WebView + visit (`HotwireWebFragmentDelegate.kt:243`) | Handled. Only check it on a device (§11). |
| Error screen | `DefaultErrorView`: hard-coded "Error loading page", the error's `localizedDescription`, "Retry" | `hotwire_error.xml`, library strings in `values/` only (English) | **English and technical in all 6 locales**. Replace with our own view (iOS `Hotwire.config.makeCustomErrorView`) / override the strings in our `values-xx` (Android). |
| JS `alert()` / `confirm()` | `WKUIController` → native `UIAlertController`, buttons hard-coded "Close" / "OK" / "Cancel" | `MaterialAlertDialogBuilder` with `hotwire_dialog_ok/cancel`, English only | Native already, which is good: Turbo's `data-turbo-confirm` (10 uses) and our 15 `confirm()` calls become native alerts. **Buttons need localizing.** |
| File input | system picker | `FileChooserDelegate` + `CameraCaptureDelegate` + library FileProvider | Works on both. iOS needs the usage strings (§8.3). |
| Camera for `getUserMedia` | **no `requestMediaCapturePermissionFor` in the library** | `onPermissionRequest` → `webViewPermissionDelegate` | iOS: WebKit's own per-site prompt on top of the system prompt **[inference, verify on device]**. |
| Download (`Content-Disposition: attachment`) | no download handling in the library | `setDownloadListener` → `visitProposedToLocation(url)`, so a download becomes a **visit** | **Exports and CSVs are dead taps or error screens** (§8.8). |
| Back navigation | pop → Turbo **restore** visit (`Session.swift:286`) | same | Our `<meta name="turbo-cache-control" content="no-cache">` means no snapshot, so every Back **refetches the page** under the screenshot. Fine if fast; measure (S7). |
| Tabs and sign-in state | one `Navigator` per tab; `Session.markContentAsStale()`, `Navigator.clearAll()` exist | one `NavigatorHost` per tab | Sign-in: the UX agent's `native_auth_gate_controller.js` makes guest gate pages in other tabs follow a sign-in (`msp-native-auth` localStorage + `storage` event). **Sign-out is not followed**: it reacts to `in` only, so other tabs keep showing signed-in pages until reloaded (M12). |
| Links to other hosts | `SafariViewControllerRouteDecisionHandler` | `BrowserTabRouteDecisionHandler` (Custom Tab) | Already right for Instagram, GitHub, organisers' sites. The in-app browser has its own cookies, not the WebView's. |

## 4. Web APIs inside the two WebViews (MDN browser-compat-data, fetched 2026-12-02) [12]

"mirror" in the data means "inherits the browser's value", which is a default, not a test.

| API | Android WebView | iOS WKWebView | Our code that depends on it |
|---|---|---|---|
| `navigator.share` / `canShare` | **not supported** (explicit, crbug 40540400) | "mirror" of Safari iOS **[unverified in WKWebView]** | `share_link_controller.js` falls back to copying the link; `share_image_controller.js` **hides the "share result image" button** in the Android app |
| `navigator.vibrate` | supported (needs a user gesture) | **not supported** (Safari iOS has none) | scanner feedback and `holo_medal_controller.js`: silent on iOS |
| Screen Wake Lock | "mirror" of Chrome **[unverified]** | "mirror" of Safari iOS 18.4+ **[unverified]** | stopwatch, compete, live entry, displays: test on both devices before relying on it |
| `Notification` / web push | **not supported** (explicit) | **not supported** (explicit) | push must be native (§7) |
| `getUserMedia` | supported (Hotwire grants through its delegate) | supported since iOS 14.3 [B 31] | web barcode scanner works in both apps |

## 5. Platform conventions, and web patterns to remove in the apps

**iOS (HIG) and Android (Material 3)** **[inference from platform conventions, no single source]**:

- **Tab bar** at the bottom, always visible on tab roots, 3-5 items, a re-tap pops to the tab's root. We have it. Keep
  `Hotwire.config.hideTabBarWhenPushed = false` (iOS shows the tab bar on pushed screens too). With Xcode 26 the iOS tab
  bar gets Liquid Glass automatically. `tabBarMinimizeBehavior` (hide on scroll) is optional, and a search *tab role*
  only makes sense with a dedicated search screen [13 snippet]. Not for v1.
- **Navigation bar**: title in the middle (iOS) or left (Android), Back on the left, **one or two actions on the right**,
  overflow as a menu (`UIMenu`, M3 overflow). No logo, no hamburger: iOS has no hamburger convention.
- **Modals/sheets** for short tasks with Cancel/Done. Hotwire already shows the sign-in funnel as a sheet
  (`MODAL_ROUTES`, `showDoneButtonOnModals`).
- **Back**: iOS edge swipe (native, free), Android system back + predictive back (on by default for targetSdk 36 on
  Android 16 [14]; we set `enableOnBackInvokedCallback="true"`). Android 16 + targetSdk 36 can no longer opt out of
  edge-to-edge [14]; Hotwire's fragments apply the insets, so check fixed-position web elements.
- **Feedback**: haptics on success, toasts/snackbars for confirmations; system alerts for destructive confirmations.
- **Appearance**: native bars match the content. A light-only site forces light bars.

**Web patterns to remove or change in the apps** (what exists on our site today):

| Web pattern | Ours | In the apps |
|---|---|---|
| Footer | `_footer.html.twig` (+ newsletter) | already hidden (`is_web()` in `base.html.twig`). Its useful links move to the More page (§9) |
| Header with logo, hamburger, icon row | `base.html.twig` `<header>` | **gone** once the shell has the Button component; native nav-bar buttons instead (§9) |
| Topbar (feedback, language, membership) | `base.html.twig` | already web-only (UX agent); the items live in the More page |
| Cookie banner | none | nothing to do |
| PWA install prompt / "add to home screen" hint | none (no `beforeinstallprompt` handler) | nothing to do (§10) |
| "Download our app" banner | none | never in the apps; on the web after launch (§10) |
| Google Analytics | `load_analytics` in `base.html.twig` | **off in the apps**: one less tracker to declare in the privacy labels / data safety. Server-side activity analytics already exist |
| Hover states, tap flash | Bootstrap `:hover`, default `-webkit-tap-highlight-color` | `-webkit-tap-highlight-color: transparent` + an `:active` state |
| Text selection / long-press callout on buttons, nav, tabs, cards | default | `user-select: none` and `-webkit-touch-callout: none` on chrome only (never on content text, names, codes) |
| iOS long-press link preview (Safari-style peek) | WKWebView default `allowsLinkPreview = true` | off in the shell (`makeCustomWebView`) |
| 300 ms tap delay, zoom on input focus | `width=device-width, …, maximum-scale=1` already | nothing to do; keep inputs ≥ 16 px |
| Bootstrap modals (`#dynamic-modal-container`, `modal-frame`) | centred web dialog | styled as a bottom sheet in the apps (§8.5) |
| Bootstrap dropdown menus ("≡" on rows, time actions) | small floating web menu | bottom action-sheet styling in v1; native Menu component later |
| Web pull-to-refresh | `pwa_lifecycle_controller.js`, PWA only | stays off in the apps; Hotwire's native pull-to-refresh is on (path configuration) |
| `target="_blank"` (84) and `data-turbo="false"` (84) links | many | same host → pushed screen (Hotwire); other host → in-app browser. Audit for downloads and Turbo-less pages (§8.8) |

## 6. Store review: what gets rejected, what passes, our risk

**Apple** (guidelines fetched raw, "Last Updated: October 16, 2026" [1]):

- 4.2: "features, content, and UI that elevate it beyond a repackaged website. If your app is not particularly useful,
  unique, or 'app-like,' it doesn't belong on the App Store." 4.2.2: not "web clippings, content aggregators, or a
  collection of links".
- 2.1(a): "fully functional URLs … placeholder text, empty websites, and other temporary content should be scrubbed".
  Crashes are the classic 2.1 rejection in WebView apps: Masilotti names `<input type="file">` without the usage
  strings [6].
- 5.1.1(i): "a link to their privacy policy … **within the app in an easily accessible manner**". In the apps today the
  privacy link exists only inside the sign-up consent sentence (`_registration_consents.html.twig`); the footer that
  carries it on the web is hidden. The More page fixes it.
- 5.1.1(v): account deletion in the app. Today it sits deep in edit-profile (`request_account_deletion`); the More page
  makes it one tap away.
- 4.5.4: push "must not be required for the app to function", and no marketing pushes without opt-in.

What reviewers reject, from forum reports (2025-2026): wrappers that look and navigate like the website; some apps were
rejected even with push, location and sharing, with Apple saying those "do not provide a robust enough experience"
[B 30][15 snippet]. The two most detailed 2026 threads did not load (403/502), so this part rests on search snippets.
The pattern that passes, per Masilotti [6] and the snippets: **the app looks and navigates natively** (native tabs,
native bar buttons and menus, native sheets, no web header or footer) and **uses the device** (push, camera scanning,
share, haptics, Home Screen actions, links that open the app), and the Notes for Review list those features. MSP has a
real case: a personal puzzle-time tracker with a stopwatch, a barcode scanner, a catalogue of 41k puzzles and live
competitions is not a "collection of links".

**Google Play** [16][17]: the webview policy forbids apps whose primary purpose is "to provide a webview of a website
**without permission from the website owner**". We are the owner, so it does not apply. Minimum functionality: "apps that
crash, force close, freeze, or otherwise function abnormally" and "Apps that load, but are not responsive" are the real
risk for us (a download tap that does nothing, a display link that hangs into an error screen). The 2020 Play blog still
advises: "think through what users can do or do better with the app than in a web experience" [18 snippet].

**Verdict (judgement):**

| | iOS 4.2 / 2.1 / 5.1.1 | Play minimum functionality |
|---|---|---|
| Today | **medium-high**: native tabs only; web header, web menu, privacy link only at sign-up, English error screens | **low** for webview spam, **medium** for broken functionality |
| After v1-must | **medium**: native chrome, no dead taps, privacy + deletion reachable | **low** |
| After v1-must + links, quick actions, haptics, push | **medium-low** | **low** |

If Apple still rejects under 4.2: reply with the Notes list and a short screen recording of the native features; the
next lever is the native scanner (§8.2).

## 7. Quick wins that delight (effort and order)

| Feature | What | Effort | Order |
|---|---|---|---|
| **Universal links + App Links** | `/.well-known/apple-app-site-association` and `/.well-known/assetlinks.json` (Play App Signing SHA-256), Associated Domains entitlement, `autoVerify` intent filter; route the incoming URL into the selected tab's navigator (iOS `scene(_:continue:)`; Android: Hotwire 1.4.1 no longer follows the launch Intent, so `onNewIntent` / `onCreate` route it yourself [B 2]) | 1-1.5 d | v1-should, together with D8's e-mailed sign-in link. **Exclude** `/api/`, `/internal-api/`, `/native/`, `/-/`, `/build/`, social-login callbacks, downloads, purchase routes, the Turbo-less pages (§8.8) |
| **Home Screen quick actions (iOS) / app shortcuts (Android)** | static, 4 items: **Add time**, **Stopwatch**, **Scan a puzzle**, **Search puzzles**. iOS: `UIApplicationShortcutItems` in `Info.plist` (localized in `InfoPlist.strings`) + `windowScene(_:performActionFor:)` and the launch `shortcutItem`. Android: `res/xml/shortcuts.xml`, `<meta-data android:name="android.app.shortcuts">`, short label ≤ 10 chars, most launchers show 4 [19]. Each opens a locale-free `/native/shortcut/{name}` redirect (like `/native/tab/*`), so destinations change server-side. Scan = the puzzles page with the scanner's existing `autostart` value | 1 d both (shares URL routing with links) | v1-should |
| **Push notifications** | 42 `NotificationType`s already feed the bell. Server: device-token table + sender (APNs HTTP/2 with a `.p8` key, FCM HTTP v1), a per-type opt-in reusing the e-mail preferences, payload = the notification's URL. Shells: own `notification-token` bridge component (the PRO one is unusable), permission asked **after a meaningful moment** (the first saved time), tap → route the URL. 4.5.4 rules | 4-6 d | v1-should, before the App Store submission (the strongest 4.2 argument); not needed for the Play closed test |
| Haptics | free Haptic component: success after a saved time (`added_time_recap`), scanner hit/miss, stopwatch start/stop | 0.5 d | v1-should |
| Review prompt | free component, after the 5th saved time, once | 2 h | later |
| Widgets, Live Activity (running stopwatch on the Lock Screen), App Intents / Siri "Start stopwatch", Android ongoing stopwatch notification | native targets, WidgetKit/ActivityKit; needs a small JSON API | 3-8 d each | later |

## 8. MSP surfaces that need native care

1. **Stopwatch** (`stopwatch_controller.js`, `round_stopwatch_controller.js`). Time is server-authoritative
   (`/api/stopwatch/{id}/resume` with `tappedMsAgo`), so backgrounding the app loses nothing. Screen awake: the page
   uses the Wake Lock API and hides its toggle when the API is missing. Whether it works inside WKWebView and Android
   WebView is **[unverified]**. If it does not, add a tiny `screen-awake` bridge component (iOS
   `isIdleTimerDisabled`, Android `FLAG_KEEP_SCREEN_ON`, ~20 lines each) that the stopwatch, compete, live entry and
   display pages call. Pull-to-refresh is already off there. Later: Live Activity / ongoing notification.
2. **Barcode scanner** (`barcode_scanner_controller.js`, zbar web scanner). Works in both apps via `getUserMedia`. Native
   would be better (instant start, autofocus, no double prompt): iOS VisionKit `DataScannerViewController`, Android Google
   Code Scanner (Play services, **no CAMERA permission**, Google's own UI) **[inference: API choice]**. It would be our own
   component named `barcode-scanner` (the hook exists; its prototype `window.webkit.messageHandlers.scanner` branch should
   become a bridge reply). 1.5-2 d. **Build it only if the device test of the web scanner disappoints**, or as the 4.2
   fallback.
3. **Photo uploads**. Both shells open the system picker. On iOS, a file input **without `accept`** also offers video
   capture, which needs `NSMicrophoneUsageDescription`; ours lacks it, so recording a video would crash the app
   **[inference, verify on device]**. Image fields without `accept` (checked in the FormTypes **and** the templates, where
   a passed `attr` replaces the FormType's): **the add-result form's two photos** (`PuzzleAddFormType::puzzlePhoto` and
   `::finishedPuzzlesPhoto`, rendered in `_solving_time_form.html.twig`), the edit-time photo
   (`EditPuzzleSolvingTimeFormType`), `EditProfileFormType::avatar`, `ArtistProfileFormType::photo`,
   `OrganizationFormType::logo`, `CompetitionFormType::logo`, `RoundPuzzleFormType::puzzlePhoto`. The add form must never
   break, so the fix there is **native only**: the usage string in `Info.plist`. `accept="image/*"` on the other fields
   is a later web cleanup, each browser-tested. HEIC from the iPhone camera: check what arrives **[unverified]**.
4. **Live pages** (Mercure SSE: `mercure_hub_controller.js`, `conversation_realtime_controller.js`, live results,
   online watch). In the background iOS suspends the WebView, so an EventSource can come back dead.
   `live_results_controller.js` already re-syncs on `visibilitychange`. Give the bell and chat the same: reopen when
   `readyState === CLOSED` and refresh the frame. Also run `pwa_lifecycle_controller.js`'s "reload after 15 min hidden,
   unless a form is dirty" in the apps (today PWA only, §10). Offline judging: §10.
5. **Modals** (`#dynamic-modal-container` + `modal-frame`, `confirm_modal_controller.js`). Keep them web in v1: Turbo
   Frame modals depend on the hosting page, and native sheets need a full page per route (path-config modal rule). Style
   them as **bottom sheets** in the apps (full width, rounded top, slide up, safe-area padding) with CSS under
   `html.native-app`. Later: move the most used modal routes to native sheets one by one.
6. **Add-result form** (must never break). **No change inside the form in v1**: no Form bridge (native submit in the
   bar), no `accept` change, no path-config change beyond the existing no-pull-to-refresh. Only verify it on devices:
   photo from camera and library, TomSelect with the keyboard, date picker, the keyboard not covering the submit button
   (Android `adjustResize` is set), redirect after POST (Hotwire iOS #274/#276, STATUS phase 1).
7. **External links**: other hosts open in SFSafariViewController / Custom Tab, which is right. Purchase routes are 404 in
   the apps (D5). `mailto:` goes to the system.
8. **Downloads and Turbo-less pages.**
   - **Downloads**: `ExportPuzzlerDataDownloadController`, `ExportPuzzleLibraryDownloadController`,
     `ExportCompetitionParticipantsController`, `OfficialResults/ExportRoundResultsController`,
     `OnlineRounds/OnlineLinksCsvController`, `ParticipantClaim/ParticipantClaimLinksCsvController`,
     `DownloadCompetitionParticipantTemplateController`, plus images from `ResultImageController` and
     `XpShareCardController`. On Android a download becomes a visit, and iOS has no handler. The in-app browser does not
     share the WebView's cookies, so it cannot fetch signed-in exports. Fix: a `DOWNLOAD_ROUTES` list in
     `NativePathConfiguration` (built from the router like `MODAL_ROUTES`) sets a property such as `"download": true`. A
     small route decision handler in each shell fetches the URL with the WebView's cookies (iOS `WKHTTPCookieStore`,
     Android `CookieManager`) and hands the file to the share sheet (iOS `UIActivityViewController`, "Save to Files") or
     to `MediaStore` Downloads with a snackbar (Android). **[inference: design]**
   - **Pages with their own layout and no Turbo** hang ~30 s (iOS) / ~4 s (Android) and then show the error screen when
     visited in an app: `competition_display/display.html.twig` (+ `not_found`), `standing/embed.html.twig` (+
     `embed_not_found`), `analytics_studio/layout.html.twig`, `asset-recovery.html.twig`, and the print sheets
     `print_round_tables`, `seating/print`, `live_results/name_tags`, `live_results/competition_tags`,
     `online_rounds/links_qr_sheet` (all call `window.print()`, which a WebView does not print without native code).
     `oauth2/consent.html.twig` sets `data-turbo="false"` (reached from a third-party app's browser flow, not from our
     app). The live entry page solved the same problem with `live_entry_native.js` (Turbo with `drive = false`). Fix:
     a `BROWSER_ROUTES` list with `"open_in_browser": true`, handled by the same route handler, which opens the **system
     browser** (Safari / default browser: venue screens, printing, the embed preview). Same mechanism as downloads.
9. **Maps**: none on the site. Nothing to do.

## 9. Header, menu and footer in the apps (concrete)

Target for the public launch: **no web header, no web footer, no web hamburger in the apps**.

- **Native title** from `<title>` (the `native_title` block exists). Hide the page H1 in the apps **on tab roots only**
  where it repeats the title (a `d-native-none` utility class on those H1s). On pushed screens the H1 can stay when it
  carries more than the title.
- **Native nav-bar buttons** (Button component, one per side), set by markup in the page or in `base.html.twig` per
  route. The button clicks the existing web element. Markup sketch:
  `<a href="{{ path('notifications') }}" data-controller="bridge--button" data-bridge-ios-image="bell" data-bridge-android-image="notifications" hidden>`

  | Tab root | Left | Right |
  |---|---|---|
  | Home (hub / welcome) | Search (`magnifyingglass`, clicks the web search toggle) | Notifications (`bell` / `bell.badge` when unread, the server picks the symbol) |
  | Puzzles | – | Scan (`barcode.viewfinder`) |
  | Community | – | Messages (`bubble.left.and.bubble.right`, `.fill` when unread) |
  | Profile (own profile / gate) | Share profile (signed in) | **More** (`ellipsis.circle` / `more_horiz`) |
  | Pushed screens | Back (native) | the page's action: Share on puzzle / player / result pages; the "≡" row menus as a native Menu later |

- **`/native/{locale}/more`** (new, web, server-rendered, styled like a grouped settings list) holds everything the
  hamburger, the topbar and the footer hold today:
  - **Explore**: Events, Marketplace, Ladder, Stopwatch, Compare, Partner finder, Badges, Guides, FAQ, Feature
    requests, For organisers / artists / developers. Moderators also see their queues.
  - **Account**: Edit profile, notification settings, membership **status** (members only, D5), export data, delete
    account, sign out.
  - **About**: Send feedback, language, privacy policy, terms of service, data deletion, Instagram, GitHub, and the app
    version and build (from the user agent).

  It is a web page, so it changes without a release.
- **Gating** (D3): hide `<header>` only when the shell advertises `button`. The server checks `bridge-components: [...]`
  in the UA, so the page renders without a flash; CSS `html[data-bridge-components~="button"]` backs it up. An older
  shell without the component keeps the slimmed web header the UX agent is building now, so nothing is ever unreachable.
- The More page replaces `native/_menu_items.html.twig` and the hamburger; `NativeAppPurchaseCanaryTest` gets the new
  page added.

## 10. PWA vs the apps

**Facts** (code, 2026-12-02):

- `templates/base.html.twig` links `site.webmanifest` (`display: standalone`, `start_url: /`). There is no
  `beforeinstallprompt` handler, no install hint and no web push (`PushManager`) anywhere.
- `assets/app.js` registers `/service-worker.js` only when `!window.isNativeApp`; `assets/live_entry.js` does the same
  for the live entry page. **The apps run without the service worker.**
- `standalone` checks: `pwa_lifecycle_controller.js` (`matchMedia('(display-mode: standalone)')` or
  `navigator.standalone`) enables the web pull-to-refresh and the "reload after 15 min hidden" only for an installed
  PWA; `compete_controller.js` only records the value in its device telemetry, next to its own `inApp` flag.
- The judges' offline copy (competition toolkit C6) lives in the worker. `judge-offline.md` already states for the
  apps: "No worker, no offline reload (the sheet says so); snapshots, drafts and the outbox work while open."

**1. What breaks or degrades without the worker.**

- **Offline judging** is the only real loss. While the live entry page stays open, nothing is lost: snapshots, drafts
  and the outbox are IndexedDB, not the worker. What is missing is **opening or reloading** the page without network:
  in the browser the worker answers that navigation with the stored shell; in the app the visit fails and the native
  error screen appears. A judge who backgrounds the app long enough for iOS to kill the WebView process (§3), or who
  pulls to refresh at a venue with dead Wi-Fi, loses the page until the network returns.
- **[inference]** Even with a worker in the app, the offline copy would not help for most visits. The worker answers only
  **navigations** (`request.mode === 'navigate'`), and Hotwire's in-app visits are Turbo `fetch()` requests. Only a cold
  boot or a session reload is a real navigation. So "turn the worker on" does not make offline judging work in the apps.
- Everything else is neutral or better without the worker: the apps do not need the asset cache (assets stay in the
  WebView's HTTP cache), they get no offline page (the native error screen takes that role, M6), and the stale-document
  and SW+SRI self-heal paths (the cache-poisoning incidents, `CACHE_VERSION` rules) cannot misfire where there is no
  worker.

**2. Can and should the apps run it?**

| | Android WebView | iOS WKWebView |
|---|---|---|
| Can it? | Yes. Android WebView runs service workers; `ServiceWorkerController` only lets the app intercept their requests. Hotwire Android's own offline interceptor (`offlineRequestHandler`) is unused by us | Only for **App-Bound Domains**: `WKAppBoundDomains` in `Info.plist` (at most 10 domains) + `limitsNavigationsToAppBoundDomains` [20][21 snippet]. A WebKit engineer gives a cap of 3 workers per app-bound WKWebView, and an Apple engineer called it unsupported in a forum thread **[snippet]** [21] |
| Side effects | Turbo fetches pass through the worker. Ours ignores non-navigation documents, so no stale document. A cold boot is a navigation: network first with one retry, offline page on failure (the native error screen would never show) | **App-bound mode turns off JS injection, user scripts, message handlers and cookie access on every non-bound domain** [20]. Hotwire iOS depends on exactly those on our own domain (`Bridge.swift`, `WebViewBridge.swift`), which would be bound, so it should keep working, but nobody documents Hotwire with app-bound domains **[unverified]**. Every navigation to another host fails in that WebView ("App-bound domain failure"); Hotwire already sends other hosts to Safari VC. `localhost` must be listed for Debug builds |
| Risk | Two caches over each other: Hotwire screenshots plus the worker's image/asset caches; a future worker change that caches HTML (rules forbid it) would show in the apps without anyone looking there | All of the left, plus an unproven configuration in the most fragile part of the shell |
| Recommendation | **Keep it off in v1** | **Keep it off** |

**Judges get another path instead.** The live entry page in the apps shows an "Open in browser for offline use" button,
handled by the `open_in_browser` route property from §8.8. It opens the **system** browser (Safari / Chrome, not the
in-app browser: that one keeps its own storage, which the judge never opens again). There the judge signs in once, and
the worker and the "Ready offline" flow work as today. The sheet's existing note stays. Native offline judging (a native
shell for the live entry page, or app-bound domains on iOS) only if referees ask for it after real events.

**3. Install hints and store pointers.**

- Nothing PWA-specific shows inside the apps: no install prompt exists, and Android WebView never fires
  `beforeinstallprompt`. The manifest link is harmless in a WebView (it is not used there). Keep it.
- After the apps are public: on the **web only** (`is_web()`), add Apple's Smart App Banner (`<meta name="apple-itunes-app"
  content="app-id=…, app-argument=<current URL>">`, Safari on iOS only, dismissible, no own UI) and store badges on
  the welcome page and in the footer. On Android, the manifest's `related_applications` +
  `prefer_related_applications` can steer Chrome's install prompt to the Play listing; only if the PWA install should
  give way to the app **[inference]**. The PWA stays for desktop and every platform without an app.

**4. `standalone` checks misfiring inside the WebView.** No danger found. A WebView reports `display-mode: browser`
**[inference, verify on device]**, so `pwa_lifecycle_controller.js` treats the apps as a plain browser: no web
pull-to-refresh on top of the native one (correct), and no stale reload after 15 minutes (a gap, M12 enables it for
`window.isNativeApp`). `compete_controller.js` only logs it. If a future change keys features on `standalone`, it must
also check `window.isNativeApp`.

## 11. Quality bar and testing

**Crash and error reporting.** The site already reports to Sentry (`sentry/sentry-symfony`). Add Sentry Cocoa (SPM) and
Sentry Android (Gradle) with `release` = app version and the environment, to catch native crashes and ANRs [22][23]. Add
a Hotwire visit-error hook that logs failed visits (URL, status) at warning, so a broken route in the apps shows up like a
web 500. The server already sees the app version in the UA (`MySpeedPuzzling iOS/1.0`); tag the Sentry PHP events with it.

**Performance.** Cold start to first content under ~2 s on a mid-range Android phone: white launch screen with the logo
(no colour flash), lazy tabs (already `lazyLoadTabs: true`), and each tab start URL is one 302. Back navigation refetches
(snapshot cache off). If a pop feels slow or flashes on a device, enable Turbo's snapshot cache **in the apps only**
(Hotwire clears it after form submissions; `turbo:before-cache` must close open modals and dropdowns). Memory: open 20
screens across tabs, background the app for 10 minutes and come back. It must reload, not show white (both libraries
handle a killed process; §3).

**Accessibility.** Android WebView follows the system font size (`textZoom`), so test at 200 %. WKWebView ignores Dynamic
Type (later: `-apple-system-body` scaling in the apps). VoiceOver/TalkBack: native buttons need an `accessibilityLabel`
(the Button component takes the title).

**Checklist before TestFlight / each Play upload** (both platforms, real device, signed-out and signed-in, one non-English
locale such as cs or ja):

1. Cold start: no colour flash, Home renders, each tab loads its root, re-tap a tab → back to its root.
2. Sign in from the Add tab → Add, Profile and Home all show the signed-in state; sign out → all tabs reset.
3. Add a result with a photo (camera **and** library; try the video option on iOS); edit it; delete it with the native
   confirm in the device language.
4. Stopwatch: start, lock the phone 2 min, unlock → time right; the screen stays on while running.
5. Scanner: the first use asks for the camera once; scan a box; deny the permission → a helpful message.
6. Every download (§8.8) produces a file or share sheet; every Turbo-less page opens in the browser; no error screen.
7. Share a puzzle, a profile and a result image: native share sheet on both platforms.
8. Airplane mode → a localized friendly error with Retry; back online → Retry works.
9. Background 15+ minutes → the page refreshes (unless a form is dirty); bell and chat receive new events.
10. Portrait only; dark-mode phone → light bars; 200 % font → no clipped buttons.
11. External links (Instagram, an organiser's site) open in the in-app browser and come back.
12. More page: privacy policy, delete account, language switch, feedback, sign out.
13. Universal/App link from Mail/Messages opens the right screen in the app (after S1); quick actions (after S2).
14. Live entry page as a referee: works while open; "Open in browser" leads to the offline-ready flow (after S8).
15. Kill the app during an upload → no crash on relaunch; a Sentry test crash arrives with the right release.

## 12. Prioritised build list

Effort = agent implementation + tests, without Jan's device walk. "Web" = later changes need no store release.

### v1-must (before the public launch, ideally before the wider closed test)

| # | Item | Why | Native / web | Platform | Effort | Verify |
|---|---|---|---|---|---|---|
| M1 | **Bridge foundation**: `@hotwired/hotwire-native-bridge` + `@joemasilotti/bridge-components` (free part) in `package.json`, `controllers` registered in `assets/app.js`; SPM package + `Hotwire.registerBridgeComponents(Bridgework.coreComponents)` in `AppDelegate.swift`; JitPack + `KotlinXJsonConverter` + registration in `MspApplication.kt` | prerequisite for M2, M8, S3; components fall back to web on old shells | both | iOS + Android + web | 0.5 d | UA shows `bridge-components: [button menu share …]`; `html[data-bridge-components]` set |
| M2 | **Native nav-bar buttons replace the web header** (§9 table); header hidden when `button` is advertised | the #1 "website in a frame" tell; 4.2 | web markup + native components | both | 1.5-2 d | screenshots of the 4 tab roots on both platforms show no web header; each button opens the right screen |
| M3 | **More page** `/native/{locale}/more` (§9), from the Profile tab's right button; replaces `native/_menu_items.html.twig` and the hamburger | privacy link 5.1.1(i), deletion 5.1.1(v), every web feature reachable | web | both | 1 d | `NativeEndpointsTest` + canary; every footer and menu link present |
| M4 | **Native look basics**: `UIUserInterfaceStyle = Light`; Android `Theme.Material3.Light.NoActionBar` with brand `colorSurface`/indicator colours; launch screen white + logo (`UILaunchScreen.UIImageName`, Android 12 SplashScreen); GA off in the apps (`load_analytics` and not `is_native_app()`) | dark bars around a light site and a colour flash read as unfinished; fewer privacy declarations | native config + 1 Twig line | both | 2-3 h | dark-mode phone screenshot; cold-start video |
| M5 | **Localized error/offline screen and alert buttons**: iOS custom `ErrorPresentableView` (friendly text per error type, Retry) via `makeCustomErrorView`, a `WKUIController` subclass with `NSLocalizedString` buttons set as `navigator.webkitUIDelegate`; Android: override `hotwire_error_message`, `hotwire_dialog_ok/cancel` etc. in `values-{cs,de,es,fr,ja}` (+ a friendlier `hotwire_error.xml` if needed) | English "Error loading page / Turbo Not Present" in a Japanese app is the definition of clumsy | native strings | both | 0.5 d | airplane mode in `cs` and `ja`; a `confirm()` in `ja` |
| M6 | **Crash/permission hardening**: `NSMicrophoneUsageDescription` (6 locales via `InfoPlist.strings`); iOS `requestMediaCapturePermissionFor` → `.grant` for our own host (in the M5 `WKUIController` subclass). The add form stays untouched | 2.1 crash risk on the add-result photo inputs; a double camera prompt | native | iOS | 2-3 h | checklist items 3 and 5 |
| M7 | **No dead taps, no hangs**: `DOWNLOAD_ROUTES` and `BROWSER_ROUTES` properties in `NativePathConfiguration` + one route handler per shell (cookie-carrying download → share sheet / Downloads; system browser for the 11 Turbo-less pages, §8.8); one pass over the 84 `data-turbo="false"` and 84 `target="_blank"` links | Play "broken functionality"; Jan's "all functionality stays available" | web config + native handler | both | 1.5-2 d | checklist item 6; a test that each listed route exists |
| M8 | **App-only CSS layer** `assets/styles/_native-app.scss` under `html.native-app`: tap highlight, `user-select`/`touch-callout` on chrome, `:active` states, bottom-sheet modals and dropdowns, `d-native-none` for repeated H1s, fixed bottom elements (toasts, comparison launcher) with safe-area padding; iOS `allowsLinkPreview = false` in `makeCustomWebView` | the small things that separate "app" from "page" | web (+1 line iOS) | both | 1 d | screen recording: tap a card, long-press a link, open a modal, open a row menu |
| M9 | **Share on Android**: `share_link_controller.js` uses the Share component when advertised; a small own `share-image` component (download the image → FileProvider → `ACTION_SEND`) for `share_image_controller.js`; iOS keeps `navigator.share` if it works in WKWebView | the share-result-image button is hidden in the Android app; sharing results is a growth loop | web + native | Android (iOS check) | 1 d | checklist item 7 |
| M10 | **Sentry Cocoa + Sentry Android** with release/env; visit-error logging; app version tag on PHP events | first mobile app: without it, crashes in testers' hands stay invisible | native + server | both | 0.5 d | a forced test crash arrives in Sentry |
| M11 | **Freshness on return**: `pwa_lifecycle_controller.js` stale reload also for `window.isNativeApp` (not its web pull-to-refresh); `mercure_hub_controller.js` / `conversation_realtime_controller.js` reopen a closed EventSource on `visibilitychange` | a stale bell, chat and lists after the phone sat in a pocket feel broken | web | both | 2-3 h | checklist item 9 |
| M12 | **Other tabs follow a sign-out**: extend the UX agent's `msp-native-auth` signal to `out` (signed-in pages in other tabs reload on `storage` / visibility) | after signing out, another tab still shows the old account's pages | web | both | 1-2 h | checklist item 2 |

**v1-must total: about 9-11 agent days**, plus a device walk of the checklist on both platforms (Jan, about half a day
per round).

### v1-should (before or shortly after launch; push before the App Store submission)

| # | Item | Why | Native / web | Platform | Effort | Verify |
|---|---|---|---|---|---|---|
| S1 | Universal links + App Links (§7), shared with D8's sign-in link | shared puzzle/player/result links and e-mails open the app; 4.2 | server files + native routing | both | 1-1.5 d | links from Mail/Messages/WhatsApp; Android `adb shell pm get-app-links` shows verified |
| S2 | Home Screen quick actions / app shortcuts: Add time, Stopwatch, Scan a puzzle, Search (§7) | Jan's ask; delight; 4.2 | native + `/native/shortcut/{name}` redirects | both | 1 d | long-press the icon; each action lands right, signed out too |
| S3 | Haptics at success moments + scanner (one `haptic(kind)` helper: the bridge when advertised, else `navigator.vibrate`) | feel; iOS has no `vibrate` | web + free component | both | 0.5 d | on device |
| S4 | `screen-awake` component, only if the web Wake Lock fails in a WebView (§8.1) | the stopwatch screen must not dim mid-puzzle | native (tiny) + web | whichever fails | 2-4 h | stopwatch 5 min untouched |
| S5 | **Push notifications** (§7) | the most "app" feature there is; the bell already has 42 types; the strongest 4.2 argument | server + native | both | 4-6 d | real device, each type, tap → right screen, opt-out works |
| S6 | Native barcode scanner (§8.2), only if the web scanner disappoints on devices or Apple asks for more | speed and feel of a core flow | native | both | 1.5-2 d | 20 boxes on both platforms, time-to-read |
| S7 | Snapshot cache in the apps, only if Back on a device is slow or flashes (§11) | instant Back as in HEY | web | both | 0.5 d | Back to a list page with 50 rows |
| S8 | **"Open in browser for offline use"** on the live entry page in the apps (uses M7's `open_in_browser`) | judges keep the offline copy without a worker in the app (§10) | web | both | 2-3 h | airplane mode after "Ready offline" in Safari / Chrome |
| S9 | Native Menu for the row "≡" menus (time actions, puzzle actions) | native overflow menus | web markup + free component | both | 1 d | every menu item works, signed in and out |

### Later

| Item | Why | Native / web | Platform | Effort | Verify |
|---|---|---|---|---|---|
| Native sheets for the most used `modal-frame` routes | native modal feel | web routes + path config | both | 0.5 d per route | open, submit, dismiss |
| Review prompt after the 5th saved time | ratings | free component | both | 2 h | TestFlight / internal track |
| Dark mode (site-wide, then drop the forced light mode) | platform expectation | web (large) | both | 5+ d | dark-mode walk |
| Dynamic Type on iOS for the web content | accessibility | web CSS + shell setting | iOS | 1 d | largest text size |
| Widgets, Live Activity for the stopwatch, App Intents / Siri "Start stopwatch", Android ongoing stopwatch notification | delight, glanceable | native + small JSON API | both | 3-8 d each | on device |
| iOS 26 tab bar minimize on scroll, native search screen or search tab | polish | native | iOS | 1-2 d | on device |
| Passkeys (Android `webAuthenticationEnabled`, iOS `webcredentials:` associated domain) | sign-in | native + auth work | both | 2-3 d | on device |
| Smart App Banner + store badges on the website (`is_web()` only) | move mobile web users to the apps | web | web | 2 h | Safari on iOS |
| Offline judging inside the apps (native shell or iOS app-bound domains) | only if referees ask (§10) | native | both | 3-5 d | venue test |
| A native Home screen (as HEY / Basecamp) | only if the web hub proves too slow; not expected | native | both | 5+ d | - |

## 13. Open questions for Jan

1. **Nav-bar buttons per tab** (§9): Home = search + bell, Puzzles = scan, Community = messages, Profile = share +
   More. OK, or different? (Changing them later is a web change, not a release.)
2. **The More page as the home of everything else** (Explore / Account / About), reached from the Profile tab. OK, or
   should every tab root reach it?
3. **Push before the App Store submission?** It adds about a week before iOS review, but it is the strongest 4.2
   argument and the most app-like feature. Android's closed test can start without it.
4. **Quick actions**: Add time, Stopwatch, Scan a puzzle, Search puzzles. Are those the right four?
5. **Native barcode scanner**: only if the web scanner disappoints on your phones (my recommendation), or straight away?
6. **Google Analytics off in the apps**: OK? (Fewer privacy declarations; server-side activity analytics stay.)
7. **Organiser downloads and print sheets in the apps**: the native download handler plus "open in the browser" (M7) cost
   about 1.5 days. Worth it, or should those organiser tools say "use the website" in the apps?
8. **Judges in the apps**: "Open in browser for offline use" (S8) and no service worker in the apps. OK?
9. **Dark mode**: forced light for v1 (my recommendation), real dark mode later?

## Sources

1. App Review Guidelines, fetched raw 2026-12-02, "Last Updated: October 16, 2026" (4.2, 4.2.2, 2.1(a), 5.1.1(i), 4.5.4): https://developer.apple.com/app-store/review/guidelines/
2. Hotwire Native sources at the pinned tags, read locally: https://github.com/hotwired/hotwire-native-ios/tree/1.3.1 (`Session.swift`, `Navigator.swift`, `WKUIController.swift`, `DefaultErrorView.swift`, `HotwireConfig.swift`, `Bridge.swift`), https://github.com/hotwired/hotwire-native-android/tree/1.4.1 (`HotwireWebChromeClient.kt`, `Session.kt`, `HotwireWebFragmentDelegate.kt`, `HotwireConfig.kt`, `hotwire_error.xml`)
3. Hotwire Native, Native screens: https://native.hotwired.dev/overview/native-screens
4. 37signals, "Bringing Card Table to the small screen" (2023-02-15): https://dev.37signals.com/bringing-card-table-to-the-small-screen/
5. Masilotti, *Hotwire Native for Rails Developers* (Pragmatic, 2025), excerpt seen via search **[snippet]**: https://www.oreilly.com/library/view/hotwire-native-for/9798888651858/
6. Masilotti, "App Store submission tips for Hotwire Native" (2023-08-14): https://masilotti.com/turbo-native-app-store-tips
7. Masilotti, Hotwire Native deep dive: native polish (Dec 2025, paywalled) **[snippet]**: https://newsletter.masilotti.com/p/hotwire-native-deep-dive-native-polish
8. Hotwire Native, Bridge components reference: https://native.hotwired.dev/reference/bridge-components
9. Bridge components catalogue (free vs PRO): https://masilotti.com/bridge-components/
10. joemasilotti/bridge-components (README, `docs/components/*.md`, MIT licence, v0.14.0 2026-07-10, via `gh api`): https://github.com/joemasilotti/bridge-components
11. Bridge Components PRO licence, §4.2 "upload it to any public code repository": https://github.com/joemasilotti/bridge-components/blob/main/PRO-LICENSE.md
12. MDN browser-compat-data (`api/Navigator.json`, `api/WakeLock.json`, `api/Notification.json`), fetched 2026-12-02: https://github.com/mdn/browser-compat-data
13. WWDC25 session 284 (tab bar minimize) **[snippet]**: https://developer.apple.com/videos/play/wwdc2025/284/ ; Donny Wals, tab bars on iOS 26 **[snippet]**: https://www.donnywals.com/exploring-tab-bars-on-ios-26-with-liquid-glass/
14. Android 16 behaviour changes (edge-to-edge opt-out removed, predictive back on by default) **[snippet]**: https://developer.android.com/about/versions/16/behavior-changes-16
15. Apple Developer Forums, 4.2 rejections of WebView apps (2025-2026) **[snippet]**: https://developer.apple.com/forums/thread/806726 , https://developer.apple.com/forums/thread/812889 , https://developer.apple.com/forums/thread/776308
16. Google Play, Spam policy (webviews, "without permission from the website owner"): https://support.google.com/googleplay/android-developer/answer/9899034
17. Google Play, Minimum functionality: https://support.google.com/googleplay/android-developer/answer/9898783
18. Android Developers Blog, common policy issues (2020-10, webview spam) **[snippet]**: https://android-developers.googleblog.com/2020/10/developer-tips-and-guides-common-policy.html
19. Android, Create shortcuts (static shortcuts, label lengths, four shown): https://developer.android.com/develop/ui/views/launch/shortcuts/creating-shortcuts
20. WebKit, "App-Bound Domains" (2020-06-26: restricted APIs on non-bound domains, 10 domains, `limitsNavigationsToAppBoundDomains`): https://webkit.org/blog/10882/app-bound-domains/
21. Service workers in WKWebView need app-bound domains (WebKit bug 227531, cap of 3 per WebView; Apple forum threads) **[snippet]**: https://bugs.webkit.org/show_bug.cgi?id=227531 , https://developer.apple.com/forums/thread/781744 , https://developer.apple.com/forums/thread/722160
22. Sentry for Apple platforms: https://docs.sentry.io/platforms/apple/
23. Sentry for Android: https://docs.sentry.io/platforms/android/
- [B n] / [V] = the sources of research B and V in this folder; `judge-offline.md` = `docs/features/competitions-management/judge-offline.md`.
