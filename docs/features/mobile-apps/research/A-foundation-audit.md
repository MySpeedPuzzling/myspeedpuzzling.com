# A. Foundation audit of the mobile-app prototype (2026-12-01)

Scope: everything commit `5148d0fc8` (Dec 2025) added for native apps, plus the web seams that use it today. Checked
against Hotwire Native iOS **1.3.1** (2026-08-14) and Android **1.4.1** (2026-11-05), the current releases, and
against the web app as it works now (native Symfony auth, Stripe membership, the tuned web barcode scanner).
Nothing has been published, so the test for every part is: "would we write this again today?". Read-only audit, no
code changed.

## Verdict

| Part | Verdict | Why (one line) |
|---|---|---|
| `ios/` (Package.swift + 6 Swift files) | **DISCARD** | No app target; does not compile against Hotwire Native 1.x; not the documented `Navigator` setup |
| `android/` shell (`MainActivity`, `MySpeedPuzzlingApplication`, `SpeedPuzzlingWebFragment`, res) | **DISCARD** (regenerate from the getting-started template) | `MainActivity` is the template already; the rest is a duplicate destination, dead nav graph, JS bridges outside Hotwire's bridge API |
| Android scanner (CameraX + ML Kit, `BarcodeScanner*.kt`) | **DISCARD** | Manifest names a class that does not exist; a native-only single read breaks the scanner's acceptance rules |
| iOS scanner (`BarcodeScannerBridge.swift`, AVFoundation) | **DISCARD** | Same rule breach; no Info.plist for the camera string |
| Native billing (StoreKit 2 + Play Billing 6.1 + OkHttp) | **DISCARD** | Broken at three points end to end; Play Billing library several majors old (support window: verify) |
| `.github/workflows/ios.yml`, `android.yml` | **DISCARD** | iOS "green" proves nothing (pipe to xcpretty, no pipefail); both only build unsigned artefacts with placeholder release steps |
| Web billing stubs (`src/Services/Billing/*`, `IosReceiptVerificationController`, `AndroidPurchaseVerificationController`, `assets/controllers/native_billing_controller.js`) | **DISCARD** | Stubs return false, factory unwired, JS callback names do not match the native ones; two live POST routes for nothing |
| `membership.platform` column + `Membership::isManagedBy*()` | **DISCARD** (generated migration) | Never written except its default, never read; re-add with real store billing if that is ever chosen |
| `Platform` enum, `PlatformDetector`, Twig `is_web()/is_ios()/is_android()/is_native_app()` | **KEEP** | Matches the real Hotwire Native user agents (`Turbo Native iOS/Android`); small, used by several seams |
| `assets/app.js` detection block + service-worker skip | **KEEP**, small **REWORK** | Correct; but the global "restore visit → full reload" handler must step aside in the app |
| `templates/base.html.twig` `{% if is_web() %}` around header and footer | **REWORK** | In the app this removes menu, sign-in/out, language, search, Inbox and footer, with no native replacement |
| Membership page native branches (`membership.html.twig`, `_subscription_plans.html.twig`) | **REWORK** | Shows a store "Subscribe" button wired to nothing; management link chosen by the viewer's device, not by where the membership was bought |
| Free trial / announcement modals web-only (`ResolveAnnouncementModal`, `insights/_lock`, members modal) | **KEEP** | Deliberate store-review choice (free-trial D7); harmless |
| Live entry native Turbo (`live_entry_native.js`, `live_results/_layout.html.twig`, `live_entry.js`, `live_results_controller.js`) | **KEEP** | Written Nov 2026 against real Hotwire behaviour, guarded by `LiveEntryLayoutTest` + `LiveResultsShellControllerTest` |
| `barcode_scanner_controller.js` native branch | **REWORK** | Routes every app user to a native scanner by user agent; must use the web scanner in the WebView |
| `assets/styles/_native.scss` | **REWORK** | Drop the `web-only` / `native-only` / `*-only` helper classes (used nowhere); the `.native-app main` padding follows the header decision |
| `comparison_entry/_launcher.html.twig` spacer, `display_editor.scss` `.native-app` | **KEEP** | Follow whatever the header/footer decision becomes |
| `docs/MOBILE_APP_IMPLEMENTATION_RESULT.md` | **DISCARD** | Superseded by `docs/features/mobile-apps/` |

Net: **nothing native survives**; on the web side keep the detector and the recent live-entry work, rework four seams,
delete the billing layer. Starting the shells from the official templates is less work than repairing these.

## Details

### iOS (`ios/`)
- **Not an app.** A Swift Package `library` product; `.gitignore` excludes `*.xcodeproj`, so there is no app target,
  Info.plist, asset catalog, launch screen, entitlements or signing. An App Store build needs an Xcode app project.
- **Does not compile against the current library.** `MySpeedPuzzlingApp.swift` assigns `Hotwire.config.userAgent`,
  which is a get-only computed property in 1.3.1 (the documented knob is `applicationUserAgentPrefix`); also,
  `MainNavigationView.swift` conforms to `VisitableViewControllerDelegate`, while 1.3.1's protocol is
  `VisitableDelegate` (`Source/Turbo/Visitable/Visitable.swift`). `Package.swift` floats
  `from: "1.0.0"` with `Package.resolved` git-ignored, so every build resolves the newest 1.x.
- **Wrong architecture even if it compiled.** It builds a SwiftUI `NavigationStack` of bare `VisitableViewController`s
  with no `Session`, so nothing would ever visit a URL (the bridges run in `viewDidLoad`, when the web view does not
  exist yet). Hotwire Native 1.x is set up with `Navigator(configuration: .init(name:startLocation:))`,
  `navigator.rootViewController` + `navigator.start()` in the SceneDelegate, a path configuration
  (`Hotwire.loadPathConfiguration(from: [.file, .server])`) and bridge components; native tabs come from
  `HotwireTabBarController` / `HotwireTab` (present in 1.3.1). The prototype also declares its own `class Navigator`, which clashes
  with the library's type name.
- **CI is not evidence.** `xcodebuild … | xcpretty` runs under GitHub's default `bash -e` (no `pipefail`), so a failed
  build still exits 0; the last runs' logs are gone (HTTP 410). The "archive" job only echoes text.
- Debug logging is hard-coded on; the scanner and billing bridges use raw `WKScriptMessageHandler` + string-built
  `evaluateJavaScript`, outside Hotwire's bridge-component API (which also advertises components in the user agent).

### Android (`android/`)
- `MainActivity` is the getting-started template (missing only `applyDefaultImeWindowInsets()`), pinned to 1.2.4;
  current is 1.4.1 (origin trust policy, render-process recovery, Activity leak fix, passkeys, path-config URL
  normalisation, launch-intent deep links no longer auto-routed). CI green here is real (pinned version,
  `assembleDebug` + `assembleRelease`), but proves only that it compiles.
- `SpeedPuzzlingWebFragment` carries the same `@HotwireDestinationDeepLink(uri = "hotwire://fragment/web")` as the
  library's `HotwireWebFragment`, and both are registered: two destinations for one URI. It finds the WebView by
  walking the view tree, calls `addJavascriptInterface` on the shared session WebView once per fragment (an interface
  added late is visible only after the next page load) and injects globals with one `evaluateJavascript` that a full
  page load wipes.
- `AndroidManifest.xml` declares `.features.BarcodeScannerActivity`, which resolves to
  `com.myspeedpuzzling.app.features.BarcodeScannerActivity`; the class is `com.myspeedpuzzling.features.…`. Opening the
  scanner would crash with `ActivityNotFoundException` (lint would flag it; CI does not run lint).
- `res/navigation/main_nav_graph.xml` points at a non-existent `com.myspeedpuzzling.app.WebFragment` (dead file);
  `proguard-rules.pro` keeps `dev.hotwire.turbo.**`, the pre-Hotwire-Native package; `.gradle/` caches sit in the
  working tree (ignored, not committed). Brand colours `#1E88E5` / `#FF6F00` are not the site's (`#fe696a` theme colour).
- Billing: `BillingManager.launchPurchaseFlow()` always reports an error (no Activity). `verifyWithBackend()` reports
  success even when the request fails, and sends no session cookie (bare OkHttp), so the server's
  "Authentication required" check would refuse it anyway. Play Billing 6.1.0 is several major versions old; whether
  Play still accepts it for new apps is a **verify** item before any store work.
- No path configuration, no bridge components, no handling of external sign-in.

### Billing chain (both platforms, end to end)
1. The web page's `native_billing_controller.js` posts to the native bridge, then waits for
   `window.onNativePurchase*`; the apps call `window.onIosPurchase*` / `window.onAndroidPurchase*`. They never meet.
2. The native verify calls (`URLSession.shared`, OkHttp) carry none of the WebView's cookies; both verify controllers
   require a signed-in profile, so they would always answer 401. iOS also reads the deprecated app receipt instead of
   sending the StoreKit 2 signed transaction.
3. `IosAppStoreBilling::verifyAndActivate()` / `AndroidPlayBilling` return `false`; no App Store Server Notifications
   or Play RTDN webhooks exist; nothing ever sets `membership.platform`.
Whether the apps should sell membership at all (store billing vs. no purchase in the app vs. a link out where store
rules allow it) is a separate decision; nothing here is worth keeping for any of those options.

### Auth inside a shell (today's web app)
- **Works in the WebView's own cookie jar:** password sign-in; the 6-digit code from the sign-in e-mail (bound to the
  requesting browser's session, so entering it in the app signs the app in); remember-me (always on, 30-day sliding
  cookie; WKWebView's default data store and Android's `CookieManager` persist it - verify across app restarts).
- **Leaves the app:** the e-mailed sign-in link opens in the phone's browser (no `apple-app-site-association` /
  `assetlinks.json`, no universal/app links).
- **Social login: expected to break, verify on a device.** The same-origin start route redirects to the provider's
  domain. Expected: Hotwire Native hands the cross-origin page to an external view (Safari view controller / Custom Tab,
  Android 1.4 origin trust policy), so the session would land there, not in the app; if it instead stays in the
  WebView, Google refuses sign-in in embedded WebViews (`disallowed_useragent`, as `src/Value/InAppBrowser.php` notes).
  `InAppBrowser` deliberately does not match `; wv)` or the Hotwire tokens, so the Google button is not re-targeted
  inside the shell. A working in-app social login needs native work (`ASWebAuthenticationSession` / Custom Tab plus a
  one-time hand-off into the WebView session) - for the auth research. Apple's Sign in with Apple requirement for apps
  with third-party login: verify; Apple is offered on the web today.
- The prototype handles none of this (it predates the Auth0 removal; no auth-related code at all).

### Barcode scanner inside the WebView
- `barcode_scanner_controller.js` sends every app user (`window.isNativeApp`, from the user agent) to the native
  scanner, falling back to the web scanner only when the bridge object is missing. With the prototype's bridges that
  means a single native read (AVFoundation / ML Kit), handed straight into the form - exactly what the scanner design
  forbids ("never trust a native-only read for storing"; acceptance rules in `assets/barcode_acceptance.js`, parity
  misread handling, multiscan continuous mode, `/-/scan-session` telemetry).
- The web scanner should simply run inside the shells: `getUserMedia` works in WKWebView (iOS 14.3+) and Android
  WebView. Needs: iOS `NSCameraUsageDescription` (no Info.plist exists yet) and WebKit's per-origin media prompt;
  Android `CAMERA` permission + WebView permission grant, which Hotwire Native Android 1.4 performs for trusted origins.
  zbar is self-hosted, so it loads in both. Whether Android WebView exposes `BarcodeDetector` (Google's reader) is a
  device check - without it Android falls back to zbar only, the configuration that halved Android scan success in
  Oct 2026. If that holds, a native reader becomes a *bridge component* feeding the same acceptance rules, gated on the
  component appearing in the user agent's `bridge-components: […]`, never on "is native app".

### Service worker
- Not registered in the apps (`app.js`, `live_entry.js` skip native user agents); the live entry layout adds Turbo for
  the app only, never into the offline shell; `live_results_controller.js` tells referees the app has no offline copy.
  Consistent and tested. WKWebView would only run a worker with App-Bound Domains anyway. Consequence: no offline
  live entry in the apps - referees keep using the browser for that (already the stated behaviour).
- The asset self-heal script still works in the apps; the stale-document check only runs under a worker (inert).

### Production bot-blocker and the shells' user agents
Judged from the sidecar's source (separate repo), not from traffic. The shells' user agents: iOS appends
`Hotwire Native iOS; Turbo Native iOS; bridge-components: […]` to WebKit's own; Android prefixes
`Hotwire Native Android; Turbo Native Android; bridge-components: […];` to the WebView's Chromium user agent.
- **iOS:** no block or scoring rule found that the app's requests would trip beyond what Safari users meet.
- **Android:** one open question - whether Android WebView sends the client-hint headers a Chromium user agent is
  expected to send when Hotwire overrides the user agent. **Unverified** (device check); if not, cookieless app
  requests start with a risk score.
- **Unverified:** the shells' own non-WebView requests (remote path configuration, Android's redirect check) come from
  a different HTTP client with the app's user agent; check how the sidecar scores them.
- **Failure mode is the real risk:** a challenge answer is a 403 HTML page. Hotwire Native treats a non-2xx visit as a
  failed visit and shows its own error screen, so a challenge would likely never be solvable inside the app (verify on
  a device). Before a beta: decide with the sidecar how app traffic that gets challenged is presented, and read the
  sidecar's logs for the first internal-test users.

### Navigation rework: state and what it means for native
- `feature/navigation-redesign` = `origin/navigation-rework` (worktree `.claude/worktrees/navigation`): **built, not
  merged**. 194 commits ahead of main, **686 behind**, last commit 2026-10-17; delivery report says 106 of 107 items
  verified, QA-06 (device check) waits for Jan; the separately deployable `nav/p0-03-deploy` (`f5255201d`) is not in
  main either. Six weeks of drift on `base.html.twig`, `app.js` and many templates make the merge a project of its own.
- Design: phone bottom tab bar Home · Puzzles · Add · Community · Profile, slim top bar (logo · search · help · Inbox
  · ☰), one complete Menu panel. Its last commit (mobile-web navigation research, 2026-10-17) reopens the browser
  bottom bar (recommends hiding it in step with the browser toolbar, fallback: bottom bar only in installed/native apps).
- **Native-ready by design (§4.14):** every layer is also a plain route (`menu`, `help`, `notifications`,
  `conversations_list`, `player_card`, `achievement_detail`); one `<html data-native-app>` flag + `assets/platform.js`;
  all web navigation chrome (bars, Menu panel, gestures, pull-to-refresh, instant Back, haptics) steps aside in the
  app; stable `data-bar-action="search|help|inbox|menu"` ids for future native buttons; app HTML never shared-cached.
  The app's native tab bar, path configuration and bridge components were explicitly out of scope.
- **Implication:** that design assumes the app brings **native chrome** (tab bar, top-bar buttons) - app code that has
  to ship through the stores when places change, which pulls against the "server ships everything" goal. The cheaper
  alternative is a shell that renders the web bars itself (web top bar + web bottom bar inside the app, no native tab
  bar). Pick one before building either shell; until then, main's `is_web()` header gate is the wrong default.

## Web seams to keep / remove

**Keep**
- `src/Value/Platform.php`, `src/Services/PlatformDetector.php`, `src/Twig/PlatformTwigExtension.php` - optionally also
  match `Hotwire Native iOS/Android` (the navigation branch already does) and drop the prototype's
  `MySpeedPuzzling iOS/Android` markers once tests use real user agents. The unused `platform` Twig global can go.
- `assets/app.js` detection (`window.isNativeApp`, `html.native-app`, `platform-*`) and the service-worker skip.
- `assets/live_entry_native.js`, `templates/live_results/_layout.html.twig` native branch, the `live_entry_native` entry
  in `webpack.config.js` (+ `PRECACHE_SKIP_ENTRIES`), `isNativeApp()` in `assets/live_entry.js` and
  `live_results_controller.js`; tests `LiveEntryLayoutTest`, `LiveResultsShellControllerTest`.
- Web-only free trial and announcement modals (`ResolveAnnouncementModal`, `base.html.twig` members modal,
  `insights/_lock.html.twig`, `membership/_free_trial_status.html.twig`).

**Rework**
- `templates/base.html.twig` header (l.187-654) and footer `is_web()` gates: the header holds the only sign-in link,
  the language menu, the search toggle, the notifications bell, the account dropdown with log-out and the menu toggler.
  Until the apps have native navigation, render the web header in the app; hide at most the footer. Decide together
  with the navigation rework (Details).
- `assets/app.js` `turbo:visit` restore → `window.location.href`: skip inside the app (native Back pops a native
  screen; a forced full load there fights Hotwire's own restore visit). The navigation branch already gates this.
- Membership page: until a store-billing decision, show no purchase button in the apps (no dead button in review); show
  management by where the membership comes from (Stripe portal for Stripe members, even in the app), not by device.
- `barcode_scanner_controller.js`: drop the user-agent routing to native; web scanner everywhere; a future native
  reader only through a bridge component.
- `AnonymousCacheHeadersSubscriber`: HTML for app user agents differs from web HTML at the same URL; never mark it
  shared-cacheable (or `Vary`). Latent today (no HTML edge cache yet), fixed only on the navigation branch.

**Remove**
- `src/Services/Billing/` (5 files), `src/Controller/Api/IosReceiptVerificationController.php`,
  `src/Controller/Api/AndroidPurchaseVerificationController.php` (live routes `POST /api/ios/verify-receipt`,
  `POST /api/android/verify-purchase` under the main firewall), `assets/controllers/native_billing_controller.js`.
- `membership.platform` + `Membership::isManagedByAppStore/PlayStore/Stripe()` (generated migration, Jan runs it).
- Store translation keys if no store billing: `membership.manage_in_app_store`, `manage_in_play_store`,
  `manage_subscription_ios_info`, `manage_subscription_android_info`, `purchase_via_app_store`,
  `purchase_via_play_store`, `membership.plans.continue_store` (6 locales each).
- `assets/styles/_native.scss` helper classes (unused), `ios/`, `android/`, both workflows,
  `docs/MOBILE_APP_IMPLEMENTATION_RESULT.md`.

## Open risks
1. **Store review of a thin shell** (Apple's minimum-functionality rule for repackaged websites) - the main argument
   for some native chrome or native features; owned by the store/policy research.
2. **In-app purchase rules** for selling membership inside the apps (Apple and Google, regional exceptions) - decide
   before touching billing; verify current rules, do not rely on this audit.
3. **Bot-blocker challenge = native error screen** (likely, verify), plus the unverified client-hint behaviour of
   Android WebView and the shells' non-WebView requests (above).
4. **The e-mailed sign-in link leaves the app, social login is expected to** (verify); password and the 6-digit code
   complete in-app.
5. **Scanner quality on Android WebView** if Google's `BarcodeDetector` is missing there (zbar-only = the known weak
   setup).
6. **Navigation branch drift** (686 commits behind) and the open native-chrome vs. web-chrome choice.
7. **Play target-SDK and Billing-library deadlines, Xcode/SDK minimums** - re-check at build time; the prototype's
   versions (compileSdk 35, Billing 6.1, Xcode 15.2 runner) are all behind.
8. **Shared HTML cache** would mix app and web HTML until `AnonymousCacheHeadersSubscriber` skips app user agents.
9. **No offline live entry in the apps** (no service worker) - acceptable, but say so to organisers.
