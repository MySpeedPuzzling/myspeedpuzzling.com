# Crash, hang and freeze reporting in the apps (#708)

**Decided 2026-12-09 (Jan)**: "we must know about crashes and debug info to fix it without users letting us know".
This reverses V1-PLAN decision #8 ("no Sentry SDK in the shells for v1"). Why: a tester reported that the Android app
"sometimes freezes", and the first real crash (#707) was found only by opening Play Console by hand. Play vitals only
sees users who share diagnostics with Google, it lags about a day, and it gives a bare stack trace. Xcode Organizer is
similar. A blank or stuck screen is not a crash at all, so no console reports it.

## Where it goes

| | Sentry project | DSN |
|---|---|---|
| Android | `speedpuzzling/android` (created 2026-12-09) | `https://9401c4f153ed034a0484350b24fcd6c5@o4506172941991936.ingest.us.sentry.io/4512572737912832` |
| iOS | `speedpuzzling/ios` (created 2026-12-09) | `https://6d5ccab6e6602b1dabe7db3035f8bee0@o4506172941991936.ingest.us.sentry.io/4512572738109440` |

These are separate from the `web` project, so a crash wave in an app never eats the web's 1,000 events/hour, and each
platform gets its own issues, alerts and symbolication. A DSN of a mobile app is public by nature: it is inside every
binary. It only lets someone send events, it cannot read anything. So it lives in the build configuration (release
builds only), not in a secret.

## What every app event carries

- **release** = the SDK's default `<bundle id>@<version>+<build>` (e.g. `com.myspeedpuzzling.app@1.0.0+1327`), so it
  matches the build number shown at the bottom of the menu.
- **environment**: `production` (a release build against myspeedpuzzling.com) or `sandbox` (a build whose base URL is
  sandbox.myspeedpuzzling.com). Debug builds send nothing (no DSN) unless a developer passes one for a test.
- **tags**: `app.platform` (`android` / `ios`) and `app.build` (the build number), the same names the server's
  `NativeAppSentryTagger` puts on web events from the apps. A crash and the server errors around it then line up.
- **No personal data**: `sendDefaultPii` off, never the player's account, e-mail, name or IP on an event. The SDK's
  **random installation id** stays (the id it creates at first start, not the account and not an advertising id): it is
  what lets Sentry count "users affected" and crash-free users, so an alert can say a crash hits many people. Both stores
  already declare a device/installation id, and it is never joined with the account. No IP: the project setting
  "Prevent storing of IP addresses" is on in both projects. No screenshots, no view hierarchy, no session replay (the
  pages show other players' data), no tracing or profiling (not needed to fix crashes; may come later).
- **Rate limit**: 300 events per hour per DSN key (set 2026-12-09), so a crash loop or someone sending junk with the
  public key never eats the organisation's quota.
- **One sanitizer** for everything that leaves the app (`beforeBreadcrumb` + `beforeSend`): any URL or path in a
  breadcrumb, a message, an exception value or a tag is reduced to its **path template** (allowlist: only a path of
  known shape survives - no host, no query, no fragment; UUIDs, numbers, tokens and codes become `:id`). The SDKs' own
  **network (HTTP) breadcrumbs are off** (they would carry full URLs, e.g. `/native/browser/t/{ticket}`,
  `/native-auth?token=`). Unit-tested on both platforms with the dangerous inputs (tickets, sign-in tokens, push
  tokens, `?return=`, e-mail addresses).
- **Breadcrumbs** (the trail that makes a crash debuggable), from the shell itself:
  - visits: proposed, started, rendered, completed, failed (with the error kind and HTTP status), dropped by
    `RouteWhenReady` (Android). Every location is reduced to its **path template**: no host, no query, no fragment,
    UUIDs and numbers replaced with `:id` (e.g. `/en/puzzle/:id`). Never a full URL.
  - tab selected, tab started over, sheet / modal opened and closed, app to background / foreground, memory warnings
    (the SDKs add lifecycle and memory breadcrumbs themselves).
  - bridge messages: component and event name only, never their data.
  - the WebView's render process gone (Android) / web content process terminated (iOS).

## What is reported

| Kind | Android | iOS |
|---|---|---|
| Crashes | Java/Kotlin uncaught exceptions + NDK native crashes | signals, Mach exceptions, uncaught NSExceptions |
| Not responding | ANR (main thread blocked 5 s) | app hangs (main thread blocked 2 s) and watchdog terminations |
| Out of memory | (the system's low-memory kill is not a crash; breadcrumbs only) | out-of-memory terminations |
| **Stuck screen** | our watchdog (below) | our watchdog (below) |
| WebView died | render process gone → event + the existing recovery | web content process terminated → event + the existing recovery |

### Stuck screen watchdog (our own, both apps)

A web screen that is **in front** and has **no rendered page** after **15 s** (counted only while the app is in the
foreground; a hidden app pauses it) sends one Sentry event `Screen stuck without a page` (level warning) with:
the screen's path template, how it got there (visit proposed / started / never started), seconds waited, whether the
WebView is attached to this screen, the session's ready state, and the breadcrumbs. Fingerprint
`["screen-stuck", <path template>]`, at most one event per screen instance. A rendered page, an error screen (which
already has its own visit-error beacon) or leaving the screen clears it. This catches the blank tab that caused the
2026-12-09 reports (a screen that never got a visit at all) and any future visit that hangs.

## Symbols (readable stack traces)

- Android: R8 mapping uploaded by the Sentry Gradle plugin in the signed release job (`android.yml`), with
  `SENTRY_AUTH_TOKEN` (repo secret). Without the token (local builds, PRs) nothing is uploaded and the build still
  works.
- iOS: the archive's dSYMs uploaded with `sentry-cli debug-files upload` in the TestFlight job (`ios.yml`).

## Store privacy answers

See `store/privacy-answers.md` C11-C12: Apple "Diagnostics - Crash Data" and Google "App info and performance -
Crash logs" become **Yes**, not linked to the user, App functionality. The privacy policy already names Sentry
(Functional Software, Inc., USA) for error reports, so no legal text changes.

## Alerts

Sentry alert rules in both projects: a new issue → e-mail to the team; an issue seen by 5+ users (installations) in an hour → e-mail.

## As built

Filled in per platform by its PR: files, how to send a test event, what was verified.

### Android

Shipped in the PR for #708 (Android). Sentry Android SDK 8.67.0 (`sentry-android-core` + `sentry-android-ndk`, nothing
else), Sentry Android Gradle plugin 6.28.0.

**Files** (`android/app/src/main/kotlin/com/myspeedpuzzling/app/`):
- `CrashReporting.kt`: `CrashReporting.start` is the first call in `MspApplication.onCreate`. It runs only when
  `BuildConfig.SENTRY_DSN` is set. It sets the environment from `BASE_URL` (`production` / `sandbox` / `development`
  for anything else), the tags `app.platform` + `app.build`, and the options: NDK on, ANR 5 s, sessions on;
  screenshots, view hierarchy, replay, tracing, profiling, logs and `sendDefaultPii` off. The SDK's own auto-init is
  off (`io.sentry.auto-init=false` in the manifest). `ReportScrubbing` holds the `beforeBreadcrumb` / `beforeSend`
  adapter: it drops HTTP breadcrumbs, scrubs message, params, exception values, thread names, transaction,
  fingerprint, tags, extras, map contexts and breadcrumbs, clears request and server name, and keeps only `user.id`
  (the installation id).
- `ReportScrubber.kt`: the one sanitizer (pure Kotlin). A path template keeps only lowercase words joined by `-` / `_`;
  every other segment becomes `:id`. Scheme, host, port, user info, query and fragment always go. Free text: e-mail
  addresses → `[email]`, `token=` / `ticket=` / `return=` / `code=` … values → `:id`, every URL and bare path → its
  template, UUIDs, runs of 20+ token characters with a digit (also push tokens), and numbers of 7+ digits → `:id`.
  If anything throws, it answers `[scrubbed]`.
- `ShellTrail.kt`: the shell's breadcrumbs (`app.visit`, `app.tab`, `app.sheet`, `app.bridge`, `app.webview`):
  - visits are proposed (`RouteWhenReady.kt`, with the action and the decision), dropped (no navigation graph),
    started, cold boot started, rendered, completed, failed (kind + status; `MspWebFragments.kt`,
    `MspSearchFragment.kt`);
  - tab selected and tab started over (`MainActivity.kt`);
  - sheet opened / closed;
  - bridge messages by `component: event` (the first line of every component's `onReceive`).

  `RenderProcessWatch` sits in front of Hotwire's logger, because Hotwire 1.4.1 reports a dead renderer only in its log
  line `onRenderProcessGone`. It sends an error event "WebView render process gone" (tag `webview.did_crash`), at most
  one per 10 s, because every tab's WebView hears the same death. Hotwire's own recovery is unchanged.
- `StuckScreen.kt`: the watchdog of `MspWebFragment` only (sheets and the search screen are not watched).
  - Every second while the screen is started, it asks whether the screen is in front: resumed, the tab selected
    (`MainActivity.isFrontNavigator`), and the screen is its navigator's `currentDestination` (no sheet or pushed
    screen over it). Hidden and preloaded tabs are resumed too, so the lifecycle alone cannot tell.
  - It counts only time in front, and `onStop` pauses it. After 15 s it fires once, the warning "Screen stuck without
    a page". Fingerprint `screen-stuck` + path template; tags `screen.path` / `.tab` / `.visit` / `.webview`; context
    `stuck_screen` with the seconds waited, the session's ready state, and the tab's last proposal.
  - These settle it: rendered, completed, an error screen (also the one with a snapshot shown), or the screen being
    destroyed.
  - Logcat `StuckScreen` logs armed / cleared / fired, also in release builds.
- `WebViewHandOver.holder()` says who holds the tab's WebView (`self`, `none`, `stopped_screen`, `sheet`, …). The
  stuck event reports it.
- `android/app/build.gradle.kts` sets up the plugin:
  - It is used only for the R8 mapping: a mapping id in every release build, the upload only when `SENTRY_AUTH_TOKEN`
    is set and not blank.
  - Off: auto-installation, tracing instrumentation, source context, dependency report, telemetry, native symbols. The
    debug build type is ignored.
  - `.github/workflows/android.yml` gives the token (repo secret) to the "Signed bundle" step only.
  - Release builds carry the DSN in `BuildConfig.SENTRY_DSN`.

**Building for a test** (never a store build):

```bash
./gradlew assembleRelease -Pmsp.sentryTestHooks=true -Pmsp.versionName=0.0.0-sentry-check -Pmsp.versionCode=7 \
  -Pandroid.injected.signing.store.file=$HOME/.android/debug.keystore -Pandroid.injected.signing.store.password=android \
  -Pandroid.injected.signing.key.alias=androiddebugkey -Pandroid.injected.signing.key.password=android
adb shell am start -n com.myspeedpuzzling.app/com.myspeedpuzzling.app.MainActivity --es msp_sentry_test crash   # or anr, message
```

- `-Pmsp.sentryDsn=<dsn>` points any build, a debug build too, at a DSN. With an empty value a release build sends
  nothing.
- `-Pmsp.sentryTestHooks=true` compiles in `CrashReporting.testHook`; without it R8 drops the hook.
- A crash is sent on the next start of the app.
- A build pointed at the sandbox cannot be used: its welcome gate answers the app's start URLs with 401 without Turbo,
  so every tab shows "Not available". Release builds also refuse cleartext to a local server. So the check below ran
  against production, with a release named `0.0.0-sentry-check`.

**Verified 2026-12-09** (emulator `msp_pixel`, Android 16; R8 release build signed with the debug key; release
`com.myspeedpuzzling.app@0.0.0-sentry-check+7`, environment `production`):
- `testDebugUnitTest` + `lintDebug` + `assembleDebug`, and `bundleRelease assembleRelease` without a token: green.
  `uploadSentryProguardMappingsRelease` says "skipping upload", and the bundle still carries the R8 mapping.
- Test crash → issue `ANDROID-1`:
  - Release, environment and both tags are right.
  - The user is the installation id only, with no IP.
  - Every breadcrumb location is a path template (`/en/puzzle/:id`, `/login`, `/native/tab/home`): no host, no query.
  - The frames are obfuscated (`e4.t`) because no mapping was uploaded for the local build. R8 `retrace` with that
    build's `mapping.txt` gives `CrashReporting$TestCrash` / `testHook$lambda$0 (CrashReporting.kt:94)`.
- The blank restored tab (#709's hand-over turned off in a local build only; Puzzles, Community, Home; three
  `wm density` changes; Home; `am kill`; back; Puzzles selected) → issue `ANDROID-2`, "Screen stuck without a page":
  `/native/tab/puzzles`, visit "never started", 15 s, webview `stopped_screen`, session ready, the trail up to "tab
  selected: puzzles". With the hand-over on, the same steps load the tab.
- The WebView renderer killed (`su 0 kill -9` on the app's sandboxed renderer) → issue `ANDROID-3`, "WebView render
  process gone", one event. The app recovered.
- A normal session stayed silent: start through `/native/tab/*`, hidden preloads (two failed with a 403 and settled
  as error screens), tab switches, a pushed puzzle page and Back, the sign-in sheet open for 18 s, Home again.
  Nothing fired.

**Not verified / known limits**:
- ANR end to end. The SDK reports an ANR at the next start only when Android ended the process for it (Android 11+,
  ApplicationExitInfo). The emulator logged "ANR in com.myspeedpuzzling.app" but showed no dialog and did not end the
  app, so nothing was reported.
- Server-side deobfuscation and whether the `SENTRY_AUTH_TOKEN` repo secret (created 2024-02) may upload to project
  `android`. Both are first seen with the first signed release run.
- Native (NDK) crash events do not pass through `beforeSend`. They carry the scope as it was (breadcrumbs and tags
  already scrubbed) and the native stack.
- Sentry infers a coarse location (country, city) from the sending IP even though the IP itself is not stored ("Prevent
  storing of IP addresses"). The event's `user.geo` showed it.
- Sentry's server-side data scrubbing shows the bridge breadcrumb of the `auth-state` component as `[Filtered]` (the
  word "auth").
- A word-shaped path segment survives the template (a public slug such as `/en/brand/ravensburger`). No route puts a
  letters-only secret into a path.

### iOS
(pending)
