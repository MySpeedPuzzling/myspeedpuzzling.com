# Android: R8 and edge-to-edge (Play Console quality warnings)

Play Console flagged release 1.0.0 (2) with two warnings (2026-12-02). Stream `android-quality`, branch `android-quality`.

## 1. "DEX code optimisation below our limit - Obfuscation 1 %"

Fix by Feb 2027; a category below 25 % costs visibility in Play.

**Root cause**: the release build had `isMinifyEnabled = false`, so R8 did not run at all. Nothing was shrunk, optimised or
renamed.

**Fix** (`android/app/build.gradle.kts`, `android/app/proguard-rules.pro`):
- `isMinifyEnabled = true`, `isShrinkResources = true`, `proguard-android-optimize.txt` + `proguard-rules.pro`.
- Keep rules: most libraries ship their own consumer rules, so the app file is short:
  - Hotwire Native core + navigation-fragments ship `-keep class dev.hotwire.** { *; }`, the `@JavascriptInterface`
    methods of `Session` / `Bridge`, and (core) a blanket `-keep class com.google.** { *; }` (meant for Gson)
  - AndroidX Fragment, WorkManager (`-keepnames` on every `ListenableWorker`), Glance (`ActionCallback`), Play Billing,
    Firebase Messaging, OkHttp, Gson and kotlinx.serialization ship their own rules too
  - the manifest's classes (activity, service, receiver, provider) are kept by AAPT's generated rules
  - our bridge components parse their messages with `org.json` and are built through constructor references (no
    reflection, no serialization models), so they need no rule
  - ours: `SourceFile,LineNumberTable` (retraced stack traces); the screens with `@HotwireDestinationDeepLink`
    (`MspWebFragment`, `MspWebBottomSheetFragment`), which Hotwire finds through kotlin-reflect by their annotation;
    `-keepnames` for `CommunityWidget`, whose class name Glance stores across app updates (the refresh worker's name is
    kept by WorkManager's own rule)
  - `res/raw/msp_keep.xml`: the four Firebase strings (generated from `google-services.json`) that Firebase reads by name
- Measured on the R8 mapping: 56.7 % of the classes in the dex are renamed. Most of the rest is
  `com.google.android.*` (Material, Firebase, GMS), which Hotwire core's blanket rule keeps whole. Play computes its
  percentage its own way, so the new value is known only after the next upload.
  - A possible later step: drop Hotwire core's consumer rules (`optimization { keepRules { ignoreFrom("dev.hotwire:core") } }`,
    AGP 8.13) and put back only its `dev.hotwire.**` and `@JavascriptInterface` rules. That would shrink Material and
    Firebase further, but it also touches Firebase, GMS and Play Billing internals that a guest walk cannot check
    (purchase, FCM token, social sign-in). So it is not in 1.0.

**Size** (release, signed, same commit):

| | before (no R8) | after (R8) |
|---|---|---|
| universal APK | 26.8 MB | 10.3 MB |
| App Bundle (`.aab`, includes the 47 MB uncompressed mapping) | 11.0 MB | 9.5 MB |

**Mapping file** (`app/build/outputs/mapping/release/mapping.txt`): AGP puts it into the bundle
(`BUNDLE-METADATA/com.android.tools.build.obfuscation/proguard.map`), so Play gets it with every upload, also a manual one.
The `release` workflow job also uploads it explicitly (`mappingFile:` of `r0adkll/upload-google-play`) and keeps it
next to the bundle in the `android-release-bundle` artifact. For a local manual upload it is at
`android/app/build/outputs/mapping/release/mapping.txt`. Keep it as long as the version is installed anywhere: crash
traces in Play Console (and in logcat from a release build) are unreadable without it (`retrace`).

**Native debug symbols**: the only native code in the bundle is androidx.datastore's `libdatastore_shared_counter.so`
(pulled in by Glance / WorkManager). It is a prebuilt library that is already stripped in its AAR, so it has only its
dynamic symbols. `ndk { debugSymbolLevel = "SYMBOL_TABLE" }` is set, but it extracts nothing from a stripped library:
neither the Mac (no NDK) nor CI (NDK present, `extractReleaseNativeSymbolTables` runs) puts
`BUNDLE-METADATA/com.android.tools.build.debugsymbols/` into the bundle. So Play's "no native debug symbols" note stays. It
is a recommendation, not a requirement, and nothing in that library is ours to symbolicate. The setting stays for any
future library that ships symbols. Jan can ignore the note. Uploading the stripped `.so` files by hand as a "symbols" zip
would hide the note but adds no information.

**CI**: the pull-request job now also runs `bundleRelease assembleRelease` (unsigned, R8, no secrets, no
`google-services.json`) as a build sanity check: R8 configuration errors and unresolved references fail there. A missing keep
rule for something used by reflection still builds green and breaks only at runtime, so those gaps show only on a device. It checks that the bundle carries the mapping, lists native symbols if there are any, and keeps
`mapping.txt` in the `android-debug` artifact.

## 2. "App uses deprecated APIs or parameters for edge-to-edge display" (Android 15+)

**Root cause**: not in our code or theme. `MainActivity` already uses `enableEdgeToEdge()` (androidx.activity). The theme
sets no `statusBarColor` / `navigationBarColor` (only `windowLightStatusBar` / `windowLightNavigationBar`, which are not
deprecated). Hotwire Native 1.4.1 calls none of the deprecated APIs either. A dexdump scan of the release APK
(callers mapped back through `mapping.txt`) finds them only in libraries, each behind an API-level check for older
Android versions:

| Caller | Deprecated API |
|---|---|
| `androidx.activity.EdgeToEdgeApi26/29` (= `enableEdgeToEdge()` itself, on Android 8-14) | `Window.setStatusBarColor`, `setNavigationBarColor` |
| `androidx.activity.EdgeToEdgeApi28/30` | `layoutInDisplayCutoutMode` (short edges / always) |
| `androidx.core.view.WindowCompat$Api30Impl` | `Window.setDecorFitsSystemWindows` |
| Material 1.12 `BottomSheetDialog` (Hotwire's bottom-sheet modal), `internal.EdgeToEdgeUtils`, `NavigationView`, `sidesheet.SheetDialog` | `setStatusBarColor`, `get/setNavigationBarColor` |

- Without R8 the scan also listed `core-splashscreen`'s `SplashScreen$Impl31`, `EdgeToEdgeApi23` and the Custom Tabs
  `TrustedWebActivityDisplayMode`; R8 removed them.
- Tried and rejected: Material 1.14.0 + androidx.activity 1.13.0. The calls stay: Material moves them into
  `EdgeToEdgeUtils` and activity 1.13 adds an `EdgeToEdgeApi35` that still calls both setters. The APK grows by 0.5 MB, so
  the bumps are not worth it.
- So the warning cannot be cleared from our side while the app supports Android 9-14 with these libraries. It is a
  warning (no deadline, no visibility rule). Check it again after Material / androidx.activity releases that drop the calls.

**What we control - the insets** (`SideInsets.kt`, one line in `MainActivity.onCreate`). The emulator walk found a real
edge-to-edge bug in landscape. Hotwire 1.4.1 pads:
- the top bar: `AppBarLayout` `fitsSystemWindows`, top only
- the bottom tab bar: system bars, left/right/bottom
- the root: keyboard (IME) only

Nothing padded the sides. In landscape with 3-button navigation, the bar on the right (126 px) covered the top bar's right
button (Search / More / Scan) and the right edge of every page. The camera cutout (136 px, left in landscape) covered the
left edge of the page; on the Puzzles page the search field sat under the camera. Now each tab's navigator host is padded
at the sides by `systemBars | displayCutout` and passes the reduced insets on. The keyboard handling (root,
`applyDefaultImeWindowInsets`) and the tab bar are unchanged. Bottom sheets (Material's `BottomSheetDialog`) handle their own insets
(the keyboard in sheets and the focused field: [keyboard.md](keyboard.md)).

**The bottom inset** (2026-12-16, a tester's report of 2026-12-09). The hosts end on the tab bar, yet the page was still told
about the system's navigation bar under it: 126 px with three buttons, 63 px with gestures (logged on the emulator, Android
16). Newer WebViews report that as `env(safe-area-inset-bottom)`, so the site's bottom bars floated over an empty strip. The
hosts now pass on 0 for the navigation bar while the tab bar or the keyboard is under them, and the real inset on a modal screen
without a tab bar (the Puzzled story, search), which reaches the bottom of the phone. The page with the keyboard open looks the
same as before. Not seen on a phone with such a WebView: the emulator's WebView 133 does not report the inset to pages.
The website's own workarounds (`is-android-app`, `.puzzle-filters-sheet-android`) stay for older builds.

## Verified (emulator `msp_pixel`, Android 16 / API 36, 2026-12-02)

Signed release APK with R8, pointed at production, as a guest (read-only browsing):
- **Insets**: portrait + landscape (both sides, 90° and 270°) in both gesture and 3-button navigation. The "before" shots
  are of the build that was already on the emulator, 1.0.0 (2) without this change. Before/after
  screenshots of the Puzzles page in landscape with 3-button navigation: before, the page was under the cutout and the nav
  bar; after, it is clear of both. Status bar icons are dark on the light bars. The keyboard pushes the WebView up on the
  Puzzles search field (portrait; live search returned results) and on the pieces field in landscape, and in the sign-in
  bottom sheet in portrait.
- **R8 (nothing missing at runtime)**:
  - all 5 tabs; the native bar buttons (`button`: avatar / Search / More / Scanning) and their taps
  - a puzzle page (push navigation) and Back
  - the native Search button opening the web search
  - the More page
  - the sign-in bottom sheet (`MspWebBottomSheetFragment`, found by its annotation); the social sign-in buttons show,
    so `social-sign-in` is advertised
  - a player preview modal and a player profile, with Share profile opening the system share sheet (`share`)
  - the error screen in airplane mode, and Try again after reconnecting
  - quick actions search / stopwatch from a cold start
  - the widget: placed on the home screen, the WorkManager refresh drew production numbers, and a tap opened the live
    feed in the Community tab
  - Firebase: `FirebaseApp initialization successful` (so `push` is registered); the four Firebase strings are in the
    shrunk resource table
  - a Glance stack trace retraced with `retrace` + `mapping.txt` to the original names and lines
- **Logs that are not from R8.** Each was checked against a build without R8, and the blank quick action and the
  profile lines also against an R8 build without `SideInsets`:
  - `Invalid resource ID 0x00000000` × 12 on a player profile (all three builds)
  - Glance "Column container cannot have more than 10 elements" (debug widget too)
  - `BillingClient` unbind warnings on start (non-R8 too; this AVD has no Play Store)

**Not verified here** (they need a signed-in player, the Play Store image or a Play upload):
- the push permission card and a push; `push` in the user agent is inferred from the Firebase init log, not observed
- a purchase (Play Billing)
- social sign-in completion (Auth Tab against production)
- App Links verification
- every signed-in flow: sign-in itself, the auth-state tab reset, the add-result form, photo upload, haptics
- a `system-browser` / `open_externally` link (the guest-reachable ones are competition pages)
- the `release` job's `mappingFile` step (runs only on a Play upload)
- Android 9-15 (API 28-35): insets were walked on API 36 only. Older versions take the other branches of
  `enableEdgeToEdge()` and report the cutout differently
- landscape side padding on pages that pad with `env(safe-area-inset-left/right)` themselves (`assets/styles/compete.scss`,
  `assets/styles/online_watch.scss`), inside the now padded host: possible double padding if the WebView still reports
  side safe-area insets there

These keep their own device checks (V1-PLAN §6). Play Billing, Firebase and the Custom Tabs/Auth Tab code are covered by
their libraries' own consumer rules and by Hotwire's blanket `com.google.**` keep. A real-phone pass on the first R8 build
from Play (internal track) is still the final check.

**Pre-existing bugs found on the way** (not caused by this stream, also in the non-R8 build):
- the search quick action while the Puzzles tab shows a pushed page (warm start, `onNewIntent`) leaves a blank page with
  a Back arrow. From a cold start it works. Routing is `mobile-polish`'s area.
- the Scanning button opens a bottom sheet that stays blank (no camera prompt) on the emulator, with or without R8.
- in landscape the keyboard covers the focused field of the sign-in bottom sheet (Material's dialog). Fixed by stream
  android-keyboard ([keyboard.md](keyboard.md)), which found tab pages affected as well.
- the widget's large layout puts 11 children into one Glance `Column`. Glance allows 10 and drops the last one (logged
  as an error on every redraw). Widget stream.
