# Releasing the mobile apps

A store release is needed only when something under `android/` or `ios/` changed (D7 in [README.md](README.md)).
Website changes reach the apps with the normal web deploy. Developing: [development.md](development.md).

Both pipelines are one click in GitHub → Actions. They build, sign and upload; a person then decides in the store
console who gets the build (testers) and when it goes to review.

## Before every store release

- The website side the build relies on is **deployed to production** (new tab URLs, path configuration, bridge
  components). The apps open production.
- Raise the user-visible version when it is more than a rebuild: iOS `MARKETING_VERSION` in `ios/project.yml`,
  Android `versionName` in `android/app/build.gradle.kts`. Build numbers are automatic (1000 + workflow run number).
- Release notes / store texts: `ios/fastlane/metadata/`, `android/fastlane/metadata/android/` (all 6 languages).
- App Review / Play checklist: README "Pre-submission checklist" (purchase canary green, demo account, account deletion,
  report/block, privacy answers).

## iOS → TestFlight → App Store

**Run**: Actions → *iOS* → *Run workflow* → server `production` (or `sandbox` to test against
sandbox.myspeedpuzzling.com, made-up data). Job `testflight`: archive + sign + upload, ~15 min. Apple then processes the
build (5-30 min, e-mail when ready).

**A sandbox build is named "MSP Sandbox"** (under the icon and in TestFlight; `MSP_DISPLAY_NAME`, `ios/project.yml`):
it has the same bundle id, version and app record as a production build and differs otherwise only by the build
number. **Never pick an "MSP Sandbox" build for an App Store version** - it opens sandbox.myspeedpuzzling.com. In App
Store Connect, check the build's display name (TestFlight → the build → Build Metadata) before *Add for Review*.

**How signing works**: cloud-managed. The App Store Connect API key (team key "GitHub Actions", Admin) lets `xcodebuild
-allowProvisioningUpdates` create or reuse the distribution certificate and profile itself - nothing to renew by hand,
no certificates in the repo.

The job runs in the GitHub **environment `app-store`** (created on its first run). **Jan:** Settings → Environments →
`app-store` → add yourself as a *required reviewer*, then move the three secrets below from the repository into that
environment (same names) - the key is an Admin key. The Android job does the same with the environment `play` (it
holds the upload key secrets already; add the required reviewer there too).

Secrets reach the workflow scripts only through `env:`, never pasted into the script text. Third-party actions that
receive a secret are pinned to a commit SHA (`r0adkll/upload-google-play`, v1.1.5) - to update, resolve the new tag to
its commit (`gh api repos/r0adkll/upload-google-play/git/ref/tags/<tag>`, dereference an annotated tag) and review the
diff first.

| Secret (now repository, move to `app-store`) | What |
|---|---|
| `APP_STORE_CONNECT_API_KEY_P8` | contents of `AuthKey_AZZBQWX749.p8` (downloadable only once - Jan keeps a copy in the password manager) |
| `APP_STORE_CONNECT_KEY_ID` | `AZZBQWX749` |
| `APP_STORE_CONNECT_ISSUER_ID` | the Issuer ID from App Store Connect → Users and Access → Integrations |

Lost or leaked key: revoke it there, generate a new Admin team key, update the three secrets.

**Testers**: App Store Connect → the app → TestFlight. *Internal testing* (up to 100 people with an App Store Connect
role) gets builds immediately, no review. *External testing* (up to 10,000, via e-mail or a public link) needs a short
beta review for the first build of each version.

**App Store release**: App Store Connect → the app → the version → pick the build, fill what the version page asks
(screenshots, texts, review notes with the demo account, privacy answers), *Add for Review*. Review usually takes 1-2
days. Choose manual release to control the launch moment.

**Local upload** (fallback, same result): archive with the same flags as `ios.yml`, export with `ExportOptions.plist`.
Keep `/usr/bin` first in `PATH` - a Homebrew `rsync` breaks `-exportArchive` with "Copy failed".

## Android → Google Play

**One-time**: Play Console account verified (identity, Android device, phone), app created (`com.myspeedpuzzling.app`,
free, app), **Play App Signing** on (Google keeps the app signing key; we hold only the upload key). The very first
bundle is uploaded **by hand** in Play Console (Testing → Internal testing → Create release) - the API cannot create
the first release of a new app. After that, the workflow uploads.

**After the first upload - App Links and the social sign-in's https callback** (links-and-quick-actions.md): Play Console
→ Test and release → App integrity → **App signing** → copy the *App signing key certificate* SHA-256 and append it to
`ANDROID_APP_CERT_SHA256` on production (and the sandbox): `<upload key>,<app signing key>`. Every Play install is
signed with that key - until it is in `/.well-known/assetlinks.json`, links open in the browser and the social sign-in
falls back to the custom scheme. Check on a phone: `adb shell pm get-app-links com.myspeedpuzzling.app` → `verified`
(re-run verification: `adb shell pm verify-app-links --re-verify com.myspeedpuzzling.app`).

**Run**: Actions → *Android* → *Run workflow* → track `internal` (up to 100 testers, minutes) or `alpha` (= closed
testing) and status `draft` (until the app has been published once - Play refuses `completed` releases of a never-published app; you then roll the draft out in Play Console) or `completed`. Job `release`: signed `bundleRelease` → `r0adkll/upload-google-play`; the bundle is also kept as the workflow artifact `android-release-bundle` (30 days) for a manual upload.

**Upload key** (created 2026-12-02): `~/.config/myspeedpuzzling/android-upload.jks` on Jan's Mac, password in the macOS
Keychain item `myspeedpuzzling-android-upload-keystore`, local build config `android/keystore.properties` (gitignored).
Back the `.jks` up together with the password (password manager). Losing it is recoverable thanks to Play App Signing
(request an upload key reset in Play Console), but takes days.

| Secret (GitHub environment `play`) | What |
|---|---|
| `MSP_UPLOAD_KEYSTORE_BASE64` | `base64 -i android-upload.jks` |
| `MSP_UPLOAD_KEYSTORE_PASSWORD`, `MSP_UPLOAD_KEY_PASSWORD` | the keystore password (same for both) |
| `MSP_UPLOAD_KEY_ALIAS` | `upload` |
| `PLAY_SERVICE_ACCOUNT_JSON` | key of a Google Cloud service account invited in Play Console → Users and permissions with release rights (set up after the app exists) |

**Personal account rule**: before the first production release, a closed test with **at least 12 testers opted in for
14 days in a row**; then apply for production access in Play Console (review up to ~7 days). Testers join through the
opt-in link of the closed-testing track (their Google account e-mail must be on the track's tester list or in a Google
Group attached to it).

**Production release**: Play Console → Production → Create release from a tested bundle (promote), rollout percentage
(start at 20-50 %, then 100 %).

## After a release

- Watch the store consoles (crashes: Play vitals, Xcode Organizer) and Sentry for the `MySpeedPuzzling iOS/Android`
  user agents.
- Old app versions stay installed for a long time: keep the server side backwards compatible (path configuration
  `*_v1.json`, tab URLs `/native/tab/*`). A breaking change gets `_v2` and keeps `_v1` working.
