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
| D5 | **v1 has no purchase UI in the apps**, permanently (not a server toggle): no prices, plans, vouchers, trial/referral CTAs, membership upsell links. **Guarded in the controllers, not only templates**: checkout start, billing portal, voucher redemption, free-trial start and referral pages refuse app user agents; a canary test requests those routes with both app UAs. Members who paid on the web keep their benefits (membership is per account) | Apple 3.1.1/3.1.1(a), Play payments §4, Apple 2.5.19 (no switching business behaviour on after review) | research C, V |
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
5. **Native chrome + auth** - Profile tab / native buttons replace the web header in the apps (navigation §4.14 action ids),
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
- **Removed where the tab bar already does it**: logo (Home tab), guest Sign in / Register icons (Profile tab gate),
  "+" add (Add tab), My profile in the avatar menu (Profile tab), guest bell, Hub / Puzzles / Players in the menu.
- **Kept**: search, messages, notifications bell, the avatar menu (statistics, library, edit profile, sign out…), the
  site menu - native buttons for them are phase 5.
- **Moved into the site menu** (the topbar is gone): Send feedback, the language switcher, a member's Membership link
  (status only, D5). Moderators and admins keep the topbar for their queue menu.
- **Modal pages** (sign-in funnel, terms, privacy) render without any header - the native sheet has its own bar.
- Guest tabs that need an account start on a sign-in gate; signing in returns through `/native/after-sign-in` →
  `/refresh_historical_location` (Hotwire's historical locations) so the modal closes and the tab reloads into the real
  page - only at the end of a Turbo form submission; loaded as a page it goes to `/native/tab/profile` (never a loop,
  links-and-quick-actions.md "Where the link lands in the apps"); sign-out lands on the welcome page as a new tab root. Details: STATUS.md "App UX in the shells".

## App Store / Play pre-submission checklist

- [ ] No purchase UI or purchase route reachable in the apps (D5 canary green)
- [ ] Account deletion reachable in-app (5.1.1(v)); revoke the Sign in with Apple token on deletion (store it at sign-in)
- [ ] Report + block on every user-generated content surface (1.2): profiles, results/photos, chat, marketplace, comments
  - 2026-12-02: report on profiles, result comments and listings + admin queue and e-mail ([../content-reports.md](../content-reports.md));
    finish photos are owner-only. Open: ratings, an admin action that clears an avatar / bio / comment
- [ ] Demo account + Notes for Review (multiplatform membership explained, no purchase in app) - the four review
  accounts: [releasing.md "Store review demo accounts"](releasing.md#store-review-demo-accounts)
- [ ] Apple account type (Individual vs Organization) confirmed; EU trader status in both stores
- [ ] Privacy nutrition labels / Play data safety, privacy policy URL, age rating, export compliance (`ITSAppUsesNonExemptEncryption = NO`)
  - 2026-12-02: support page `/en/contact`, privacy/terms/support reachable in the apps, GA off in the apps,
    privacy policy + Terms draft (apps, processors, children) **waiting for Jan** - STATUS.md "Store review readiness"
- [ ] Guests can use the app without signing in (5.1.1)
