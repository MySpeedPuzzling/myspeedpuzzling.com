# Links that open the apps, and quick actions (V1-PLAN.md WP16)

Status: built on branch `mobile-links` (2026-12-02), review fixes the same day. Not device-verified yet (see "Verified so
far").
Related: [social-sign-in.md](social-sign-in.md) (the verified https callback uses the same association files),
[README.md](README.md) D5 (no purchase in the apps), D8.

## What it does

- **Links open the app** (iOS universal links, Android App Links) - a short allow-list only:
  a puzzle (`puzzle_detail`), a result (`puzzle_result_detail`), a player profile (`player_profile`, and the
  short `/@code` = `profile_link`, 302 to it - `docs/features/profile-link.md`; Android from 1.1.1) and the account
  e-mails' links: sign-in (`sign_in_link_check`), address confirmation (`verify_email`), password reset
  (`password_reset`) and account deletion (`confirm_account_deletion`, 2026-12-07) - see
  [E-mailed account links](#e-mailed-account-links-2026-12-06), and the Home tab itself (`/app/home` = `app_home_link`,
  one redirect to the Hub or a guest's welcome page - the App Store's in-app event "Puzzled 2026" links there,
  2026-12-19; Android from 1.3.0, iPhone every version through the server's AASA), and "Your registration" of an event
  (`my_registration`, linked by the registration e-mails; Android from 1.5.0, iPhone every version; the personal link of
  somebody without an account stays in the browser, its address is the secret), and a player's Results
  (`player_results`, tab Community like the profile) and a box with several puzzles (`puzzle_box`, tab Puzzles; both Android from
  1.5.0, iPhone every version), and the QR code of a stopwatch for several people (`/s/<32 hex>` = `stopwatch_join`, tab Add;
  Android from 1.6.0, iPhone every version; `docs/features/stopwatch.md` "The join address"). No code is shown to anybody
  until the stopwatch with a clock for each is out. Every other link keeps opening in the browser.
- **Quick actions** (long press on the app icon): Add time, Stopwatch, Scan, Search. The **quick-add widget** triggers
  the first three the same way (widget.md "Quick-add widget", 2026-12-15).
- Both open on the app's own site, in a tab the server names.

## Server side

| Piece | Where |
|---|---|
| Allow-list (route → tab) | `NativeAppLinks::ROUTES` (`src/Services/Native/NativeAppLinks.php`) |
| `/.well-known/apple-app-site-association` | `AppleAppSiteAssociationController`: `applinks` (the allow-list as `components`, every locale, Japanese paths both as text and percent-encoded) + `webcredentials` (the social sign-in's https callback). App id `XBVR8YE2W6.com.myspeedpuzzling.app` |
| `/.well-known/assetlinks.json` | `AndroidAssetLinksController`: `delegate_permission/common.handle_all_urls` for `com.myspeedpuzzling.app`, fingerprints from **`ANDROID_APP_CERT_SHA256`** (comma-separated; `.env` default = the upload key). 404 when none is valid |
| Quick action redirects | `NativeShortcutController`: `/native/shortcut/{add,stopwatch,scan,search}` → one 302 to the page in the player's language (Add time → add form, Stopwatch → `stopwatch`, Scan → `multiscan` (camera starts at once), Search → `puzzles`); signed out, the first three land on the Add tab's sign-in gate |
| Which tab | path configuration property **`tab`** (`NativePathConfiguration::tabRules()`): the link shapes and `/native/shortcut/*`. A URL without `tab` is not routed by the shells |

Both association files: GET/HEAD, 200 without redirects, `application/json`, public `max-age=3600`, no cookies. Open
in the sandbox gate (`SandboxGate::OPEN_PATHS`, `SandboxGateTest`) - Apple's CDN and Google's verifier send no cookie;
the same two paths must be open on lily's edge router (sandbox) and past the bot-blocker / CrowdSec (production).

**Each link is the exact shape of its route**: a path id is a 36-character UUID and nothing may follow it
(iOS `/en/puzzle/????????-????-????-????-????????????`, Android `pathPattern` `/en/puzzle/........-....-....-....-............`);
a token parameter is its exact length instead (`NativeAppLinks::TOKEN_PARAMETERS`: the reset and deletion tokens = 64
`?` / `.`, so `/password-reset/sent` and the request form `/password-reset` stay in the browser).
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
- the path configuration names the right tab for each link and quick action;
- every quick action opens as an ordinary page in its tab. The rule of the search screen (`/native/{_locale}/search`) also
  caught `/native/shortcut/search`, so "Search puzzles" opened in a full-screen window without the tab bar (found
  2026-12-16); where a route names its languages, the rule now matches only those
  (`NativePathConfiguration::exactPath()`). The apps load the rules at their start, so an installed app may need one
  more start after a deploy.

## Shells

**iOS** (`IncomingLinks.swift`, `SceneController.swift`, `MySpeedPuzzling.entitlements`, Info.plist):
- Associated Domains `applinks:$(MSP_LINK_HOST)` + `webcredentials:$(MSP_LINK_HOST)`; `MSP_LINK_HOST` =
  `myspeedpuzzling.com` (`Config/*.xcconfig`), `sandbox.myspeedpuzzling.com` for a sandbox TestFlight build (`ios.yml`).
  `MSP_ASSOCIATED_DOMAINS_MODE = ?mode=developer` in `Config/Local.xcconfig` for a device test against another host.
- `scene(_:willConnectTo:)` (cold start), `scene(_:continue:)` (universal link), `windowScene(_:performActionFor:)`
  (quick action). The link's path + query go onto `Environment.baseURL` (a Debug build opens production links on the
  local site); `/native/*` is never opened from outside; no `tab` property → handed back to Safari.
- `openIncoming`: dismisses a modal, selects the tab, `start()`s a lazy tab that never loaded, then `route(url)`.
- Quick actions: set by the app at every start in its chosen language (`QuickActions`, types `com.myspeedpuzzling.app.shortcut.<name>`, SF Symbols),
  titles in `<lang>.lproj/InfoPlist.strings` (6 locales).
- The quick-add widget: `com.myspeedpuzzling.app:/widget/shortcut/{add,stopwatch,scan}` → `WidgetLink.shortcutURL`
  (exact shape, its own three-name whitelist, then `IncomingLinks.shortcutURL`) → `openIncoming`, from
  `scene(_:willConnectTo:)` (cold) and `scene(_:openURLContexts:)` (warm) - the same calls as the community widget.
- The My puzzling widget: `com.myspeedpuzzling.app:/widget/stats/{month,year,sign-in}` → `WidgetLink.statsURL` (exact shape,
  three names) → `/native/widget/open?show=me&period=…` in the Me tab (widget.md "My puzzling on iOS").

**Android** (`IncomingLinks.kt`, `AppShortcuts.kt`, `MainActivity.kt`, `AndroidManifest.xml`):
- App Links intent filter `android:autoVerify="true"`, `https://${linkHost}` + one `pathPattern` per link shape,
  `path="/login-link/check"`, `path="/verify-email"` and the reset and deletion tokens' `pathPattern`s; `linkHost` = host of the release base URL (manifest placeholder, `BuildConfig.LINK_HOST`);
  a debug build claims production's host too (unverified, see below).
- `MainActivity` (exported, any app can send it a VIEW intent): `IncomingLinks.appUrl()` accepts only https on the link
  host, never `/native/*`; then only a URL with a `tab` property is routed (`selectTab`, then `route` once the tab's
  first real page has settled - `routeWhenTabSettled`, the tab's start redirect would otherwise replace it); another
  link on our host goes to the browser. Launch intent in `onCreate` (not when restored, not when relaunched from Recents
  - `FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY`), later ones in `onNewIntent`; a handled intent is replaced (`setIntent`).
- Quick actions: dynamic shortcuts set at every start (`ShortcutManagerCompat`, labels follow the phone's language -
  `res/values*/shortcuts.xml`, 6 locales, short labels ≤ 10 characters), explicit intents to `MainActivity`. "Start the
  stopwatch" goes through the pushes' non-exported alias instead and also starts it ([lock-screen.md](lock-screen.md)).
- The quick-add widget (`widget/QuickAddWidget.kt`) sends the very intent of a dynamic shortcut (`AppShortcuts.ACTION` +
  `EXTRA_NAME` = add / stopwatch / scan, `QuickAddActions.intent`), so `openIncoming` and `IncomingLinks.shortcutUrl`'s
  whitelist route it unchanged.

## The e-mailed sign-in link in the app

`/login-link/check` is on the list: the GET only renders a page that POSTs the link itself (Safe Links proof,
`SignInLinkCheckController`), so a repeated GET (Hotwire iOS #274) burns nothing; the POST signs the app's WebView in and
lands on the usual "Set a fresh password?" sheet (iOS simulator and Android emulator 2026-12-02, a fixture account).

**The page does not submit itself** (review S4 - links now drive the app's WebView from outside) when:
- the visitor is **signed in to another account** - web and apps: "You're signed in as X" + "Sign in as ja•••@… instead"
  / "Stay signed in as X". A link someone else sent never swaps a session silently (login CSRF). Cheap and safe on the
  web too, so the web has it as well; a visitor signed in to the same account still submits at once;
- **in the apps, the link was not asked for in this WebView**: "Sign in to the app?" + "Sign in as ja•••@…". "Asked for
  here" = this session holds the pending six-digit code of exactly the link's request (`SignInCodePending`, set when the
  link was requested). A link requested on a computer or in the phone's browser and opened in the app therefore takes
  one tap.

The account shown is the link's own row (looked up by the hash in `login_link_request`), so a link we never issued shows
nothing. Mail scanners are not affected (they never run in the app and send no session). The web's guest visitor keeps
today's self-submitting page. Tests: `SignInLinkGuardTest`.

**Where the link lands in the apps** (fix of the RC walk's known issue #1, 2026-12-03, stream `signin-link-fix`): the
sign-in sheet books `/native/after-sign-in` with every request - the path that closes the sheet and reloads the tab under
it (`/refresh_historical_location`). The 6-digit code is typed in the sheet and keeps that path. The link never runs in
the sheet: it opens as a page of its own (a pushed page in the Me tab (`profile`), from the mail app through a universal link /
App Link). Before the fix an account with a password (no "Set a fresh password?" step) got `/native/after-sign-in` as
the link's landing:
- **Android** proposed `/native/after-sign-in` as a new screen; its Turbo visit followed the redirect to the refresh,
  and Hotwire Android's refresh outside a modal reloads the screen in front - whose own URL was `/native/after-sign-in`.
  Each reload (a cold boot) answered "refresh" again: ~20 requests a second until the app was killed.
- **iOS** ran the page's self-submit as a WebView navigation in the middle of the Turbo visit that brought the page (the
  sheet closing and the link being routed are two visits there); most likely Turbo reported the cut-off visit as status
  0, which the shell shows as "No connection" - over the page the POST had loaded (inferred: status 0 = "offline", no
  visit-error beacon; the Android chain is logged).

Now (server only - the TestFlight / Play builds out there are fixed by the deploy, no shell change):
- `LoginLinkSuccessHandler` - the link (not the code, `afterSignInCode()`) never lands on a sheet-only path
  (`/native/after-sign-in`, `*_historical_location`; `NativeHistoricalLocationController::isNativeOnlyPath()`), it goes
  to the profile; a normal booked page stays the target. **Android since 2026-12-07**: to `/native/signed-in` instead,
  the Me tab's start with `replace_root` in Android's path configuration - the profile was pushed over the link's page
  and the guest gate (Known issue #8, native-chrome.md "Open RC issues #8, #9, #11"). Web and apps alike: a link asked for in the app's sheet and
  opened in the phone's browser now lands on the profile there too (before: the home page, through two redirects).
- In the **iOS** app the link page submits through **Turbo** (`data-turbo="true"`, `data-turbo-action="replace"`,
  `requestSubmit()` 0.8 s after `turbo:load`, only while the page is still shown - the second of the two visits sends;
  a plain submit after 6 s if Turbo never comes). The landing is then an ordinary visit the shell routes itself: it
  replaces the link page. Not for an Auth0-legacy account (`turbo_submit` in `SignInLinkCheckController`): through
  Turbo its "Set a fresh password?" sheet was lost, so it keeps the plain POST it always had. **Android** and the web keep the plain self-submitting POST: Hotwire Android turns the POST's
  redirect into a visit by itself (`shouldOverrideUrlLoading`), and the Turbo variant left a blank screen there. Either
  way the profile reports `auth-state` and every other tab starts over signed in (older shells: `msp-native-auth`).
- `/native/after-sign-in` is loop-proof: it hops to the refresh only at the end of a Turbo form submission (Turbo asks a
  form POST for `text/vnd.turbo-stream.html` and keeps the header through the redirects - the sheet's password, code,
  social and sign-up forms). Loaded any other way (a WebView navigation, a reload, a Turbo visit) it redirects to the
  Me tab's start `/native/tab/profile` (profile, or the gate for a guest), which never leads back.

Walked on the iOS simulator and the Android emulator against a local server: link asked for in the sheet (sent at
once), link from outside ("Sign in to the app?" + tap), a legacy account (still the "Set a fresh password?" sheet),
password and code in the sheet (unchanged) - table in STATUS.md "Stream: signin-link-fix". Still for a real phone: the link from the Mail / Gmail app through the
verified association. Tests: `SignInLinkInTheAppsTest`, `NativeEndpointsTest::testAfterSignInLoadedAsAPageNeverLoops`.

## Threat notes

| Threat | Note |
|---|---|
| A purchase page opened in the app (D5) | Not on the list; `NativeAppLinksTest` walks the router and fails for any `#[NotInNativeApp]` route, `membership`, `claim_voucher` or unlisted route that a link shape would match. The server's purchase guard (404 to app user agents) stays the backstop. |
| Another app sends `MainActivity` (exported) a crafted VIEW intent | Only https on the link host, never `/native/*`, and only URLs the path configuration gives a `tab`; any other link on our host goes to the browser. The page itself is the same one the site serves. |
| Login CSRF through the sign-in link | The guard above: no silent session swap, no self-submit in the apps for a link this WebView did not ask for. |
| A relaunch from Recents re-opens an old link | Android ignores a launch intent with `FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY` and replaces a used intent (`setIntent`). |
| A Debug build's link secrets on another host | A Debug build opens production's links on its own base URL - but never a link that is a secret (both shells refuse `/login-link/*`, `/verify-email`, `/password-reset/*`, `/delete-account/*` when the link host is not the base host - `IncomingLinks.carriesSecret`). For a local test build of these links set the link host = base host (`-Pmsp.linkHost=localhost`, `MSP_LINK_HOST`). |
| A reset or confirmation link someone else sent, opened in an app signed in to another account | Confirmation: confirms the link's own account, signs nobody in or out (`EmailedAccountLinksTest`). Reset: the form names its account, and signed in to another account the page asks first ("You're signed in as X" - Continue / Stay; Continue = a CSRF-protected POST recorded in the session for this token and account, never a link flag; Stay keeps the session and the link unused) - web and apps (`PasswordResetAccountSwitchTest`, auth-ux-redesign.md §4.6). |
| A deletion link of another account, opened in an app signed in to another account | The link only ever deletes its own account; the page names it and asks first (Continue / Delete nothing; Continue = a CSRF-protected POST recorded in the session for this token and account; the deletion POST without it goes back to the question) - web and apps (`AccountDeletionOtherAccountTest`). |

## Jan's console steps

- **Apple:** nothing by hand expected - the release build archives with automatic signing (`-allowProvisioningUpdates`),
  which enables Associated Domains on the App ID. If the archive fails with "Provisioning profile doesn't include the
  com.apple.developer.associated-domains entitlement": developer.apple.com → Identifiers → `com.myspeedpuzzling.app` →
  tick **Associated Domains** → Save, re-run the workflow.
- **lily (Jan):** let `/.well-known/apple-app-site-association` and `/.well-known/assetlinks.json` through the sandbox's
  edge router list (it mirrors `SandboxGate`) and past the bot-blocker / CrowdSec on production, like
  `/.well-known/microsoft-identity-association.json` (setup-microsoft.md). Check after the deploy:
  `https://app-site-association.cdn-apple.com/a/v1/myspeedpuzzling.com` (and the sandbox host) and Google's
  `https://digitalassetlinks.googleapis.com/v1/statements:list?source.web.site=https://myspeedpuzzling.com&relation=delegate_permission/common.handle_all_urls`.
- **Google:** after the first upload, Play Console → Test and release → App integrity → **App signing** → copy the
  **App signing key certificate SHA-256** and add it to `ANDROID_APP_CERT_SHA256` on production (comma after the
  upload key's) - every Play install is signed with that key; without it App Links stay unverified and the social
  sign-in falls back to the custom scheme.

## Verified so far / needs a device

- Server: `NativeAppLinksTest`, `NativeShortcutTest`, `NativeEndpointsTest`, `BundledPathConfigurationTest`,
  `SignInLinkGuardTest`, `SandboxGateTest`. iOS: `MySpeedPuzzlingTests` (unit). Android: `IncomingLinksTest`,
  `SocialSignInUrlsTest`.
- Android emulator: see STATUS.md "Stream: links".
- Polish stream (2026-12-02, [polish.md](polish.md)): a link into the tab already in front left a blank page on Android
  (fixed); links cold and warm, the same link twice, Back from a never-opened tab, quick actions and the sign-in link
  guard walked on the iOS simulator (through a temporary hook) and the Android emulator.
- Needs a real device: universal links from Mail / Messages / WhatsApp (iOS verifies through Apple's CDN), App Links
  verification against production (`adb shell pm get-app-links com.myspeedpuzzling.app` → `verified`), the quick actions
  on a real launcher / home screen, iOS warm links (`scene(_:continue:)`), Back from a link opened into a never-opened
  tab, an own-domain link without a `tab` handed back to Safari.

## E-mailed account links (2026-12-06)

Jan, TestFlight 1191 (production build, `MSP_LINK_HOST = myspeedpuzzling.com`), iOS Mail: the "confirm your e-mail" link
opened Safari. **Cause**: the link `https://myspeedpuzzling.com/verify-email?token=…` was not in the association - the
live `/.well-known/apple-app-site-association` and Apple's CDN copy (`app-site-association.cdn-apple.com/a/v1/myspeedpuzzling.com`,
checked once each on 2026-12-06) listed 22 components: puzzle, result, player profile and `/login-link/check` only. The
password reset link (`/password-reset/{64 hex}`) had the same gap. Not the cause: the URL itself (absolute, the site's
host, no locale prefix - `UrlGeneratorInterface::ABSOLUTE_URL`, the token in the query) and click tracking (the
`transactional` SES configuration set has no open/click tracking - mass-mailing/README.md "2026-10-14"; not re-checked
against AWS this time, the CLI session had expired). The sign-in link was already listed.

Now `verify_email` and `password_reset` are on `NativeAppLinks::ROUTES` (tab `profile` = Me), so they are in the AASA,
the Android filter and the path configuration's `tab` rule. `EmailedAccountLinksTest` takes each link from the mail as
sent (sign-in, confirmation, reset) and checks that its host is the site and its path is in the AASA, the Android
filter and a `tab` rule - a changed URL fails there, not on a phone.

In the app:
- **Confirmation** opens as a page in the Me tab: the GET confirms (idempotent, `StateChangingGetRoutesTest`) and shows
  "Email address confirmed" with a link to the profile, whether the app is signed out, signed in to the same account or
  to another one (the link's account is confirmed; nobody is signed in or out). The unverified banner on pages already
  open in other tabs goes at their next load. The page keeps the signed-in player's saved language
  (`UserLocaleListener::KEEPS_PLAYER_LOCALE` - it negotiates its own from the phone).
- **Password reset** opens as the sign-in funnel's sheet (`NativePathConfiguration::MODAL_ROUTES`) over the Me tab;
  the form names the account, and an app signed in to another account is asked first (Continue / Stay, as the sign-in
  link does); saving signs the app's WebView in and lands on the profile (the 303 to `my_profile` leaves the sheet), the profile
  reports `auth-state` and the other tabs start over signed in. Before, the reset happened in Safari and signed in
  Safari only.
- **When it reaches the phones**: iOS needs no new build - the app routes by the server's path configuration, and iOS
  reads the AASA through Apple's CDN, which refreshes it on its own schedule (Apple caches it; an installed app picks up
  a change at its next install/update or when the system re-fetches - a new TestFlight build is the quickest way). A
  cold start right after the deploy may still use the cached path configuration of the previous run for its first link
  (no `tab` → handed back to Safari once); the app downloads the new one at every launch. Android compiles its filter
  into the binary: the next build.

### Account deletion link (2026-12-07, App Store 5.1.1(v))

The deletion starts in the app (Me → Settings → Delete account) and was confirmed by the e-mailed link - which
opened the browser, so the player left the app to finish. Now `confirm_account_deletion` (`/delete-account/{64 hex}`)
is on `NativeAppLinks::ROUTES` (tab Me): AASA, Android filter, `tab` rule, `IncomingLinks.carriesSecret` in both shells
(a Debug build never forwards it to another host). In the app:
- the link opens the last-chance page as a pushed page in the Me tab; the GET deletes nothing (a repeated GET -
  Hotwire iOS #274 - is harmless). **In the apps the deletion form goes through Turbo** (`data-turbo-action="replace"`;
  the web keeps its plain `data-turbo="false"` form): the walk of 2026-12-07 showed that a plain WebView POST answered
  with a page (the unticked re-render, a dead link) loads it without Hotwire's bridge - Android logged `turboNative is
  not defined` and the tab's next link never loaded. So every answer to the POST is a redirect or a 422 (the unticked
  re-render, an expired / used link, a failure), and the goodbye page replaces the last-chance page (Back never
  returns to a used link). Continue (the other-account question) was a Turbo form already (303 to the link);
- after deleting **the account the app is signed in to** (a sign-out reported by the Me tab): on **iOS** the goodbye
  page stays in front, the other tabs start over, Back shows the Me tab's sign-in gate (`TabStartOver.tabsToStartOver`);
  on **Android** a sign-out reported by another tab than Home lands at Home (`TabStartOver.plan`, `landAtHome`) - the
  welcome page is in front within 2 s, the goodbye page is hardly seen. So that welcome page says "Your account has
  been deleted" (Jan 2026-12-07, "the recommended way" - the shell contract unchanged): the deletion's redirect sets
  `AccountDeletedNoticeCookie` (a 2-minute flag, nothing about the account, `Path=/native/`, apps only) and
  `native_welcome` shows the notice, re-setting it as `shown` for 10 s (no state change on GET - a repeated request of
  the landing still says it); a signed-in tab start clears it (`docs/features/account-deletion.md` "In the apps",
  `AccountDeletedNoticeTest`). Server side only: every build with `auth-state` (all current internal builds) gets it
  with no new binary - a shell without it never lands on the guest Home by itself;
- after deleting **another account**: "The account A has been deleted. You're still signed in as B." + Back to my
  profile (`AccountDeletedController`, a one-time session marker); Back shows B's You page;
- **signed in to another account** than the link's, the page asks first ("This link deletes another account" -
  Continue / Delete nothing), web and apps; only the recorded Continue lets the deletion POST through
  (`docs/features/account-deletion.md` "In the apps, and a link of another account", `AccountDeletionOtherAccountTest`);
- signed out or signed in to the link's own account: as on the web (the own account is signed out before the delete).

Rollout: iOS needs no build (AASA from the server through Apple's CDN, routing from the path configuration); Android
compiles the filter - the next build.

**Walked 2026-12-07** against a local server (dev, throwaway database), iOS 26.1 simulator (XCUITest, the link handed
to the app as at a cold start by a scratch-only hook - the same `IncomingLinks.appURL` + `openIncoming` path) and the
Android emulator (`am start` with the link, `-Pmsp.linkHost=localhost`): the question in the Me tab, Continue, the
last-chance page with "You stay signed in as B", the unticked submit (422, "Please tick the box"), the deletion of the
other account and its goodbye page, Back; the own account's link, deletion, goodbye page, signed out, Back. Before the
Turbo change Android stuck after the plain POST (above). Real phone only: the link from Mail / Gmail into the app
through the verified association.

## Changing the list

1. `NativeAppLinks::ROUTES` (route → tab). Keep it short; never a purchase or Turbo-less page.
2. Copy `NativeAppLinks::androidPathPatterns()` into the manifest filter (the test says what is missing).
3. Regenerate the bundled path configurations (`UPDATE_BUNDLED_PATH_CONFIGURATION=1`, BundledPathConfigurationTest).
4. Android needs a release for the change; iOS picks it up when Apple re-fetches the file.
