# Links that open the apps, and quick actions (V1-PLAN.md WP16)

Status: built on branch `mobile-links` (2026-12-02). Not device-verified yet (see "Verified so far").
Related: [social-sign-in.md](social-sign-in.md) (the verified https callback uses the same association files),
[README.md](README.md) D5 (no purchase in the apps), D8.

## What it does

- **Links open the app** (iOS universal links, Android App Links) - a short allow-list only:
  a puzzle (`puzzle_detail`), a result (`puzzle_result_detail`), a player profile (`player_profile`) and the e-mailed
  sign-in link (`sign_in_link_check`). Every other link keeps opening in the browser.
- **Quick actions** (long press on the app icon): Add time, Stopwatch, Scan, Search.
- Both open on the app's own site, in a tab the server names.

## Server side

| Piece | Where |
|---|---|
| Allow-list (route → tab) | `NativeAppLinks::ROUTES` (`src/Services/Native/NativeAppLinks.php`) |
| `/.well-known/apple-app-site-association` | `AppleAppSiteAssociationController`: `applinks` (the allow-list as `components`, every locale, Japanese paths both as text and percent-encoded) + `webcredentials` (the social sign-in's https callback). App id `XBVR8YE2W6.com.myspeedpuzzling.app` |
| `/.well-known/assetlinks.json` | `AndroidAssetLinksController`: `delegate_permission/common.handle_all_urls` for `com.myspeedpuzzling.app`, fingerprints from **`ANDROID_APP_CERT_SHA256`** (comma-separated; `.env` default = the upload key). 404 when none is valid |
| Quick action redirects | `NativeShortcutController`: `/native/shortcut/{add,stopwatch,scan,search}` → one 302 to the page in the player's language (Add time → add form, Stopwatch → `stopwatch`, Scan → `multiscan` (camera starts at once), Search → `puzzles`); signed out, the first three land on the Add tab's sign-in gate |
| Which tab | path configuration property **`tab`** (`NativePathConfiguration::tabRules()`): the link shapes and `/native/shortcut/*`. A URL without `tab` is not routed by the shells |

Both association files: GET/HEAD, 200 without redirects, `application/json`, public `max-age=3600`, no cookies.

**Each link is the exact shape of its route**: a path id is a 36-character UUID and nothing may follow it
(iOS `/en/puzzle/????????-????-????-????-????????????`, Android `pathPattern` `/en/puzzle/........-....-....-....-............`).
Prefixes would have pulled in the puzzle QR-code PNG, the Turbo-less analytics studio, artist claims and more. The
wildcards of both formats (`?`, `.`) match any character, `/` included, so a crafted path of exactly that length can still
reach the app; what the shells then open is decided by the path configuration's `tab` regex (hex digits and dashes
only) - without a `tab`, nothing is opened.

**Guard** - `NativeAppLinksTest`:
- walks the whole router: any route whose path (ids filled in, text and percent-encoded) matches an iOS component or an
  Android pattern must be on `NativeAppLinks::ROUTES`; every `#[NotInNativeApp]` route (found by the attribute, class or
  method), `membership` and `claim_voucher` never are;
- the AndroidManifest App Links filter carries exactly `NativeAppLinks::androidPathPatterns()` (Android compiles its list
  into the binary - a change needs a new release; iOS follows the server file);
- the path configuration names the right tab for each link and quick action.

## Shells

**iOS** (`IncomingLinks.swift`, `SceneController.swift`, `MySpeedPuzzling.entitlements`, Info.plist):
- Associated Domains `applinks:$(MSP_LINK_HOST)` + `webcredentials:$(MSP_LINK_HOST)`; `MSP_LINK_HOST` =
  `myspeedpuzzling.com` (`Config/*.xcconfig`), `sandbox.myspeedpuzzling.com` for a sandbox TestFlight build (`ios.yml`).
  `MSP_ASSOCIATED_DOMAINS_MODE = ?mode=developer` in `Config/Local.xcconfig` for a device test against another host.
- `scene(_:willConnectTo:)` (cold start), `scene(_:continue:)` (universal link), `windowScene(_:performActionFor:)`
  (quick action). The link's path + query go onto `Environment.baseURL` (a Debug build opens production links on the
  local site); `/native/*` is never opened from outside; no `tab` property → handed back to Safari.
- `openIncoming`: dismisses a modal, selects the tab, `start()`s a lazy tab that never loaded, then `route(url)`.
- Quick actions: static `UIApplicationShortcutItems` (types `com.myspeedpuzzling.app.shortcut.<name>`, SF Symbols),
  titles in `<lang>.lproj/InfoPlist.strings` (6 locales).

**Android** (`IncomingLinks.kt`, `AppShortcuts.kt`, `MainActivity.kt`, `AndroidManifest.xml`):
- App Links intent filter `android:autoVerify="true"`, `https://${linkHost}` + one `pathPattern` per link shape and
  `path="/login-link/check"`; `linkHost` = host of the release base URL (manifest placeholder, `BuildConfig.LINK_HOST`);
  a debug build claims production's host too (unverified, see below).
- `MainActivity` (exported, any app can send it a VIEW intent): `IncomingLinks.appUrl()` accepts only https on the link
  host, never `/native/*`; then only a URL with a `tab` property is routed (`selectTab` + `route`, posted after the
  tabs' fragments exist). Launch intent in `onCreate`, later ones in `onNewIntent`.
- Quick actions: dynamic shortcuts set at every start (`ShortcutManagerCompat`, labels follow the phone's language -
  `res/values*/shortcuts.xml`, 6 locales, short labels ≤ 10 characters), explicit intents to `MainActivity`.

## The e-mailed sign-in link in the app

`/login-link/check` is on the list: the GET only renders a page that POSTs the link itself (Safe Links proof,
`SignInLinkCheckController`), so a repeated GET (Hotwire iOS #274) burns nothing; the POST signs the app's WebView in and
lands on the usual "Set a fresh password?" page in the Profile tab (iOS simulator 2026-12-02, a fixture account).
Other tabs revalidate through the existing `native-auth-gate` (storage event / visibility). The six-digit code stays
the way to sign in when the link opens in the browser instead (no app installed, link not verified).

## Threat notes

| Threat | Note |
|---|---|
| A purchase page opened in the app (D5) | Not on the list; `NativeAppLinksTest` walks the router and fails for any `#[NotInNativeApp]` route, `membership`, `claim_voucher` or unlisted route that a link shape would match. The server's purchase guard (404 to app user agents) stays the backstop. |
| Another app sends `MainActivity` (exported) a crafted VIEW intent | Only https on the link host, never `/native/*`, and only URLs the path configuration gives a `tab`; the page itself is the same one the site serves. |
| **Login CSRF through the sign-in link** | Someone sends a player *their own* sign-in link; opened in the app it signs the app into the sender's account. The web has the same property (any sign-in link signs in whoever opens it); the app only makes an outside link able to drive its WebView. **For Jan:** acceptable as on the web, or the check page asks "Sign in as <name>?" before submitting when the WebView is already signed in / the link came from outside - not built. |

## Jan's console steps

- **Apple:** nothing by hand expected - the release build archives with automatic signing (`-allowProvisioningUpdates`),
  which enables Associated Domains on the App ID. If the archive fails with "Provisioning profile doesn't include the
  com.apple.developer.associated-domains entitlement": developer.apple.com → Identifiers → `com.myspeedpuzzling.app` →
  tick **Associated Domains** → Save, re-run the workflow.
- **Google:** after the first upload, Play Console → Test and release → App integrity → **App signing** → copy the
  **App signing key certificate SHA-256** and add it to `ANDROID_APP_CERT_SHA256` on production (comma after the
  upload key's) - every Play install is signed with that key; without it App Links stay unverified and the social
  sign-in falls back to the custom scheme.

## Verified so far / needs a device

- Server: `NativeAppLinksTest`, `NativeEndpointsTest`, `BundledPathConfigurationTest`.
- Android emulator: see STATUS.md "Stream: links".
- Needs a real device: universal links from Mail / Messages / WhatsApp (iOS verifies through Apple's CDN), App Links
  verification against production (`adb shell pm get-app-links com.myspeedpuzzling.app` → `verified`), the quick actions
  on a real launcher / home screen, iOS warm links (`scene(_:continue:)`), Back from a link opened into a never-opened
  tab, an own-domain link without a `tab` handed back to Safari.

## Changing the list

1. `NativeAppLinks::ROUTES` (route → tab). Keep it short; never a purchase or Turbo-less page.
2. Copy `NativeAppLinks::androidPathPatterns()` into the manifest filter (the test says what is missing).
3. Regenerate the bundled path configurations (`UPDATE_BUNDLED_PATH_CONFIGURATION=1`, BundledPathConfigurationTest).
4. Android needs a release for the change; iOS picks it up when Apple re-fetches the file.
