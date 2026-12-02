# Mobile apps - status

The record of progress. Decisions and phases: [README.md](README.md).

## Road to launch (reconciled 2026-12-02 evening - read this first)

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

**1. Finish implementation (Claude, now → ~Dec 5)**
- [x] Merged + deployed: shells #520, links/verified callback/quick actions #525, native chrome #522, push #521, widget #523, no trial wait #526
- [ ] Purchases #524 (rebasing onto main, last big PR) → merge
- [ ] Review demo accounts #527 → merge → create the 4 accounts on production (credentials: Jan's `~/Documents/myspeedpuzzling/review-accounts.md`)
- [ ] CI caching/reliability PR, store-listing runbook + metadata upload workflow PR → merge
- [ ] Production secrets in Infisical (prod + sandbox): `APNS_PRIVATE_KEY`, `FCM_SERVICE_ACCOUNT_JSON`, then the store billing ones (billing-runbook.md)
- [ ] lily (needs Jan's OK, asked 2026-12-02): sandbox `.well-known` passthrough, `/webhooks/` router without the bot-blocker, `myspeedpuzzling:store:reconcile` cron
- [ ] Store consoles (Claude in Chrome, Jan only for passwords/approvals): Play subscription `membership` (monthly/yearly, trial offer, prices incl. £5/£50) + RTDN Pub/Sub; App Store Connect subscription group + products + intro offer + Server Notifications V2 URLs; sandbox purchase on both → then `STORE_BILLING_ENABLED_IOS/_ANDROID=1`
- [ ] Fresh builds with everything: TestFlight (workflow_dispatch `ios.yml`, Jan approves the `app-store` environment) + Play internal (`android.yml`, `play` environment)
- [ ] Claude's device walks (V1-PLAN §6) on simulator/emulator + the open device-only checks of each stream (STATUS stream sections): iOS Add-tab re-tap, push permission card, widget tap, links via Apple/Google association, social sign-in https callback round trip → then `NATIVE_AUTH_HTTPS_CALLBACK_*` on

**2. Jan's review round (~Dec 6-8)** - on his iPhone (TestFlight) and Android phone (Play internal): visual feedback only,
including the top bar variant (`NATIVE_TOP_BAR_VARIANT`, default 1). Also before testers: **approve the legal drafts**
(`LEGAL_TEXTS_V2=1` - nothing sells and no store review without it).

**3. Fixes + final store assets (~Dec 8-10)** - visual fixes; final screenshots from production in the release build
(frame 1 = Evening in Pisa chart; consent: Simona, Wiktor, Tereza, Riina + Puzzl__inge pending Jan's outreach), 6 locales,
replace the 2 DRAFT screenshots in Play; App Store listing + App Privacy answers; refresh numbers.

**4. Testers (~Dec 10)** - Play **closed test** with the testers from `~/Documents/MSP Android testers.csv` (12+ needed,
~30 ready; Google requires **14 days** of closed testing before production access) + TestFlight for iOS testers. Jan
says go before anyone is invited.

**5. Store submissions** - Play: apply for production access ~Dec 24 (after 14 days), Google review up to ~7 days;
App Store: submit ~Jan 4-5 (review notes + demo accounts `app-review@…` member, `app-review-expired@…` for the purchase
test). Launch Tue 2027-01-12.

**Not in 1.0** (docs/TODO.md): "Rate this app" prompt, Xcode Cloud, Insights frames (Insights not public), Simona's
App Store Connect invite loop (retry with a fresh invite later).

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
  listings and the report e-mails' recipient; no personal address in public, `ContactControllerTest` guards it), report/block, account deletion, ideas, legal links. Not deployed:
  production still serves the prototype; switch every `support_url.txt` (now `/en/faq`) after the deploy
- [x] Privacy / Terms / Data deletion / Support reachable in the apps: end of the app menu + Edit profile
  (`_legal_links.html.twig`)
- [x] Google Analytics off in the apps (`is_web()`; Jan can veto) - privacy-answers.md updated (Tracking: No)
- [x] "Report" on profiles, result comments, marketplace listings + admin section + e-mail
  ([../content-reports.md](../content-reports.md)); migration `Version20261202010348` (new table only)
- [ ] **Jan approves** the privacy policy + Terms draft (all 6 locales; until then behind `LEGAL_TEXTS_V2`, off - turn
  it on before any store review): apps section 19, children section 20 (no minimum age), reports kept after the
  reported player's deletion (section 18), Seznam removed, Turnstile + jsDelivr added; Terms split into general
  (account, children, community rules with "as soon as we can", your content) / the Stripe membership terms (shown on
  the web only) / final
- [x] Reviewer URLs on production (GET, Safari desktop + iPhone UA, 2026-12-02): `/en/contact`,
  `/en/privacy-policy`, `/en/puzzle-tracker-app`, `/en/faq` all 200 (plain curl too, that day)
- [ ] Open: an admin action that clears an avatar / bio / result comment; report on ratings; feature-request
  comment reports have no queue (content-reports.md "Open")

## Branch review fixes (2026-12-02, review of PR #520 before the merge)

- [x] **B1** privacy policy + Terms drafts behind `LEGAL_TEXTS_V2` (off): the web keeps the texts in force (main's,
  only the contact address is the one support address) until Jan approves; drafts in `*_v2` keys
  (`docs/features/feature_flags.md`)
- [x] **Jan's calls of 2026-12-02** (in the drafts, still behind the flag until he approves them as a whole):
  **no minimum age** - children below their country's age of digital consent (15 CZ, 16 some EU, 13 US) use
  MySpeedPuzzling with a parent's or guardian's permission, a parent may create and manage the account (Terms "Your
  account", privacy section 20 "Children", Art. 8 GDPR, no marketing to children; `Value\MinimumAge` removed);
  reports: **"as soon as we can"**, no hour promise in public (the App Review notes say 24 hours); **reports about a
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
- [ ] **Open: tabs after sign-out** keep their signed-in pages until refreshed or navigated (only the tab you signed out
  in starts over). Proper fix is in the shells: reset every tab to its start URL when the site signals an auth change
  (a bridge component or a path property) - needs a store release
- [ ] Open: a 4xx/5xx visit shows Hotwire's native "Error loading page" (e.g. a deleted puzzle) - a native error view
  with Retry / Back, or a rule that renders the site's own error page
- [ ] Open: Android logs `bridgeLoadBlockedForUntrustedOrigin` on every page - the Hotwire Native bridge does not load
  on Android for the debug host (check the trusted-origin setting for the production host before relying on bridge
  components there)
- [ ] Open: after "Add time" the result page is pushed over the form (Back = an empty form); a `replace` rule for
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
  `routeWhenTabSettled`. Built and unit-tested on both platforms; the tap after the rebase is not yet walked on a
  simulator or emulator
- [ ] Real phones (iPhone + the Android phone): place the widget, wait one refresh, tap it
- [ ] First TestFlight run with the extension: automatic signing should register `com.myspeedpuzzling.app.widget`
  itself (the App Store Connect key is Admin). If the archive step fails on the extension's profile, register the App ID
  once in the developer portal (no capabilities)
- [ ] Lock-screen accessories (iOS) checked in the build only, not placed on a lock screen

## Later phases

See README.md phases 2-7.
