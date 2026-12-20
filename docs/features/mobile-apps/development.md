# Developing the mobile apps

The apps are thin Hotwire Native shells (`android/`, `ios/`) around the website. **Almost every change is a website
change**: edit Twig/PHP/JS as usual and the apps show it on the next page load - no app build, no store release.
Rebuild an app only when you change something under `android/` or `ios/` (tabs, icons, native code, bridge components).

Decisions behind all this: [README.md](README.md). Releasing to the stores: [releasing.md](releasing.md).

## One-time setup (macOS)

| What | How |
|---|---|
| Xcode | App Store, then `sudo xcode-select -s /Applications/Xcode.app/Contents/Developer && sudo xcodebuild -license accept && xcodebuild -runFirstLaunch && xcodebuild -downloadPlatform iOS` |
| XcodeGen | `brew install xcodegen` - the `.xcodeproj` is generated from `ios/project.yml` and is not in git. `ios/MySpeedPuzzling/Info.plist` is kept by hand (no `info:` block in project.yml) and preprocessed: `NSAllowsLocalNetworking` sits under `#if MSP_ALLOWS_LOCAL_NETWORKING`, defined for Debug only - a Release build's Info.plist has no ATS exception (`plutil -p <app>/Info.plist`) |
| Java 21 | `brew install openjdk@21` |
| Android SDK | `brew install --cask android-commandlinetools`, then `sdkmanager "platform-tools" "platforms;android-36" "build-tools;36.0.0" "emulator" "system-images;android-36;google_apis;arm64-v8a"` |
| Android emulator | `avdmanager create avd -n msp_pixel -k "system-images;android-36;google_apis;arm64-v8a" -d pixel_8` |

Put these in your shell profile (Android tools are keg-only/Homebrew paths):

```bash
export JAVA_HOME=/opt/homebrew/opt/openjdk@21
export ANDROID_HOME=/opt/homebrew/share/android-commandlinetools
export PATH="$ANDROID_HOME/platform-tools:$ANDROID_HOME/emulator:$PATH"
```

Android Studio is optional (nice for the layout inspector and logcat); everything below works from the terminal.

**Shared devices, nothing left behind.** Many sessions build here and every simulator, emulator and DerivedData folder
costs 2-4 GB (2026-12-18 the disk was down to 15 GB). Test on the shared devices: iOS `msp-iphone` or one of Xcode's
standard simulators, Android `msp_pixel` (and `msp_play`, the Play Store image). A device of a worktree's own is named
`wt_<slug>` or `wt_<slug>-…` (`bin/worktree status` prints the name) - `bin/worktree cleanup` deletes it together with
that worktree's DerivedData. Anything else created outside a worktree is deleted by whoever created it when the work
is done (`xcrun simctl delete <udid>`; an emulator: `~/.android/avd/<name>.avd` and `<name>.ini`).

## Which website do the apps open?

| Build | Opens | Change it |
|---|---|---|
| Android debug | `http://localhost:8080` | `./gradlew installDebug -Pmsp.baseUrl=http://localhost:8085` |
| Android release | `https://myspeedpuzzling.com` | `android/app/build.gradle.kts` |
| iOS Debug | `http://localhost:8080` | `ios/Config/Local.xcconfig` (gitignored): `MSP_BASE_URL = http:/$()/localhost:8085` |
| iOS Release | `https://myspeedpuzzling.com` | `ios/Config/Release.xcconfig`; TestFlight builds can target the sandbox (releasing.md) |

(`http:/$()/` is not a typo: `//` starts a comment in xcconfig files.)

The Android emulator reaches your Mac through `adb reverse`, so `localhost` works inside the app too:

```bash
adb reverse tcp:8080 tcp:8080     # website (use tcp:8080 tcp:8085 to point the app at another local server)
adb reverse tcp:19100 tcp:19100   # images (UPLOADS_BASE_URL must be http://localhost:19100)
adb reverse tcp:8082 tcp:8082     # Mercure (live updates)
```

`adb reverse` is forgotten when the emulator restarts - run it again.

**Judge visuals on real GPU rendering.** An emulator started with `-gpu swiftshader_indirect` (software GL, e.g. a
headless one) loses WebView tiles after late repaints - empty bands, half-drawn lists (polish.md), and "ghost" cards: stale
tiles of another tab's WebView over the Puzzles list (2026-12-05: DOM and the renderer's own capture clean, `-gpu host` 3/3
clean on the same APK). Start it with
`-gpu host` (or check on a phone) before calling a layout broken.

## Daily loop

**Website change** (most of the time): `docker compose up`, edit, reload the page in the app (pull to refresh). Twig
changes need `docker compose restart web` (FrankenPHP worker mode).

**Android shell change**:

```bash
emulator -avd msp_pixel &                  # or start it from Android Studio
cd android && ./gradlew installDebug       # builds + installs com.myspeedpuzzling.app.debug
adb shell am start -n com.myspeedpuzzling.app.debug/com.myspeedpuzzling.app.MainActivity
```

**iOS shell change**:

```bash
cd ios && xcodegen generate && open MySpeedPuzzling.xcodeproj   # then Run (⌘R) on any iPhone simulator
```

or headless: `xcodebuild -scheme MySpeedPuzzling -destination 'platform=iOS Simulator,name=iPhone 16' build`.

**On your own iPhone**: plug it in, select it in Xcode, Run. Signing is automatic (team `XBVR8YE2W6`); the first time,
enable Developer Mode on the phone (Settings → Privacy & Security). The phone must reach your Mac's server: set
`MSP_BASE_URL` in `Local.xcconfig` to `http:/$()/<your-mac-LAN-IP>:8080`.

## Links and quick actions locally

Links that open the app ([links-and-quick-actions.md](links-and-quick-actions.md)) are verified against the real site,
which a local build cannot pass. A Debug build claims production's links (`myspeedpuzzling.com`) and opens them on its
own base URL, so you can try them against your local server:

```bash
# Android: approve the domain for the debug app by hand, then send a link (cold or warm start)
adb shell pm set-app-links --package com.myspeedpuzzling.app.debug 2 myspeedpuzzling.com
adb shell am start -a android.intent.action.VIEW -c android.intent.category.BROWSABLE \
    -d "https://myspeedpuzzling.com/en/puzzle/018d0003-0000-0000-0000-000000000001"
adb shell cmd package query-activities --brief -a android.intent.action.VIEW -d "https://myspeedpuzzling.com/en/membership"  # must not list the app
# a quick action without a launcher
adb shell am start -n com.myspeedpuzzling.app.debug/com.myspeedpuzzling.app.MainActivity -a com.myspeedpuzzling.app.SHORTCUT --es shortcut search
```

The e-mailed sign-in link is the exception: a build never opens it on a site other than the link's own host (its secret
would travel there). To try it locally, build with the link host = the base host - Android
`./gradlew installDebug -Pmsp.linkHost=localhost` (then `pm set-app-links-user-selection --user cur --package
com.myspeedpuzzling.app.debug true localhost`, or send the link with an explicit `-n …/MainActivity`), iOS
`MSP_LINK_HOST = localhost` in `Local.xcconfig`. A link this app did not ask for shows "Sign in to the app?" first.

iOS universal links need the association file on a public https host: set `MSP_LINK_HOST = <host>` and
`MSP_ASSOCIATED_DOMAINS_MODE = ?mode=developer` in `Local.xcconfig`, serve `/.well-known/apple-app-site-association` there
(Settings → Developer → Associated Domains Development on a real phone), then open a link from Notes or Messages - a
link typed into Safari's address bar never opens an app.

## Recognising the apps on the server

`SpeedPuzzling\Web\Services\PlatformDetector` (PHP) and `window.nativePlatform` / `window.isNativeApp` (JS, set in
`assets/app.js`) read the user agent: `MySpeedPuzzling iOS/<version>; build/<build>;` or `MySpeedPuzzling Android/<version>; build/<build>;`
(`AppUserAgent.swift` / `AppUserAgent.kt`; the build token since 2026-12-03, older builds send the version only -
`PlatformDetector::appBuild()` is then null) plus
Hotwire's own `Hotwire Native iOS|Android` tokens. In Twig: `is_native_app()`, `is_ios()`, `is_android()`, `is_web()`.
Rules that matter:

- **Never show purchase UI in the apps** (D5). Purchase controllers carry `#[NotInNativeApp]`; the
  `NativeAppPurchaseCanaryTest` fails when a new purchase path appears without the guard.
- Native features come only through bridge components the shell advertises (`assets/native_bridge.js`), never through
  "this is the app" checks.
- Per-URL behaviour (modal sheets, pull to refresh) lives in `NativePathConfiguration` and reaches installed apps
  without a release. Tabs are compiled into the apps.

## Debugging

- **Android WebView**: open `chrome://inspect` in desktop Chrome while the debug app runs - full DevTools for the page.
  Native logs: `adb logcat | grep -i hotwire`.
- **iOS WKWebView**: Safari → Develop → Simulator → the page (the debug build is inspectable). Native logs: Xcode
  console.
- Test what the server sends to the apps without an app:
  `curl -A 'MySpeedPuzzling iOS/1.0; Hotwire Native iOS; Turbo Native iOS' http://localhost:8080/native/tab/home -i`.

## Tests and CI

| Where | What runs |
|---|---|
| `test.yml` (every PR) | PHP tests incl. `NativeAppPurchaseCanaryTest`, `NativeEndpointsTest` |
| `android.yml` (changes in `android/`) | `assembleDebug testDebugUnitTest lintDebug` |
| `ios.yml` (changes in `ios/`) | build + unit tests + UI smoke test on a simulator (`MySpeedPuzzlingUITests`), one retry of the tests |

A change to only `*.md` or `fastlane/**` (store listings) under `ios/`/`android/` builds nothing. A newer push to
the same branch cancels the app build in flight. Caching, retries, timeouts and the pinned XcodeGen:
[docs/ci-pipeline.md "Mobile apps"](../../ci-pipeline.md#mobile-apps-iosyml-androidyml).

Locally: `cd android && ./gradlew testDebugUnitTest lintDebug`;
`cd ios && xcodebuild -scheme MySpeedPuzzling -destination 'platform=iOS Simulator,name=iPhone 16' test`.
