# Releasing the mobile apps

A store release is needed only when something under `android/` or `ios/` changed (D7 in [README.md](README.md)).
Website changes reach the apps with the normal web deploy. Developing: [development.md](development.md).

Both pipelines are one click in GitHub → Actions. They build, sign and upload; a person then decides in the store
console who gets the build (testers) and when it goes to review.

## Before every store release

- The website side the build relies on is **deployed to production** (new tab URLs, path configuration, bridge
  components). The apps open production.
- The version and the changelog are right ("Versions and changelog" below). Build numbers are automatic (1000 + workflow
  run number).
- Release notes / store texts: `ios/fastlane/metadata/`, `android/fastlane/metadata/android/` (all 6 languages) -
  numbers, texts, screenshots and their upload: [store/updating-listings.md](store/updating-listings.md).
- App Review / Play checklist: README "Pre-submission checklist" (purchase canary green, demo account, account deletion,
  report/block, privacy answers).

## Versions and changelog

**One number for both apps**, in three places that `AppVersionTest` keeps equal: `MARKETING_VERSION` in `ios/project.yml`,
`versionName` in `android/app/build.gradle.kts`, the newest heading in [CHANGELOG.md](CHANGELOG.md). **Both apps go out
at the same time** (Jan, 2026-12-17): one version, built from the same commit of main, sent to both stores together. Never a
version for one store only; a fix for one app waits for, or brings forward, the next version of both.

- **Planned versions** (top of CHANGELOG.md): what goes into which coming version. Every change to `ios/` or `android/`
  targets one; a new app idea gets its line there first, the pull request moves it to the version's lines when it merges.
- **Every pull request that changes `ios/` or `android/`** adds its line to the newest version in CHANGELOG.md. Is that
  version already released in a store? Then the pull request opens the next one: a new heading + both numbers.
- **Which number:** fixes and small things = the last one (1.0.1), a new native feature = the middle one (1.1.0), the first
  one only when Jan says so. Apple accepts no new build of a version it has already released.
- **What's New for players** comes from that version's changelog lines, in plain words, only what a player notices, in all
  6 languages: `ios/fastlane/metadata/<locale>/release_notes.txt` (uploaded by *Store listings* with the new version) and
  `android/fastlane/metadata/android/<locale>/changelogs/default.txt` (at most 500 characters; the *Android* workflow sends it
  with every build). Limits and banned words: `python3 tools/store-metadata/check.py`.
- **After the release** write the date and the build number into the heading.

**Backward compatibility.** Most changes are on the website and reach every installed version at once, so most need no
release. The price: the website talks to **old apps too**, for months or years. So:
- The website uses a native feature only when the app says it has it (`native_bridge_component()` in Twig,
  `hasBridgeComponent()` in PHP), and works without it.
- Nothing an installed app already relies on is renamed, removed or given another meaning: bridge components, their events
  and fields, the user agent, `/native/*` addresses, `*_v1.json`, store product ids. Only add; a breaking change is a `_v2`
  next to a working `_v1`. `NativeContractTest` pins the names.
- The website side is deployed before the app version that needs it.
- Last resort for a version that cannot be kept working: the "please update" page (`NATIVE_APP_MIN_VERSION_*`,
  `NATIVE_APP_MIN_BUILD_*`), with Jan's OK.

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
no certificates in the repo. The archive on a fresh runner also creates a new "Apple Development" certificate, and the
team holds only ~10 of those: after the upload the step *Revoke this run's development certificate*
(`ios/ci/revoke_run_dev_certificates.py`) revokes exactly the one in the runner's keychain (matched by content, never
the distribution certificate, never a parallel run's). It never fails the build; a warning in the run means it could
not. If an archive still fails with "Choose a certificate to revoke": developer.apple.com → Certificates → revoke the
old **Development** ones "Created via API" (never *Distribution Managed*), then re-run the failed job (2026-12-04:
10 of them, build 1159).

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
days. Choose manual release to control the launch moment. The whole order for 1.0, with what only Jan can check: README
"Pre-submission checklist" → "Submission day".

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

**Run**: Actions → *Android* → *Run workflow* → track `alpha` (= closed testing, the default since 2026-12-09: Jan, "we test and build in public" - every build goes to all testers) or `internal` (a private check, minutes) and status `completed` (the default) or `draft` (until the app has been published once - Play refuses `completed` releases of a never-published app; you then roll the draft out in Play Console) or `completed`. Job `release`: signed `bundleRelease` → `r0adkll/upload-google-play`; the bundle is also kept as the workflow artifact `android-release-bundle` (30 days) for a manual upload.

**R8 and the mapping file** (android-quality.md): release builds are minified, shrunk and obfuscated. The bundle carries
the R8 mapping (`BUNDLE-METADATA/.../proguard.map`), so Play gets it with any upload, also a manual one; the workflow also
sends it explicitly (`mappingFile`) and keeps it in the `android-release-bundle` artifact. Local build:
`android/app/build/outputs/mapping/release/mapping.txt` - keep it per versionCode; `retrace` turns a release stack trace
back into names and lines. The pull-request job builds the R8 release as a sanity check (R8 config, unresolved references); a missing keep rule for
reflection still builds green and shows only on a device.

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

## Store review demo accounts

Apple and Google sign in with accounts of their own. Four of them, one per state the reviewers check:

| E-mail | Name | Code | `membershipEndsAt` | For |
|---|---|---|---|---|
| `app-review@myspeedpuzzling.com` | App Review | `appreview` | `"lifetime"` | Google's reviewers (App access); Apple: the second account, its password typed at the end of the Notes in App Store Connect |
| `app-review-expired@myspeedpuzzling.com` | App Review (expired) | `appreview2` | `"2025-01-31"` (any past date) | a membership that has **ended** - **Apple's Sign-In Information** (`APP_REVIEW_DEMO_USER`): the paywall, a sandbox purchase, then every member feature |
| `app-review-new@myspeedpuzzling.com` | App Review (new) | `appreview3` | `null` | **never a member** - the free-trial eligibility path |
| `play-review@myspeedpuzzling.com` | Play Review | `playreview` | `"lifetime"` | Google's pre-launch report robot (Firebase Test Lab), which needs a sign-in too |

**What `myspeedpuzzling:review-account:create` makes** (`CreateReviewAccount`): a native account with the given password
hash, e-mail verified, and its player (locale, country). It refuses an e-mail registered already and a code taken
already - nothing is created then. Kept out of public places:

- **private profile** - masked in every list for everybody (`PrivateProfileAccess`), never on a global ranking (MSP
  Rating ladder, XP / karma / Achievement Points lists, who earned an achievement);
- **ranking opt-out** (`ranking_opted_out`) - off the MSP Rating ladder even if made public later;
- **no e-mail that a switch turns off** - newsletter, digest and "we miss you" (`content_digest_frequency = off`), chat
  notifications, result / feature request / partner / borrow / listing / import e-mails. Sign-in links and password
  resets still arrive.

The membership is an ordinary grant (`GrantMembership`, no Stripe): `"lifetime"` (or any year 2199+) = the lifetime
grant the pages show as "Lifetime membership" - **not** `2099-12-31`, which would read "member until 2099"; a past date
= a membership row that has ended: not a member, no free trial, the membership page offers the subscription
(`ReviewAccountMembershipPageTest`); `null` = no row, the free trial is offered. A lifetime grant sends the "membership
granted" e-mail; a grant that has ended already sends nothing. In the apps the two non-member accounts get the store
paywall while the platform sells (`STORE_BILLING_ENABLED_IOS` / `_ANDROID`, `LEGAL_TEXTS_V2`) - the ended one without
the trial; with the switch off they see "no active membership" (D5).

**Before creating them**: the four addresses must receive mail (aliases on myspeedpuzzling.com). A hard bounce puts
the address on the suppression list and the account then shows the "we can't deliver your e-mails" banner to the
reviewer.

**Create one** (repeat per account; production = `/srv/myspeedpuzzling`, sandbox = `/srv/msp-sandbox`):

```sh
umask 077; D=~/Documents/myspeedpuzzling; mkdir -p "$D"
# 1. A new password, straight into a file - never typed, never in shell history
openssl rand -base64 18 > "$D/app-review.password"
# 2. The hash - the password goes in on stdin, never as an argument (any running dev stack's web container)
HASH=$(docker compose exec -T web php bin/console security:hash-password < "$D/app-review.password" | grep -o '\$argon2id\$[^ ]*')
# 3. The JSON, as a file
jq -n --arg hash "$HASH" '{email: "app-review@myspeedpuzzling.com", name: "App Review", code: "appreview",
  passwordHash: $hash, locale: "en", country: null, membershipEndsAt: "lifetime"}' > "$D/app-review.json"
# 4. Onto the box as a file, run from the file (a heredoc into `exec -T` gets truncated), then remove it
ssh -o IdentitiesOnly=yes -i ~/.ssh/id_rsa root@lily.srv.thedevs.cz 'cat > /root/review-account.json' < "$D/app-review.json"
ssh -o IdentitiesOnly=yes -i ~/.ssh/id_rsa root@lily.srv.thedevs.cz 'cd /srv/myspeedpuzzling && docker compose exec -T web php bin/console myspeedpuzzling:review-account:create < /root/review-account.json; shred -u /root/review-account.json'
rm "$D/app-review.json"
```

It prints the player id and code (never the hash). **Credentials live only in `~/Documents/myspeedpuzzling/`** on
Jan's Mac (the password files) and in the store consoles - never in git, this repository is public. Then enter them:
App Store Connect → the version → App Review Information → Sign-in required (the expired account; the store-listings
workflow fills it from `APP_REVIEW_DEMO_USER` / `_PASSWORD`, and the lifetime account's password goes by hand onto the
last line of the Notes - `notes.txt` names that line, the file never holds a password; while `notes.txt` has not changed since
the last upload, run the workflow with `apple_review_info` off and that line stays); Play Console → App content → App access
(instructions + credentials), and the pre-launch report's sign-in credentials for `play-review@`.

**On the sandbox** every player becomes a member at the first sign-in (`GrantSandboxMembership`) unless a membership
row exists: the expired account stays expired there, the "new" one turns member at its first sign-in.

**Changing a password**: delete the account (`myspeedpuzzling:player:delete <email> --force`) and create it again.

## After a release

- Watch Sentry: the app projects `android` and `ios` (crashes, ANRs / app hangs, stuck screens - filter by the release
  `com.myspeedpuzzling.app@<version>+<build>`; alerts e-mail new issues and anything hitting 5+ installations an hour,
  `crash-reporting.md`) and the `web` project for the `MySpeedPuzzling iOS/Android` user agents (tag `app.build`). The
  store consoles (Play vitals, Xcode Organizer) stay a second check.
- A build's symbols: the release jobs upload the R8 mapping (Android) and dSYMs (iOS) to Sentry - a crash with
  unreadable frames means the upload step failed in that run.
- Old app versions stay installed for a long time: keep the server side backwards compatible (path configuration
  `*_v1.json`, tab URLs `/native/tab/*`). A breaking change gets `_v2` and keeps `_v1` working.
