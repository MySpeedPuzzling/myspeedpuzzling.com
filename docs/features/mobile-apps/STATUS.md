# Mobile apps - status

The record of progress. Decisions and phases: [README.md](README.md).

## Road to launch (reconciled 2026-12-07 - read this first)

**Both apps are out.** iOS: App Store 2026-12-14 (1.0, build 1340, 174 countries; Jan, the same evening: waiting for a joint launch
would cost players). **Android: Google Play 2026-12-17** (1.2.0, build 1577, Santa hat icon, 177 countries + rest of world;
[production-access.md](store/production-access.md)). Done with it: website links for iPhones (`APP_PUBLIC_SINCE_IOS`), Apple's Production test notification,
Streamlined Purchasing off, `store:reconcile` for both stores, the Google Play store page uploaded.
**1.5.0 is live in both stores since 2027-01-01** (Google Play build 2310 on 2026-12-31 at about 11:00, App Store build 1936 on 2027-01-01 at 00:04, Prague
time), with the normal icon again, the phones' own lists behind ⋯ and purple in the dark look. A repair of 1.5.0 would start from `ada599a6b5`. Before that:
**1.4.0 is live in both stores since 2026-12-29** (App Store build 1842 at 06:45, Google Play build 2158 at about 07:29 Prague time), with the dark look and
the menu under the page, both on for everybody since about 07:00 that day; every version since is in [CHANGELOG.md](CHANGELOG.md). Before that:
**1.2.1 is in review in both stores since 2026-12-18 ~00:17 Prague** (iOS build 1493 - the iPhone skipped 1.2.0, Jan 2026-12-17; Android build 1595 in production + closed test; both with the Santa hat; each released automatically once approved, not necessarily on the same day - Jan). **1.1.0 is live since 2026-12-16** (build 1386, with the fixes of the evening before; 1.0.1 never went out), **1.1.1 was approved and released the same evening** (build 1425: fixes, Me always opens the menu, the Santa hat icon; with it the 8 discount products 5/10/15/20 %, approved too, sold to voucher holders in the iOS app since the same evening (`STORE_BILLING_DISCOUNTS_IOS`), in the Android app since 2026-12-17) - the widgets Quick add and My puzzling, the clearer tab bar, the name "MySpeedPuzzling Puzzle Tracker" in every language but Japanese and the store's rating window
([review-prompt.md](review-prompt.md)).

Target: **both stores live Tue 2027-01-12**. Jan's rule (2026-12-02): testers are invited only **after Jan's own
review round**, which comes when **all implementation is finished**; that round is **visual feedback only, no new
features**. The store screenshots are captured **after** the visual fixes (they must show the final UI).

**Jan's two milestones (2026-12-02)**
- **M1 - send the tester e-mails**: when Google approves the closed test (submitted 2026-12-02 19:07; release 1.0.0 (2),
  39 testers + Jan). Claude says "READY"; Jan approves the 39 Mailordomo drafts (tag `android-closed-test-2026-12`).
  The 14-day clock starts when testers opt in.
- **M2 - Jan starts giving feedback**: when Claude says "RC READY FOR FEEDBACK" (target Dec 6): every PR merged
  (purchases included), the polish stream's fixes in, fresh builds on both phones (TestFlight + the closed-test update),
  Claude's own walk done, and a **known-issues list** published here so Jan does not report what is already being fixed.
  Before M2, Jan's findings are not needed (but welcome if something is completely broken).

**1. Finish implementation (Claude, now → ~Dec 5)** - reconciled 2026-12-03 (rc-walk stream)
- [x] Merged + deployed: shells #520, links/verified callback/quick actions #525, native chrome #522, push #521, widget #523, no trial wait #526
- [x] Purchases #524 merged 2026-12-02 (selling switched off: `STORE_BILLING_ENABLED_IOS/_ANDROID=0` on production); App Store purchase intents + runbook as configured #535; polish #530 + top bar v5 #533 merged 2026-12-03
- [x] Review demo accounts #527 merged → the 4 accounts created on production (credentials: Jan's `~/Documents/myspeedpuzzling/review-accounts.md`)
- [x] CI caching/reliability #528, store-listing runbook + metadata upload workflow #529 (squash-pushed as 9e34106f0), CI docs #534 merged
- [x] Production secrets in Infisical (prod + sandbox): `APNS_PRIVATE_KEY`, `FCM_SERVICE_ACCOUNT_JSON` and the store billing ones (billing-runbook.md)
- [ ] lily: sandbox `.well-known` passthrough (not confirmed in the 2026-12-03 reconcile)
- [x] lily: `/webhooks/` router without the bot-blocker, `myspeedpuzzling:store:reconcile` cron (both stores since 2026-12-14) - it was paused until the App Store release (Apple's production API refuses the key before the app is live)
- [x] Store consoles configured on both stores: Play subscription `membership` (monthly/yearly, trial offer, prices incl. £5/£50) + RTDN Pub/Sub (project `myspeedpuzzling-a161d`); App Store Connect subscription group + products + intro offer + Server Notifications V2 URLs (billing-runbook.md "As configured")
- [x] Fresh builds with everything: TestFlight (run 47012322325) + Play internal (run 47012326722)
- [x] `LEGAL_TEXTS_V2=1` live on production (legal V2, review fixes #536)
- [x] Claude's simulator/emulator walk (V1-PLAN §6, 2026-12-03) - findings in "Known issues (RC)" below, coverage in "Stream: rc-walk"
- [x] **Fix the e-mailed sign-in link in the apps** (Known issues #1, high) - #542, 2026-12-03
- [x] **Purchase test on both phones** passed 2026-12-03 (Android test + real charge with refund, iOS TestFlight) - billing-runbook.md; selling on/off per platform: `STORE_BILLING_ENABLED_IOS` / `_ANDROID`
- [ ] **Device-only checks** (a simulator/emulator cannot do them; the iOS Add-tab re-tap was walked by the polish stream): push permission card + a real push on both phones, widget on the home screen + its tap, links opening the app through Apple's / Google's association (Associated Domains, App Links), the social sign-in https callback round trip → then `NATIVE_AUTH_HTTPS_CALLBACK_*` on, a purchase intent started from the App Store page
- [ ] **Account deletion confirmed inside the app** (5.1.1(v) hardening, 2026-12-07, branch `deletion-in-app`): the
  e-mailed deletion link opens the app (AASA from the server; the Android filter needs the next build), a link of
  another account asks first - account-deletion.md "In the apps, and a link of another account". Device check: tap the
  link in Mail / Gmail, delete a throwaway account in the app, see the goodbye page and the other tabs signed out
- [x] App Store: **Streamlined Purchasing OFF** once 1.0 is approved (billing-runbook.md Apple step 12)
- [x] App Store: re-run Apple's **Production test notification** after the release (it answered 401 before the app was live) and lift the reconcile pause

**2. Jan's review round** - **done 2026-12-04 → 12-07** (feedback F1-F26 in many rounds, all merged and live;
builds iOS 1204 / Android 1221, Jan 2026-12-07: "so far I love it"). Still open from it: the 4th tab (Jan considers a
new "Challenges" section, usage data delivered) and the desktop stopwatch button order. Last fixes merged and live
2026-12-07 (#641 Times boards class B, #642 App Store readiness, #643 known issues #8 / #9 / #11, #644 account
deletion in the apps, #648 chat reports e-mailed) - all in **builds iOS 1220 (TestFlight) / Android 1240 (internal)**.
The iOS recap after Save did not reproduce; it stays in docs/TODO.md.
- [ ] **Link menu** (Jan 2026-12-07 "tap and hold on links", branch `link-long-press`, draft PR, not merged): a long
  press on a link to a page opens the shell's own menu - Open, Copy link, Share (iOS context menu, Android bottom
  sheet) - native-chrome.md "Link menu". **Needs new builds of both apps** (bridge component `link-menu`, iOS
  `allowsLinkPreview` on); installed builds without it are unchanged. Walked on the iOS 26.1 simulator and the Android
  16 emulator; to check on a phone: the haptics, and Android 12- (the "Link copied" toast). Merged as #668; a puzzle
  row of `/puzzle` adds its Add solving / Stopwatch to the menu (`data-native-link-menu-actions`, 2026-12-08) -
  native-chrome.md "A link's own actions".

**3. Final store assets** - **after Jan's final Android feedback**: final screenshots from production in the release
build (frame 1 = Evening in Pisa chart; consent: Simona, Wiktor, Tereza, Riina, **Puzzl__inge (given 2026-12-07)** -
all in), 6 locales, replace the 2 interim screenshots in Play; App Store listing + App Privacy answers (Apple "Other
Data" to confirm for the year of birth - privacy-answers.md); refresh numbers.

**4. Testers** - Android: Play **closed test live since 2026-12-02** (39 testers + Jan; Google requires 12+ opted-in
testers for **14 days** before production access). iOS: TestFlight external testers optional (Beta App Review).

**5. Store submissions** - **iOS: submit as soon as the store assets are done, ideally before Christmas** (Jan
2026-12-07; was ~Jan 4-5). App Store readiness audit 2026-12-07 (PR #642): README "Pre-submission checklist" with the
submission-day order - its plist / privacy-manifest fixes need a new iOS build from main. Demo accounts:
`app-review-expired@…` in Sign-In Information (the paywall and the purchase test), `app-review@…` (member) with its
password typed at the end of the Notes. Play: production access granted 2026-12-17, first public release out the same evening.
Play account: the merchant payment method is verified (2026-12-07, see below). Launch Tue 2027-01-12 (or earlier if
both stores are approved).

**Not in 1.0** (docs/TODO.md): "Rate this app" prompt, Xcode Cloud, Insights frames (Insights not public), Simona's
App Store Connect invite loop (retry with a fresh invite later).

## Known issues (RC)

**Release candidate for Jan's UI+UX round (refreshed 2026-12-05 morning, his feedback round F1-F8):** iOS TestFlight
**1.0.0 (1176)**, Android internal testing **1.0.0 (1183)** (both main 89bad4210, adding to 1171/1172 below: sign-in state right in every tab incl. the one in front #595, Android tab preload #593, the "You" page #586 (server)). iOS 1.0.0 (1171), Android 1.0.0 (1172) (main 267f6ea21: top bar keeps its buttons on push/Back,
no grey band, sheets one white surface #585 (iOS); loading state with the A-sweep logo after 0.4 s + fade-in #584;
server-side and live in every build: no smooth scroll #584, search backdrop #583, push titles #582, page cache stage A
#591, add form 1.2 MB -> 129 KB #589/#592, Most solved #590, timing beacon #588). Before it iOS 1.0.0 (1159), Android
1.0.0 (1167) (main f6b0bd15c: white launch screen #571, blocked screen #574, ☰ Variant 1 #575, picker order #573,
portrait #570), then iOS 1.0.0 (1145), Android 1.0.0 (1152) (main 05518e6c4, the night's work), then iOS 1.0.0 (1135), Android 1.0.0 (1146). First RC 2026-12-03: iOS 1.0.0 (1120), Android 1.0.0 (1130). Purchase test passed on production the same day (Android test +
real charge with refund, iOS TestFlight) - `billing-runbook.md`.

Already known - no need to report them in the review round. Severity: **high** = blocks launch, **medium** = should be
fixed for 1.0, **low** = cosmetic or rare. Simulator/emulator walk 2026-12-03 (rc-walk stream).

| # | Issue | Platform | Severity | Status / owner |
|---|---|---|---|---|
| 1 | **E-mailed sign-in link** (an account that has a password, so no "Set a fresh password?" step): signed in, but the Profile tab never settled - Android looped `/native/after-sign-in` → `/refresh_historical_location` (the refresh reloaded a screen whose own URL was that path, ~20 requests a second), iOS ended on "No connection" (the page's self-submit cut into the Turbo visit that brought it). Fixed server-side: the link lands on the profile (the code in the sheet keeps the sheet-closing path), submits through Turbo in the apps, and `/native/after-sign-in` refreshes only at the end of a Turbo form submission - links-and-quick-actions.md "Where the link lands in the apps". Walked on both simulators; check once on a phone after the deploy | both | **high** | fixed in #542 (merged + deployed 2026-12-03, server-side - works in every build) |
| 2 | Landscape: the keyboard covers the e-mail field of the sign-in sheet | Android | medium | fixed in #540 (merged 2026-12-03; in the next build), real-phone keyboards open (keyboard.md); moot since portrait only (Jan 2026-12-04) - only large screens (sw600dp) still turn |
| 3 | Scanner: after "Don't allow" for the camera the Barcode reader sheet stays empty - no message how to allow it (V1-PLAN §6.6; `barcode_scanner_controller.js` only stops on the error, so the web and iOS likely too) | Android (seen) | medium | fixed in #545 (rc-fixes): message + Open settings (`app-settings`) + Try again + type instead; verified Android (add form, multiscan, search), iOS with a forced refusal - the real prompt needs an iPhone |
| 4 | System Back on a tab root closes the app even while a web overlay is open (the search bar, the Barcode reader) - it should close the overlay first | Android | medium | fixed in #545 (rc-fixes): bridge component `overlay`, predictive back kept; verified on the emulator (search, scanner, dropdown, tab switch) |
| 5 | A larger text size (iOS Dynamic Type, accessibility sizes) enlarges only the native bars, not the page text; Android follows the system font scale | iOS | medium | fixed in #545 (rc-fixes): text follows Dynamic Type up to 200 % (`PageTextSize`); verified simulator XXXL + AX5 |
| 6 | After sign-out the other tabs start over on the guest page but with one extra Back (Back shows the same guest page) | iOS | low | not reproduced in #545 (iOS 26.1 simulator, local) - check on a phone (the walk saw it on iOS 27.2) |
| 7 | A page opened from the menu sheet (e.g. Stopwatch) replaces the tab's page with neither Back nor the logo; Android pushes it with Back | iOS | low | fixed in #545 (rc-fixes): redirect waits for the push (`RedirectAfterTransition`); verified simulator |
| 8 | After signing in from the Profile tab's gate, the own profile shows Back (stacked on the gate) until the tab is re-tapped (seen once; iOS lands on the root) | Android | low | fixed for accounts with their own password in `apps-open-issues` (2026-12-07, server only - every build): only the **e-mailed link** did it (a password in the sheet landed on the root in every walk) - Android's plain POST pushed the profile over the link page and the gate; the Android link now lands on `/native/signed-in` (`replace_root`) = the Me tab's root. Left (docs/TODO.md): an Auth0-legacy account's link ("Set a fresh password?" sheet, then `my_profile`) and a password reset saved over the gate still push the profile - not walked / both platforms - native-chrome.md "Open RC issues #8, #9, #11" |
| 9 | After the connection returns, every tab that showed "No connection" stays there until its own "Try again" (no retry on reconnect or tab switch) | Android (iOS needs a phone) | low | fixed in `apps-open-issues` (2026-12-07, **new builds of both apps**): the page in front tries again once online, a tab's page when shown / the app back in front ("No connection" and "too slow" only, once per occasion); Android shows a tap made offline as "No connection" too. Walked emulator + simulator; the iOS reconnect itself needs a phone |
| 10 | Guest quick actions Stopwatch / Scan land on the Add tab's gate "Add your puzzle times"; on iOS Add / Stopwatch stack a second gate (Back) | both | low | wording fixed in #545 (`?for=stopwatch|scan`, then the page after sign-in); the iOS second gate (Back) stays open |
| 11 | "Browse puzzles without an account" on the guest Home opens the puzzle list inside the Home tab, not the Puzzles tab | iOS (seen) | low | fixed in `apps-open-issues` (2026-12-07, **new builds of both apps**; Android had it too): bridge component `tab-links` - a link to another tab's start URL switches to that tab; older builds keep the push |
| 12 | The stopwatch wraps 4-digit hours onto two lines (a stopwatch left running for 42+ days) | both | low | fixed in #545 (rc-fixes), also the digits at the largest text size (both); verified simulator + emulator |
| 13 | Landscape: top bar + labelled tab bar leave about 40 % of the height for the page | Android | low | moot since portrait only (Jan 2026-12-04, native-chrome.md "Portrait only") |
| 14 | Hotwire Native iOS 1.3.1 (#274) re-requests a tapped link up to 3 times on a fast redirect | iOS | low | mitigated: no state change on GET (`StateChangingGetRoutesTest`); upstream fix pending |
| 15 | Crash "setGraph() before getGraph()" when a visit reaches a navigator without a graph (Hotwire Native Android `Navigator.route` without `isReady()`) - first found with a density change, then seen by Play vitals on 2 Samsung phones (2026-12-08/09, #707); cause reproduced: hidden tabs restored after Android ended the app in the background have pages but no graph | Android | **high** | guarded in our shell: `RouteWhenReady` drops such a visit before Hotwire builds the rule (keyboard.md §2); upstream report hotwired/hotwire-native-android#230; in builds 1327+ (closed test 2026-12-09), #707 closed 2026-12-10 |
| 16 | Small: the puzzle list's ☰ action button has no accessible name; the 200 % font cuts the "From" filter placeholder; the welcome page counts mix "12779+" and "618 995+"; the Search quick action does not focus the search field | both | low | #545: ☰ named "Actions"; the counts follow the site's number rule (not a bug); "From" at 200 % and the Search focus stay open (rc-fixes.md) |
| 17 | The scanner's camera picture played in iOS's full-screen player (no sheet, no hint) - WKWebView needs `allowsInlineMediaPlayback` | iOS | medium | fixed (#541 legal-code added the line, #545 found it independently); verified on the simulator: the picture sits in the sheet |
| 18 | After signing out, the Profile tab (and Add) still showed the previous account's pages - only after Android had recreated the app (ended in the background and opened again, or a font size / language change): the restored tabs were skipped by the tab reset. Seen on Jan's phone (1.0.0 (1123)), reproduced on the emulator with `am kill` | Android | **high** | fixed in #553 (merged 2026-12-03, `TabStartOver`) - in the RC Android build; iOS not affected (no state restoration; sign-out walked on the simulator) |
| 19 | A new chat message (or notification) showed no unread mark in the top bar: the filled icon / `bell.badge` was tinted like the rest, and an open page never updated (Jan, iPhone, 1.0.0 (1120)) | both | medium | topbar-badges stream (draft PR): count badges on Messages and Notifications, live by Mercure + on foreground; needs a new build of both apps (`nav-badges`) - native-chrome.md "Top bar" |
| - | Bottom tab bar redesign | both | - | done: proposal C (Jan's pick), #546 + #547 (even icon-to-label gap) |

Not issues: empty bands / half-drawn lists on the shared emulator (software GL, polish.md); a non-app link (e.g.
Membership) opening in the browser is by design.

## Jan's to-dos (long lead time first)

- [x] **Crash reporting (#708, 2026-12-09)** - done by Claude in Jan's signed-in Chrome 2026-12-09: Sentry "Prevent
      Storing of IP Addresses" on in both projects `android` / `ios`; App Store Connect App Privacy published with Crash
      Data (C11, 15 types); Play Data safety "Crash logs" (C12) sent for review after the 1.0.0 (1327) review cleared.
      Shipped: Android #711 (build 1338, closed test), iOS #712 + #720 (TestFlight build 1306, 2026-12-10)

- [x] Google Play Console personal developer account created 2026-12-02 (developer name "Jan Mikes" - "Jan Mikeš" was taken)
- [x] Play: identity verification, trader status, Android device check (the closed test was approved 2026-12-02)
- [x] **Play: merchant payment method verified** 2026-12-07 (Jan entered the test deposit; the "removed on 2027-01-01"
      banner is gone from the Play Console home)
- [x] **Play: 15% service fee tier** registered 2026-12-07 (account group "Jan Mikes" = this account only, no
      associated accounts declared; Terms of Service for 15% Service Fee Tier accepted on Jan's OK) - 15% on the first
      US$1M of earnings a year
- [x] Recruit Android testers: 39 in the closed test (2026-12-02)
- [x] EU trader disclosure: Apple trader since 2025-12; Google Play trader declared with the account
- [x] Xcode set up; app id `com.myspeedpuzzling.app`; Apple Individual account (team `XBVR8YE2W6`), agreements,
      App Store Connect app record "MySpeedPuzzling"
- [x] App Store Connect API access + team key "GitHub Actions" (Admin) - CI signs and uploads to TestFlight with it
      (releasing.md); Play uploads from CI work too (android.yml)
- [x] Apple: "Other Data" in App Privacy covers the year of birth - confirmed by Jan 2026-12-07 (privacy-answers.md)

## Phase 0 - prep

- [x] Research A (prototype audit), B (shell approach), C (store policy + payments), V (verification) - 2026-12-01
- [x] Decisions D1-D10 - 2026-12-01
- [ ] JDK 21 + Android command-line tools + emulator
- [x] Remove the prototype, web side (D2) - 2026-12-01: `src/Services/Billing/*`, the two purchase-verification
  controllers (`POST /api/ios/verify-receipt`, `/api/android/verify-purchase`), `native_billing_controller.js`, the
  store branches of the membership page + plan picker, their 7 translation keys and the "subscribed in the app" FAQ item,
  `docs/MOBILE_APP_IMPLEMENTATION.md`, the unused `_native.scss` helpers and the `platform` Twig global.
  **`membership.platform` stays** (D2, payments phase) - no migration.

## Phase 1 - walking skeleton

- [x] Server endpoints - 2026-12-01 (`src/Controller/Native/`, all under `/native/`, robots.txt disallows it, noindex):
  - `GET /native/path-configuration/{ios,android}_v1.json` (`NativePathConfiguration`, built from the router, public
    5 min): default context + pull-to-refresh (Android `hotwire://fragment/web`); no pull-to-refresh on the add form and
    the stopwatch; modal (Android `hotwire://fragment/web/modal/sheet`) for the sign-in funnel (`MODAL_ROUTES`). External
    hosts need no rule (Hotwire opens them in an in-app browser). Patterns allow a query string (iOS matches path+query).
  - `GET /native/tab/{home,puzzles,add,community,profile}` - one 302 to the final page, locale = profile → Accept-Language
    → en: home = hub / guest `native_welcome`; puzzles = `puzzles`; add = `puzzle_add` / guest `/login?return=…`;
    community = Players page (`players`; the navigation rework's Community landing is not on main); profile = own
    `player_profile` / guest `/login?return=<my_profile>`. The tab and path-configuration routes keep the player's saved
    language (`UserLocaleListener::KEEPS_PLAYER_LOCALE` - a locale-free request would otherwise reset it to `en`).
  - `native_welcome` (`/native/{locale}/welcome` etc., 6 locales) - guest Home: sign in, create account, browse puzzles,
    the homepage counters; a signed-in player is sent to the hub.
  - `NativeEndpointsTest`
- [x] Web header rendered in the apps (footer still hidden), `.native-app` header overrides removed; `app.js` restore-visit
  reload skipped in the apps; `PlatformDetector` + `app.js`/`live_entry.js`/`live_results_controller.js` also match
  `Hotwire Native iOS/Android`; barcode scanner = web scanner unless the shell advertises the bridge component
  **`barcode-scanner`** (`assets/native_bridge.js`, `NATIVE_SCANNER_COMPONENT`); app HTML is never marked shared-cacheable
  (`AnonymousCacheHeadersSubscriber`)
- [x] iOS shell on simulator, Android shell on emulator - walked 2026-12-02 as guest and signed in ("App UX in the
  shells" below)
- [x] Hotwire iOS #274 / #276 checked against our forms (2026-12-02): #276 needs a cached Turbo snapshot - the site sends
  `turbo-cache-control: no-cache` on every page (apps included), and the forms walked (add time 422 + success, sign-in,
  sign-up, code) render their answers on both platforms. #274 (a fast redirect re-requested): the tab start URLs are
  one redirect, sign-in/out hops are form/logout answers. **Reproduced** on the iOS simulator: one tap on the guest
  menu's Stopwatch (302 to /login) requested `/en/stopwatch` 3× and `/login` 2× (dev profiler index). Harmless today -
  no GET that changes something and then redirects sits on a tapped link in the apps (the notifications dropdown marks
  read through a frame, idempotent) - but keep it that way until the upstream fix. 2026-12-02 follow-up (a screenshot
  walk saw one tap start three stopwatches): the unlinked legacy GET routes `/start-stopwatch`,
  `/stopwatch/{id}/stop|resume|reset` now only redirect to the stopwatch page (actions need a POST),
  `delete_collection` is POST only, and `StateChangingGetRoutesTest` fails for any new GET route whose controller
  dispatches without a method/form check unless it is listed with why a repeat is harmless (mark-read, callbacks,
  favorites - idempotent, kept as GET for the guest sign-in continuation). Re-checked on the iOS simulator: one tap
  on Start = one `POST /api/stopwatch/start` = one stopwatch; the triple start itself was not reproduced on the
  branch's own links

## Phase 2 - first Play closed-test build

- [x] D5 purchase guard (branch `mobile-apps`, 2026-12-01) - **not deployed yet**:
  - `#[NotInNativeApp]` + `NativeAppPurchaseGuardSubscriber` (kernel.controller, before security): 404 to both apps for
    `buy_membership`, `stripe_checkout_success`, `billing_portal`, `membership_switch_plan`, `membership_keep_plan`,
    `membership_plan_switched`, `claim_voucher`, `start_free_trial`, `free_trial_started`, `affiliate_dashboard` and the
    `ReferralCodeInput` live component; `ReferralCookieSubscriber` ignores `?ref=` in the apps; logged at info
  - templates: `membership/native.html.twig` (status only), members-only modal and Insights locks without a button,
    every "Become a member / Unlock with membership" link, the referral menu items and the profile's supporters section
    web-only; the topbar Membership link only for members
  - `NativeAppPurchaseCanaryTest`: every guarded route × both app UAs × guest / player / member = 404 (web control ≠ 404);
    rendered membership page, modal, Insights locks, teasers, own profile carry no purchase markup (each with a web
    control); route discovery by imports (Stripe, vouchers, free trial, referral, membership management) fails for an
    unguarded controller; templates linking a purchase page need `is_web()` or a listed reason
- [ ] Deploy the guard to production before the first upload
- [x] Social sign-in buttons hidden in the apps until the hand-off exists (D8) - stop-gap (`is_web()`), kept for app
  builds without the `social-sign-in` bridge component
- [x] **Social sign-in in the apps (D8)** - built 2026-12-02, [social-sign-in.md](social-sign-in.md) (flow, threat
  model): WebView `begin` (HttpOnly verifier cookie) → system browser `start` (ASWebAuthenticationSession / Auth Tab) →
  shared web callback, intent `NativeHandoff`, never signs the browser in → single-use 2-min hand-off token via
  `com.myspeedpuzzling.app:/native-auth` → WebView `complete` (token + verifier cookie) → `Security::login`; rule 4
  continues in the interstitial inside the WebView. No provider console change. `NativeSocialSignInTest` (15 tests,
  fake provider). Device check 2026-12-02 against a local server with dummy Google credentials: Android emulator
  (Chrome 133 = Custom Tab fallback) sheet opens on Google, closing it → "cancelled" message, a hand-off minted for the
  same challenge and delivered through the scheme intent → modal closed, tab reloaded signed in; iOS simulator sheet
  (system prompt) opens on Google, Cancel → message. **Not deployed.** Open: a real provider round trip (Auth Tab on
  Chrome 137+, the iOS token leg, Apple's form_post → scheme) on sandbox with credentials; connect buttons in
  edit-profile still web only; native Sign in with Apple sheet later
- [x] Device check: guest Add / Profile tabs - they did not (empty root, "Turbo Not Present"); now a sign-in gate page, see below
- [ ] Open: a shared HTML edge cache (none today) could still hand a stored web variant to an app - add `Vary` / skip
  app UAs at the edge before HTML caching is switched on

## Store review readiness (website side, 2026-12-02)

- [x] Help and support page `/en/contact` (+ 5 locales; was a Czech prototype): FAQ, **one address**
  `support@myspeedpuzzling.com` (`Value\SupportContact::EMAIL`, Jan 2026-12-02 - also the legal texts, e-mails, store
  listings and the report e-mails' recipient; no personal address in public, `ContactControllerTest` guards it), report/block, account deletion, ideas, legal links. Deployed
  (reviewer URLs 200 on production 2026-12-02, below); every `support_url.txt` points to the localized contact page
- [x] Privacy / Terms / Data deletion / Support reachable in the apps: end of the app menu + Edit profile
  (`_legal_links.html.twig`)
- [x] Google Analytics off in the apps (`is_web()`; Jan can veto) - privacy-answers.md updated (Tracking: No)
- [x] "Report" on profiles, result comments, marketplace listings + admin section + e-mail
  ([../content-reports.md](../content-reports.md)); migration `Version20261202010348` (new table only)
- [x] **Jan approves** the privacy policy + Terms draft (approved 2026-12-03, `LEGAL_TEXTS_V2=1` live on production and
  sandbox): apps section 19, children section 20 (minimum age since 2026-12-03), reports kept after the
  reported player's deletion (section 18), Turnstile + jsDelivr added; Terms split into general
  (account, children, community rules with "as soon as we can", your content) / the Stripe membership terms (shown on
  the web only) / in-app membership / final. Review fixes of 2026-12-03 in (operator + publisher, retention after
  deletion, Apple refresh token, processors incl. Seznam as the inbound mailbox, no ODR) - `feature_flags.md`
- [x] Reviewer URLs on production (GET, Safari desktop + iPhone UA, 2026-12-02): `/en/contact`,
  `/en/privacy-policy`, `/en/puzzle-tracker-app`, `/en/faq` all 200 (plain curl too, that day)
- [ ] Open: an admin action that clears an avatar / bio / result comment; report on ratings; feature-request
  comment reports have no queue (content-reports.md "Open")

## Branch review fixes (2026-12-02, review of PR #520 before the merge)

- [x] **B1** privacy policy + Terms drafts behind `LEGAL_TEXTS_V2` (off): the web keeps the texts in force (main's,
  only the contact address is the one support address) until Jan approves; drafts in `*_v2` keys
  (`docs/features/feature_flags.md`)
- [x] **Jan's calls of 2026-12-02** (in the drafts, still behind the flag until he approves them as a whole):
  ~~no minimum age~~ - **replaced on 2026-12-03 by a minimum age**: the Art. 8 GDPR age of digital consent in the EU/EEA (15 CZ, 13-16 elsewhere) and 13 everywhere else; a younger child's account is deleted; organisers may enter younger participants with a parent's or guardian's permission; texts only, no age gate (Terms "Your account", privacy section 20 "Children", no marketing to children; `Value\MinimumAge`
  removed);
  reports: **"as soon as we can"**, no hour promise in public (the App Review notes say 24 hours - Jan OK 2026-12-07); **reports about a
  player are kept** when that player deletes the account, without the link (`DeletePlayerHandler`, privacy section 18,
  `ReportContentHandlerTest`); **one public address** `support@myspeedpuzzling.com` everywhere (pages, legal texts,
  e-mails, store listings, report e-mails) - **the mailbox must receive mail before this deploys**
- [ ] **Jan:** the report retention is live with the merge (no flag - it is the handler), its disclosure (privacy
  section 18) only once `LEGAL_TEXTS_V2` is on - approve the drafts soon after the deploy, or say if the handler
  should wait behind the flag too. The store consoles' own contact / support e-mail fields are not in the repo: set
  them to `support@myspeedpuzzling.com` by hand
- [ ] **MUST before the public launch (Jan 2026-12-02): the verified https callback for social sign-in** (Android App
  Links + the Auth Tab's https redirect, iOS ASWebAuthenticationSession `.https` callback - the WP16 part for sign-in),
  **not cut to 1.1** - the apps must never lose social sign-in. The confirmation page is the interim for the closed
  test only.
- [x] **B2** social sign-in: our confirmation page in the system browser before the hand-off (only Continue mints the
  token), Google `prompt=select_account` in the apps' flow ([social-sign-in.md](social-sign-in.md) "Confirmation page")
- [x] **B3** gate G-M: bundled path configuration = the server's (`BundledPathConfigurationTest`);
  `NSAllowsLocalNetworking` Debug only (preprocessed Info.plist, checked on built products)
- [x] **B3 waiver - Play Billing library:** WAIVED on this branch (orchestrator, 2026-12-02). The first Play bundle was
  built from `mobile-apps-billing`, which carries `com.android.billingclient`; that branch brings the library to main.
  `mobile-apps` itself has no billing dependency.
- [x] **S1** social buttons check that the bridge is attached (`this.enabled`) before begin - a message instead of dead
  buttons; **S2** Android: a crafted `com.myspeedpuzzling.app:` link with a broken escape no longer crashes the app;
  **S3** `upload-google-play` pinned to a SHA, secrets through `env:`, TestFlight job in environment `app-store`, sandbox
  builds named "MSP Sandbox" ([releasing.md](releasing.md)); **S4** `NativeAuthSentryScrubber`
- [ ] **S5** (planned, before the store submissions) - in `docs/TODO.md` "Mobile apps": report on ratings / partner
  finder / pair-team names / organisation pages + the feature-request comment queue; an admin action that removes an
  avatar / bio / result comment; Sign in with Apple token
  revocation (WP15); guideline 4.8 provider check on production; tabs after sign-out (below)
- [ ] **Jan:** GitHub → Settings → Environments: `app-store` (created on the TestFlight job's first run) and `play` -
  add yourself as required reviewer; move the three `APP_STORE_CONNECT_*` repository secrets into `app-store`
- [ ] **Open, device:** the confirmation page's Continue → 303 → custom scheme hop in ASWebAuthenticationSession and
  the Auth Tab / Custom Tab is not verified on a device (no real provider round trip locally; the page itself was
  checked in iOS Safari). Also confirm on a release build against production that the Android bridge attaches
  (`bridgeLoadBlockedForUntrustedOrigin` below) - S1 now shows a message when it does not
- Nits: **N1** collection delete = a POST form; **N2** the bridge library loads lazily (not in the web's vendor chunk,
  golden files back to main's chunk name); **N3** a rate-limited start goes back to the app with a message; **N4**
  `MainActivity` handles fold / split screen / keyboard changes - **not** `uiMode`: a dark-mode switch while the sign-in
  tab is open still recreates the activity and drops the pending sign-in (handling uiMode ourselves would leave the native
  colours on the old theme; a sign-in open across a theme switch is rare - tap again); **N5** dead `contact.*` keys
  removed; **N6** ASWebAuthenticationSession Callback API on iOS 17.4+; **N7 skipped**: the report form opens for any
  id and fails only on submit - the handler refuses wrong and own ids, the cost is one useless form, not worth a lookup
  per subject type now; **N8 confirmed**: `/en/contact` and its 5 siblings stay indexable on purpose (the stores' support
  URL); **N9 skipped**: `StateChangingGetRoutesTest`'s method/form check is a tripwire by design (its own comment),
  a stricter parse would need per-controller reasoning

## App UX in the shells (2026-12-02)

Walked against the branch (a copy of the test fixtures database) as guest and as fresh accounts:
- **Android emulator** (API 36): all five tabs, puzzle detail, a player profile, Back, pull to refresh, add time (422 +
  success), sign-up from a gate, wrong password (422 in the sheet), e-mailed code sign-in from the Profile gate (Profile
  tab lands on the own profile as root), the other tabs following the sign-in, sign-out (welcome as root)
- **iOS simulator** (iOS 27.2): all five tabs, puzzle detail, Back, pull to refresh, add time (422 + success), sign-up
  from a gate, password sign-in from the Add gate (Add form as root, no Back), the Home tab following it, sign-out
  (welcome as root), terms from the sign-up sheet and Back (typed e-mail kept), a guest tapping a login-gated menu link
  (sign-in shown pushed, Back returns cleanly)
- Not walked: Android terms-from-the-sheet (Android keeps one WebView per tab - Back may re-fetch the form), Android
  guest tapping a login-gated link, iOS e-mailed code

- [x] Guest Add / Profile tabs start on a **sign-in gate** (`native_sign_in_gate`, illustration + one line + Sign in +
  Create an account, 6 locales) instead of a redirect to `/login` (a modal cannot be a tab root)
- [x] Signing in / up from a gate or the guest welcome page returns to `/native/after-sign-in` → (apps only) 302
  `/refresh_historical_location`: Hotwire closes the modal and reloads the tab, the gate / welcome page redirects once
  to the real page. Never the historical URL in a query string - both shells match rules against path + query. Sign-up
  shows the onboarding welcome on top; Back reloads the gate into the real page
- [x] Other tabs follow a sign-in: `msp-native-auth` meta → localStorage → `storage` event in every other WebView →
  `native-auth-gate` revalidates the guest page (Android keeps hidden tabs "visible", visibilitychange never fires)
- [x] Sign-out in the apps lands on `native_signed_out` (the welcome page) with `presentation: replace_root`
- [x] Native titles: no site name, the part before the first " – "; tab roots titled like their tab
  (`native_title` block)
- [x] Web chrome slimmed in the apps (README "Web chrome in the apps"); no header on modal pages; terms + privacy open
  as modals (iOS: Back from them returns to the half-filled sign-up form - as pushed pages they closed it; Android not
  walked)
- [x] iOS: web view controllers no longer extend under the bars (`edgesForExtendedLayout = []`) - the sticky header and
  the top of every page sat behind the navigation bar (also in the modal)
- [x] (closed by native-chrome WP14 `auth-state`; a switch to another account too since the polish stream) **Open: tabs after sign-out** keep their signed-in pages until refreshed or navigated (only the tab you signed out
  in starts over). Proper fix is in the shells: reset every tab to its start URL when the site signals an auth change
  (a bridge component or a path property) - needs a store release
- [x] (closed by native-chrome WP12; a 404 walked on both 2026-12-02, polish) Open: a 4xx/5xx visit shows Hotwire's native "Error loading page" (e.g. a deleted puzzle) - a native error view
  with Retry / Back, or a rule that renders the site's own error page
- [ ] Open: Android logs `bridgeLoadBlockedForUntrustedOrigin` on every page - the Hotwire Native bridge does not load
  on Android for the debug host (check the trusted-origin setting for the production host before relying on bridge
  components there)
- [x] (closed by native-chrome's add flow; iOS walked 2026-12-02, polish) Open: after "Add time" the result page is pushed over the form (Back = an empty form); a `replace` rule for
  `time_added` is an option
- [ ] Open (dev only): the local `speedpuzzling` database lacks the artist tables, so puzzle detail and player profiles
  500 there - the walk used a copy of the test fixtures database

## Stream: links (2026-12-02, branch `mobile-links`)

Verified sign-in callback (WP16 MUST), links that open the apps, quick actions - [links-and-quick-actions.md](links-and-quick-actions.md),
[social-sign-in.md](social-sign-in.md) "Verified https callback".

- [x] Server: `/.well-known/apple-app-site-association` (applinks + webcredentials), `/.well-known/assetlinks.json`
  (`ANDROID_APP_CERT_SHA256`, default = upload key), `/native/shortcut/{name}`, path configuration `tab`, https
  callback mode through every exit + its fallback page, kill switch `NATIVE_AUTH_HTTPS_CALLBACK` (on). Tests:
  `NativeAppLinksTest`, `NativeSocialSignInTest` (https mode), `BundledPathConfigurationTest` (regenerated)
- [x] iOS: Associated Domains entitlement (`MSP_LINK_HOST`, sandbox in `ios.yml`), `.https(host:path:)` session on
  17.4+, universal links + quick actions routed into their tab (`IncomingLinks.swift`), titles in 6 locales
- [x] Android: App Links filter (`autoVerify`, exact path patterns), Auth Tab https redirect with automatic fallback to
  the custom scheme on a failed verification, links + dynamic shortcuts (6 locales) routed into their tab
- [x] Emulator (2026-12-02, debug build on the local test-fixtures site, domain approved by hand): a puzzle link from
  a cold start opens Puzzles → the puzzle pushed over the list; a player link while running opens Community → the
  profile; membership, voucher, puzzle list and QR-code URLs do not resolve to the app; a Japanese link does; the four
  dynamic shortcuts are published; the Stopwatch shortcut opens the Add tab. Found and fixed on the way: a link routed
  into a never-opened tab was replaced by the tab's start redirect (now waits until the tab's first page settled)
- [x] iOS simulator (own simulator, a temporary launch-argument hook - not committed): cold start with a puzzle link →
  Puzzles → the puzzle; a Japanese player link → Community → the profile; the Add time quick action → Add tab; an
  e-mailed sign-in link (fixture account) → Profile tab, signed in once, "Set a fresh password?" - no error
- [x] iOS https attempt that cannot start or fails (not a cancel) starts over once with the custom scheme; Android does
  the same on a failed Auth Tab verification
- [x] Review fixes (Fable review of #525, 2026-12-02): iOS fallback also for a missing association reported as
  `canceledLogin` (B1, unit-tested); iOS deployment target 17.4, shells advertise `social-sign-in-https`, per-platform
  `NATIVE_AUTH_HTTPS_CALLBACK_*` (default off) and `NATIVE_AUTH_SCHEME_FALLBACK_*` (closes the downgrade where off,
  judged by the system browser) (B2, S2); association files open in the sandbox gate (S1); Auth Tab pinned to the
  checked browser (S3); the sign-in link asks first when signed in to another account or not asked for in this WebView
  (S4); tests (S5); Android sign-in link walked on the emulator (link from outside → "Sign in to the app?" → one tap →
  signed in once, "Set a fresh password?" sheet, no error) and a relaunch from Recents no longer re-opens it (S6); log
  channel `native_auth`; nits N1, N2, N4, N6-N9, N13. Custom Tab + https researched: not reliable, Android keeps the scheme
  (social-sign-in.md)
- [ ] **Needs a real device**: first of all that the sign-in's start URL carries `callback=https` (page → shell → server,
  never run in a shell yet); universal links through Apple's CDN (links from Mail / Messages / WhatsApp), App Links
  verified against production (`pm get-app-links` → verified - after the Play App Signing fingerprint is added), the
  social sign-in round trip through the https callback (iOS 17.4+, Chrome 137+) and its fallback, quick actions from
  the real home screen / launcher, iOS warm links, Back from a link opened into a never-opened tab
- [ ] Jan: add the Play App Signing SHA-256 to `ANDROID_APP_CERT_SHA256` after the first upload (releasing.md); open the
  two `.well-known` paths on lily (sandbox edge router, bot-blocker/CrowdSec); then the switches in order
  (feature_flags.md "The apps' social sign-in callback")

## Stream: native-chrome (2026-12-02, branch `mobile-native-chrome`, PR #522)

V1-PLAN WP11-WP14 + WP17; design and contract: [native-chrome.md](native-chrome.md). Closes the open items of "App UX
in the shells" above: tabs after sign-out, Hotwire's English error screen, the result page pushed over the form.
Gated on the component the shell advertises, except four things that reach the TestFlight 1.0.0 build with the
deploy (the app-only CSS, the 15-minute reload, the Mercure reconnect, no snapshot of the live entry page) - the list
and what was walked: native-chrome.md "What reaches the installed 1.0.0 build".

- [x] WP14 - every other tab starts over after a sign-in / sign-out (`auth-state`); stale reload after 15 min and
  Mercure reconnect in the apps; `NativeContractTest`, `NativeSnapshotCacheTest`; "please update" page
  (`NATIVE_APP_MIN_VERSION_*`, off); Sentry `app.platform` / `app.version`
- [x] WP12 - localized error screen + "Try again", visit-error beacon (`native_app` channel), localized alerts, light
  only, permission strings in 6 locales incl. the microphone, no second camera prompt (iOS), `PrivacyInfo.xcprivacy`,
  app-only CSS (bottom-sheet modals, tap feedback)
- [x] WP11 - native bar buttons per tab root (`button`), `/native/{locale}/more`, no web header for such a shell
- [x] WP13 - `open_externally` + one-time ticket for signed-in files and print sheets, `system-browser`, `share`,
  "Open in the browser for offline use" on the live entry page, the recap replaces the add form
- [x] WP17 - haptics (`haptic`): saved time, scanner, stopwatch
- [x] PR #522 review fixes (2026-12-02): the ticket keeps the player's language (B1); the add flow - re-tapping Add
  always gives a fresh form, the recap never becomes the Add tab's root nor stacks, and the old build no longer sees a
  presentation change (S1, Jan's call); the 15-minute reload never on a touched form (S2); the edge lets `/native/`
  through (S3, live); public pages open at their own address (S4); a sign-in/out finishing in the background resets
  the tabs on return (S5, Android); ticket expiry / another player's export / HEAD tests (S6); "No connection" only
  when the network says so, everything else reported (S7); a truthful microphone string (S8); store schemes on the
  update page, App Store id 6841723655 (S9); the ticket endpoints as single-action controllers (S11); nits
- [x] Top bar (Jan 2026-12-02): avatar left, title, actions right (variant 1, default); variants 2 and 3 one env switch
  away (`NATIVE_TOP_BAR_VARIANT`) - screenshots of all three for Jan's pick
- Device verification: see native-chrome.md "Verified"
- [x] WP16 note for the links stream: the system-browser hand-off URLs (`/native/browser/…`) never open the app - the
  links are an allow-list of routes (`NativeAppLinks::ROUTES`)

## Stream: push notifications (WP20, branch `mobile-push`)

Design and as-built: [push-notifications.md](push-notifications.md).

- [x] Server: `push_device` + `push_settings` (generated migration), `NotificationCreated` on every bell notification,
  chat messages, followed times (opt-in); texts from the bell row's keys in the player's language; APNs (ES256 JWT) and
  FCM v1 (service account) over Symfony HttpClient, async `DeliverPush`, dead-token clean-up, burst limit, no tokens in
  logs; register endpoint + sign-out removal + switches page + card; 6 locales; privacy `_v2` paragraph; store
  privacy answers
- [x] iOS: `push` component, APNs token, permission only on a tap, `aps-environment` (development Debug / production
  Release), tap → tab + page (cold start too), foreground banners
- [x] Android: `push` component (only with a Firebase config), FCM token, `POST_NOTIFICATIONS` (13+), a channel per
  category, tap → tab + page, foreground display; `google-services.json` gitignored, read by Gradle
- [ ] Jan: Apple Developer → Identifiers → `com.myspeedpuzzling.app` → enable **Push Notifications** (automatic signing
  may do it at the first archive) - the key `443ZBSVD6P` is already a Sandbox & Production APNs key
- [ ] Jan: Infisical (production + sandbox) `APNS_PRIVATE_KEY` (content of the .p8) and `FCM_SERVICE_ACCOUNT_JSON`
  (content of the Firebase Admin SDK JSON); GitHub secret `GOOGLE_SERVICES_JSON` (content of google-services.json) for
  `android.yml` - without it release bundles ship without push
- [x] Simulator / emulator walk 2026-12-02 (push-notifications.md "Verified"): real APNs sandbox and FCM deliveries,
  permission from the card, taps incl. cold start and a never-opened tab - two shell bugs found and fixed there
- [ ] Device verification on real phones (iPhone via TestFlight = production APNs; an Android phone with the Play build)

## Stream: widget (2026-12-02, branch `mobile-widget`)

Home-screen widget with the community's last 24 hours: `widget.md` is the record.

- [x] Server `GET /native/widget/community_v1.json` (`GetCommunityPulse`, `NativeWidgetCommunity`, 10-minute snapshot,
  ETag). Public players nobody blocked are the only ones named. Pinned by `NativeWidgetCommunityTest` and the
  blocklist / private-profile canaries
- [x] iOS WidgetKit extension `MySpeedPuzzlingWidget` (small, medium, large, lock-screen rectangular + inline). A tap
  opens the Community tab, cold and warm. Simulator: placed on the home screen, light + dark, tap checked
- [x] Android Glance widget (2×2 / 4×2 / 4×4 responsive) + WorkManager 30-minute refresh. A tap opens the Community tab.
  Emulator: placed and resized small → medium → large, light + dark, a worker refresh redraws the live widget. A tap on
  the widget opened the Community tab, and the widget's intent was checked on Home → Community (running app,
  `onNewIntent`) and after a force-stop (new process, `onCreate`)
- [x] Review fixes (2026-12-02, review of PR #523):
  - the fastest is only a plausible time: settled 30 min, at least 15:00, no open verification case, not under 0.75×
    the fastest of a well-solved puzzle. Otherwise the most solved puzzle of the day is the highlight (`mostSolved`,
    added to v1)
  - the ETag leaves out `generatedAt`
  - made-up brands in the iOS gallery preview
  - iOS refuses a payload that is not version 1
  - Android ignores the widget extra when re-created from Recents
  - the global block rule is kept and its costs are written down (`widget.md`, `player-blocklist.md`)
  - merge notes for the shared files are in `widget.md`
  - the `mostSolved` card was built on both platforms but not yet seen on a screen
- [x] Edge: the `/native/*` exemption live on production (D113) covers the endpoint
- [x] Rebased onto main after #521, #522, #525 and #526 (2026-12-02). A tap now opens the live activity feed in the
  Community tab (`/native/widget/open`) through the links' routing: iOS `openIncoming`, Android
  `routeWhenTabSettled`. Built and unit-tested on both platforms. Walked 2026-12-02 (polish stream): iOS simulator
  cold + warm, Android emulator cold + warm (the widget's intent) - the live feed in the Community tab
- [ ] Real phones (iPhone + the Android phone): place the widget, wait one refresh, tap it
- [ ] First TestFlight run with the extension: automatic signing should register `com.myspeedpuzzling.app.widget`
  itself (the App Store Connect key is Admin). If the archive step fails on the extension's profile, register the App ID
  once in the developer portal (no capabilities)
- [ ] Lock-screen accessories (iOS) checked in the build only, not placed on a lock screen

## Stream: billing (branch `mobile-apps-billing`, 2026-12-02)

Rebased onto `main` after #520 (the drafts' `*_v2` keys hold the store Terms section and privacy §6; the texts in force
are untouched). Console checklist, production env vars and the runbook: [billing-runbook.md](billing-runbook.md).

Done in this round (after the server / web parts below):
- [x] **Jan's calls applied**: trial = 1-week store intro offer, eligibility by our one rule (`StoreTrialEligibility`:
  no membership row ever - Jan dropped the 7-day account age on 2026-12-02), `STORE_BILLING_OFFER_TRIAL` stays off until the products exist and the
  Apple spike passed; sandbox purchases accepted (`STORE_BILLING_ACCEPT_SANDBOX=1`); **a reversed refund gives the
  membership back** (pinned end to end: `StoreSubscriptionSyncTest::testAReversedAppleRefundGivesTheMembershipBack`);
  GBP £5 / £50 in the console checklist.
- [x] **Reconcile** `myspeedpuzzling:store:reconcile` (H §12.7): re-reads expiry ±3 days, pending / grace / billing retry,
  unacknowledged Google purchases (so the gateway acknowledges them), failed or stuck notifications (also ones whose
  first sync never made a ledger row); Apple notification history catch-up (production, + sandbox while accepted);
  warnings after 48 h: unacknowledged, unmapped, pending. A store outage is not a failed run - one summed warning.
  `StoreReconcileTest`. lily cron row in place (hourly at :46, D114) - inert until `touch /var/lib/myspeedpuzzling/store-reconcile.on` after the billing deploy (billing-runbook.md).
- [x] **Per-platform server switch** `STORE_BILLING_ENABLED_IOS` / `STORE_BILLING_ENABLED_ANDROID` (default off,
  feature_flags.md): a binary advertising `store-subscription` sells only while its platform's switch is on - off = the
  members' status page as before, purchase endpoints 404. So a TestFlight / Play build after the merge shows no empty
  paywall; each switch goes on after that store's products exist and a sandbox purchase passed.
- [x] **Cancellation wording**: the Terms draft and the paywall both say "at least 24 hours before the end of the
  (current) period" (Apple's standard); `ContactControllerTest` bans hours only in the report promise.
- [x] **Review of PR #524 (fable-review-pr524.md), fixed 2026-12-02:**
  - **B1** an existing ledger row moves to another living player when the store's fresh answer carries that player's
    account token (Apple keeps `originalTransactionId` across a resubscribe): the previous owner's access from the
    row ends (`MembershipBillingWriter::releaseMovedSubscription()`), the move is kept in `owner_history`; a paid row of
    a deleted account with an unknown token stays unbound with a warning; admin **Assign to player** on the row's page
    (Apple also gets the new account's token). Tests: deleted account → new account, shared Apple Account (A lapsed,
    B buys), same player resubscribes, unknown token, admin assign.
  - **S1** vouchers: the Stripe branches run only for a Stripe-managed row; free months for a store subscriber start
    after the store period (`granted_until`), lifetime is granted and the player is told to cancel in the store (flash +
    e-mail `lifetime_store_billing`), a percentage voucher waits for a web subscription; the web trial's reminder skips
    store-billed memberships.
  - **S2** `StorePurchaseGone` (Google 400 / 404 / 410, Apple not found in both environments): a notification about it
    is final (`ignored_unknown`, 2xx), an attach answers `inactive`, the reconcile does not count it as failed.
  - **S3** limiter `store_purchase` (20 per 10 minutes per player) on both attach routes and the intro eligibility → 429.
  - **S4** a genuine Apple notification refused by our app check logs a warning (a wrong `APP_STORE_APP_APPLE_ID`).
  - **S5** nothing sells while `LEGAL_TEXTS_V2` is off (`StoreBillingSettings::sellsIn()`); the reconcile warns when a
    selling switch is on without it.
  - **S6** the reconcile re-reads `active` rows long past expiry, warns about a row once (`warned_at`), treats an
    in-flight history notification as nothing to do; index `store_notification (store, store_key)`.
  - **S7** a store trial our rule did not allow that got access logs a warning (detection).
  - **S8** `SyncStoreSubscription` takes the subscription's lock around the store read - read and record are one step.
  - **Jan**: no account-age condition for the store trial (`StoreTrialEligibility`; the web follows in its own PR).
  - Nits: N1 acknowledge / refund from the writer's status, N2 a stale Stripe row is no running subscription, N3 a
    resubscribe after a lapse sends the welcome e-mail, N4 store keys up to 1024, N5 an authenticated push that is not
    ours answers 204, N7 a pending in-app purchase blocks the web checkout, N8 Google line items compared as times,
    N10 iOS logs only the verification error, N11 runbook line, N12 a hash instead of the purchase token in logs, N13
    was already in place. Left: N6 (the Google cancel inside the deletion transaction follows the Stripe precedent),
    N9 (privacy §6 names both stores inside the iOS app - Jan).
  - Migration `Version20261202131104` (generated): `owner_history`, `warned_at`, store keys 1024, the index.
- [x] **The paywall's bridge controller is lazy** (`stimulusFetch: 'lazy'`, like the social sign-in one): the
  `@hotwired/hotwire-native-bridge` library is never loaded for web visitors.
- [x] **Admin** `/admin/store-subscriptions`: summary tiles per store (Paying, Free trial, Payment trouble, Ended,
  Needs a look), rows with a store icon, one plain status + its date (`StoreSubscriptionAdminStatus`), flags, TEST
  badge; filters Needs a look / Test purchases (sandbox, or marked by hand - `marked_as_test_at`, display only);
  legend; detail = plain summary (access, membership, flags), **Re-sync now** (POST, CSRF, through
  `SyncStoreSubscription`), Mark as test / Not a test, Assign, notifications in plain words, raw fields + snapshot
  folded. Redesigned 2026-12-18 (Jan: "confused about dates and statuses"). `StoreSubscriptionsControllerTest`,
  `StoreSubscriptionAdminStatusTest`, `MarkStoreSubscriptionAsTestHandlerTest`.
- [x] **WP15 Sign in with Apple revocation**: refresh token stored at every Apple sign-in (link, register, rule-1 sign-in;
  migration `Version20261202092117`), revoked after the deletion committed (`RevokeAppleSignInTokens`, best effort).
  `AppleSignInTokenRevocationTest`. The rest of WP15: the store notice and Google cancel were built in WP4; the web
  deletion URL exists (`data_deletion`); "two taps from the More page" belongs to WP11.
- [x] **App Store purchase intents** (2026-12-03, branch `billing-intents`): StoreKit `PurchaseIntent` listener next to
  `Transaction.updates`; it never buys - opens `/native/membership/open?plan=…` (sign-in gate first for a guest, then
  the paywall with the plan preselected, or the status page while the switch is off). Needed before Streamlined
  Purchasing can go off. Consoles as configured: [billing-runbook.md](billing-runbook.md) "As configured".

#### Joint web ↔ native run (2026-12-02, iOS simulator + local server)

The real paywall of this branch (own FrankenPHP container on :8091, `APP_ENV=dev`, assets built from the branch, a
clone of the test fixtures DB, fixture player `player1`) inside the Debug iOS app (`MSP_BASE_URL` → :8091, own iPhone 17
simulator, iOS 27.2), StoreKit from an `SKTestSession` on `ios/StoreKit/MySpeedPuzzling.storekit` (intro offers
removed - see "Not exercised"), driven by a temporary XCUITest; a shell watcher on the DB did the wipe and ran
`myspeedpuzzling:store:reconcile`. Harness pieces lived only in a dev-only service override and were deleted
afterwards (never committed - the run cannot be replayed from the repo; a copy stayed in the session scratchpad): Xcode's StoreKit signs with a local certificate and its transactions are not on Apple's
API, so a request listener re-signed the posted transaction with a test PKI that the **real** verifier was configured
to trust, and a stand-in gateway answered the "API read" from that transaction. Controller, verifier checks, sync,
record, projection, membership page, reconcile and the JS controller ran unchanged.

| Step | Result |
|---|---|
| Sign in in the app, open Membership | paywall with StoreKit's prices **$6.00 / $60.00**, Subscribe enabled after `connect` |
| Buy monthly | StoreKit purchase with our `appAccountToken` → `POST /native/store/apple/purchases` → ledger row `app_store / sandbox / active`, account token matched, membership writer set → page shows "Your membership is active" + Manage subscription **1-5 s** after the tap (four runs) |
| Paid but never attached (ledger + membership rows deleted) | pull to refresh → paywall `connect` returns `owned` → silent attach → member again within seconds, new ledger row |
| Restore purchases | inside the paid period: the attach and the page reload are in the dev log (the transient "Welcome" was not caught by the UI test, so `active` is inferred from the reload); right after the compressed period lapsed and before StoreKit produced the renewal: "No purchases to restore were found" (what the device reported) |
| Expiry | auto-renew off in the session (monthly = 30 s), reconcile → ledger `expired`, membership `ends_at` = expiry, the app shows the paywall again on refresh |
| Android | JVM tests (`testDebugUnitTest`, fake billing client) green; no device run - an emulator without a Play account answers `BILLING_UNAVAILABLE` (verified in the earlier round) |

**Not exercised** (needs the real stores, WP8/WP9): Apple's certificate chain on a real JWS, the App Store Server API
read, App Store notifications, the intro-offer eligibility JWS (StoreKit's local environment cannot verify our key, so
the run used products without intro offers - the H §13.3 spike stays open), the real purchase sheet
(`disableDialogs`), anything on Google Play.

### In-app billing - server (WP1-WP3 of H §20, branch `mobile-apps-billing`, 2026-12-02)

Spec: [research/H-billing-verification.md](research/H-billing-verification.md). Dark: nothing changes until a shell
advertises the `store-subscription` bridge component (WP5/WP6) and the paywall exists (WP4).

- [x] **WP1 core**: ledger `store_subscription` (one row per Apple chain / Google token, survives deletion) +
  `store_notification` (idempotency, audit), `player.store_account_token` (UUIDv5 of the player id,
  `StoreAccountToken`, filled by `EnsureStoreAccountToken` / on first use - no backfill), `membership.store_subscription_id`
  = the one writer of the subscription columns (null = Stripe). Flow: notification / attach →
  `HandleStoreNotification` (register once → sync → outcome, each its own message) → `SyncStoreSubscription`
  (outside a transaction: store API read through a `StoreBillingGateway`, Stripe asked when it decides anything,
  fails closed) → `RecordStoreSubscriptionState` (own transaction, subscription lock + **membership row lock**
  `findByPlayerIdForUpdate()`, mapping H §12.5, `MembershipBillingWriter`, `Membership::projectStoreSubscription()`,
  events by column diff) → after commit: gateway's acknowledge / revoke / Set App Account Token, Stripe re-projection on
  a handover. Stripe guards: checkout refused next to a living store subscription, `UpdateMembershipSubscription` /
  `CancelMembershipSubscription` / `TerminateMembershipDueToDispute` lock the row and leave a store-written row alone
  (warning when two paid sources are alive), Stripe ending hands over to a waiting store row,
  `GetRunningStripeSubscriptionIds` skips store-written rows, `planSwitchTarget()` null for them,
  `isEndedFreeTrialOnly()` false after a store subscription. Account deletion detaches the ledger rows.
  `STORE_BILLING_ACCEPT_SANDBOX` (default 1). Migration `Version20261202014003` (generated).
- [x] **WP2 Apple**: `AppStoreSignedDataVerifier` (own port of Apple's verifier: ES256, exactly 3 certs, intermediate signed by the
  pinned `config/store-billing/AppleRootCA-G3.cer`, both OIDs, CA flag, P-256, dates at `signedDate`, bundle id, environment
  Production/Sandbox only, `appAppleId` in production), `AppStoreServerApi` (statuses, Set App Account Token,
  notification history, test notification; JWT in `store_billing_token_cache`), `AppStoreBillingGateway` (production
  first, sandbox on 4040010), `POST /webhooks/app-store`, `POST /native/store/apple/purchases`,
  `GET /native/store/apple/intro-eligibility` (`AppleIntroOfferEligibilitySigner`, our one trial rule
  `StoreTrialEligibility`).
- [x] **WP3 Google**: `GooglePlayPushVerifier` (OIDC via `CachedJwks`: iss, aud, email, email_verified, exp),
  `GooglePlayNotification` (all RTDN types), `GooglePlayDeveloperApi` (subscriptionsv2 get / revoke with full refund /
  cancel, acknowledge; service-account token cached), `GooglePlayBillingGateway` (states, `linkedPurchaseToken` →
  the old token `replaced` once the new one has access and the new one takes over as writer - a plan change is never a
  second paid source, `testPurchase` → sandbox, `outOfAppPurchaseContext`), `POST /webhooks/google-play`,
  `POST /native/store/google/purchases`; account deletion cancels a living Google subscription.
- Attach answer `{"result": …}`: `active`, `pending`, `inactive`, `other_account`, `stripe_alive`, `other_store_alive`,
  `failed` (H §15.3 listed five - `inactive` and `other_store_alive` added).

**Deviations from H (and why)**
- Store trials do **not** write `trial_*` (H §11.2/§13.3 win over the §8 table / §18.1 line). Their record is
  `store_subscription.free_trial_started_at` / `free_trial_ends_at` (never cleared - 2026-12-18), counted on `/admin/free-trial`.
- One writer is guarded by the membership **row lock** (H §12.4), not the `membership-player-` lock key of §18.1/R4.
- Access comes back when the store says alive again (H §11.2) - **confirmed by Jan 2026-12-02** ("a reversed refund
  gives the membership back").
- `membership.platform` is **unmapped from reading but kept as a dead column** for one release (blue-green: the old
  container still maps it); dropped by the next release - docs/TODO.md.
- The Apple chain is anchored on the pinned root: the intermediate must be signed by Apple Root CA - G3; `x5c[2]` is
  not compared byte for byte (H §12.2 step 2) - Apple's own verifier never reads it, and Apple's library test vectors
  carry an `x5c[2]` that differs from their test CA, so a byte comparison would reject data Apple's library accepts.
- Intro eligibility JWS: header `typ` `JWT`, `aud` `introductory-offer-eligibility`, a nonce, **no `exp`** - Apple's
  "Generating JWS to sign App Store requests"; H §13.3/§15.1 said typ "introductory-offer-eligibility" and exp 5 min.
- Ledger `plan` uses the existing `MembershipPlan` enum (Stripe lookup keys) in a 32-character column; timestamps are
  the project's `timestamp(0)` columns (UTC), not timestamptz; `expires_at` gets a plain index (the reconcile cron is WP7).
- A renewal is announced only for an `active` row: Google moves `expiryTime` forward during the grace period (row G9),
  which H §11.2's event table would announce as a renewal of a failed payment.
- Google cancel on account deletion is built here (H puts it in WP7) - the API client exists, and it is one call.
- Every store sync of a player whose membership names a Stripe subscription asks Stripe whether it runs, and fails
  closed (the store retries) - a store purchase is never revoked or let in on a guess.
- Extra ledger columns: `access_granted_at` (drives "had a store subscription"), `acknowledged_at` (the Google ack
  retry), `shared_ownership` (Family Sharing recorded, never projected). Extra conflict `other_store_alive` (App Store
  and Google Play both alive: the second is recorded, not projected, Google one not acknowledged → refunded by Google).
- A row of a deleted account is never claimed by another account (V1-PLAN proposal 3 undecided): `other_account`.
- Invalid / wrong-app Apple notifications answer 400 (Apple retries for 3 days - time to fix `APP_STORE_APP_APPLE_ID`);
  an in-flight duplicate answers 503.

**Jan decides / configures**
- [x] Trial option (c), 1 week (Jan 2026-12-02) - switch on after the consoles and the spike (billing-runbook.md)
- [x] Sandbox purchases on production: accepted (V1-PLAN §7 row 5)
- [x] Access handed back after a reversed refund (Jan 2026-12-02)
- [ ] Infisical: `APP_STORE_APP_APPLE_ID`, `APP_STORE_SERVER_API_KEY_ID`, `APP_STORE_SERVER_API_ISSUER_ID`,
  `APP_STORE_SERVER_API_PRIVATE_KEY`, `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON`, `GOOGLE_PLAY_PUSH_AUDIENCE`,
  `GOOGLE_PLAY_PUSH_SERVICE_ACCOUNT_EMAIL`, optionally `GOOGLE_PLAY_PUBSUB_SUBSCRIPTION` (`.env` documents each)
- [ ] lily: bot-blocker / CrowdSec let `/webhooks/app-store` (Apple, 17.0.0.0/8) and `/webhooks/google-play` through
- [ ] Migration on deploy (Jan runs it)

**Open (other work packages)**
- [x] WP4: see "In-app billing - web" below
- [x] WP7: reconcile cron, Apple notification history pull, Google acknowledgement retry + 48 h warning,
  unmapped-after-48 h warning, `/admin/store-subscriptions` (list, detail, re-sync) - "Stream: billing" above
- [ ] Still open: admin "assign to player" and Google "refund and revoke" / "cancel" buttons (H §14), voucher defer /
  grant for store subscribers (H §13.4), member statistics split by billing source, `store_notification` / deleted
  players' ledger prune after 400 days (H §17), the store trial-ending reminder e-mail (H §8, optional)

### In-app billing - web (WP4 of H §20, branch `mobile-apps-billing`, 2026-12-02)

Dark like the server: nothing changes for a binary that does not advertise `store-subscription` (canary-pinned).

- [x] **Paywall** `membership/native_store.html.twig` - `MembershipController` renders it in an app only when the user
  agent advertises the component and `InAppPaywall::offersTo()` says nothing paid is alive (no lifetime, no living /
  retried / pending store subscription, no running Stripe subscription - an ended-looking one is asked from Stripe,
  fail closed; free days of a trial / voucher are no subscription → paywall + "billed from today"). A pending ledger
  row → status page. Content: benefits (`_benefits`), monthly + yearly with the store's `displayPrice` only (skeleton
  until `connect` answers, 8 s → "store not available" + retry), yearly's monthly equivalent small, auto-renew text per
  store (Android + Play subscriptions link), Terms + Privacy links, Restore. Trial line only when the server says
  eligible **and** the component reports an `introOffer`.
- [x] **Status page** `membership/native.html.twig` for every other app request; with the component: billing line by
  source (own store: renews / ends / payment problem / pending + **Manage**; Stripe or the other store: "billed outside
  this app", never named), conflict notices (`GetStoreSubscriptionNotices`: pending, `stripe_alive`,
  `other_store_alive`), **Restore**. Without the component: unchanged.
- [x] **Trial switch** `STORE_BILLING_OFFER_TRIAL` (default 0, `feature_flags.md`) inside `StoreTrialEligibility` - off =
  nobody eligible, so Apple's JWS signs `false` too.
- [x] **Gating**: Twig `sells_membership()` (= web or `store-subscription`) on every plain link to `membership` from a
  members lock (members modal, Insights locks, "Members exclusive", achievements / XP teasers, collections, lend /
  borrow / sell, team stats, Picker, onboarding tile, app menu for non-members); web trial forms, vouchers, referral,
  portal and prices stay `is_web()`. The 10 `#[NotInNativeApp]` routes unchanged.
- [x] **Web page of a store subscriber**: "billed by the App Store / Google Play" + the store's management link, no
  portal (even with a Stripe customer), plan switch, voucher link, plans or sticky bar; billing retry / pending shown as
  the store's, never the Stripe plans; FAQ "cancel" names the store; conflict notices.
- [x] **E-mails**: welcome / renewal / cancelled carry `store` + `storeManageUrl` → store texts
  (`emails/_store_billing.html.twig`); a store subscription that expired or was refunded without a cancel first gets
  "has ended" (`alreadyEnded`). Failed payment is skipped for a store-written row (Stripe id kept as history). There
  is no "expired" membership e-mail.
- [x] **Account deletion** (edit-profile danger zone + the last-chance page, `account/_store_subscription_deletion_notice`):
  Apple → cancel first + App Store sheet (bridge `manage`) or its web page; Google → "cancelled by the deletion, no
  refund"; in the iOS app the other store is not named.
- [x] **Terms** `terms_of_service.store_membership` everywhere (web names both stores, iOS only the App Store, Android
  only Google Play); privacy policy §6 names Apple and Google. 6 locales.

**Bridge contract as built** (`assets/controllers/store_subscription_controller.js`; the native side's record is
`store-billing-bridge.md` - both agree).
Every message also carries `metadata: {url}` (added by `BridgeComponent`).

| Event (web → native) | Data the page sends | Reply the page expects (native → web) |
|---|---|---|
| `connect` (on load of the paywall) | `{products: [{plan: "monthly"\|"yearly", appleProductId, googleProductId: "membership", googleBasePlanId: "monthly"\|"yearly", googleTrialOfferTag: "trial"}]}` | `{store, canMakePayments: bool, products: [{plan, productId, basePlanId? (Android), displayName, displayPrice, price: "6.00", currency: "EUR", period: "P1M"\|"P1Y", introOffer: {type: "free_trial", period: "P1W", eligible? (iOS: isEligibleForIntroOffer), offerToken? (Android)} \| null, offerToken? (Android base plan)}], appTransactionId? (iOS, digits)}` (`error` is ignored; `owned` - iOS `[{productId, jws}]`, Android `[{productId, purchaseToken, state}]` - is attached silently, once per item and tab for 30 min, `assets/store_owned_purchases.js`). Products matched by `plan`, else by Apple product id / Google base plan. The trial line needs the server's eligibility **and** `introOffer.eligible !== false`. No reply in 8 s, or no products → "store not available" |
| `purchase` | iOS `{plan, productId, accountToken, introEligibilityJws?}` - the JWS (from `GET /native/store/apple/intro-eligibility`) is sent iff the product reported an `introOffer`; without it the purchase is not started (fail closed). Android `{plan, productId, basePlanId, accountToken, offerToken}` - the trial offer's token only when the server says eligible, else the base plan's | `{status: "purchased", jws (iOS) \| purchaseToken (Android), productId}` · `{status: "pending"}` · `{status: "cancelled"}` · `{status: "failed", code: not_allowed\|network\|store_unavailable\|product_unavailable\|already_owned\|eligibility_required\|invalid_request\|unknown}` (`already_owned` → the page runs `restore`; unknown codes read as "did not go through") |
| `restore` | `{}` | iOS `{status: "ok", jws: [..]}` · Android `{status: "ok", purchases: [{purchaseToken, productId, state}]}` (only `purchased` is posted) · `{status: "cancelled"}` (silent) · `{status: "failed", code}` |
| `manage` | `{}` | `{status: "closed"}` when the store's sheet / page closes → the page reloads the status |

Then the page POSTs each item to the attach route (`{jws, csrfToken}` / `{purchaseToken, productId: "membership",
csrfToken}`) and shows `result` (`active` → "Welcome" + reload; `pending`; `inactive` - on restore "nothing found";
`other_account`; `stripe_alive` / `other_store_alive` → "you already have a membership" + Apple's refund link or
"Google refunds it"; `failed` / network → "went through, shows within minutes" + retry).

Differences from H §15: `connect` sends the plan objects of §15.1 (not bare ids); Android `purchase` also sends
`basePlanId`; `manage` sends no `productId`.

**Open (WP4 leftovers, need Jan or other WPs)**
- [ ] Jan: the wording for a Stripe member in the apps - built as "billed outside this app" (H §13.6), not "member via
  the website"; privacy policy §6 names both stores also inside the iOS app
- [x] Referral page "from subscriptions on the website" - not needed: store payments pay too since 2026-12-22
  ([referral-program.md](../referral-program.md))
- [ ] Voucher claim page for store subscribers (H §13.4/§13.5, with
  WP7's voucher defer), the store trial-ending reminder (H §8)
- [ ] Device walk of the paywall with real components (WP5/WP6) - only rendered with a fake user agent so far
- [ ] README D5 / D6 still carry the pre-billing text - H §21 has the proposed revision
- [x] `OfficialRoundResultsGoldenTest` golden files regenerated (2026-12-02): the webpack vendor chunk now carries
  `@hotwired/hotwire-native-bridge` (the paywall's bridge controller), the admin menu gained "Store subscriptions", and
  the base template's live component id moved with it - checked against CI's "actual" output
- [ ] An iOS purchase of a product with an intro offer needs our signed eligibility JWS - so the In-App Purchase key
  (`APP_STORE_SERVER_API_PRIVATE_KEY`) must be configured even while `STORE_BILLING_OFFER_TRIAL` is off

## Stream: polish (2026-12-02, branch `mobile-polish`)

Fixes from testing the release build on the Android emulator against production, then a walk of every open
simulator/emulator item of the other streams. Root causes and what was walked: [polish.md](polish.md).

- [x] **Blank page from a link while the app runs (Android)**: a link, quick action, push or widget tap into the tab
  already in front re-selected it; the reselect listener popped the tab to its root while the link was routed - the
  pushed page got no visit (blank) and the tab stayed broken. Now the tab is selected only when another one is in front
  (`IncomingRouting`, JVM test). iOS was never affected (walked)
- [x] **Community tab band / unpainted tiles (Android)**: a rendering artifact of the emulator's software GPU
  (`-gpu swiftshader_indirect`), not the page - the same AVD and WebView draw it correctly with `-gpu host`; also seen
  on Leaderboards. No code change; review visuals on a `-gpu host` emulator or a phone (development.md)
- [x] **Long native titles**: a short `native_title` on about 30 pages (the menu's label where it fits, else
  `native_app.titles.*`, 6 locales); `NativeTitlesTest` keeps every tab root, every More page link and the static pages
  one tap further within 22 columns (CJK counts double) in all six languages
- [x] Found on the way: the guest avatar on Android showed an "n" (JSON `null` read as text); signing in through
  another account's e-mailed link left the other tabs on the previous account (`auth-state` now reports the account);
  closing the "Set a fresh password?" sheet after a sign-in link put it up again in a loop (the link page now
  redirects an already signed-in owner to the profile)
- [x] Walked (iOS simulator iPhone 17e / iOS 27.2 + Android emulator API 36, local server, fixtures): links cold/warm
  into a never-opened tab, the tab in front, the same link twice, Back; widget tap cold + warm; the four quick actions;
  the 404 error screen; the Add-tab flow on iOS with real saves (recap pushed, Add new time, re-tap with the recap);
  push permission card → OS prompt → on (iOS); the sign-in link guard (another account, and "Sign in to the app?");
  the More page; Download CSV through the one-time ticket (Android: Chrome offers the file); the new titles; a link
  into the tab in front with a sheet up (the e-mailed sign-in link with the code sheet open - the sheet closes, signed
  in, other tabs follow)
- [ ] Needs a real device: everything in the links / push / widget "real device" lists; the Community / Leaderboards
  painting on a real Android GPU (expected fine); quick actions from a real launcher (here: explicit intents and an
  iOS test hook)
- [ ] Shell changes (Android routing, avatar, `auth-state` account on both) reach users only with new builds - the
  waiting Play bundle and the current TestFlight build still have the blank-page bug
- [x] **Top bar of Jan's decision** (stacked branch `mobile-topbar`, PR #533; native-chrome.md "Top bar"): no title
  text, logo → Home, Search / Messages / Notifications or Sign in, ☰ = the More page as a sheet with "Your account"
  from the web dropdown's partial (parity-tested), the player's picture as the Profile tab icon, inner pages Back only.
  Screenshots (iPhone 17e + SE, Android 411 dp + 360 dp, guest + signed in, menu sheet, avatar tab) were handed over
  outside the repo. Found on the way (Android): Hotwire's title came back behind a sheet; a pushed tab-root page (e.g.
  the Puzzles list opened from Home or by the Search quick action) showed the avatar where Back belongs - no Up;
  an app closed right after signing in came back signed out (cookies flushed on sign-in/out now)

### Back navigation (audit 2026-12-02, Android with 0.8 s added latency, iOS simulator)

| Case | Android | iOS |
|---|---|---|
| Back on a pushed page (system back / toolbar Up; swipe-back / Back button) | ✓ the previous page, scroll kept | ✓ the previous page, scroll kept; after Load more **fixed** (see below) |
| Back on a tab's first screen | ✓ leaves the app (by design) | nothing to go back to (by design) |
| A pushed tab-root page (Puzzles list from Home, Search quick action) | **fixed**: Back/Up was replaced by the avatar | ✓ Back kept (left items supplement it) |
| After a form that redirects: Edit profile → profile | ✓ the redirect pops back to the profile (Hotwire: target = previous page) | not walked (edit/delete time not walked on either) |
| After saving a time (recap) | ✓ native-chrome add flow (both walked) | ✓ |
| After a modal (sign-in sheet, menu sheet) | ✓ Back closes the sheet; links in the menu sheet close it and push on the tab | ✓ swipe-down closes |
| After a link / quick action / push into a never-opened tab | ✓ Back → the tab's root | ✓ |
| A link into the tab already in front | **fixed** (was a blank page + broken tab) | ✓ |
| After a tab reset (sign-in/out) | ✓ the other tabs start at their root | ✓ tabs reset (walked); Back on them not tried |
| After `/native/after-sign-in` → `refresh_historical_location` | ✓ Back leaves the app from the Profile root (no gate or login in the history) | by inference from the sign-in walks (no Back tried) |
| After the sign-in link's "Set a fresh password?" sheet | **fixed** (closing it put it up again) | **fixed** (same server fix) |
| After a `replace` visit (add flow, sign-in link) | ✓ | ✓ |

- Walked after the review (Android, host-GPU emulator): sign-in and sign-out from inside the menu sheet (sign-out:
  the welcome page in the current tab, the other tabs start over, the Profile icon back to the person); a language
  switch keeps the sheet (`native_menu` in the new language); Send feedback opens over the sheet, Back closes the
  sheet; the logo from another tab lands on the Hub root of Home (a pushed Home page is popped); a pushed Puzzles list
  in Home keeps Back (JVM-tested `NavButtons.takesNavigationIcon`). Fixed on the way: "Skip to content" showed up
  after a sheet closed (focus fell on it) - hidden in the apps; the Profile tab picture is set again for a new
  activity / scene (`ProfileTabAvatar.forget`). Not walked: iOS sign-out from the sheet, the avatar after an
  activity recreation, edit/delete time and Back, VoiceOver/TalkBack, the guest bar in es/fr/de at 360 dp / on the SE
- [x] **Signing out from the menu sheet on another tab than Home** (both shells): the welcome page lands at Home as its
  root and the tab it came from starts over (it kept the welcome page as its root). iOS takes the `replace_root`
  redirect to Home once the sign-out answered and the push/dismiss transition is over - switching tabs earlier let
  Home's own requests race the sign-out and the remember-me cookie signed the player in again (simulator); Android
  switches to Home when the signed-out page reports it, then restarts that tab (hidden). Walked on both (iPhone 17e,
  R8 release build on the API 36 emulator)
- Pages without a visible `<h1>` in the apps (top bar without titles): Stopwatch got one (apps only); the Hub keeps
  its screen-reader-only greeting (Jan 2026-10-02: a visible one pushed the feed down); Activity calendar, Puzzle
  library and Achievements are named by the player header and its active tab
- [x] **Scroll position on Back (iOS)** - root cause: Back is a Turbo restore visit that fetches the page fresh (no
  snapshot cache: `no-cache` stays while Hotwire iOS is pinned to 1.3.1, #276). A plain scrolled list comes back at
  its place (probe on the simulator: offset restored after the render); pages appended with **Load more** were missing
  from the fresh page, so the restore stopped at the end of page one. `puzzle_load_more_controller.js` keeps the
  number of appended pages and the offset per history entry (Turbo's restoration identifier) and, in the apps, loads
  them again on Back and scrolls there (walked: 4709 px of 6077 restored). The other "Show more" lists (Live
  Components with a `limit` prop: ladders, player times, marketplace, comparison) still come back with their first
  page - follow-up if Jan sees it there
- [x] **Apple Account prompt (iOS) since #524**: our code never asks at launch - the launch listener only reads
  `Transaction.updates` / `Transaction.unfinished`, `AppStore.sync()` runs only on Restore, `AppTransaction.shared`
  only when the paywall connects. Fresh guest launch, signed-in launch and relaunch on the simulator: no prompt. The
  prompt comes from Xcode's StoreKit testing: the device log shows `storekitd` saving the StoreKit configuration
  (`SKTestSession` in `StoreKitBillingTests`, the scheme's `.storekit` file on an Xcode Run) and then `appstored`
  starting `AMSAuthenticateTask` for the sandbox account → SpringBoard's "Sign in to Apple Account" alert, which stays
  up after the tests and so greets the next launch. Builds from TestFlight / the App Store load no StoreKit
  configuration. For the billing stream: `AppTransaction.shared` on the paywall may ask on a device without a local
  app transaction - worth a look on a real device
- [x] **iOS sheets close with ✕** instead of Hotwire's Done (a brand-red circle with a checkmark on iOS 26+, which read
  as "confirm" on the menu sheet): `MspWebViewController` (ModalClose.swift); VoiceOver reads the system "Close"
- [x] **Android "SIGN IN" in capitals** in the guest bar: the action menu text appearance keeps the casing
  (`MspTheme.ActionMenuText`); walked on the R8 release build
- [x] **v5 bar (Jan 2026-12-02)**: the same actions on every page (search, messages, notifications / Sign in, ☰), the
  left slot alone changes (logo on a tab's first screen, Back on a pushed one - decided by the navigation stack in
  both shells, so a blank Add form pushed from another tab gets Back, not the logo). Sheets keep their close and no
  actions. Old builds get the legacy bar (capability `top-bar`). Screenshots `*-v5-*.png` handed over outside the
  repo (iPhone 17e + SE, Android 411 + 360 dp, guest + signed in, pushed puzzle detail)
- [x] Review fixes of #530/#533: the sign-in link's early redirect honours the booked page; a tab's first screen
  whose page brings no logo clears the old one (Android); the More page / Stopwatch `<h1>` only for top-bar shells;
  no `return` on the progression link in the apps; What next? / How progress works / Getting started not twice on the
  More page; cookies flushed off the main thread; R8 release build walked (guest, sign-in, pushed page, sign-out,
  Profile tab picture - the restricted `NavigationBarItemView` tint works minified)
- [ ] **Landscape keyboard over the sign-in sheet (Android, #531 c) - not fixed**: the sheet now opens fully, and in
  portrait Material lifts it above the keyboard; in landscape the keyboard still covers the field. adjustResize does
  nothing in the edge-to-edge sheet window (enforced from Android 15), `decorFitsSystemWindows` is ignored, and IME
  padding / margin on the sheet left it blank or hidden - needs its own look (IME insets inside Hotwire's sheet layout)
- [ ] Found: a density change (`wm density`, display size in the settings - not in `configChanges`) while a visit is
  being proposed crashed the R8 build: `Navigator.route` → "You must call setGraph() before calling getGraph()"
  (Hotwire Android, the old WebView proposing into the recreated activity). Rare for players; for the Android shell
  owner
- Item 8 (if time): the Profile tab picture after an activity recreation ✓ (Android, density change); the bar
  buttons' screen-reader labels ✓ in the accessibility trees (iOS XCUITest, Android uiautomator: Home, Search, Sign
  in, More - each the page's `data-title`), not listened to with VoiceOver/TalkBack; the guest bar in es/fr/de at
  360 dp / SE and edit/delete a time then Back - not walked
- [x] Widget large layout (#531 d): the latest solves in their own `Column` (Glance draws 10 children per Column) -
  builds; not placed on a home screen here
- Reported by the android-quality stream (#531), status here: (a) Search quick action blank with a pushed Puzzles
  page - the front-tab race, fixed in #530; (b) Scanning from the menu opens a blank sheet - not reproduced with the
  menu sheet (the page pushes on the tab, the camera prompt shows); not checked on the old `/more` page; (c) and (d):
  see above

## Stream: android-quality (2026-12-02, branch `android-quality`)

Play Console's two warnings on 1.0.0 (2): `android-quality.md` is the record.

- [x] "DEX code optimisation - obfuscation 1 %": R8 was off. Now `isMinifyEnabled` + `isShrinkResources` with
  `proguard-rules.pro`; 56.7 % of the classes are renamed (Hotwire core's blanket `com.google.**` keep holds the rest).
  APK 26.8 → 10.3 MB, bundle 11.0 → 9.5 MB. The mapping is in the bundle, explicit in the Play upload (`mappingFile`) and
  in the CI artifacts. The pull-request job builds the R8 release
- [x] Native debug symbols: the only `.so` (androidx.datastore) ships stripped, so there is nothing to extract and Play's note stays
  (`debugSymbolLevel` set for future libraries)
- [x] Edge-to-edge warning: every deprecated call is in androidx.activity (`enableEdgeToEdge()` itself, on Android < 15),
  androidx.core and Material. There are none in our code, theme or Hotwire. Library bumps (Material 1.14, activity 1.13)
  do not remove them. It cannot be cleared from our side; it is a warning only
- [x] Real inset bug fixed: in landscape the 3-button nav bar and the camera cutout covered the top bar's buttons and the
  page sides (`SideInsets.kt`, one line in `MainActivity`)
- [x] Emulator walk (API 36, R8 release vs production, guest): see android-quality.md "Verified"
- [ ] Real phone: install the first R8 build from the internal track. Check sign-in (e-mail code + social), a purchase,
  the push card and a push, and App Links. Then confirm Play's obfuscation figure on that upload
- [ ] Found, not fixed here (all also without R8):
  - the search quick action on a warm start with a pushed Puzzles page → blank page (`mobile-polish`)
  - the Scanning sheet stays blank on the emulator
  - in landscape the keyboard covers the sign-in sheet's field
  - the widget's large layout has 11 children in one Glance `Column` (widget)

## Stream: legal-followups (2026-12-03, branch `legal-followups`)

The two follow-ups the legal review of the V2 texts left for later (`LEGAL_TEXTS_V2`, on in production): privacy
sections 21 (competitions and events), 22 (online competitions) and 23 (other data - messages, import, screenshots,
time zone and the rest found in `src/Entity`), plus small additions to sections 10 and 16, in all 6 locales. Terms
unchanged. Details and open points: `docs/features/feature_flags.md` `LEGAL_TEXTS_V2`, `docs/TODO.md`.

## Stream: android-keyboard (2026-12-03, branch `android-keyboard`)

Record: [keyboard.md](keyboard.md).

- [x] Keyboard over the focused field (Android). Sheets: Hotwire keeps the sheet's WebView at its content height inside
  a `NestedScrollView`, so the keyboard only clipped it. Every WebView: Chromium does not reliably scroll the focused
  field into view in this edge-to-edge app (it did in portrait, not on the Puzzles tab in landscape). Fix: `SheetScrollView` (WebView = visible height
  while the keyboard is up), `KeyboardFocus` (focused field into the middle on each resize with the keyboard up), and the
  sheet's top bar steps aside when less than 160 dp is left (phone landscape). JVM-tested in `SheetKeyboardTest`.
  Walked on the emulator: sign-in and sign-up sheets in portrait and landscape (also rotated with the keyboard up), a
  tablet-size display, the Puzzles tab in portrait and landscape, a field in a web modal (the page behind stays),
  drag-to-dismiss unchanged. Not walked: the add-result form (needs sign-in)
- [ ] Real phone: other keyboards (Samsung/SwiftKey, floating), Android 9-14, a foldable, the R8 release build, and
  whether the bar stepping aside in landscape feels right
- [ ] Density-change crash (polish stream, above): the trace from that session is all Hotwire Native
  (`Navigator.route` reads the graph without `isReady()`), so it is upstream. Not reproduced here, and no upstream issue
  exists. No code change and no fork. The trace is in keyboard.md §2, for an upstream report if Jan wants one
## Stream: rc-walk (2026-12-03, branch `rc-walk`)

Claude's walk for M2 (V1-PLAN §6) on an own iOS simulator (iPhone 17, iOS 27.2) and the shared Android emulator
(Pixel, API 36, software GL). Guest flows against **production** (iOS Release build, Android debug build with the
production base URL), signed-in flows against a **local server** on a fixtures copy (fixture accounts, never
production). Simulator-only hooks (a URL-scheme debug link, an XCUITest walk) were not committed. Findings: "Known
issues (RC)" above.

| §6 item | Verified on simulator / emulator | Needs a real phone |
|---|---|---|
| 1 Cold start, tabs, re-tap | ✓ both (prod); first launch offline → "No connection" + Try again ✓ Android | iOS offline (no airplane mode in the simulator) |
| 2 Sign-in | password ✓ both (local), e-mailed code requested ✓ (code not entered), e-mailed link ✗ (#1), sign-out resets tabs ✓ Android, iOS with #6 | Google / Apple / Microsoft / Facebook round trip, https callback |
| 3-4 Add a result | puzzle → Add solving → saved, recap page ✓ iOS (local); form, scan button, Add re-tap ✓ Android | photo from camera / library, the oldest iPhone, edit + delete |
| 5 Stopwatch | page, "Display always on" ✓ both (not in landscape) | lock 2 min / unlock, screen stays on |
| 6 Scanner | opens, camera prompt (Android), deny ✗ (#3) | 10 real boxes per phone |
| 7 Membership | non-member status page, no purchase markup (selling off) ✓ Android; a member account not walked | sandbox purchase, restore, manage (Jan) |
| 9, 13 Share, external links | - | share sheet, in-app browser |
| 10 Airplane mode | ✓ Android (#9) | iOS |
| 11 Background 20 min, bell/chat | - | ✓ needed |
| 12 Dark mode → light bars, large text, landscape | ✓ both (tab roots, a sheet, a pushed page); large text #5; landscape #2, #13; stopwatch and a wide table in landscape not seen | - |
| 14 More page | menu sheet guest + signed in, legal/support/language/log out ✓; puzzle library ✓ Android | - |
| 15 iPad | - | iPad simulator run (not done) |
| 16 Links, quick actions, widget | debug-hook link → right tab with Back ✓; non-app link → browser ✓; quick actions ✓ (iOS from the home-screen icon, warm; Android by intent); widget tap (its URL) → Community live feed ✓ | Associated Domains / App Links verification, widget on the home screen, push |

Walked in English only (no `cs` / `ja` pass). Screenshots: kept locally with the session (not in the repo - they
show real players).

## Stream: rc-fixes (2026-12-03, branch `rc-fixes`, PR #545)

Fixes for Known issues #3, #4, #5, #7, #10, #12, #16 and the new #17 (iOS scanner picture full screen - its fix `allowsInlineMediaPlayback` also came with #541 legal-code; this branch keeps main's line and the simulator confirms the picture sits in the sheet) - design, what was verified and what was left: [rc-fixes.md](rc-fixes.md). New bridge
components `app-settings` (both shells) and `overlay` (Android) - pinned in `NativeContractTest`, rows in
native-chrome.md "Contract". Verified on an own iOS simulator (iPhone 17, iOS 26.1) and the shared Android emulator
against a local server on fixtures; screenshots kept locally with the session.

| Needs a real phone | Why |
|---|---|
| iPhone: "Don't Allow" the camera → message → Open settings → allow → back; the camera picture inline | the simulator's camera ignores a refused permission |
| Android phone: Back with the keyboard up in the search bar (first Back hides the keyboard) | the emulator has a hardware keyboard |
| iPhone: #6 (extra Back after sign-out) | not reproduced on iOS 26.1 |

## Stream: legal-code (2026-12-03, branch `legal-code`)

Code the privacy policy review (PR #539) depends on - the app-side part (F6); the server parts are in
`online-competitions/media-consent-withdrawal.md` and `account-deletion.md`.

- [x] iOS permission texts in 6 locales: the camera names online competitions' photos + live video and the live
  studio, the microphone the live studio (+ the photo picker's video) - `Info.plist` + `*.lproj/InfoPlist.strings`
- [ ] iOS: `allowsInlineMediaPlayback` on the web view configuration (`AppDelegate.swift`) - an iPhone's WKWebView
  honours `<video playsinline>` only with it; the scanner's, the compete page's and the studio's live previews. Built,
  **not verified on a device** (a simulator has no camera) - one line, drop it if the device walk shows no difference
- [x] Android: `RECORD_AUDIO` + `MODIFY_AUDIO_SETTINGS` (+ microphone feature not required). Hotwire Native 1.4.1's
  `WebViewPermissionDelegate` already grants WebView camera/microphone to our own origin (registered origins = the
  tabs' start locations, `NavigatorHost` → `registerStartLocation()`) after the runtime prompt, but denies the whole request when a needed permission is not in
  the manifest - every microphone request (the studio's talk-back) was refused. No shell code needed
- [x] `store/privacy-answers.md`: "Console changes after the legal review" C1-C10 (C9 decided by Jan 2026-12-03: live audio/video = collected, processed ephemerally)
- [ ] Real phones: the compete page (camera preview inline, evidence photos upload) and the studio (camera + microphone,
  one prompt each) on an iPhone and an Android phone; the scanner preview stays inline on the iPhone
- [ ] Consoles (Claude in Chrome): C1-C10 in App Store Connect / Play Console

## Stream: store-library-copy (2026-12-03, branch `store-library-copy`)

Jan (2026-12-03): the listings missed the puzzle library (collections, own info, wishlist, sell/swap, lending), which
matters to every puzzler, plus achievements and the Puzzle Picker.

- [x] Descriptions, all 7 App Store + 6 Play locales: a library sentence in the opening paragraph (after tracking and
  comparing, before the numbers) and a "Your puzzle library" section right after "See your progress": collection with
  your times and unsolved puzzles, notes + My fields, spreadsheet import, wishlist with marketplace offers, marketplace,
  ask to borrow + lending, sell/swap + bring to events, the Puzzle Picker by mood (free filters only). Achievements
  bullet under XP. The Membership paragraph names the collection, wishlist and Picker as free, and "as many collections
  of your own as you like" as members-only. Every feature checked in code/docs (free vs members-only)
- [x] App Store keywords, all 7 locales, with library terms (collection/sbírka, wishlist, swap, library, lend)
- [x] Jan's calls (2026-12-03): Czech "sbírka" everywhere (store texts here; the app UI in the separate `cs-sbirka`
  PR, URLs keep "kolekce"); swap/lend keywords stay; promotional text rewritten in all 7 locales (tracking + progress
  + collection and wishlist, number and claim kept); screenshots: library at frame 2, App Store 10 frames, Play 8
  (`captions.json` "stores", checked by `check.py`, honoured by `compose.py`), new frames library, picker,
  achievements with captions in 6 locales; personal-best left the set
- [x] Age rating answers (Jan 2026-12-03, `store/privacy-answers.md`): Apple 13+ (digital purchases, UGC, messaging,
  social media Yes, contests Frequent, unrestricted web No, never Made for Kids), Play target audience 13-15 / 16-17 /
  18+, IARC with Users Interact + In-App Purchases; purchase-history rows Yes (#524). 1.1 lowering in docs/TODO.md
- [ ] Captures of the three new frames (02-library, 06-picker, 08-achievements) with the final UI (step 3 of the road to launch)
- [ ] Upload with the next listing run (updating-listings.md step 4); nothing uploaded from this stream

## Stream: tabbar (2026-12-03, branch `mobile-tabbar-c`)

Record: [native-chrome.md "Tab bar"](native-chrome.md#tab-bar-jans-pick-2026-12-03-proposal-c). Jan's pick: proposal C
on both platforms ("i like coral disc and i like own user avatar").

- [x] Phosphor icons (MIT, notice in both apps), outline idle → fill selected; Add = coral disc (still a labelled tab);
  Profile = the player's picture with a coral ring when selected, the person glyph for a guest. Generated by
  `tools/store-assets/tabs/build_tab_icons.py`
- [x] iOS: system UITabBar kept; idle glyphs #4B566B, selected glyph #E5484D, selected label #C22B2F (Jan's call
  2026-12-03, 4.6:1 - AA; with Increase Contrast the glyph too); a failed picture download is retried with backoff; images set before
  Hotwire's tabs reach the bar (the iOS 26.1 glass bar breaks its labels when all tabs' images change later).
  Unit tests `TabBarTests` (choice per iOS generation, every asset bundled, ring canvas)
- [x] Android: white bar + hairline, whole-item tile #FFE1E1 (71 x 64 dp at most - narrower on items under 72 dp, checked
  at 320 dp; 20 dp corners), 11 sp labels (dark #2B3445 on the tile, 10.2:1), 36 dp Add disc,
  Material's pill off, colours baked into the drawables (the restricted-API tint call for the picture is gone). JVM
  test `TabBarStyleTest` (selectors, WCAG ratios, ring geometry)
- [x] Walked, iOS simulator (iPhone 17 iOS 26.1, iPhone SE 3rd gen iOS 26.1, iPhone 17 iOS 27.2; Debug against a
  local server on fixtures): guest and signed in, every tab selected, dark-mode phone (light bar, as designed), de /
  fr / ja (SE too), the largest accessibility text size (the bar does not grow - system behaviour), VoiceOver labels
  unchanged ("Home" … "Profile"), Add re-tap → fresh form, a cold start while signed in (picture on Home without
  visiting Profile)
- [x] Walked, Android emulator (Pixel API 36 at 411 dp and 360 dp): guest and signed in, every tab, dark mode (light
  bar), de / fr / ja / es / cs at 360 dp, 200 % font size (ja, fr - the bar's labels keep their size, Material 1.12), Add re-tap → fresh form
- [ ] **Differs from the mockup** (Jan to judge on his phones): iOS idle **labels** stay the system's near-black on the
  Liquid Glass bar (no API greys them; the icons are grey); iOS 27 `prominentTabIdentifier` not used (it moves Add
  out of the bar without its label); the iOS selected label is darker than the icon (#C22B2F vs #E5484D - Jan's call
  for AA, side by side in the stream's label-compare image)
- [ ] Not seen on any simulator: iOS 17.4-18 (no runtime on the Mac; CI builds on the newest) - 18.0-26.0 show the
  outline tinted in the label's coral when selected (no fill: UITab has no selected image there), 17 outline / fill. Needs a real
  older iPhone or a downloaded runtime
- [ ] Not walked: sign-out turning the picture back into the guest glyph (both platforms - the code path is the old
  one's: `profileImages = nil` / `item.icon = ic_tab_profile`)
- [ ] Real phones: the coral on Liquid Glass over real content, the Large Content Viewer (long press at accessibility
  sizes), TalkBack on the tile, a photo picture with the ring
- [x] Follow-up (Jan 2026-12-03, branch `tabbar-android-gap`): one icon → label gap per platform - every icon (glyphs,
  disc, picture ring) ends on one line: iOS 4 pt (was 6 / 2.3 / 3), Android 5 dp (was 19 / 9.5 / 12); Android disc
  36 → 34 dp, labels moved up. Measured on the iPhone 17 (26.1) simulator and the 411 dp emulator, also 360 dp

## Stream: signin-link-fix (2026-12-03, branch `signin-link-fix`)

Known issue #1 (RC walk). Server only - every shipped build is fixed by the deploy. Root cause and the change:
links-and-quick-actions.md "Where the link lands in the apps". Walked against a local server on a fixtures copy (own iOS
simulator iPhone 17 Pro / iOS 27.2 with a temporary URL-scheme hook standing in for the universal link, the shared
Android emulator with a `-Pmsp.linkHost=localhost` debug build; nothing of the walk committed):

| Flow | Android | iOS |
|---|---|---|
| Before: link asked for in the sheet, account with a password | ✗ loop `/native/after-sign-in` ↔ refresh (reproduced on the unfixed server, ~150 requests in 2 s) | ✗ "No connection" - seen with the landing fix already in (plain POST); the unfixed server was not run on iOS |
| Link asked for in the sheet (sent at once) | ✓ profile, Home signed in (hub), Add form, Back ×2 shows the profile again then the root | ✓ profile, Home / Community / Add signed in, one Back → profile as tab root |
| Link asked for in the Home welcome sheet (Profile tab never opened) | - | ✓ profile, Home signed in |
| Link from outside ("Sign in to the app?" + tap) | ✓ | ✓ (Turbo form) |
| Legacy account (link → "Set a fresh password?") | ✓ unchanged (sheet) | ✓ unchanged (plain POST, the page in place); through Turbo the prompt was lost - hence `turbo_submit` |
| Password in the sheet (`/native/after-sign-in` → refresh) | ✓ unchanged | ✓ unchanged |
| 6-digit code in the sheet | ✓ unchanged | ✓ unchanged |

On iOS the Turbo submit was needed on top of the landing: with the plain POST the profile loaded and the other tabs
signed in, but "No connection" covered it (most likely the cut-off Turbo visit reported as status 0 - the shell maps
that to "offline" and sends no beacon; inferred, not logged). A first Turbo version (submit at once on `turbo:load`) was cut off by the
second visit and showed "Sign in to the app?" (one tap from the profile) - hence the 0.8 s settle. The same Turbo form
on Android left a blank screen, so Android keeps the POST.

Seen on the way, not changed (sheet path, older than this fix): on the Android emulator a code sign-in once lost the
profile's `auth-state` report (`bridgeDidIgnoreMessage`, the gate's restore visit rendered the profile under the gate's
URL) - no top bar and Home stayed a guest until re-tapped; the next code and password runs were fine.

## Stream: paywall-layout (2026-12-03, branch `paywall-layout`)

Jan's Android purchase test: the paywall's plan cards squeezed the name to a third of the width (store display name +
note + trial line in six short lines), the trial was easy to miss. The paywall now has the web membership page's look:

- **Trial box** (the web's `free-trial-offer`): only when `trial_eligible` (server) renders it and the store's MONTHLY
  product carries the intro offer (`offersTrial`) shows it - "Try membership free for 1 week" (store period, `Intl`),
  a sub-line, **"Then 150,00 Kč a month" as large as the title right above the button** (Apple 3.1.2(a)), "Start my free
  trial" (buys the monthly plan with the trial: Android the trial `offerToken`, iOS the server-signed intro eligibility -
  `purchase` takes `data-store-subscription-plan-param`), small print on auto-renewal and cancelling in this app's own
  store (iOS never names Google Play). Then "or subscribe right away".
- **Plan picker** as the web: name + "2 months free" pill (yearly, only when the store's yearly price ≤ 10× monthly) +
  note on the left, the amount with the period under it on the right, the trial line a full-width row under; the
  store's `displayName` is no longer shown (every plan is the membership). Dark button "Subscribe · <price of the
  picked plan>". No trial → "Choose your plan" and the picker only, as the web for a non-trial visitor.
- No outer card below 576 px (`.store-paywall-offer`); the web page's card lives in `membership.html.twig`, unchanged.
- The temporary trial diagnostic (#549, `NativePaywallReportController` + `reportTrialDiagnostic()`) is removed.

Verified in headless Chrome with a fake `store-subscription` adapter (Android- and iOS-shaped answers, trial / no trial /
server-eligible but no intro offer) at 360, 390, 430 px in cs, en, de: layout, labels, and that the trial button with
the yearly plan picked asks for `monthly` + `trial-monthly` (Android) / an intro eligibility JWS (iOS). Not walked on a
device. Tests: `InAppMembershipTest::testTheTrialBoxIsTranslatedAndNamesOnlyTheAppsOwnStore` (6 locales × both apps).

## Stream: build-number (2026-12-03, branch `build-number`)

Testers could not tell builds apart: the menu said "app version 1.0.0" for every TestFlight / Play build.

- **User agent**: the shells now send `MySpeedPuzzling iOS/1.0.0; build/1116;` / `MySpeedPuzzling Android/1.0.0;
  build/1123;` (iOS `CFBundleVersion`, Android `versionCode`; built in `ios/MySpeedPuzzling/AppUserAgent.swift` and
  `android/.../AppUserAgent.kt`, each with a unit test). The version token is unchanged (frozen contract §5.3, the edge's
  app matching, the old servers' `appVersion()` regex); the build is a separate token after it, digits only.
- **Server**: `PlatformDetector::appBuild()` (only the token right after our prefix, so an Android WebView's own
  `Build/AP3A…` never counts; null for older builds) and `appVersionWithBuild()`; the menu / More page line shows
  "app version 1.0.0 (1123)", older builds keep "1.0.0"; Sentry tag `app.build` (only when known); `app_build` in the
  `/native/visit-error` log. `NATIVE_APP_MIN_VERSION_*` still compares the marketing version only. The JS markers
  (`app.js`, `live_entry.js`, `live_results_controller.js`, `native_bridge.js`) are substring tests - unchanged.
- **Not changed**: the widgets' own requests (`MySpeedPuzzling iOS/<version>; widget`) and the push registration's
  `appVersion` (the phones list) - separate contracts.
- **Verified**: PHP tests (`NativeContractTest`, `NativeMorePageTest`, `NativeChromeTest`, `NativeAppSentryTaggerTest`),
  Android `AppUserAgentTest`, iOS `AppUserAgentTests` on a simulator built with `CURRENT_PROJECT_VERSION=1116` (the built
  Info.plist carries `CFBundleVersion` 1116). The iOS debug app on a simulator (iOS 27.2) sent
  `… MySpeedPuzzling iOS/1.0.0; build/1116; Hotwire Native iOS; Turbo Native iOS; bridge-components: [...]` to a local
  capture server. Android not run on the emulator (unit test only). Not walked on a device.
- **Jan, before the first build with it goes to testers**: check that the production bot-blocker / CrowdSec rule for
  app traffic still lets `MySpeedPuzzling iOS/1.0.0; build/1116; Hotwire Native iOS; …` through (the prefix is the
  same; only a rule anchored on `<version>; Hotwire` would miss it).

## Stream: signout-profile-tab (2026-12-03, branch `signout-profile-tab`)

Jan, real phone, Android 1.0.0 (1123): signed in as A, signed out from the menu sheet - the top bar and the Add tab were
signed out, but the Profile tab showed A's profile.

- **Root cause** (Android shell, known issue #18): `MainActivity.startOver` reset only tabs whose navigator
  `isReady()`. After an **activity recreation** (Android ended the app in the background - e.g. while the player read
  the sign-in e-mail - and restored it; or a font size / language / density change, which `configChanges` does not
  cover) the FragmentManager brings back every tab opened before with its pages, but Hotwire Android 1.4.1 builds a
  tab's graph only when it is first selected (`setCurrentNavigator` → `initControllerGraphIfNeeded`), so those tabs
  were "not ready" and skipped. Selecting the tab later restored its old back stack: A's public profile, rendered for
  a guest. Not the avatar / tab bar change (#546/#547), not the sign-out page.
- **Fix** (shell only, no server change): such a tab gets its graph built while hidden (`setCurrentNavigator` to it and
  back), then `Navigator.reset()` once it is ready (`TabStartOver`, `TabStartOverTest`). The same gap hid guest pages
  after a sign-in and the previous account after an account switch - fixed by the same change. A server-only fix is not
  possible: the stale WebView never asks the server, and its page cannot tell which tab it sits in.
- **Builds**: needs a new Android build; 1.0.0 (1123) keeps the bug. iOS is not affected (no state restoration: an
  ended app starts cold); the same sign-out flows were walked on the iOS simulator.
- **Verified** (emulator API 36, debug build against a local server, fixture players): restore case before ✗ / after ✓
  (Add → guest gate, Profile → guest gate, guest icon); sign-out from Home, from Community and from the Profile tab's
  own menu sheet, with password, 6-digit code and e-mailed link sign-in ✓ (also before the fix - those were never
  broken); sign-in as B afterwards → Profile shows B. iOS simulator (iPhone 17e, iOS 27.2, XCUITest walk, not
  committed): sign-out from the Profile tab's menu sheet and from Home → Add and Profile on the guest gate, the guest
  icon back; sign-in as B → Profile shows B. Not on a real phone yet. Screenshots before/after were handed over.

## Stream: push-soft-ask (2026-12-03, branch `push-soft-ask`)

Jan's real iPhone (2026-12-03): pushes work once allowed, but the only way to allow them was the card on the
notifications page - never found, no push for a chat message. iOS asks only once per install, so a soft ask at
meaningful moments (push-notifications.md "Asking for permission"). Server/web only - uses the existing `push` bridge
messages, **no new app build**.

| What | State |
|---|---|
| Sheet `push/_soft_ask.html.twig` + `native-push` mode `ask` (only `undetermined`, 30 days after shown, never on the web) | built |
| Moments: after a sent chat message (composer + new conversation), opening a conversation with replies, fresh recap of a player with favorites | built |
| Allow after a saved time switches on `followed` (off by default) - **Jan's call** to keep or drop | built |
| Texts 6 locales (`native_app.push.ask.*`) | built |
| Tests `PushSoftAskTest`, `PushSoftAskScriptTest` | green |
| iOS simulator (iOS 26.1, Debug, local stack): message sent in a conversation without replies → sheet → Allow → OS dialog → Allow → `push_device` row (APNs sandbox); granted → no sheet later; fresh install: fresh recap of a player with favorites → sheet after the XP card → Not now → a conversation with replies stays quiet; fresh install: profile → Message → start-conversation modal → Send → the modal closes, then the sheet (one backdrop) → Not now leaves the page clean | verified 2026-12-03 |
| Android emulator (API 36, `.debug`): conversation with replies → sheet → Allow → Android 13+ prompt → `push_device` row (FCM); cleared data: message sent → sheet → Not now → a conversation with replies stays quiet; cleared data: fresh recap → Allow → prompt → registered + `followed` on, other switches untouched | verified 2026-12-03 |
| Real phones | not yet - with the next TestFlight / Play build (server-side only, works with today's builds that advertise `push`) |

## Stream: topbar-badges (2026-12-03, branch `topbar-badges`)

Known issue #19. Count badges on the top bar's Messages and Notifications - design and contract: native-chrome.md
"Top bar" (Unread badges). New bridge name `nav-badges` (pinned in `NativeContractTest`), `button` gains the fields
`badge` / `badgeLabel` and the event `badges`; new endpoint `GET /native/unread-counts`. Needs new builds of both apps;
older builds keep the unread icons and get no live update.

Jan's decisions + review of #555 (2026-12-03, same branch): brand coral #FE696A with a bold white number (2.8:1,
documented); the Messages count also counts pending message requests to the player - web header and apps from the
one query, live for the request's recipient, `BlocklistCanaryTest` + accept / decline tests; a Mercure replace sends
only its own badge; the foreground fetch's 15 s are shared by all pages; Android attaches the badge only to an
existing action view, in queue order.

- Server: counts from the web header's own queries; tests `NativeChromeTest::testTheTopBarCarriesUnreadBadges` (+
  guest, stream), `BlocklistCanaryTest::testABlockedPlayersMessagesAreNoUnreadBadgeInTheApps`.
- Shells: unit tests `NavBadgesTests` (iOS), `NavBadgesTest` (Android) - text rule 1-9 / 9+, label, store, contrast.
- Verified 2026-12-03 (fixture player, a second player sending through the real send route; own Mercure hub - the
  shared dev hub allows only `localhost:8080` as CORS origin), iOS 26.1 simulator and Android emulator (API 36):
  badges 2 / 9+; a message sent while Home is open → badge live; counts changed while the app was in the background →
  right after foreground (`/native/unread-counts`, seen with the change made in the database only, no Mercure);
  opening the conversation clears Messages; the notifications page clears the bell on another tab's already loaded
  bar without a reload (shared store); VoiceOver / TalkBack labels ("Messages, unread: 1", back to "Notifications" at
  0 - Material's badge detach leaves an empty description, `ToolbarBadge.speakTitle`). Not seen: iOS 17/18's
  custom-view badge (no runtime on the Mac), real phones.

## Night 2026-12-04 - review round as product owner (Claude, Jan asleep)

Jan (2026-12-04 ~01:00): "review, improve, UX, UI, native feel, architecture, multiple reviews with different angles -
if you do not break the web you have my permission to keep improving the apps overnight". Rules kept: the web output
unchanged (golden/byte-identical comparisons in every PR; three deliberate web improvements in #567 named below), the
add-result form walked on web + both apps before merge, every PR reviewed by an independent agent before the merge,
Jan's fixed decisions untouched (tab bar C, top bar v5, coral badges, light only, soft-ask rules).

**Reviews** (reports kept in the session scratchpad, findings carried into the PRs or docs/TODO.md): iOS native feel
(17 findings), Android native feel (18), architecture/robustness/security (10), in-app UX walk on both platforms (24),
then a release QA walk of the merged result.

**Merged + deployed**
- **#561 server robustness**: `myspeedpuzzling:store:reconcile --store=…` (Google Play reconciled hourly on lily since
  2026-12-04 - a failed Play acknowledge is retried before Google refunds; App Store after its release), the
  acknowledge failure is a warning; `schemeFallback` in the native social sign-in `begin` answer; JS error beacon for
  the apps (`POST /native/js-error`, apps only, first report of an error per hour = a Sentry issue "JavaScript error in
  the app", max 30/h); `NATIVE_APP_MIN_BUILD_IOS/_ANDROID` (off) + the widget/unread JSON exempt from the update gate.
- **#562 Android shell**: white surfaces (no Material lilac) + hairline under the top bar; notification channel
  importances (messages/together high, marketplace/events default, catalogue/followed low) with descriptions in 6
  locales; splash held until the first page (cap 2.5 s); top bar pre-filled with the tab's last buttons (no blink);
  push taps through a non-exported alias (other apps can no longer open paths in the app; logout/sign-in-link/native
  paths refused); no latch to the custom scheme after a cancelled social sign-in; tab re-tap scrolls to the top; no
  notification for the conversation on screen; drag handle on sheets.
- **#563 iOS shell**: launch screen held until the first page draws (cap 2.5 s), spinner after 0.35 s, Puzzles /
  Community / Profile loaded in the background after the first paint (Add stays fresh); iOS 26+ pages scroll under the
  glass tab bar (insets, iOS 26.1 double safe-area workaround; iOS 17/18 unchanged); no banner for a chat push of the
  conversation on screen; `schemeFallback`; bridge messages only from our main frame; push installation id in the
  Keychain (this device only, migrated once); re-tap / logo scrolls to top; Large Content Viewer; destructive confirm
  style (data attributes, no template uses it yet); sheet grabber.
- **#566 server native feel**: pull-to-refresh off on ~90 clock/live/chat/form routes (+ Android: once a form is
  touched); no link sheet / selection on UI links and cards (text stays selectable); press states on rows and cards;
  iOS ☰ menu as a half-height sheet, account rows restyled, Log out higher, sentence case; haptics (switches, failed
  form, chat send, favourite/wishlist - never on the time forms); QR images open outside the app (share sheet); web
  "Back to …" links hidden in the apps; profile sub-tabs replace instead of stacking; phone wording on photo fields;
  no Compare pill on recap/Messages/Notifications; notifications empty state with an action; unread dots in the
  Messages list; welcome copy leads with tracking + library + community; Android password sharing with the website.
- **#567 in-app flows**: chat composer no longer jumps under the top bar on iOS (**also the web**: the fit test uses the
  chat, not the document); add-form pickers open above the keyboard on Android (`native_keyboard_fields_controller.js`,
  scroll/size only); search results fill the room above the keyboard; stopwatch "Completed! Add time" primary, Reset
  small with a confirmation; Edit profile: name/photo/country first, developer sections collapsed; puzzle list filters
  behind "Filters (n)" + whole-card tap; full-screen barcode reader; statistics opens on the newest month with a
  counted result when the current month is empty (**also the web**, explicit month URLs untouched); no
  autocapitalize/autocorrect on handles, codes, e-mails (**also the web**, attributes only); library toolbar.
- **#569 release QA fixes**: iOS sign-out from the ☰ sheet on another tab left Home blank (older shell behaviour,
  bisected: not #566) → `animated: false` on the sign-out landing (server, reaches every build); a page loaded again in
  the apps starts at the top (Android Add re-tap opened the fresh form at Save); Android badge placed again on layout
  (Messages count after sign-out → sign-in; in 1.0.0 (1146)).

**Check on a real phone** (simulators/emulators cannot): launch screen → page on mobile data, glass tab bar on iOS 26/27
incl. the add form with the keyboard, long press on cards, press tint, haptics, in-chat push silence, push tap from
the tray (background + killed), notification channel sounds on a phone that had 1.0, splash on Android, password
autofill with the Play-signed app, the full-screen scanner reading a real barcode, Back on a scrolled list.

**Open from the night** (docs/TODO.md): iOS recap after Save sometimes opens mid-page (not traced); the JS beacon's
first catch - `ChunkLoadError` (WEB-HJ/HK/HM) was Google Play's pre-launch robot leaving pages mid-load, not a deploy: the
beacon is quiet while a page is left or hidden and logs chunk loads at info (native-chrome.md "JS error beacon");
R2-9 system photo picker (touches the add form), R2-7 page transitions, R3-5 end-to-end shell tests, R3-7 TestFlight
job's silent Xcode fallback, R3-10 path configuration refresh on foreground, R4-2 brand focus on a slow connection (done 2026-12-28),
R4-18/R4-23, R1-10 stopwatch wake lock on iOS, R1-11 app-icon badge.

## Stream: native-you-page (2026-12-05, branch `native-you-page`)

Jan's feedback round on the ☰ (Variant 1, #575): too much in one sheet. Three ways to take the player's own items out
were mocked up on real templates (branch `menu-split-mockups`, not merged: A = a "You" sheet from a bar button on the
profile, B = the tiles on the profile page, C = the Profile tab opens a "You" page); **Jan picked C** (his own idea).

- **Built** (native-chrome.md "You page", "Menu sheet"): server only - the shells in the stores (1159/1167) get it with
  a deploy. Shells with the native top bar (`top-bar`): the Profile tab's start URL and its sign-in gate (once signed
  in) land on `/native/{locale}/you` (`NativeYouController`, apps only) - player row → own profile (pushed), "Your
  account" tiles + Membership + the two chips, Log out; the ☰ sheet keeps Moderation, Explore, Learn, language, help
  and legal (Delete account included). Older shells keep the profile + the full `/more`. Link counts (fixture member):
  ☰ 51 → 34, the You page 17.
- **Edit profile in the apps** saves with `data-turbo-action="replace"` (app-only, the web's HTML byte-identical): from
  the You page Back went to the stale form after saving (You → form → profile); now the profile replaces the form.
  From the profile the shells still pop back to it.
- **Tile columns**: `native_menu_controller.js` measures again when the menu's width changes - on iOS the You page,
  a tab's first page, kept one column for good (seen 3 of 3 times in the mockup walk; two columns with the fix).
- **Verified** (iOS simulator iPhone 17 / iOS 27.2 and the Android emulator, debug builds of main's shell code against
  a local server, fixture member Sarah, moderator John, guest): guest ☰ and Profile gate; sign-in from the gate lands
  on the You page (tab icon = initial); player row → profile with Back, a sub-tab and Back; re-tapping the tab pops to
  the You page; slim ☰ (member, moderator); Edit profile → Save → profile, Back → You (both shells), from the profile
  → Save pops to it; pull-to-refresh reloads the You page; own name in the Home feed opens the profile in Home; Log
  out on the You page → Home welcome, Profile tab back on the gate with the guest icon; largest text (iOS AX5, Android
  2.0) one column. Not on a real phone yet.
- **Later**: docs/TODO.md "the Profile tab's You page" (the ☰ further after Jan's feedback round; the tab's label).

## Stream: app-links-account-emails (2026-12-06, branch `app-links-account-emails`)

Jan, TestFlight 1191 (production build), iOS Mail: the e-mail confirmation link opened Safari. Cause: `/verify-email` (and
`/password-reset/{64 hex}`) were never in the AASA / Android filter - live file and Apple's CDN copy checked once on
2026-12-06 (22 components: puzzle, result, profile, `/login-link/check`). Both are now on `NativeAppLinks::ROUTES` (Me
tab), shells' Debug host guard covers them too. Details: links-and-quick-actions.md "E-mailed account links".

Verified: `EmailedAccountLinksTest` (links from the mails as sent; confirmation and reset with both app user agents,
signed out / another account), `NativeAppLinksTest`, the mails in Mailpit from a local server (direct site links, no
redirect), iOS `LinksAndSignInTests` (simulator, 12 passed), Android `IncomingLinksTest` (5 passed) + debug APK build.
Not walked: the Android emulator (shared lock held by another stream the whole time) and a real phone - iOS needs no
build (AASA via Apple's CDN, delayed), Android needs the next build (manifest).

## Later phases

See README.md phases 2-7.
