# Mobile apps (iOS + Android)

Goal: MySpeedPuzzling in the App Store and Google Play with the least possible overhead for a single developer.
One codebase (the website), thin native shells, new web features reach the apps without a store release.
Started 2026-12-01. Progress and open items: [STATUS.md](STATUS.md). Research: [research/](research/).
Releasing: [releasing.md](releasing.md). Store listings (numbers, texts, screenshots, upload):
[store/updating-listings.md](store/updating-listings.md). Guide to share with testers (install, update, version,
reporting): [testers.md](testers.md).

## Decisions (2026-12-01)

| # | Decision | Why | Source |
|---|---|---|---|
| D1 | **Hotwire Native** on both platforms (iOS 1.3.1, Android 1.4.1, pinned) | Drives the site's own Turbo; native features = Stimulus bridge components; per-URL behaviour from server JSON; native tabs/stack/modals help Apple 4.2 | research B, V |
| D2 | **Start both shells fresh** from the official templates; delete the Dec 2025 prototype (`ios/`, `android/`, their workflows, `src/Services/Billing/*`, the two purchase-verification controllers, `native_billing_controller.js` together with its template branches and translation keys). **`membership.platform` stays** until the payments phase (D6 wants a source field there) | iOS has no Xcode project and does not compile against 1.3.1; Android pinned to 1.2.4 with a crashing scanner activity; billing is three broken stubs | research A, V |
| D3 | Keep web seams: `PlatformDetector`, Twig `is_*()` helpers, `app.js` detection + SW skip, live-entry native work. Rework: `is_web()` header gate, restore-visit reload in `app.js`, scanner native-first branch, membership templates | Still correct and tested; the reworked ones break the app or show purchase UI | research A |
| D4 | **Native tab bar** (Jan): the navigation rework's D1 set **Home · Puzzles · Add · Community · Profile** (`docs/features/navigation/README.md`). Tab start URLs are locale-free redirect endpoints `/native/tab/{home,puzzles,add,community,profile}` - the server picks the locale (profile, else the WebView's Accept-Language) and the destination page, so destinations change without a release. Tab titles are native strings in the 6 locales (device language). Tab set changes = store release (rare). **Jan confirms the set before the first upload.** | Jan 2026-12-01: "native bar if it risks the rejection, puzzle, add and consider more like profile" | Jan, navigation D1 |
| D5 | **v1 has no purchase UI in the apps**, permanently (not a server toggle): no prices, plans, vouchers, trial/referral CTAs, membership upsell links. **Guarded in the controllers, not only templates**: checkout start, billing portal, voucher redemption, free-trial start and referral pages refuse app user agents; a canary test requests those routes with both app UAs. Members who paid on the web keep their benefits (membership is per account). **The referral program is shown from app version 1.3.1 on** (Jan 2026-12-22, [referral-program.md](../referral-program.md) "In the apps") | Apple 3.1.1/3.1.1(a), Play payments §4, Apple 2.5.19 (no switching business behaviour on after review) | research C, V |
| D6 | Selling in the apps is a **later phase**; on iOS the safe answer is IAP (StoreKit, Small Business Program 15%), on Android Play Billing (10%+5%); one `membership` row stays the source of truth | 3.1.3(b) literally requires IAP; US link-out fee unsettled | research C, V |
| D7 | Ordinary web features ship freely; **app-visible business/behaviour changes** (selling, new members-only areas, anything gated on the app UA) ship with a new binary + Notes for Review | Apple 2.5.19 / 2.3.1(a) | research V |
| D8 | Social login runs in the system browser session (ASWebAuthenticationSession / Custom Tabs) with a one-time token hand-off into the webview ([social-sign-in.md](social-sign-in.md), built 2026-12-02); e-mailed sign-in link via universal links / App Links | Google blocks OAuth in embedded webviews | research B, V |
| D9 | Google Play: **personal** account (Jan) → 12 testers opted in for 14 consecutive days in a closed test before production | Jan; Play rule for personal accounts | Jan, research C |
| D10 | iOS project generated from a text spec (XcodeGen `project.yml`), never a hand-edited `.pbxproj`; CI = GitHub Actions (public repo, free macOS runners) + fastlane / Gradle Play Publisher | Replicable, reviewable, no Xcode GUI knowledge needed | own call |

## Phases

Android is the long pole (14-day closed test), iOS is blocked until Xcode is set up - so server + Android go first.

0. **Prep** - toolchains (Xcode license, JDK 21, Android SDK + emulator), remove the prototype (D2), this doc.
1. **Walking skeleton** - server: `/native/path-configuration/{ios,android}_v1.json`, `/native/tab/*` redirects,
   `/native/welcome`; apps: 5 tabs, guest browsing on emulator/simulator against local Docker; the web header is still
   rendered in the apps (until phase 5). Check: Add as a tab root (login-gated form) and the Hotwire iOS 1.3.1 open
   bugs #274 (redirect chain) and #276 (snapshot cancels form response) on our forms.
2. **First Play closed-test build** (milestone, as early as possible):
   - D5 purchase guard merged and **deployed to production** + canary test;
   - social sign-in buttons hidden in the apps until the hand-off exists (password + e-mail code work);
   - production bot-blocker / CrowdSec check with the real Android and iOS user agents;
   - release signing (Play App Signing upload key), confirmed app id, Play app record, data safety, content rating,
     minimal listing; upload to the closed track; 12+ testers opted in -> **14-day clock starts**.
3. **CI** - build + unit + UI smoke tests on PRs touching `ios/`, `android/`, native server code; signed builds uploaded to
   Play internal/closed track and TestFlight from `main` (manual dispatch). Xcode version pinned to what GitHub runners
   offer.
4. **iOS TestFlight** - once Xcode is set up: simulator, signing (App Store Connect API key), TestFlight.
5. **Native chrome + auth** - Me tab (`profile`) / native buttons replace the web header in the apps (navigation §4.14 action ids),
   social login hand-off (D8), universal links / App Links for the sign-in link.
6. **Store review + launch** - full listings, screenshots (simulator / headless Chrome), icons (ComfyUI), the
   pre-submission checklist below; App Store review; Play production application after the 14 days.
7. **Native extras** - push notifications, share, native scanner only if the web scanner is not good enough.
8. **Payments** (later, Jan decides) - IAP + Play Billing or US link-out; `membership.platform`/source field.

## Web chrome in the apps (2026-12-02)

Until native chrome exists (phase 5) the apps show the website's header, slimmed (`base.html.twig`, web output
unchanged):

- **Title**: the native bar shows `<title>`: in the apps without " – MySpeedPuzzling" and only the part before the first
  " – "; a page can give its own `native_title` (tab roots: the tab's word). Hotwire Native convention - the bar is the
  page's title, short.
- **Removed where the tab bar already does it**: logo (Home tab), guest Sign in / Register icons (Me tab gate),
  "+" add (Add tab), My profile in the avatar menu (Me tab), guest bell, Hub / Puzzles / Players in the menu.
- **Kept**: search, messages, notifications bell, the avatar menu (statistics, library, edit profile, sign out…), the
  site menu - native buttons for them are phase 5.
- **Moved into the site menu** (the topbar is gone): Send feedback, the language switcher, a member's Membership link
  (status only, D5). Moderators and admins keep the topbar for their queue menu.
- **Modal pages** (sign-in funnel, terms, privacy) render without any header - the native sheet has its own bar.
- Guest tabs that need an account start on a sign-in gate; signing in returns through `/native/after-sign-in` →
  `/refresh_historical_location` (Hotwire's historical locations) so the modal closes and the tab reloads into the real
  page - only at the end of a Turbo form submission; loaded as a page it goes to `/native/tab/profile` (never a loop,
  links-and-quick-actions.md "Where the link lands in the apps"); sign-out lands on the welcome page as a new tab root. Details: STATUS.md "App UX in the shells".
- **The guest Home** (the Home tab signed out): a drifting wall of puzzle covers, Sign in / Create an account, today in
  the community - guest-home.md (redesign 2026-12-07).

## App Store / Play pre-submission checklist

Refreshed 2026-12-07 by the App Store readiness audit (App Review Guidelines of 2026-10-16). **done** = in the repo and
checked, **open** = code or doc work still to do, **Jan** = console, phone or production - only Jan can do or confirm it.
Guideline numbers in brackets.

**Binary (iOS)**
- [x] done - iPhone only (`TARGETED_DEVICE_FAMILY: "1"` on the app **and** the widget target, `ios/project.yml`; the
  project-wide value alone lost to XcodeGen's preset, so builds up to 1337 claimed the iPad too - found at the submission
  2026-12-14, `ios/check-iphone-only.sh` guards every build): screenshots for the 6.9" iPhone only
  (1320 × 2868 or 1290 × 2796, portrait), no iPad set. App Review may still open it on an iPad in compatibility mode.
- [x] done - `ITSAppUsesNonExemptEncryption = NO` (HTTPS only): no export compliance question per build.
- [x] done - Usage strings in 6 locales: camera, microphone, photo library and, since 2026-12-07, **adding to the
  photo library** (`NSPhotoLibraryAddUsageDescription` - the share sheet's "Save Image" of a result card or QR code,
  WebKit's "Save to Photos"; iOS requires the key for any write to Photos) [2.1, 5.1.1(ii)].
- [x] done - Privacy manifests: the app declares UserDefaults (CA92.1, since 2026-12-07 - `InstallationId.swift`), the
  widget too; no tracking; Hotwire Native 1.3.1 uses no required-reason API [5.1.2].
- [x] done - Push: `aps-environment` = production in Release; no background modes (none needed) [2.5.4].
- [ ] **Jan** - a **new build from main after the 2026-12-07 audit PR** (the plist and the manifest are in the binary):
  Actions → iOS → `production`; pick a build named "MySpeedPuzzling", never "MSP Sandbox" (releasing.md).
- [ ] **Jan** - on a phone with that build: Sign in with Apple (App Review tries it), a push, the widget, a universal
  link, "Save Image" from a result card's share sheet (STATUS "Road to launch" 1, device-only checks) [2.1].

**Purchases** [3.1.1, 3.1.2, 2.1(b)]
- [x] done - no web purchase route or link in the apps (D5, `NativeAppPurchaseCanaryTest`); the paywall shows the
  store's prices, the period, auto-renewal and how to cancel, Restore, Terms of Use and Privacy Policy
  (`membership/native_store.html.twig`).
- [x] done - Terms of Use link at the end of every App Store description (2026-12-07; fr-FR is at 3,986 of 4,000
  characters).
- [x] done - on production: `STORE_BILLING_ENABLED_IOS=1`, `LEGAL_TEXTS_V2=1`, `STORE_BILLING_ACCEPT_SANDBOX=1`
  (the `.env` default; read from the running container 2026-12-07, `STORE_BILLING_ENABLED_ANDROID=1` too) - with the
  switch off the app shows no paywall and the attached subscriptions cannot be found (2.1(b)). Re-check on submission day.
- [ ] **Jan** - version 1.0: both subscriptions added to the version, each with its review screenshot and note "Me tab →
  Membership", state "Ready to Submit" (billing-runbook.md Apple 7, 14); Paid Apps agreement active.
- [x] **Jan** - the trial: `STORE_BILLING_OFFER_TRIAL=1` stays on in production - **Jan accepted the risk 2026-12-07**
  instead of waiting for the iOS 17/18 sandbox spike (billing-runbook.md "Then, before the trial is switched on"). The
  risk: on iOS 17/18 StoreKit may ignore `allowIntroductoryOffer: false`, so a player our server marks not eligible (had
  the web trial or a membership) could still get the store's free week on Apple's purchase sheet. Our paywall shows
  the trial line only to eligible players either way. The spike stays worth doing on any iOS 17/18 phone; if `false` is
  ignored there, keep the trial Android-only.
- [ ] **Jan, after the approval** - Streamlined Purchasing off; the Production test notification again; lift the
  reconcile pause (billing-runbook.md Apple 10, 12).

**Accounts and privacy** [5.1.1, 4.8]
- [x] done - guests use Home, Puzzles and Community without an account [5.1.1(v)].
- [x] done - account deletion in the app: Me → Settings → Delete account, and ☰ → Delete account; the Sign in with
  Apple token is revoked on deletion [5.1.1(v)].
- [ ] open - the deletion is confirmed by an e-mailed link that opens in the browser (`confirm_account_deletion` is not
  an app link); App Review cannot read the demo mailbox, so the notes ask them to delete an account of their own. A
  confirmation inside the app would remove the risk (code change).
- [x] done - privacy policy, terms, support and data deletion reachable in the app (☰, Edit profile) and in the
  listing; support page `/en/contact` with `support@myspeedpuzzling.com` [1.5, 5.1.1(i)].
- [x] done - Sign in with Apple shown wherever the other social logins are (same component) [4.8].
- [x] done - App Privacy "Other Data" (App Functionality, linked, no tracking) covers the year of birth - confirmed by
  Jan 2026-12-07 (it is for age-group filters); no change in App Store Connect (privacy-answers.md).
- [x] done - "Sign in with Apple for Email Communication": `mail.`, `notify.`, `news.` and the apex registered by Jan
  2026-09-29 (auth-hardening/setup-apple.md §4). Since SES (2026-10-14) Apple's DKIM path carries it: Easy DKIM signs
  with the From domain (`d=mail.…` / `notify.…` / `news.…`), the envelope is `bounce.<domain>` (not registered, SPF path
  unused). Checked 2026-12-07: 78 mails to `@privaterelay.appleid.com` since the switch, all delivered, none bounced.
- [x] done - Apple Individual account, EU trader status in both stores, age rating 13+ saved (privacy-answers.md).

**User-generated content** [1.2]
- [x] done - Terms with zero tolerance accepted at sign-up; Report on profiles, result comments, listings and chats;
  Block on profiles and chats; message requests; every report e-mailed and queued ([../content-reports.md](../content-reports.md)).
- [x] done 2026-12-12 - **result comments** (home feed phase 4, live 2026-12-11): Report and Block from a comment's ⋯
  menu, the author deletes their own, an admin removes any (`docs/features/home-feed/phase-4-comments.md`); **puzzle
  Q&A** (phase 5, live 2026-12-11): Report and Block from the ⋯ menu of a question, answer or tip, the author deletes
  their own, an admin removes any, Q&A text never reaches a guest with a name (`phase-5-puzzle-qa.md`). Both are in the
  App Review notes' 1.2 part (3,931 characters, room for the password line) and in `store/privacy-answers.md`.
- [ ] open - an admin action that clears an avatar / bio (today SQL); Report on ratings.

**Review information** [2.1, 2.3.1]
- [x] done - `ios/fastlane/metadata/review_information/notes.txt` (2026-12-07): native parts, demo accounts, paywall,
  deletion, UGC - under 4,000 characters with room for one line typed by hand; never a password in the file.
- [x] done 2026-12-07 (secrets set by Jan) - `APP_REVIEW_DEMO_USER` / `_PASSWORD` = **`app-review-expired@`** (the paywall and a sandbox purchase are
  what App Review must test); after the last metadata upload add the line `Lifetime account password: …` at the end of
  the Notes in App Store Connect by hand (a later upload with the demo secrets overwrites the Notes - add it again).
- [ ] **Jan** - final 6.9" screenshots in 6 locales (store/updating-listings.md) [2.3.3].

**Submission day (iOS 1.0), in order**
1. Production: the switches above; sign in once as each demo account on production (the password works, no e-mail
   banner). Nothing new that shows players' content to others (a photo or UGC flag - docs/features/galleries.md D14;
   galleries and event photos have no flag since 2026-12-08) is switched on while the review runs.
2. The new build from main processed in TestFlight; the phone checks above passed on it, and **signed in as
   `app-review-expired@`, Me → Membership shows the paywall with both prices** (one check for the switches, the
   products and a leftover sandbox subscription).
3. GitHub environment `app-store`: `APP_REVIEW_DEMO_USER` / `_PASSWORD` = the expired account (both secrets, before
   the upload - `notes.txt` names that account). Actions → *Store listings* → App Store `version`, dry-run, then upload
   (texts, notes, demo account; screenshots with artwork).
4. App Store Connect → 1.0: the build, both subscriptions, App Review Information (sign-in required, contact), the
   Notes' hand-typed line, release **manually**, then *Add for Review*.
5. After the approval: Streamlined Purchasing off, the Production test notification, the reconcile pause lifted, the
   release on launch day.

**Google Play**
- [x] Merchant payment method verified 2026-12-07
- [x] Production access granted 2026-12-17; first public release 1.2.0 (build 1577) live the same evening;
  App access with `app-review@` and the pre-launch report with `play-review@` (releasing.md).
