# Mobile apps - status

The record of progress. Decisions and phases: [README.md](README.md).

## Jan's to-dos (long lead time first)

- [x] Google Play Console personal developer account created 2026-12-02 (developer name "Jan Mikes" - "Jan Mikeš" was taken)
- [ ] Play: identity verification (submitted 2026-12-02, waiting), trader status (pick trader, as on Apple), Android device check (sign in to the Play Console app on a real Android phone once - borrowing one is enough), contact phone
- [ ] Recruit 15+ Android testers (Google accounts) for the 14-day closed test
- [ ] EU trader disclosure: Apple already declares **trader** (since 2025-12); Google Play still to declare - same answer
- [x] Xcode: `sudo xcode-select -s /Applications/Xcode.app/Contents/Developer && sudo xcodebuild -license accept && xcodebuild -runFirstLaunch && xcodebuild -downloadPlatform iOS`
- [x] App id `com.myspeedpuzzling.app` confirmed by Jan 2026-12-01 (permanent on both stores)
- [x] Apple: Individual account (team `XBVR8YE2W6`), program + Paid Apps agreements re-accepted 2026-12-02, bundle id registered, App Store Connect app record "MySpeedPuzzling" (SKU `myspeedpuzzling-ios`, primary language en-US) created 2026-12-02
- [ ] Apple membership renews 2026-12-03 - keep auto-renew on (agreements lapse with it)
- [ ] App Store Connect API: "Request Access" (Account Holder, accepts the API terms), then a Team key
- [ ] Later: App Store Connect API key (for CI uploads), Play service account JSON (for CI uploads)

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
- [ ] iOS shell on simulator
- [ ] Android shell on emulator
- [ ] Hotwire iOS #274 / #276 checked against our forms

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
- [ ] Social sign-in buttons hidden in the apps until the hand-off exists (D8) - not done
- [ ] Device check: guest Add / Profile tabs start on the sign-in modal as a tab root - does Hotwire present it well?
- [ ] Open: a shared HTML edge cache (none today) could still hand a stored web variant to an app - add `Vary` / skip
  app UAs at the edge before HTML caching is switched on

## Later phases

See README.md phases 2-7.
