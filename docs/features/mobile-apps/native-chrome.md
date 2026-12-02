# Native chrome, error screens, no dead taps, tab reset

The "it must not feel like a website in a frame" work of the v1 plan ([V1-PLAN.md](V1-PLAN.md) WP11-WP14, WP17;
spec [research/E-native-feel.md](research/E-native-feel.md) M1-M12, S8, §8-§9). Branch `mobile-native-chrome`.
Progress: [STATUS.md](STATUS.md) "Stream: native-chrome".

Rules that hold for everything here (README D3, V1-PLAN §5):

- **Native features only through bridge components the shell advertises.** The server reads the shell's
  `bridge-components: [...]` from the user agent (`native_bridge_component('name')` in Twig) and renders a feature's
  markup only for a shell that has it. An older shell (the TestFlight 1.0.0 build advertises only `social-sign-in`)
  keeps exactly what it had: the slim web header, the web menu, the localStorage sign-in follow-up.
- **The web stays unchanged**: every change sits behind `is_native_app()` + a component check, server-side; the
  golden tests guard the web output.
- One new file per platform per component; the only shared edit is its registration line.

## Contract (frozen from 1.0 - V1-PLAN §5.3)

Pinned by `tests/Controller/Native/NativeContractTest.php` (each pinned item must still exist; other streams add
beside them). A breaking change gets a new name, never a changed meaning.

### Bridge components

Every message the web sends carries `metadata.url` (the bridge library adds it).

| Component | Web controller | Event (web → native) | Data | Reply (native → web) |
|---|---|---|---|---|
| `auth-state` | `native_auth_state_controller.js` (in `base.html.twig`) | `connect` | `{signedIn: bool}` | none |

### Path-configuration properties

`context` (`default` / `modal`), `presentation` (`replace_root`), `pull_to_refresh_enabled`, Android `uri`.

### Endpoints

`/native/tab/{home,puzzles,add,community,profile}`, `/native/path-configuration/{ios,android}_v1.json`.

## WP14 - Tab reset, freshness, old versions

**After a sign-in or sign-out every other tab starts over** (Jan 2026-12-02). Each tab keeps its own WebView, so
before this the other tabs kept the old account's pages after a sign-out. Now:

1. `base.html.twig` renders `<div hidden data-controller="native-auth-state" data-native-auth-state-signed-in-value>`
   for a shell that advertises `auth-state`; on every page it sends `connect {signedIn}`.
2. The shell keeps the last value in memory for the process (iOS `AuthStateComponent.record`, Android
   `AuthStateTracker`). The first report after launch is only the baseline. When the value changes, every tab
   **except the one in front** starts over from its start URL `/native/tab/<name>` - the server redirects it to the
   right page for the new state (guest gate / welcome, or the real page). iOS: a `replace_root` proposal of the tab's
   start URL on each started navigator (`SceneController.startOtherTabsOver`; `clearAll()` would re-visit the old
   signed-in URL); Android: `Navigator.reset()` on each ready navigator host (`MainActivity.startOtherTabsOver`).
   Tabs never opened (lazy) have nothing to reset.
3. The tab in front is already right: sign-out lands on `native_signed_out` (`replace_root`), a sign-in closes the
   modal and refreshes the screen under it. A sign-in flow that goes on inside the modal (set a password after the
   e-mailed code) is not interrupted - only other tabs are touched.
4. The reset tabs load and report the same state: no second reset (tested on Android: `AuthStateTrackerTest`).

Old shells keep the earlier mechanism (the `msp-native-auth` meta + localStorage + `native-auth-gate` on guest
pages), which follows a sign-in only.

**Repeated redirects (Hotwire iOS 1.3.1 #274)**: done in the main branch (`StateChangingGetRoutesTest`: actions are
POSTs). **Snapshot cache (#276)**: `NativeSnapshotCacheTest` - every layout the apps can visit carries
`turbo-cache-control: no-cache` (the live entry layout got it for the apps), the others are listed with the reason no
app WebView visits them.

**Fresh after the background**: `pwa_lifecycle_controller.js` reloads a page hidden for 15+ minutes in the apps too
(as a Turbo `replace` visit), never while a form has typed input or a clock runs (stopwatch, round stopwatch, compete,
live entry). `mercure_hub_controller.js` reopens its EventSource when the app comes back and the stream was closed
(apps only), so the bell and the chat stay live.

**Old versions**: `NativeAppMinimumVersionSubscriber` - env `NATIVE_APP_MIN_VERSION_IOS` / `_ANDROID` (empty = off,
the default; `docs/features/feature_flags.md`). An app below the version gets `native/update_required.html.twig` (a
200 page with the store link) instead of every GET page except the path configuration, legal pages, support and
sign-out.

**Sentry**: events from app requests carry the tags `app.platform` and `app.version` (`NativeAppSentryTagger`, read
from the event's own request headers - never kept between requests).

## WP12 - Native basics and crash hardening

- **Error screen** instead of Hotwire's English "Error loading page / Turbo Not Present": a friendly, localized
  message per kind (no connection, too slow, page not found, not available, server problem, other) with "Try again".
  iOS `ErrorScreen.swift` (`Hotwire.config.makeCustomErrorView`), Android `ErrorScreen.kt` in our own web fragments
  `MspWebFragment` / `MspWebBottomSheetFragment` (registered for the two URIs the path configuration serves). Texts in
  the 6 locales: iOS `Localizable.strings`, Android `strings_native_chrome.xml` (the block between the markers and the
  files are generated by the stream's script - edit them by hand like any other strings now).
- **Visit-error beacon** (no crash SDK in v1, V1-PLAN §7 #8): when the error screen shows (not for offline), the shell
  posts `{url, kind, status}` with its user agent to `POST /native/visit-error` (`NativeVisitErrorController`: apps
  only, 2 KB cap, 60 per 15 min per IP, the path without the query string). One info line on the `native_app` channel
  - its own prod handler, counted in Loki, never a Sentry issue (a 500 behind it is one already).
- **Alerts**: `alert()` / `confirm()` / `data-turbo-confirm` are native alerts with localized buttons - iOS
  `UIController.swift` (a `WKUIController` subclass set on every tab's navigator), Android overrides Hotwire's
  `hotwire_dialog_ok/cancel` (and the file chooser titles) in every locale.
- **Camera**: iOS grants WebKit's own per-site camera prompt for our host (`requestMediaCapturePermissionFor`), so the
  scanner asks once (the system prompt). **Permission strings** in 6 locales (`InfoPlist.strings`), including
  `NSMicrophoneUsageDescription`: the site's photo fields have no `accept`, so iOS offers video, which records sound -
  without the string that crashed the app. The add-result form itself is unchanged.
- **Light only**: iOS `UIUserInterfaceStyle = Light`, Android `Theme.Material3.Light` with the brand red (and the
  bottom bar's pill a light tint of it instead of Material You lilac); a dark-mode phone gets light bars. Android no
  longer recreates the activity on a dark-mode switch (`uiMode` in `configChanges`).
- **iOS** link previews off (`allowsLinkPreview`), brand tint on bar buttons and the selected tab,
  `PrivacyInfo.xcprivacy` (no tracking, no required-reason API - Hotwire 1.3.1 uses none either).
- **App-only CSS** (`assets/styles/_native-app.scss`, under `html.native-app`, which the server now renders for app
  user agents): no tap flash, `:active` feedback, no selection / callout on buttons, tabs and menus (never on
  content), Bootstrap modals as bottom sheets on a phone.
