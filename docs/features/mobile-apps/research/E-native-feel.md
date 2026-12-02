# E. Native feel: what to build natively for v1, and what later

Research date: 2026-12-02. Question: how do the iOS and Android apps feel like good native apps, and not "a website in a
frame", while staying one web codebase with the least extra work? Jan's bar: "the first version does not need to be
perfect but it must not feel clumsy or buggy". Everything on the website stays available in the apps.

Method: Hotwire Native iOS **1.3.1** and Android **1.4.1** sources read at their release tags (cloned, not docs only), the
free bridge-component library read through `gh api`, the App Review Guidelines fetched raw ("Last Updated: October 16,
2026"), Google Play policy pages, MDN browser-compat-data for WebView API support, our own code on branch `mobile-apps`,
and Jan's Android screenshots from 2026-12-02 (taken before the UX agent's current header work). Numbered sources are at
the end. Tags as in B and V: **[inference]** = my conclusion, no source states it; **[unverified]** = needs a device or
a source I could not load; **[snippet]** = seen in a search result only, not on the fetched page.

Out of scope here, because other agents own them: guest gate pages, top-bar clutter, hiding social login (UX agent);
social sign-in through the system browser (D8 agent); store listings, icons and screenshots (research D).

## Summary

**The ten things to build, in order** (effort = implementation by an agent plus Jan's device check):

| # | What | Effort |
|---|---|---|
| 1 | Bridge foundation + **native nav-bar buttons replace the web header** in the apps | 2-2.5 d |
| 2 | **"More" page** replaces the hamburger menu and the footer (privacy, delete account, language, feedback, app version) | 1 d |
| 3 | **Reset the other tabs after sign-in / sign-out** (no stale "Sign in" gate on a second tab) | 0.5 d |
| 4 | Native basics: **forced light appearance**, brand-tinted bars, white launch screen with the logo | 2-3 h |
| 5 | **Localized, friendly native error/offline screen** and localized alert/confirm buttons (both are English-only today) | 0.5 d |
| 6 | **Crash and permission hardening**: microphone usage string, `accept="image/*"` on 7 file fields, no double camera prompt on iOS | 2-3 h |
| 7 | **No dead taps**: native download handling for exports/CSV/images + a link audit | 1-1.5 d |
| 8 | **App-only CSS layer**: no tap flash, no text selection on chrome, no iOS link previews, Bootstrap modals and menus as bottom sheets, no duplicate page title | 1 d |
| 9 | **Share on Android** (links and the result image; Android WebView has no `navigator.share`) | 1 d |
| 10 | **Sentry in both shells** + stale page reload and Mercure reconnect when the app returns from the background | 1 d |

Right behind them (v1-should): universal links / App Links + Home Screen quick actions (2 d together), haptics,
keep-screen-awake for the stopwatch, and **push notifications (4-6 d), strongly recommended before the App Store
submission**.

**Review risk (judgement, see §6):** as the apps are today (web header under a native title, web hamburger menu,
English-only error screens, no device features beyond the tab bar), **iOS 4.2 risk is medium-high**. Google Play risk is
**low** for "webview spam", because we own the site, but **medium for "broken functionality"** (dead download taps, a
possible crash on the file picker). After the v1-must list plus push, quick actions, universal links, share and haptics,
the risk is **medium-low on iOS and low on Play**. No source promises approval: 4.2 is enforced inconsistently.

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
- One screenshot shows Hotwire's default error screen: "Error loading page / Turbo Not Present". That was the Add tab
  before the gate pages existed. It shows what any page or response without Turbo would look like (a download, a
  non-HTML answer), and the text is English and technical.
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
| Button | free | native nav-bar button (text or SF Symbol / Material Symbol), one per side (`data-bridge-side="left"`) that clicks the HTML element under it |
| Menu | free | native `UIMenu` / Android `DropdownMenu` built from HTML links, for the "≡" action menus |
| Share | free | native share sheet for a **URL** (not files) |
| Haptic | free | success/warning/error haptics (Android 11+) |
| Alert, Toast, Form, Search, Theme, Review Prompt | free | Alert/Form not needed in v1 (see §5); Review Prompt later |
| Barcode Scanner, Notification Token, Location, Permissions, Biometrics, Document Scanner, NFC | **PRO** | **cannot be used here**: the PRO licence forbids uploading the software "to any public code repository" [11], and this repo is public. Write our own scanner and notification-token components (small, see §8 and §7) |

Requirements: Hotwire Native iOS 1.2+ / Android 1.2+, Kotlin 2.2.0+ (we have 2.3.0), `KotlinXJsonConverter` on
Android [10].

## 3. What we inherit from Hotwire Native 1.3.1 / 1.4.1 (read in the sources)

| Behaviour | iOS 1.3.1 | Android 1.4.1 | Consequence |
|---|---|---|---|
| WebView content process killed (memory) | `webViewWebContentProcessDidTerminate` → `reloadIfPermitted` (`Navigator.swift:244`) | `onRenderProcessGone` → new WebView + visit (`HotwireWebFragmentDelegate.kt:243`) | Handled. Only check it on a device (§10). |
| Error screen | `DefaultErrorView`: hard-coded "Error loading page", the error's `localizedDescription`, "Retry" | `hotwire_error.xml` with library strings in `values/` only (English) | **English and technical in all 6 locales**. Replace with our own view (iOS `Hotwire.config.makeCustomErrorView`) / override the strings in our `values-xx` (Android). |
| JS `alert()` / `confirm()` | `WKUIController` → native `UIAlertController`, buttons hard-coded "Close" / "OK" / "Cancel" | `MaterialAlertDialogBuilder` with `hotwire_dialog_ok/cancel`, English only | Native already, which is good: Turbo's `data-turbo-confirm` (10 uses) and our 15 `confirm()` calls become native alerts. **Buttons need localizing.** |
| File input | system picker | `FileChooserDelegate` + `CameraCaptureDelegate` + library FileProvider | Works on both. iOS needs the usage strings (§8.3). |
| Camera for `getUserMedia` | **no `requestMediaCapturePermissionFor` in the library** | `onPermissionRequest` → `webViewPermissionDelegate` | iOS: WebKit's own per-site prompt on top of the system prompt **[inference, verify on device]**. |
| Download (`Content-Disposition: attachment`) | no download handling in the library | `setDownloadListener` → `visitProposedToLocation(url)`, so a download becomes a **visit** | **Exports and CSVs are dead taps or error screens** (§8.8). |
| Back navigation | pop → Turbo **restore** visit (`Session.swift:286`) | same | Our `<meta name="turbo-cache-control" content="no-cache">` means no snapshot, so every Back **refetches the page** under the screenshot. Fine if fast; measure (§7 S8). |
| Tabs and sign-in | one `Navigator` per tab; `Session.markContentAsStale()` and `Navigator.clearAll()` exist | one `NavigatorHost` per tab | Nothing resets the other tabs when the sign-in state changes (§7 M3). |
| Links to other hosts | `SafariViewControllerRouteDecisionHandler` | `BrowserTabRouteDecisionHandler` (Custom Tab) | Already right for Stripe-free external links, Instagram, GitHub, organisers' sites. |

## 4. Web APIs inside the two WebViews (MDN browser-compat-data, fetched 2026-12-02) [12]

| API | Android WebView | iOS WKWebView | Our code that depends on it |
|---|---|---|---|
| `navigator.share` / `canShare` | **not supported** (crbug 40540400) | mirrors Safari iOS (supported) | `share_link_controller.js` falls back to copying the link; `share_image_controller.js` **hides the "share result image" button** in the Android app |
| `navigator.vibrate` | supported (needs a user gesture) | **not supported** | scanner feedback and `holo_medal_controller.js`: silent on iOS |
| Screen Wake Lock | "mirror" of Chrome (an inherited default, not a test) | "mirror" of Safari iOS 18.4+ | stopwatch, compete, live entry, displays. **[unverified]**: test on both devices before relying on it |
| `Notification` / web push | **not supported** | **not supported** | push must be native (§7 S5) |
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
- **Back**: iOS edge swipe (native, free), Android system back + predictive back (enabled by default for targetSdk 36 on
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
| "Download our app" banner | none | never in the apps; on the web later as Apple's Smart App Banner (`is_web()` only) |
| Google Analytics | `load_analytics` in `base.html.twig` | **off in the apps**: one less SDK-like tracker to declare in the privacy labels / data safety. Server-side activity analytics already exist |
| Hover states, tap flash | Bootstrap `:hover`, default `-webkit-tap-highlight-color` | `-webkit-tap-highlight-color: transparent` + an `:active` state |
| Text selection / long-press callout on buttons, nav, tabs, cards | default | `user-select: none` and `-webkit-touch-callout: none` on chrome only (never on content text, names, codes) |
| iOS long-press link preview (Safari-style peek) | WKWebView default `allowsLinkPreview = true` | off in the shell (`makeCustomWebView`) |
| 300 ms tap delay, zoom on input focus | `width=device-width, …, maximum-scale=1` already | nothing to do; keep inputs ≥ 16 px |
| Bootstrap modals (`#dynamic-modal-container`, `modal-frame`) | centred web dialog | styled as a bottom sheet in the apps (§8.5) |
| Bootstrap dropdown menus ("≡" on rows, time actions) | small floating web menu | bottom action-sheet styling in v1; native Menu component later |
| Web pull-to-refresh | `pwa_lifecycle_controller.js`, PWA only | already off in the apps; Hotwire's native pull-to-refresh is on (path configuration) |
| `target="_blank"` (84) and `data-turbo="false"` (84) links | many | same host → pushed screen (Hotwire); other host → in-app browser. Audit for downloads (§8.8) |

## 6. Store review: what gets rejected, what passes, our risk

**Apple** (guidelines fetched raw, "Last Updated: October 16, 2026" [1]):

- 4.2: "features, content, and UI that elevate it beyond a repackaged website. If your app is not particularly useful,
  unique, or 'app-like,' it doesn't belong on the App Store." 4.2.2: not "web clippings, content aggregators, or a
  collection of links".
- 2.1(a): "fully functional URLs … placeholder text, empty websites, and other temporary content should be scrubbed".
  Crashes are the classic 2.1 rejection in WebView apps: Masilotti names `<input type="file">` without the usage
  strings [6].
- 5.1.1(i): "a link to their privacy policy … **within the app in an easily accessible manner**". Our footer holds the
  privacy link and is hidden in the apps, so **today the apps have no privacy link**. The More page fixes it.
- 5.1.1(v): account deletion in the app. Reachable today only through edit-profile; the More page makes it one tap away.
- 4.5.4: push "must not be required for the app to function", and no marketing pushes without opt-in.

What reviewers reject, from forum reports (2025-2026): wrappers that look and navigate like the website; a few apps
were rejected even with push, location and sharing, with Apple saying those "do not provide a robust enough
experience" [B 30][15 snippet]. The two most detailed 2026 threads did not load (403/502), so this rests on search
snippets. The pattern that passes, per Masilotti [6] and the forum snippets: **the app looks and navigates natively**
(native tabs, native bar buttons and menus, native sheets, no web header or footer) and **uses the device** (push,
camera scanning, share, haptics, Home Screen actions, links that open the app). The Notes for Review list those
features. MSP has a real case: a personal puzzle-time tracker with a stopwatch, a barcode scanner, a catalogue of 41k
puzzles and live competitions is not a "collection of links".

**Google Play** [16][17]: the webview policy forbids apps whose primary purpose is "to provide a webview of a website
**without permission from the website owner**". We are the owner, so it does not apply. Minimum functionality: "apps that
crash, force close, freeze, or otherwise function abnormally" and "Apps that load, but are not responsive" are the real
risk for us (a download tap that does nothing, an English error page). The 2020 Play blog still says "think through what
users can do or do better with the app than in a web experience" [18].

**Verdict (judgement):**

| | iOS 4.2 / 2.1 | Play minimum functionality |
|---|---|---|
| Today | **medium-high**: native tabs only; web header, web menu, footer gone without a privacy link, English error screens | **low** for webview spam, **medium** for broken functionality |
| After v1-must | **medium**: native chrome, no dead taps, privacy + deletion reachable | **low** |
| After v1-must + S1-S5 (links, quick actions, haptics, wake, push) | **medium-low** | **low** |

If Apple still rejects under 4.2: reply with the Notes list and a short screen recording of the native features; the
next lever is the native scanner (§8.2).

## 7. Quick wins that delight (effort and order)

| Feature | What | Effort | Order |
|---|---|---|---|
| **Universal links + App Links** | `/.well-known/apple-app-site-association` and `/.well-known/assetlinks.json` (Play App Signing SHA-256), Associated Domains entitlement, `autoVerify` intent filter; route the incoming URL into the selected tab's navigator (iOS `scene(_:continue:)`; Android: Hotwire 1.4.1 no longer follows the launch Intent, so `onNewIntent` / `onCreate` route it yourself [B 2]) | 1-1.5 d | v1-should, together with D8's e-mailed sign-in link. **Exclude** `/api/`, `/internal-api/`, `/native/`, `/-/`, `/build/`, social-login callbacks, downloads, purchase routes |
| **Home Screen quick actions (iOS) / app shortcuts (Android)** | static, 3-4 items: **Add time**, **Stopwatch**, **Scan a puzzle**, **Search puzzles**. iOS: `UIApplicationShortcutItems` in `Info.plist` (localized in `InfoPlist.strings`) + `windowScene(_:performActionFor:)` and the launch `shortcutItem`. Android: `res/xml/shortcuts.xml`, `<meta-data android:name="android.app.shortcuts">`, short label ≤ 10 chars, most launchers show 4 [19]. Each opens a locale-free `/native/shortcut/{name}` redirect (like `/native/tab/*`), so destinations change server-side. Scan = puzzles page with the scanner's existing `autostart` value | 1 d both (shares URL routing with links) | v1-should |
| **Push notifications** | 42 `NotificationType`s already feed the bell. Server: device-token table + sender (APNs HTTP/2 with a `.p8` key, FCM HTTP v1), a per-type opt-in reusing the e-mail preferences, payload = the notification's URL. Shells: own `notification-token` bridge component (PRO one unusable), permission asked **after a meaningful moment** (first saved time), tap → route URL. 4.5.4 rules | 4-6 d | v1-should, before the App Store submission (the strongest 4.2 argument); not needed for the Play closed test |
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
   is better (instant start, autofocus, no double prompt): iOS VisionKit `DataScannerViewController`, Android Google
   Code Scanner (Play services, **no CAMERA permission**, Google's own UI) **[inference: API choice]**. Own component
   named `barcode-scanner` (the hook exists; its prototype `window.webkit.messageHandlers.scanner` branch should become a
   bridge reply). 1.5-2 d. **Build only if the device test of the web scanner disappoints**, or as the 4.2 fallback.
3. **Photo uploads** (add result, avatar, puzzle box, logos). Both shells open the system picker. On iOS, a file input
   **without `accept`** also offers video capture, which needs `NSMicrophoneUsageDescription`; ours lacks it, so
   recording would crash the app **[inference, verify on device]**. Seven `FileType` fields have no `accept`:
   `EditProfileFormType::avatar`, `PuzzleAddFormType::puzzlePhoto`, `PuzzleRecordFormType::puzzlePhoto`,
   `ArtistProfileFormType::photo`, `OrganizationFormType::logo`, `CompetitionFormType::logo`,
   `RoundPuzzleFormType::puzzlePhoto`. Add `accept="image/*"` (better on the web too) **and** the usage string. HEIC from
   the iPhone camera: check what arrives (WebKit transcodes to JPEG when HEIC is not accepted **[unverified]**).
4. **Live pages** (Mercure SSE: `mercure_hub_controller.js`, `conversation_realtime_controller.js`, live results,
   online watch). In the background, iOS suspends the WebView, so an EventSource can come back dead. `live_results_controller.js`
   already re-syncs on `visibilitychange`. Give the bell and chat the same: reopen when `readyState === CLOSED` and refresh
   the frame. Also enable `pwa_lifecycle_controller.js`'s "reload after 15 min hidden, unless a form is dirty" in the apps
   (today PWA only).
5. **Modals** (`#dynamic-modal-container` + `modal-frame`, `confirm_modal_controller.js`). Keep them web in v1: Turbo
   Frame modals depend on the hosting page, and making them native sheets means a full page per route (path-config
   modal rule). Style them as **bottom sheets** in the apps (full width, rounded top, slide up, safe-area padding) with
   CSS under `html.native-app`. Later: move the most used modal routes to native sheets one by one.
6. **Add-result form** (must never break). **No native change inside the form in v1**: no Form bridge (native submit
   in the bar), no path-config change beyond the existing no-pull-to-refresh. Only verify it on devices: photo,
   TomSelect with the keyboard, date picker, the keyboard not covering the submit button (Android `adjustResize` is set),
   redirect after POST (Hotwire iOS #274/#276, STATUS phase 1).
7. **External links**: other hosts open in SFSafariViewController / Custom Tab, which is right. Purchase routes are 404 in
   the apps (D5). `mailto:` goes to the system.
8. **Downloads**: `ExportPuzzlerDataDownloadController`, `ExportPuzzleLibraryDownloadController`,
   `ExportCompetitionParticipantsController`, `OfficialResults/ExportRoundResultsController`,
   `OnlineRounds/OnlineLinksCsvController`, `ParticipantClaim/ParticipantClaimLinksCsvController`,
   `DownloadCompetitionParticipantTemplateController`, plus images from `ResultImageController` and
   `XpShareCardController`. On Android a download becomes a visit; iOS has no handler. The in-app browser does not share
   the WebView's cookies, so it cannot fetch signed-in exports. Fix: a `DOWNLOAD_ROUTES` list in
   `NativePathConfiguration` (built from the router like `MODAL_ROUTES`) adds a property such as `"download": true`. A
   small route decision handler in each shell fetches the URL with the WebView's cookies (iOS `WKHTTPCookieStore`,
   Android `CookieManager`) and hands the file to the share sheet (iOS `UIActivityViewController` → "Save to Files") or
   `MediaStore` Downloads + a snackbar (Android). **[inference: design]**
9. **Maps**: none on the site. Nothing to do.

## 9. Header, menu and footer in the apps (concrete)

Target for the public launch: **no web header, no web footer, no web hamburger in the apps**.

- **Native title** from `<title>` (the `native_title` block exists). Hide the page H1 in the apps **on tab roots only**
  where it repeats the title (a `d-native-none` utility class on those H1s). On pushed screens the H1 can stay when it
  carries more than the title.
- **Native nav-bar buttons** (Button component, one per side), set by markup in the page or in `base.html.twig` per route.
  Markup sketch, the button clicks the existing web element:
  `<a href="{{ path('notifications') }}" data-controller="bridge--button" data-bridge-ios-image="bell" data-bridge-android-image="notifications" hidden>`

  | Tab root | Left | Right |
  |---|---|---|
  | Home (hub / welcome) | Search (`magnifyingglass`, clicks the web search toggle) | Notifications (`bell` / `bell.badge` when unread, server picks the symbol) |
  | Puzzles | – | Scan (`barcode.viewfinder`) |
  | Community | – | Messages (`bubble.left.and.bubble.right`, `.fill` when unread) |
  | Profile (own profile / gate) | Share profile (signed in) | **More** (`ellipsis.circle` / `more_horiz`) |
  | Pushed screens | Back (native) | the page's action: Share on puzzle / player / result pages; the "≡" row menus as a native Menu later |

- **`/native/{locale}/more`** (new, web, server-rendered, styled like a grouped settings list): everything the hamburger,
  the topbar and the footer hold today, in three groups.
  - **Explore**: Events, Marketplace, Ladder, Stopwatch, Compare, Partner finder, Badges, Guides, FAQ, Feature requests,
    For organisers / artists / developers. Moderators also get their queues.
  - **Account**: Edit profile, notification settings, membership **status** (members only, D5), export data, delete
    account, sign out.
  - **About**: Send feedback, language, privacy policy, terms, data deletion, Instagram, GitHub, and the app version
    and build (read from the user agent).

  It is a web page, so it changes without a release.
- **Gating** (D3): hide `<header>` with CSS only when the shell advertises `button` (`html[data-bridge-components~="button"]`
  plus a server-side check of `bridge-components: [...]` in the UA, so it renders right without a flash). An older shell
  without the component keeps the slimmed web header that the UX agent is building now, so nothing is ever unreachable.
- The More page replaces `native/_menu_items.html.twig` and the hamburger; the canary tests that check purchase links
  (`NativeAppPurchaseCanaryTest`) get the new page added.

## 10. Quality bar and testing

**Crash and error reporting.** The site already reports to Sentry (`sentry/sentry-symfony`). Add Sentry Cocoa (SPM) and
Sentry Android (Gradle) with `release` = app version and the environment, to catch native crashes and ANRs [20][21]. Add
a Hotwire visit-error hook that logs failed visits (URL, status) at warning, so a broken route in the apps shows up like a
web 500. The server already sees the app version in the UA (`MySpeedPuzzling iOS/1.0`). Tag Sentry PHP events with it.

**Performance.** Cold start to first content under ~2 s on a mid Android phone: white launch screen + logo (no colour
flash), lazy tabs (already `lazyLoadTabs: true`), tab start URLs are one 302. Back navigation refetches (snapshot cache
off); if a pop feels slow or flashes on a device, enable Turbo's snapshot cache **in the apps only** (Hotwire clears it
after form submissions; `turbo:before-cache` must close open modals and dropdowns). Memory: open 20 screens across tabs,
background the app for 10 minutes and come back. It must reload, not show white (both libraries handle a killed
process; §3).

**Accessibility.** Android WebView follows the system font size (`textZoom`), so test at 200 %. WKWebView ignores Dynamic
Type (later: `-apple-system-body` scaling in the apps). VoiceOver/TalkBack: native buttons need `accessibilityLabel`
(the Button component takes the title).

**Checklist before TestFlight / each Play upload** (both platforms, real device, signed-out and signed-in, one non-English
locale such as cs or ja):

1. Cold start: no colour flash, Home renders, each tab loads its root, re-tap a tab → back to its root.
2. Sign in from the Add tab → Add, Profile and Home all show the signed-in state (M3); sign out → all reset.
3. Add a result with a photo (camera **and** library); edit it; delete it with the native confirm in the device language.
4. Stopwatch: start, lock the phone 2 min, unlock → time right; screen stays on while running.
5. Scanner: first use asks for the camera once; scan a box; deny the permission → a helpful message.
6. Every download (§8.8) produces a file or share sheet; no error screen.
7. Share a puzzle, a profile and a result image: native share sheet on both platforms.
8. Airplane mode → localized friendly error with Retry; back online → Retry works.
9. Background 15+ minutes → the page refreshes (unless a form is dirty); bell and chat receive new events.
10. Rotate is locked to portrait; dark-mode phone → light bars; 200 % font → no clipped buttons.
11. External links (Instagram, an organiser site) open in the in-app browser and return.
12. More page: privacy policy, delete account, language switch, feedback, sign out.
13. Universal/App link from Mail/Messages opens the right screen in the app (after S1); quick actions (after S2).
14. Kill the app during an upload → no crash on relaunch; a Sentry test crash arrives with the right release.

## 11. Prioritised build list

Effort = agent implementation + tests, excluding Jan's device walk. "Web" = no store release needed for later changes.

### v1-must (before the public launch, ideally before the first wider closed test)

| # | Item | Why | Native / web | Platform | Effort | Verify |
|---|---|---|---|---|---|---|
| M1 | **Bridge foundation**: add `@hotwired/hotwire-native-bridge` + `@joemasilotti/bridge-components` (free part) to `package.json`, register `controllers` in `assets/app.js`; SPM package + `Hotwire.registerBridgeComponents(Bridgework.coreComponents)` in `AppDelegate.swift`; JitPack + `KotlinXJsonConverter` + registration in `MspApplication.kt` | prerequisite for M2, M9, S3; components degrade to web on old shells | both | iOS + Android + web | 0.5 d | UA shows `bridge-components: [button menu share …]`; `html[data-bridge-components]` set |
| M2 | **Native nav-bar buttons replace the web header** (§9 table), header hidden when `button` is advertised | the #1 "website in a frame" tell; 4.2 | web markup + native components | both | 1.5-2 d | screenshots of 4 tab roots on both platforms show no web header; each button opens the right screen |
| M3 | **Reset other tabs on sign-in/out**: a tiny `auth-state` bridge component in `base.html.twig` carrying "guest"/player id; on change the shell calls `markContentAsStale()` / `clearAll()` on the other tabs (iOS) and pops/reloads the other `NavigatorHost`s (Android) | without it the Profile tab keeps showing the sign-in gate after signing in from Add; that feels buggy | native (~40 lines each) + 1 line web | both | 0.5 d | checklist item 2 |
| M4 | **More page** `/native/{locale}/more` (§9), linked from the Profile tab's right button; replaces `native/_menu_items.html.twig` and the hamburger | privacy link 5.1.1(i), deletion 5.1.1(v), every web feature reachable | web | both | 1 d | `NativeEndpointsTest` + canary; every footer/menu link present |
| M5 | **Native look basics**: `UIUserInterfaceStyle = Light`; Android `Theme.Material3.Light.NoActionBar` with brand `colorSurface`/indicator colours; launch screen white + logo (`UILaunchScreen.UIImageName`, Android 12 SplashScreen); GA off in the apps (`load_analytics` and not `is_native_app()`) | dark bars around a light site and a colour flash read as unfinished; fewer privacy declarations | native config + 1 Twig line | both | 2-3 h | dark-mode phone screenshot; cold start video |
| M6 | **Localized error/offline screen and alert buttons**: iOS custom `ErrorPresentableView` (friendly text per error type, Retry) via `makeCustomErrorView`, subclass `WKUIController` with `NSLocalizedString` buttons set as `navigator.webkitUIDelegate`; Android override `hotwire_error_message`, `hotwire_dialog_ok/cancel` etc. in `values-{cs,de,es,fr,ja}` (+ a friendlier `hotwire_error.xml` if needed) | English "Error loading page / Turbo Not Present" in a Japanese app is the definition of clumsy | native strings | both | 0.5 d | airplane mode in `cs` and `ja` |
| M7 | **Crash/permission hardening**: `NSMicrophoneUsageDescription` (6 locales via `InfoPlist.strings`); `accept="image/*"` on the 7 fields (§8.3); iOS `requestMediaCapturePermissionFor` → `.grant` for our own host (in the M6 `WKUIController` subclass) | 2.1 crash risk; double camera prompt | native + web | iOS (+ web) | 2-3 h | checklist items 3 and 5 |
| M8 | **No dead taps**: `DOWNLOAD_ROUTES` property in `NativePathConfiguration` + cookie-carrying download handler per shell (§8.8); one pass over the 84 `data-turbo="false"` and 84 `target="_blank"` links and every non-HTML route | Play "broken functionality"; Jan's "all functionality stays available" | web config + native handler | both | 1-1.5 d | checklist item 6; a path-config test that each listed route exists |
| M9 | **App-only CSS layer** `assets/styles/_native-app.scss` under `html.native-app`: tap highlight, `user-select`/`touch-callout` on chrome, `:active` states, bottom-sheet modals and dropdowns, `d-native-none` for repeated H1s, fixed bottom elements (toasts, comparison launcher) with safe-area padding; iOS `allowsLinkPreview = false` in `makeCustomWebView` | the small things that separate "app" from "page" | web (+1 line iOS) | both | 1 d | screen recording: tap a card, long-press a link, open a modal, open a row menu |
| M10 | **Share on Android**: `share_link_controller.js` uses the Share component when advertised; a small own `share-image` component (download the image → FileProvider → `ACTION_SEND`; iOS keeps `navigator.share`) for `share_image_controller.js` | the share-result-image button is hidden in the Android app today; sharing results is a growth loop | web + native | Android (iOS check) | 1 d | checklist item 7 |
| M11 | **Sentry Cocoa + Sentry Android** with release/env; visit-error logging; app version tag on PHP events | first mobile app: without it, crashes in testers' hands stay invisible | native + server | both | 0.5 d | a forced test crash arrives in Sentry |
| M12 | **Return-to-app freshness**: `pwa_lifecycle_controller.js` stale reload also in the apps; `mercure_hub_controller.js` / `conversation_realtime_controller.js` reopen a closed EventSource on `visibilitychange` | stale bell, chat and lists after the phone sat in a pocket feel broken | web | both | 2-3 h | checklist item 9 |

**v1-must total: about 8-10 agent days**, plus a device walk of the checklist on both platforms (Jan, ~half a day per round).

### v1-should (before or shortly after launch; push before the App Store submission)

| # | Item | Why | Native / web | Platform | Effort | Verify |
|---|---|---|---|---|---|---|
| S1 | Universal links + App Links (§7), shared with D8's sign-in link | shared puzzle/player/result links and e-mails open the app; 4.2 | server files + native routing | both | 1-1.5 d | link from Mail/Messages/WhatsApp; Android `adb shell pm get-app-links` verified |
| S2 | Home Screen quick actions / app shortcuts: Add time, Stopwatch, Scan a puzzle, Search (§7) | Jan's ask; delight; 4.2 | native + `/native/shortcut/{name}` redirects | both | 1 d | long-press the icon, each action lands right, signed-out too |
| S3 | Haptics at success moments + scanner (one `haptic(kind)` helper: bridge when advertised, else `navigator.vibrate`) | feel; iOS has no `vibrate` | web + free component | both | 0.5 d | on device |
| S4 | `screen-awake` component, only if the web Wake Lock fails in a WebView (§8.1) | the stopwatch screen must not dim mid-puzzle | native (tiny) + web | whichever fails | 2-4 h | stopwatch 5 min untouched |
| S5 | **Push notifications** (§7) | the most "app" feature there is; the bell already has 42 types; strongest 4.2 argument | server + native | both | 4-6 d | real device, each type, tap → right screen, opt-out works |
| S6 | Native barcode scanner (§8.2), only if the web scanner disappoints on devices or Apple asks for more | speed and feel of a core flow | native | both | 1.5-2 d | 20 boxes, both platforms, time-to-read |
| S7 | Snapshot cache in the apps, only if a Back on a device is slow or flashes (§10) | instant Back as in HEY | web | both | 0.5 d | Back after a list page with 50 rows |
| S8 | Native Menu for the row "≡" menus (time actions, puzzle actions) | native overflow menus | web markup + free component | both | 1 d | each menu item works, signed in/out |

### Later

- Native sheets for the most used `modal-frame` routes (path-config modal rule, route by route).
- Review prompt after the 5th saved time.
- Dark mode (a site-wide project, then drop the forced light mode).
- Dynamic Type on iOS for the web content.
- Widgets (my stats, running stopwatch), Live Activity for the stopwatch, App Intents / Siri "Start stopwatch", Android
  ongoing stopwatch notification.
- iOS 26 tab-bar minimize on scroll, a native search screen or search tab.
- Passkeys (Android `webAuthenticationEnabled`, iOS `webcredentials:` associated domain), with the auth work.
- Smart App Banner on the website (`is_web()` only) once the apps are public.
- A native Home screen (as HEY/Basecamp) only if the web hub ever proves too slow. Not expected.

## 12. Open questions for Jan

1. **Nav-bar buttons per tab** (§9): Home = search + bell, Puzzles = scan, Community = messages, Profile = share +
   More. OK, or would you place them differently? (Changing them later is a web change, not a release.)
2. **More page as the home of everything else** (Explore / Account / About), reached from the Profile tab. OK, or do you
   want it reachable from every tab root?
3. **Push before the App Store submission?** It adds ~1 week before iOS review, but it is the strongest 4.2 argument and
   the most app-like feature. Android's closed test can start without it.
4. **Quick actions**: Add time, Stopwatch, Scan a puzzle, Search puzzles. Is that the right four?
5. **Native barcode scanner**: build it only if the web scanner disappoints on your phones (my recommendation), or
   straight away for v1?
6. **Google Analytics off in the apps**: OK? (Fewer privacy declarations; server-side activity analytics stay.)
7. **Organiser downloads (CSV exports) in the apps**: the native download handler (M8) costs ~1 day. Is that worth it, or
   should organiser exports show "available on the website" in the apps?
8. **Dark mode**: forced light for v1 (my recommendation), real dark mode later?

## Sources

1. App Review Guidelines, fetched raw 2026-12-02, "Last Updated: October 16, 2026" (4.2, 4.2.2, 2.1(a), 5.1.1(i), 4.5.4): https://developer.apple.com/app-store/review/guidelines/
2. Hotwire Native sources at the pinned tags, read locally: https://github.com/hotwired/hotwire-native-ios/tree/1.3.1 (`Session.swift`, `Navigator.swift`, `WKUIController.swift`, `DefaultErrorView.swift`, `HotwireConfig.swift`), https://github.com/hotwired/hotwire-native-android/tree/1.4.1 (`HotwireWebChromeClient.kt`, `Session.kt`, `HotwireWebFragmentDelegate.kt`, `HotwireConfig.kt`, `hotwire_error.xml`)
3. Hotwire Native, Native screens: https://native.hotwired.dev/overview/native-screens
4. 37signals, "Bringing Card Table to the small screen" (2023-02-15): https://dev.37signals.com/bringing-card-table-to-the-small-screen/
5. Masilotti, *Hotwire Native for Rails Developers* (Pragmatic, 2025), excerpt seen via search **[snippet]**: https://www.oreilly.com/library/view/hotwire-native-for/9798888651858/
6. Masilotti, "App Store submission tips for Hotwire Native" (2023-08-14): https://masilotti.com/turbo-native-app-store-tips
7. Masilotti, Hotwire Native deep dive: native polish (Dec 2025, paywalled) **[snippet]**: https://newsletter.masilotti.com/p/hotwire-native-deep-dive-native-polish
8. Hotwire Native, Bridge components reference: https://native.hotwired.dev/reference/bridge-components
9. Bridge components catalogue (free vs PRO): https://masilotti.com/bridge-components/
10. joemasilotti/bridge-components (README, `docs/components/*.md`, licence MIT, v0.14.0 2026-07-10, via `gh api`): https://github.com/joemasilotti/bridge-components
11. Bridge Components PRO licence, §4.2 "upload it to any public code repository": https://github.com/joemasilotti/bridge-components/blob/main/PRO-LICENSE.md
12. MDN browser-compat-data (`api/Navigator.json`, `api/WakeLock.json`, `api/Notification.json`), fetched 2026-12-02: https://github.com/mdn/browser-compat-data
13. WWDC25 session 284 "Build a UIKit app with the new design" (tab bar minimize) **[snippet]**: https://developer.apple.com/videos/play/wwdc2025/284/ ; Donny Wals, tab bars on iOS 26 **[snippet]**: https://www.donnywals.com/exploring-tab-bars-on-ios-26-with-liquid-glass/
14. Android 16 behaviour changes (edge-to-edge opt-out removed, predictive back default) **[snippet]**: https://developer.android.com/about/versions/16/behavior-changes-16
15. Apple Developer Forums, 4.2 rejections of WebView apps (2025-2026) **[snippet]**: https://developer.apple.com/forums/thread/806726 , https://developer.apple.com/forums/thread/812889 , https://developer.apple.com/forums/thread/776308
16. Google Play, Spam policy (webviews, "without permission from the website owner"): https://support.google.com/googleplay/android-developer/answer/9899034
17. Google Play, Minimum functionality: https://support.google.com/googleplay/android-developer/answer/9898783
18. Android Developers Blog, common policy issues (2020-10, webview spam) **[snippet]**: https://android-developers.googleblog.com/2020/10/developer-tips-and-guides-common-policy.html
19. Android, Create shortcuts (static shortcuts, label lengths, four shown): https://developer.android.com/develop/ui/views/launch/shortcuts/creating-shortcuts
20. Sentry for Apple platforms: https://docs.sentry.io/platforms/apple/
21. Sentry for Android: https://docs.sentry.io/platforms/android/
- [B n] / [V] = sources of research B and V in this folder.
