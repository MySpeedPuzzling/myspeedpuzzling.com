# B. Shell approach: how to wrap MySpeedPuzzling as iOS + Android apps

Research date: 2026-12-01. Scope: which shell technology fits a single developer with no mobile experience, an existing
server-rendered Symfony/Twig + Turbo/Stimulus site, and the goal "new features reach the apps without store releases".
The existing `ios/`/`android/` prototype is deliberately not assessed here (separate audit). The store payment *policy*
is covered by another research document; here only the technical integration cost. Every factual claim cites a
numbered source (list at the end). **[inference]** = my conclusion, no source states it; **[unverified]** = not confirmed.

## Recommendation (short)

**Hotwire Native on both platforms** (iOS 1.3.1, Android 1.4.1, JS bridge 1.2.2 [1][2][3]).

- It is built for this stack: the shell drives the site's own Turbo session, and the web side of every native feature is a
  Stimulus controller (`BridgeComponent`) [7]. The site already runs Turbo Drive globally (`assets/app.js`) and already
  recognises the native user agents (`src/Services/PlatformDetector.php`).
- It is the most server-driven option that still has native navigation: per-URL behaviour (push/modal/replace/refresh,
  pull-to-refresh, native screen) comes from a JSON file the server serves and the app caches [4][5][6]. Web features
  need **no release**; only a new native capability (bridge component), a new native screen or a tab change does.
- It gives native tab bar, navigation stack and modals out of the box [10][11]. That is what hybrid apps usually show to pass
  App Store guideline 4.2 [18][33], and it is what Capacitor remote mode and PWABuilder lack.
- The native code is small and mostly one-time: an app delegate, a tab list, and one Swift + one Kotlin class per bridge
  component. Dependencies are two libraries plus the platform SDKs. Capacitor brings a yearly major with a plugin
  ecosystem that lags [20][23]; Expo brings three SDK upgrades a year [32].

Runner-up: **Capacitor remote-URL mode**, only if writing any Swift/Kotlin is unacceptable. Its own docs say `server.url` is
"not intended for use in production" [21], its UI is all-web (higher 4.2 risk) and its plugin set is mid-migration to v9 [25].
**TWA (Bubblewrap)** is a solid Android-only fallback but leaves iOS unsolved, so two stacks; **PWABuilder iOS** is
experimental and has a documented 4.2 rejection [30]. **Expo/RN WebView** adds a third language/runtime with no benefit
for a server-rendered site.

## Comparison

| | Hotwire Native | Capacitor (`server.url`) | TWA (Android) + WKWebView wrapper (iOS, e.g. PWABuilder) | Expo + react-native-webview |
|---|---|---|---|---|
| Current version / health | iOS 1.3.1 (2026-08-14), Android 1.4.1 (2026-11-05), at least 8 Android releases in 2026; small community (312 / 170 stars) [1][2] | 9.0.0 (2026-11-30), ~yearly majors, Ionic/OutSystems, 17.2k stars [20][24] | Bubblewrap 1.28.1 (2026-12-01), Google-maintained [29]; PWABuilder iOS "Experimental", "100% community driven" [30] | SDK 58 (2026-10-15), react-native-webview 17.1.0, community-maintained [32] |
| Store release per web feature | None. Path config + bridge-component UA negotiation are server-side [5][9] | None for web; a new plugin = release | None (TWA is the browser) | None for web; shell JS via EAS Update [32] |
| Tabs / menus / screens | Tabs in Swift/Kotlin code [10][11]; per-URL presentation in server JSON [4]; native buttons/menus via bridge components driven by HTML [7][15] | No native navigation in core (all web) **[inference from API list]**; young 3rd-party native tab plugin [25] | All web, no native chrome | Tabs in JS code (expo-router) [32] |
| Barcode scanner | `getUserMedia` works in the shell (WKWebView since iOS 14.3 [31]; Android 1.2.8 handles media-capture permission [2]). Today's controller sees the native UA, tries a native bridge first and falls back to the web scanner when it is missing (repo fact). Native scanner later as a bridge component (PRO one exists [15]) | `@capacitor-mlkit/barcode-scanning` 8.2.2, CocoaPods-only, no v9 yet [25] | Web scanner as in Chrome [29] **[inference]** | Web scanner via `mediaCapturePermissionGrantType` [32] |
| Push | Native APNs/FCM code + bridge component (token) [15] | `@capacitor/push-notifications` + 2 AppDelegate methods + FCM [25] | Android: web push via notification delegation **[inference]** [29]; iOS wrapper: no web push (only Home Screen web apps) [31] | expo-notifications **[unverified]** |
| In-app purchase | Native StoreKit/Play Billing in a bridge component, or RevenueCat native SDKs; PurchaseKit does it but is a Rails gem [16][17] | `@revenuecat/purchases-capacitor` 15.0.0 JS API, no native code; v15 needs SPM [25] | Android: Digital Goods API + Payment Request in web JS [29]; iOS: hand-written StoreKit | react-native-purchases (JS) **[unverified]** |
| Share sheet | Free `share` bridge component [15] | `@capacitor/share`, no native code [25] | Web Share API (Chrome) | RN Share |
| Social login (Google blocks webviews [34]) | System browser session + one-time token handoff into the webview [19] | Same via `@capacitor/browser` (SFSafariViewController) + `appUrlOpen` [25], or Capgo native SDK plugin (no Microsoft) [25] | Android works as real Chrome **[inference]** [29]; iOS as Hotwire, hand-written | Same token-handoff pattern **[unverified]** |
| 4.2 risk (iOS) | Lowest of the webview options: native tabs/nav/modals are the usual fix [18] | Higher: all-web UI; maintainer calls it a "gray area", approvals and rejections both reported [22][28] | Highest: documented 4.2 rejection of a PWABuilder app [30] | Medium; depends on what is built natively |
| Native code you own | ~100 lines per platform for the skeleton **[estimate]** + per component | Config + a few lines in AppDelegate | Android: generated, none; iOS: generated Xcode project | TS/React app |
| Local dev loop | Simulator/emulator against Docker; web change = reload, no rebuild [40] | `npx cap run --url http://<LAN-IP>:port`, same Wi-Fi [25] | TWA needs HTTPS + asset links to verify [29]; dev details **[unverified]** | Expo dev client **[unverified]** |
| CI + upload | GitHub Actions + fastlane / Gradle Play Publisher [38] | Official guide is generic CI, no fastlane section [25] | Bubblewrap CLI build; iOS as Hotwire **[unverified]** | EAS Build/Submit, free 15+15 builds, low-priority queue [32] |
| UI tests in CI | XCUITest / Espresso on runners [38] | WebdriverIO + Appium example, self-described alpha [25] | **[unverified]** | **[unverified]** |
| Recurring upgrade work | Bump 2 deps; yearly Xcode/targetSdk bumps | Yearly major incl. every plugin; v9 needs Xcode 27, targetSdk 37 [23] | Bubblewrap update; iOS wrapper unowned | 3 SDKs/year with breaking changes [32] |

## Per option, the details that decide it

### Hotwire Native
- **Path configuration**: JSON with `settings` (free-form app settings) and ordered `rules` (`patterns` regexes ->
  `properties`: `context` default/modal, `presentation` push/pop/replace/replace_root/clear_all/refresh/none,
  `pull_to_refresh_enabled`, `animated`; Android `uri`/`title`; iOS `view_controller`, `modal_style`) [4]. The app loads
  the bundled file, then the cached server copy, then downloads a fresh copy and caches it for the next launch [5][6].
  So a server change takes effect on the next launch, not instantly.
- **Tabs are code**: `HotwireTabBarController.load([HotwireTab(title:image:url:)])` on iOS [11],
  `HotwireBottomNavigationController.load(tabs)` with one `NavigatorHost` per tab in the layout on Android [10]. Tab
  *URLs/titles/visibility* could be read from path-config `settings`, but only from the cached copy at launch, and adding a
  tab still needs a layout change on Android **[inference]**. Pick tabs once; let the pages behind them evolve.
- **Bridge components** degrade by themselves: the app advertises `bridge-components: [...]` in its user agent [9], the JS
  component's `this.enabled` is false on older app versions or the web [7], and CSS `[data-bridge-components~="x"]` hides
  the web fallback only where the native one exists [8]. An old app version simply keeps the web UI.
- **External links**: other hosts open in SFSafariViewController (universal links first), `mailto:`/`tel:` go to the
  system [12]; Android has equivalent handlers [2].
- **Ready-made components**: `joemasilotti/bridge-components` (MIT): alert, button, form, haptic, menu, review prompt, search,
  share, theme, toast are free; barcode scanner, notification token, location, permissions, biometrics are PRO (paid) [15].
- **Requirements**: Xcode 15+, iOS 14+ library minimum [13][14]; Android minSdk 28 [13]. Store minimums sit above that:
  Xcode 26 / iOS 26 SDK for uploads since 2026-04-28 [38], targetSdk 36 on Play [38].
- **Android 1.4.1 breaking note**: `NavigatorHost` no longer follows a launch Intent's deep link; route the URL yourself
  from the Activity [2]. This matters for App Links and the magic link (below).
- **Site-specific watch points** (code facts, to check on the skeleton): Hotwire appends `Turbo Native iOS/Android` to any
  UA prefix [9], so the site's existing native branches switch on at once: `base.html.twig` hides header/footer for
  non-web (`is_web()`), the membership templates show store-billing buttons, `barcode_scanner_controller.js` tries a native
  scanner bridge. These branches should key on the advertised bridge component (`bridge-components: [...]` in the UA [9]),
  not on "is native". `app.js` turns Turbo *restore* visits into full
  page loads; in the apps "back" is a native pop, so this listener should be skipped for native user agents. About 84
  `data-turbo="false"` links exist in templates; they navigate outside Turbo and should be checked against the default
  `LinkActivatedWebViewPolicyDecisionHandler` [12]. The live-entry page already loads Turbo for native apps only
  (`assets/live_entry_native.js`).

### Capacitor in remote-URL mode
- `server.url` doc: "intended for use with live-reload servers. This is not intended for use in production." [21]
- The bridge is injected for the `server.url` origin (Android) / every main-frame page (iOS); plugins should be bundled into
  the site's JS (`@capacitor/core` + plugin packages) to be safe [25] **[unverified that it works without]**.
- Plugin coverage is the strength: push, share, browser, app (deep links), RevenueCat, Capgo social login all need no or a
  few lines of native code [25]. The weakness is drift: 9.0.0 shipped a day ago, third-party plugins still target 8.x,
  ML Kit scanner is CocoaPods-only while RevenueCat 15 is SPM-only [25], and CocoaPods trunk goes read-only 2026-12-02 [23].
- Live updates (Appflow) are being shut down for new customers (existing until 2027-12-31) [26]; Capgo is a paid alternative [27]. Irrelevant in remote mode.

### TWA (Android) + iOS wrapper
- TWA = the site in Chrome, verified by Digital Asset Links; on failure it degrades to a Custom Tab with URL bar [29].
- Play Billing in a TWA goes through Digital Goods API + Payment Request; Play requires Play Billing for digital goods,
  except alternative/external billing programs in eligible countries [29].
- iOS has no TWA. PWABuilder generates a WKWebView Xcode project, is marked experimental, and a reported rejection quotes
  Apple: "push notifications, Core Location, and sharing do not provide a robust enough experience" [30]. In a WKWebView
  app there is no web push (only Home Screen web apps get it) [31] and Google OAuth fails with `disallowed_useragent` [34].
- Net: Android is trivial, iOS needs the same native work as Hotwire Native but without its navigation framework.

### Expo + react-native-webview
- Tabs in code (`(tabs)/_layout.tsx`), web<->native via `postMessage`/`injectJavaScript` [32]. Free plan: 15+15 builds,
  low-priority queue (90+ min waits at peak) [32]. SDKs 56, 57, 58 all shipped in 2026; SDK 58 had several breaking changes [32].
- For a server-rendered site this is a React Native app whose only job is hosting a webview: more moving parts than Hotwire
  Native, no server-driven navigation. Not lower overhead.

## Cross-cutting topics

**App Store 4.2.** "Your app should include features, content, and UI that elevate it beyond a repackaged website" [33];
4.2.2 rules out "web clippings" [33]. Rejections of WebView wrappers are repeated and unpredictable [33 forum]. The Hotwire
Native author's advice: native tab bar, push notifications, native menus instead of a web hamburger [18]. For MySpeedPuzzling
the natural set is: native tab bar + native navigation (free with Hotwire), push for notifications, native barcode scanner,
native share, native "add result" buttons in the nav bar (button component).

**Social login.** Google forbids OAuth in an embedded user-agent [34]; alternatives are the system browser,
SFSafariViewController, Custom Tabs, Google Sign-In / AppAuth [34]. `ASWebAuthenticationSession.Callback.https(host:path:)`
(iOS 17.4+) allows an https (universal-link) callback instead of a custom scheme [35]. Android Credential Manager offers
native Sign in with Google [36] (that it returns an ID token for the backend is **[unverified]** on that page). One pattern covers all four providers the site has (Google, Microsoft,
Apple, Facebook) **[inference]**: a native intercept of `/login/social/{provider}` (path rule or route decision handler) opens
it in ASWebAuthenticationSession / Custom Tab; the existing OAuth callback, when started from the app, mints a short-lived
one-time token and redirects to the app callback; the app loads `/native/session?token=...` in the webview, which signs in
and sets the cookie there. Mike Dalton shows the same token handoff on iOS (SFSafariViewController, custom-scheme callback,
5-minute signed token, Apple only, roughly 70 lines of Swift by my count) [19].
4.8: offering Google/Facebook login requires an equivalent privacy login option, which Sign in with Apple satisfies [33].

**Magic link opening the app.** Needs `/.well-known/apple-app-site-association` (https, no redirects, fetched via Apple's CDN
within ~24 h) + Associated Domains [37], and `/.well-known/assetlinks.json` + `autoVerify` (Android 12+ verifies per domain;
Android 15+ re-verifies in background, up to 7 days) [37]. Scope the links narrowly (the e-mailed link hits `/login-link/check`) so normal web
links keep opening in Safari. Same-domain taps inside Safari stay in Safari [37]. Click-tracking redirect domains break
universal links **[forum reports]** [37]. The app must route the incoming URL into its navigator; on Android 1.4.1 that
means routing the launch Intent URL from the Activity yourself [2]. Fallback when the link opens in the browser: the existing sign-in code flow
(`SignInCodeController`).

**In-app purchase (technical cost only).** Hotwire Native: a bridge component per platform around StoreKit 2 / Play Billing
or RevenueCat's native SDKs, plus server-side verification/webhooks; the paywall stays HTML [17]. PurchaseKit packages this
for Hotwire Native but its server side is a Rails gem [16], so for Symfony only its approach is reusable **[inference]**.
Capacitor: RevenueCat JS plugin, no native code [25]. Server-side work (entitlement sync into `membership`) is the same for all.

**Local dev loop (Hotwire Native).** Web changes need no rebuild: reload the screen. iOS Simulator: point the base URL at
`http://localhost:8080` and allow it in Debug builds via `NSAllowsLocalNetworking` (covers unqualified names such as
`localhost`) [40]. Android emulator: the host's loopback is `10.0.2.2` [40], but the dev `.env` publishes Mercure and images
as `http://localhost:8082` / `:19100`, so `adb reverse tcp:8080 tcp:8080` (+ 8082, 19100) [42] and plain `localhost` is
simpler; allow cleartext to `localhost` in a debug-only network security config. Native code changes: Xcode Run / Android Studio Run (seconds). Service workers in WKWebView reportedly
require App-Bound Domains, which also restrict script injection [41] (**forum reports**, not Apple docs): do not count on
the service worker in the iOS app; check on the skeleton.

**CI and upload.** The repo is public, so standard GitHub-hosted runners, macOS included, are free [38]. `macos-26` has Xcode
26.0.1-26.6; Xcode 27 is on the `xcode-27` label [38]. Uploads: fastlane 2.242.0 (signing + TestFlight/Play upload) [38] or
Gradle Play Publisher 4.1.2 for Play [38]; Xcode Cloud includes 25 compute h/month [38]. Play: new personal
accounts need a closed test with 12 testers for 14 days before production [39]. Fees: Apple $99/year, Google $25 once [39].

**Testing.** XCUITest on `macos-26` simulators [38]; Android instrumented tests on ubuntu with KVM via
android-emulator-runner v2.38.0 [38]. The cheapest high-value tests are server-side: a PHPUnit test that the path-config JSON
is valid and every pattern matches a real route, plus web canary tests for the native user agent **[suggestion]**.

## Walking skeleton (Hotwire Native)

Goal: both apps run on simulator/emulator against local Docker, guests browse, 4 native tabs, path config from the server.

**Server (Symfony), no native knowledge needed**
1. `GET /native/path-configuration/{platform}_v1.json` (`ios`|`android`; versioned like the docs' example [5], so a later
   rule format never breaks installed binaries): single action controller returning a JSON built in
   PHP (one rules list, Android adds `uri`). Public, cacheable for minutes. Initial rules:
   ```json
   {"settings": {},
    "rules": [
     {"patterns": [".*"], "properties": {"context": "default", "uri": "hotwire://fragment/web", "pull_to_refresh_enabled": true}},
     {"patterns": ["/login", "/login-link", "/register", "/add-time"], "properties": {"context": "modal", "uri": "hotwire://fragment/web/modal/sheet", "pull_to_refresh_enabled": false}}]}
   ```
   (Patterns illustrative; the `uri` values are the documented Android defaults [6].)
2. `GET /native/welcome`: the mobile-only home screen, a normal Twig page (guest-friendly, sign-in CTA), used as the first
   tab's start URL. Changing it never needs a release.
3. `base.html.twig` already hides header/footer for non-web user agents (repo fact). Skip the restore-visit listener in
   `app.js` for native, add `@hotwired/hotwire-native-bridge` to `package.json` [3], and switch the native branches of the
   scanner and membership templates to "bridge component advertised" checks so a fresh shell shows the web versions.
4. Later, not in the skeleton: `/.well-known/apple-app-site-association`, `/.well-known/assetlinks.json`, `/native/session`.

**iOS (Xcode 26, Swift, default UIKit "App" template [13])**
- Swift Package `https://github.com/hotwired/hotwire-native-ios` 1.3.1 [1].
- `Config.xcconfig` per configuration: `BASE_URL = http:/$()/localhost:8080` (Debug), `https:/$()/myspeedpuzzling.com`
  (Release); read via `Info.plist`. Debug-only `NSAppTransportSecurity > NSAllowsLocalNetworking = YES` [40].
- `AppDelegate`: `Hotwire.config.applicationUserAgentPrefix = "MySpeedPuzzling iOS;"` [9] (matches `PlatformDetector`);
  `Hotwire.loadPathConfiguration(from: [.file(bundled), .server(baseURL + "/native/path-configuration/ios_v1.json")])` [5];
  `NSCameraUsageDescription` in Info.plist (the web scanner needs the camera).
- `SceneDelegate`: `HotwireTabBarController(navigatorDelegate: self, lazyLoadTabs: true)` loading 4 `HotwireTab`s
  (Home `/native/welcome`, Puzzles, Events, Me) [11]; `window.rootViewController = tabBarController`.
- Bundled `path-configuration.json` = a copy of the server output (CI can refresh it).

**Android (Android Studio, Kotlin, "Empty Views Activity", minSdk 28 [13], targetSdk 36 [38])**
- `implementation("dev.hotwire:core:1.4.1")`, `implementation("dev.hotwire:navigation-fragments:1.4.1")` [2][13].
- `buildConfigField("String", "BASE_URL", ...)`: debug `http://localhost:8080` with `adb reverse` [42] (or `10.0.2.2` [40]),
  release production URL; debug-only `network_security_config.xml` allowing cleartext to `localhost`.
- `Application.onCreate`: user agent prefix `"MySpeedPuzzling Android;"` [9];
  `Hotwire.loadPathConfiguration(context, PathConfiguration.Location(assetFilePath = "json/path-configuration.json",
  remoteFileUrl = BASE_URL + "/native/path-configuration/android_v1.json"))` [6]; `CAMERA` permission in the manifest.
- `activity_main.xml`: 4 `NavigatorHost` fragment containers + `BottomNavigationView`; `MainActivity : HotwireActivity`
  with `HotwireBottomNavigationController(...).load(tabs)` and `navigatorConfigurations() = tabs.navigatorConfigurations` [10].

**Definition of done for the skeleton**: `docker compose up`, run both apps, browse as a guest through 4 tabs, open a
puzzle (native push), open `/login` (native modal), edit a rule on the server and see it after an app restart.

**Next steps after the skeleton, in order**: social login handoff + magic link (universal/app links) -> push (notification
token component + APNs/FCM sender) -> native barcode scanner component -> share/menu/button components -> CI
(GitHub Actions: Android build+test on ubuntu, iOS on macos-26, fastlane/GPP upload to TestFlight/internal track) -> IAP.

## Open points
- No source confirms Google OAuth inside a TWA or web push inside a TWA (both inferred) [29].
- Gmail/Apple Mail universal-link behaviour for the magic link depends on link tracking; test with real SES mail.
- Hotwire Native iOS: last release and last default-branch commit 2026-08-14, although the repo was pushed 2026-11-23
  (another branch) [1]; Android is far more active [2]. Watch it.
- The Masilotti IAP article [17] was seen via search only (newsletter, partly paywalled).

## Sources
1. Hotwire Native iOS releases / Package.swift: https://github.com/hotwired/hotwire-native-ios/releases
2. Hotwire Native Android releases (1.2.8, 1.3.0, 1.4.0, 1.4.1 notes): https://github.com/hotwired/hotwire-native-android/releases
3. Hotwire Native Bridge releases: https://github.com/hotwired/hotwire-native-bridge/releases ; install: https://native.hotwired.dev/reference/bridge-installation
4. Path configuration reference: https://native.hotwired.dev/reference/path-configuration
5. iOS path configuration: https://native.hotwired.dev/ios/path-configuration
6. Android path configuration: https://native.hotwired.dev/android/path-configuration
7. Bridge components reference: https://native.hotwired.dev/reference/bridge-components
8. iOS bridge components (CSS hiding): https://native.hotwired.dev/ios/bridge-components
9. Configuration / user agent: https://native.hotwired.dev/ios/configuration , https://native.hotwired.dev/android/configuration
10. Android tabs: https://native.hotwired.dev/android/tabs
11. iOS HotwireTabBarController / Navigator: https://github.com/hotwired/hotwire-native-ios/blob/main/_autodocs/api-reference/view-controllers.md
12. iOS routing (route decision handlers): https://github.com/hotwired/hotwire-native-ios/blob/main/_autodocs/api-reference/routing.md
13. Getting started: https://native.hotwired.dev/ios/getting-started , https://native.hotwired.dev/android/getting-started
14. iOS library minimum (iOS 14): https://github.com/hotwired/hotwire-native-ios/blob/main/Package.swift
15. Bridge components collection (free vs PRO, v0.14.0): https://github.com/joemasilotti/bridge-components
16. PurchaseKit (Rails gem, StoreKit + Play Billing): https://purchasekit.com/
17. Masilotti, Hotwire Native IAP deep dive (search result): https://newsletter.masilotti.com/p/hotwire-native-deep-dive-in-app-purchases
18. Masilotti, App Store tips for hybrid apps: https://masilotti.com/turbo-native-app-store-tips
19. Dalton, Hotwire Native OAuth bridge component (2026-01-26): https://mikedalton-co-v2.pages.dev/2026/01/26/hotwire-native-oauth-bridge-component
20. Capacitor 9.0.0 release: https://github.com/ionic-team/capacitor/releases/tag/9.0.0
21. Capacitor config (`server.url`): https://capacitorjs.com/docs/config
22. Capacitor discussion on `server.url` in production: https://github.com/ionic-team/capacitor/discussions/4080
23. Capacitor 9 upgrade guide: https://capacitorjs.com/docs/updating/9-0
24. Capacitor support policy: https://capacitorjs.com/docs/main/reference/support-policy
25. Capacitor plugins: https://capacitorjs.com/docs/apis/push-notifications , https://capacitorjs.com/docs/apis/browser , https://capacitorjs.com/docs/guides/deep-links , https://capawesome.io/plugins/mlkit/barcode-scanning/ , https://www.revenuecat.com/docs/getting-started/installation/capacitor , https://capgo.app/docs/plugins/social-login/getting-started/ , https://capgo.app/docs/plugins/native-navigation/ , https://capacitorjs.com/docs/guides/live-reload , https://capacitorjs.com/docs/guides/ci-cd , https://github.com/ionic-team/ionic-e2e-example ; bridge injection source: https://github.com/ionic-team/capacitor/blob/9.0.0/ios/Sources/Capacitor/JSExport.swift
26. Ionic commercial products sunset (Appflow): https://ionic.io/blog/?p=6282
27. Capgo pricing (live updates, bundled mode only): https://capgo.app/pricing/
28. Apple forum, Capacitor app rejected under 4.2 (2026-01): https://developer.apple.com/forums/thread/812889
29. TWA: https://github.com/GoogleChromeLabs/bubblewrap/releases , https://developer.chrome.com/docs/android/trusted-web-activity/quick-start , https://developer.chrome.com/docs/android/trusted-web-activity/receive-payments-play-billing , https://support.google.com/googleplay/android-developer/answer/9858738 , https://github.com/GoogleChrome/android-browser-helper
30. PWABuilder iOS: https://github.com/pwa-builder/PWABuilder/blob/main/docs/builder/app-store.md , https://github.com/pwa-builder/PWABuilder/blob/main/docs/builder/faq.md , https://github.com/pwa-builder/PWABuilder/issues/2487
31. WebKit: web push for Home Screen web apps https://webkit.org/blog/13878/web-push-for-web-apps-on-ios-and-ipados/ ; getUserMedia in WKWebView https://webkit.org/blog/11353/mediarecorder-api/
32. Expo: https://expo.dev/changelog/sdk-58 , https://expo.dev/pricing , https://docs.expo.dev/versions/latest/ , https://docs.expo.dev/router/advanced/tabs/ , https://github.com/react-native-webview/react-native-webview/blob/master/docs/Guide.md
33. App Store Review Guidelines (4.2, 4.2.2, 4.8, 3.1.1): https://developer.apple.com/app-store/review/guidelines/ ; 4.2 rejections forum: https://developer.apple.com/forums/thread/785584
34. Google OAuth policies / native apps: https://developers.google.com/identity/protocols/oauth2/policies , https://developers.google.com/identity/protocols/oauth2/native-app
35. ASWebAuthenticationSession.Callback: https://developer.apple.com/documentation/authenticationservices/aswebauthenticationsession/callback
36. Credential Manager, Sign in with Google: https://developer.android.com/identity/sign-in/credential-manager-siwg
37. Universal/App Links: https://developer.apple.com/documentation/xcode/supporting-associated-domains , https://developer.apple.com/documentation/xcode/allowing-apps-and-websites-to-link-to-your-content , https://developer.android.com/training/app-links/verify-android-applinks ; tracking caveat: https://docs.customer.io/messaging/channels/links/universal-links/
38. CI/stores: https://github.com/actions/runner-images , https://github.com/actions/runner-images/issues/15397 , https://docs.github.com/en/billing/concepts/product-billing/github-actions , https://developer.apple.com/xcode-cloud/ , https://developer.apple.com/news/upcoming-requirements/ , https://developer.android.com/google/play/requirements/target-sdk , https://github.com/fastlane/fastlane/releases , https://github.com/Triple-T/gradle-play-publisher/releases , https://github.com/ReactiveCircus/android-emulator-runner
39. Fees/testing: https://developer.apple.com/programs/ , https://support.google.com/googleplay/android-developer/answer/6112435 , https://support.google.com/googleplay/android-developer/answer/14151465
40. Local networking: https://developer.apple.com/documentation/bundleresources/information-property-list/nsapptransportsecurity/nsallowslocalnetworking , https://developer.android.com/studio/run/emulator-networking-address
41. Service workers in WKWebView need App-Bound Domains: https://webkit.org/blog/10882/app-bound-domains/ , https://developer.apple.com/forums/thread/781744
42. adb `reverse` (man page): https://android.googlesource.com/platform/packages/modules/adb/+/refs/heads/main/docs/user/adb.1.md
