# Mobile apps - the binding v1 plan

Written 2026-12-02 by the chief reviewer. It turns research A-H into one plan that agents execute as work packages.
Why each call was made: [research/G-review.md](research/G-review.md). Billing build spec:
[research/H-billing-verification.md](research/H-billing-verification.md) - **where H and this plan differ on a billing
detail, H wins**; H was still being written when this plan was finished (its verification, sequence and trial sections
were empty), so the work packages below name the H section they wait for.

Tags as in G: **[R]** re-fetched by the reviewer on 2026-12-02 · **[U]** unverified · **[J]** judgement.

## 0. Decided (Jan, 2026-12-02) - not open any more

Billing decisions carry H's own labels (H §0, J1-J5); this table does not renumber them.

| Decision |
|---|
| **Both apps sell membership through the stores' own billing in their first public release.** No "Android billing in 1.1" |
| Billing is built **in-house**. No RevenueCat, also not as a fallback |
| **In-app prices = web prices** (150 Kč / 1,500 Kč, €6 / €60, the web's USD price), each mapped to the closest store price point. Known cost: an in-app sale in a VAT country nets roughly a quarter less than a web sale (G finding 9) |
| **The web free trial exists in the apps too.** How: H §8 (server-side trial, store intro offer, or both) |
| **VAT:** no VAT handling on web sales today; if that ever changes, the price stays and the margin drops. The stores remit VAT on in-app sales |
| The store account token is a UUID derived from the player id (H §10.1) |
| Native tab bar: Home · Puzzles · Add · Community · Profile (D4) |
| Store screenshots use production data with consenting hero accounts |
| The icon is the exact logo plus gloss |
| As little work as possible, but it must feel good |

## 1. Definition of done for "v1 in both stores"

v1 is done when **all** of this is true on one launch day:

1. **Both apps are public**: "Ready for Distribution" in App Store Connect and released to production on Google Play,
   in the 6 languages, on the same day (L).
2. **Membership can be bought, restored and managed in both apps** through StoreKit / Play Billing at the web's
   prices; a purchase makes the same account a member on the web and in the other app within a minute; a web (Stripe)
   member is a member in the apps and never sees a paywall; the trial works as H §8 specifies.
3. **No web purchase path is reachable in the apps** (Stripe checkout, billing portal, plan switch, vouchers,
   referral): the canary test is green on `main`.
4. **Every website feature is reachable in the apps or opens cleanly in the browser** - no dead tap, no page that
   hangs into an error screen (the route lists of WP13 are complete and tested).
5. **It does not read as a website in a frame**: no web header, hamburger or footer in a v1 binary; native bar
   buttons; localized native error and alert screens; no dark bars around a light page; no colour flash at launch.
6. **The device walk (§6) passes on a real iPhone and a real Android phone**, signed out and signed in, in English
   and one other language, on the release builds that are submitted.
7. **Review obligations are met**: account deletion in the app with the store-subscription notice, report and block
   on every user-content surface, privacy policy and terms reachable in the app and on the paywall, privacy labels
   and Data safety that match the binaries, two demo accounts, Notes for Review.
8. **Operations are in place**: the store webhooks reach production through the bot-blocker; a player's store
   subscription is visible and re-syncable on `/admin`; unsynced and doubled subscriptions raise a warning; the
   runbook exists; the native contract (§5.3) is pinned by a test.

Not part of v1: push notifications (1.1, D11), a native barcode scanner, link-outs to the web checkout, an in-app plan
switch, the review prompt, dark mode, widgets.

## 2. Release sequence

Anchors: **M** = PR #520 merged and deployed to production. **B** = the day the closed test has 12 opted-in testers
(the 14-day clock starts). **L** = launch day. Calendar dates assume M = Fri 2026-12-04 and B = Mon 2026-12-07; every
date moves with its anchor.

### 2.1 What sets the pace

**Billing, not Play's 14 days.** About 23.5 agent days of billing work (server, two components, trial, consoles,
end-to-end) sit before both submissions; run in three lanes that is about 12 working days to "verified end to end".
The Play clock (14 days + up to 7 for the production application **[R]**) runs in the background and ends at about the
same time - but only if it starts **now**. So:

- **The first Android bundle carries the Play Billing library and nothing else of billing.** Play unlocks product
  creation once a build with the library is published "to any track, including the internal test track" **[R]**. No
  `store-subscription` bridge component in that build, so the server never offers it a paywall.
- **Not the full billing UI in the first build.** It does not exist yet; waiting for it would cost the clock about
  three weeks; and a half-working paywall in front of testers on production is worse than none.
- **The paywall arrives as an update inside the running closed test.** Play's requirement counts testers and
  consecutive days, not builds; it encourages updates and asks what changed. It is **silent** on whether a new build
  affects the clock and on whether production access is tied to the tested build - both **[U]**, no evidence either
  way. If Play objects, the fallback is to keep testing the billing build for the days it asks.
- **Apply for production access at B+14 whatever the state of billing.** Access is a permission; the first production
  release is the billing build, created when it is verified.

### 2.2 Timeline

| When | Date (if M = 12-04, B = 12-07) | What | Gate |
|---|---|---|---|
| now → M | 12-02 → 12-04 | WP0 lands and is committed; WP1 (library-only bundle, bundled path configuration, golden file, CI green); merge #520 | G-M |
| M → B | 12-04 → 12-07 | Jan: device check on the Android phone, Play app record, first bundle by hand to **internal**, then closed; testers opt in (WP3). WP2 part 1 (app traffic through the bot-blocker) verified on the real phone | G-B |
| B | 12-07 | **Clock starts.** Payments profile linked, subscription products created (WP8). TestFlight internal continues | |
| M → M+5 | → 12-09 | WP4a (ledger, projection, rules, bridge contract). Shell lanes: WP12, WP11, WP13 native parts. Web lane: WP11w, WP12w, WP13w | |
| M+5 → M+11 | → 12-15 | WP4b ‖ WP4c ‖ WP4d, WP7 (trial), WP5 (iOS component), WP6 (Android component), WP10 (terms, privacy, labels), WP14, WP15. One closed-test update with the native chrome (testers see progress) | |
| M+11 → M+15 | → 12-19 | **WP9 end to end on the sandbox host**: iOS sandbox purchases through TestFlight, Android license testers on the internal track. WP2 part 2 (store webhooks) verified | |
| M+15 → M+17 | → 12-21 | Billing server live on production (dark until a binary advertises the component); terms and privacy policy live; **closed-test update with the paywall** (all closed testers are license testers); TestFlight external to invited testers. Device walk round 1 (§6) | G-TF |
| B+14 | 12-21 | **Apply for production access** on Play | |
| M+17 → M+20 | → 12-24 | Fixes, device walk round 2, screenshots from the final builds (WP18). **Submission freeze**: iOS 1.0 with both subscriptions → App Review, manual release | G-AS |
| ≤ B+21 | ≤ 12-28 | Play grants production access ("usually seven days or less" **[R]**). Create the production release from the tested billing build → Play's review (duration undocumented, plan a week) | G-PP |
| M+20 → M+34 | → 01-07 | Review rounds. Budget **one iOS rejection round**. WP20 (push, for 1.1) starts here | |
| **L** | **Tue 2027-01-12** (M+39) | Release iOS by hand, Play production at 100%, website badges and Smart App Banner, posts (`store/launch-plan.md`) | all DoD |
| L+7 → L+14 | | 1.1: push notifications; whatever testers and reviews found | |

**Slip rule.** L is the first Tuesday or Wednesday after both stores have approved and the device walk has passed on
the approved builds. If billing is not verified end to end by M+17, L moves a week for each week of slip. If one store
is approved and the other is stuck for more than 7 days, launch the approved one alone and add the other as a second,
smaller wave.

**What can shorten it:** nothing safely. What lengthens it: Play identity verification still pending; a payments
profile that takes days to verify **[U]**; the holidays (whether App Review slows down is **[U]**); a 4.2 or 3.1
rejection round.

### 2.3 Gates - what must be true before each step

| Gate | Must be true |
|---|---|
| **G-M** merge #520 | WP0 committed by its agents; WP1 done; `test.yml`, `android.yml`, `ios.yml` green; the golden file updated; the canary green |
| **G-B** first closed-test build | G-M deployed; billing library in the bundle, **no** billing component; guests can browse; password and e-mail-code sign-in work on the real phone; photo upload and the web scanner work on the real phone; no bot-blocker challenge on app traffic (WP2 part 1); privacy policy URL live and reachable from Google's side; account deletion and report/block reachable in the app; Play: Data safety, content rating, target audience, App access (demo account), trader status. **Not** required: native chrome, billing UI, deep links |
| **G-TF** TestFlight external / closed-test paywall build | Billing server on production; store webhooks verified against production (WP2 part 2); products created and "ready"; terms of service cover store purchases; privacy policy updated; all closed testers on the license-tester list; TestFlight external by invitation only; microphone usage string and camera grant in the build (WP12); demo account in the Beta App Review form |
| **G-AS** App Store submission | DoD 2-8; WP4-WP15 done; both subscriptions attached to version 1.0 with review screenshots; Paid Apps agreement, tax and bank complete; Small Business Program enrolled; App Privacy says Purchases = Yes; Notes for Review rewritten (WP10); iPad pass done; device walk round 2 passed on the exact build |
| **G-PP** Play production | 14 days served and access granted; Data safety says Purchase history = Yes; subscription disclosures on the paywall; the web deletion URL in Data safety; payments profile active; the production release is the tested billing build; listing in 6 locales |

## 3. Who owns which files (so the packages can run in parallel)

Several agents commit to one branch. A package may edit files outside its lane only by handing the edit to the lane's
owner. Commit with `git commit -- <paths>`.

| Lane | Owns | One agent at a time |
|---|---|---|
| **iOS** | `ios/**`, `.github/workflows/ios.yml` - hot: `AppDelegate.swift`, `SceneController.swift`, `project.yml`, `Info.plist` | yes |
| **Android** | `android/**`, `.github/workflows/android.yml` - hot: `MspApplication.kt`, `MainActivity.kt`, `build.gradle.kts`, `AndroidManifest.xml` | yes |
| **Web chrome** | `templates/base.html.twig`, `templates/native/**`, `assets/app.js`, `assets/native_bridge.js`, `assets/styles/**`, `assets/controllers/native_*`, `src/Controller/Native/**` (not billing), `src/Services/Native/NativePathConfiguration.php`, `tests/Controller/Native/**` | yes |
| **Billing** | everything new under `src/**` with `Store` in its name, `src/Entity/Membership.php`, `src/Services/MembershipManagement.php`, `templates/membership/**`, `src/MessageHandler/DeletePlayerHandler.php`, `src/EventSubscriber/NativeAppPurchaseGuardSubscriber.php`, `tests/NativeAppPurchaseCanaryTest.php`, `assets/controllers/store_subscription_controller.js` | 4a alone; then 4b, 4c, 4d in parallel on disjoint files |
| **Docs and store** | `docs/features/mobile-apps/**` (README and STATUS: one editor at a time), `ios/fastlane/metadata/**`, `android/fastlane/metadata/**`, `tools/store-*/**` | no |

Shared by everyone: `translations/messages.*.yml` - append only, each package under its own key prefix
(`native_app.<topic>.*`, `store_subscription.*`), all 6 locales in the same change. **Known limit of the shared
checkout:** `git commit -- <path>` takes the whole file, so one agent's commit would carry another's half-finished
keys. Therefore translation files are never left dirty: add the keys for all 6 locales and commit them in the same
step, and check first that `git diff translations/` shows only your own keys. If it shows someone else's, wait or
ask. The same holds for `README.md` and `STATUS.md`. Every new native feature is one new
file per platform; the only shared edit is its registration line, made by the lane owner.

Rules that hold for every package: native features only through bridge components the shell advertises; migrations are
generated, never written, and Jan runs them; state changes go through Messenger handlers; `CLAUDE.md` checks after PHP
changes; the add-result form is not changed.

## 4. Work packages

Effort = agent days including tests, without Jan's device time. "Parallel" names what it can run next to.

### WP0 - Finish what is in flight (4 agents, running)

- **Scope:** UX polish (guest gates, top bar, sign-out), D8 social sign-in, submission readiness (support page, legal
  links, privacy policy draft, report buttons, reviewer URLs), visuals (icon, splash, feature graphic, compositor).
- **Acceptance:** everything committed, nothing left dirty in the tree; `ZzScratchWalkTests.swift` removed or
  committed on purpose; `MinimumAge` and `SupportContact` placeholders flagged for Jan (§7); the report feature has an
  admin queue; **the agents are told that the apps now sell** (their review notes, privacy answers and storyboard
  assumptions are stale - WP10 rewrites them, they must not finalise the old texts).
- **Effort:** theirs. **Blocks:** G-M.

### WP1 - Merge-ready, and the first bundle with the billing library only

- **Scope:** add `com.android.billingclient:billing-ktx:9.1.0` **[R: current version]** to the Android app, with no
  component and no code that touches it; generate both bundled `path-configuration.json` files from
  `NativePathConfiguration` and pin them with a test (today they hold only the default rule and nothing refreshes
  them); make `NSAllowsLocalNetworking` Debug-only; update the pending golden file.
- **Files:** `android/app/build.gradle.kts`, `android/app/src/main/assets/json/path-configuration.json`,
  `ios/MySpeedPuzzling/path-configuration.json`, `ios/project.yml`, one new PHP test.
- **Depends on:** WP0 committed. **Parallel:** WP2.
- **Acceptance:** the merged manifest of the release bundle contains `com.android.vending.BILLING`; the user agent of
  that build does **not** contain `store-subscription`; the test fails when a route is added to `MODAL_ROUTES` without
  regenerating the bundled files; all three workflows green; first launch in airplane mode then online shows the
  sign-in funnel as a sheet.
- **Effort:** 0.5 d.

### WP2 - The bot-blocker and the edge, for apps, reviewers and the stores

- **Scope (sidecar repo and lily, not this repo):** (1) **App traffic**: real iOS and Android app user agents,
  WebView requests and the shells' own requests (path configuration, Android's redirect check) pass without a
  challenge; decide how a challenge is presented if one ever fires in an app (a page the WebView can show, not a 403
  that becomes the native error screen). (2) **Store servers**: `POST /webhooks/app-store` and
  `POST /webhooks/google-play` are never challenged or rate-limited away; same for `/.well-known/*`. (3) **Reviewers**:
  the support, terms and marketing URLs open from Apple's and Google's networks; Play's pre-launch crawler can sign
  in with the demo account. The **privacy policy URL** belongs to part 1: Play asks for it before the first
  closed-test release.
- **Depends on:** nothing. **Parallel:** everything.
- **Acceptance:** part 1 - a walk on the real Android phone and an iPhone on mobile data, 30 minutes signed out and
  signed in, no challenge, sidecar logs read afterwards; `curl` of the privacy policy URL from outside returns 200.
  Part 2 - Apple's "Request a Test Notification" and Play's "Send test message" both arrive at production and are
  logged. Part 3 - `curl` of the other three public URLs from outside returns 200; the Play pre-launch report shows screens behind the sign-in.
- **Effort:** 1 d. **Blocks:** part 1 G-B, part 2 G-TF, part 3 G-AS. All of it is **[U]** today.

### WP3 - Play Console setup and the start of the closed test (Jan, with an agent for the texts)

- **Scope:** identity verification done, device check on the phone, trader status, app record
  `com.myspeedpuzzling.app`, Play App Signing on, the first bundle uploaded **by hand to internal testing** (this is
  what unlocks products), then a closed-testing release; minimal listing; Data safety and content rating as the build
  is on that day; App access with the demo account; the Google Group as tester list; opt-in link sent with the "what
  to try" list.
- **Unverified:** whether Play reviews the first closed-track release before testers can opt in, and for how long
  (**[U]**; the internal track is available at once). If it does, B moves by that many days - upload on the first
  possible day.
- **Acceptance:** Play Console shows ≥ 12 opted-in testers (aim 18-20); "Monetize → Products → Subscriptions" is
  available; the Play service account can upload from CI.
- **Effort:** Jan 3-4 h, agent 0.25 d. **Blocks:** B.

### WP4 - Billing server (spec: H §10-§17)

H is the spec. This plan adds **one requirement** and **three proposals for H to accept or reject** (H §12, §17):

- **Requirement:** entitlement is written only after our server has read the subscription from the store's API. A
  notification or a client message never writes membership by itself. (F and H's data model already point this way.)
- **Proposal 1 - where signature verification can come last.** When the store API's answer carries an account token
  that equals the signed-in player's token, a forged client message or notification can only trigger a re-read of the
  truth. On those paths local verification of Apple's JWS and of Google's push token is defence in depth and may be
  built last.
- **Proposal 2 - where it cannot.** When no matching token comes back (a purchase made outside the app, an orphaned
  row, "Restore purchases" in general), the only proof that *this device's store account* owns the subscription is
  the signed transaction the device hands over. There signature verification **is** the trust boundary and is built
  with that path, not after it.
- **Proposal 3 - orphaned subscriptions.** A ledger row whose player was deleted can be claimed through "Restore
  purchases" by a new account that proves ownership as in proposal 2. Without it, a player who deletes the account,
  keeps paying Apple and signs up again has no way back to what they pay for. H §17 decides the exact rule.

| Part | Scope | Depends on | Effort |
|---|---|---|---|
| **4a** | Data model (`store_subscription`, `store_notification`, `player.store_account_token`, `membership.store_subscription_id`, drop `membership.platform`) as generated migrations; the projection onto the existing membership columns; the conflict rules with Stripe; **the bridge message contract** (H §15) written down first, so WP5 and WP6 can start | H §10, §11, §13, §15 | 4 d |
| **4b** | Apple: App Store Server API client, notification endpoint, purchase-attach and restore endpoints, sandbox handling with a refuse-only switch | 4a | 2.5 d |
| **4c** | Google: Play Developer API client (`subscriptionsv2`, acknowledge, cancel), Pub/Sub push endpoint, attach and restore | 4a | 2.5 d |
| **4d** | Web surfaces: the paywall template (store prices from the component, restore, terms and privacy links, no word about the web), the membership page for store subscribers on the web, refusal of a Stripe checkout next to a store subscription, e-mail texts by billing source, `/admin` page (per player: ledger rows, last sync, re-sync; counts by store and environment), daily reconcile command, account deletion (Apple notice with the manage link and an immediate-delete option; Google cancel), canary extended, 6 locales | 4a | 2.5 d |

- **Parallel:** 4b ‖ 4c ‖ 4d after 4a; all of WP4 next to the shell and web-chrome lanes.
- **Acceptance (CI):** one test per store state and notification type against the membership columns (H §11);
  refund after cancel never restores access; late and duplicate notifications are harmless; a forged notification
  changes nothing; a purchase whose token belongs to another account is refused; orphaned rows behave as H §17 decides; Stripe
  alive + store purchase → Stripe keeps writing, warning raised; store alive → Stripe checkout refused; deleting an
  account detaches the ledger row; canary: an app user agent **without** `store-subscription` gets the status page
  and no store markup, **with** it gets the paywall containing terms, privacy and restore and no web price, Stripe URL
  or membership-plan link; a store subscriber on the web gets no billing portal.
- **Acceptance (production, dark):** deployed with no binary advertising the component → no visible change, canary
  green on `main`.
- **Effort:** 11.5 d over three agents after 4a (calendar about 8 working days).

### WP5 - iOS `store-subscription` component (spec: H §15, §16)

- **Scope:** StoreKit 2 component (products, purchase with the account token, restore, manage sheet, transaction
  updates listener started at launch), a StoreKit configuration file for unit tests, the In-App Purchase capability.
- **Files:** new `ios/MySpeedPuzzling/StoreSubscriptionComponent.swift`, its tests, one registration line, `project.yml`.
- **Depends on:** 4a's contract; WP8 for real products. **Parallel:** WP6, WP4b-d.
- **Acceptance:** unit tests with `SKTestSession` (load, buy, cancel, pending, restore); on TestFlight with a sandbox
  Apple Account against the sandbox host: buy monthly → member within a minute; renewals; cancel → access until the
  period ends; restore after reinstall; restore in a second MSP account → refused with the right message; a Stripe
  member sees no paywall; killing the app during the purchase sheet still ends in membership (notification path).
- **Effort:** 3 d.

### WP6 - Android `store-subscription` component (spec: H §15, §16)

- **Scope:** Play Billing component (query products, launch the flow with the account token and the base plan's offer,
  purchases-updated listener, restore through `queryPurchases`, the Play manage link).
- **Files:** new `android/.../StoreSubscriptionComponent.kt`, its tests, one registration line.
- **Depends on:** 4a's contract; WP3 and WP8 for products. **Parallel:** WP5, WP4b-d.
- **Acceptance:** unit tests with a fake billing client; on the internal track with a license tester against the
  sandbox host: approve, decline and slow test cards; accelerated renewals; cancel; restore; the purchase is
  acknowledged by the server (no refund after 3 days - check with one purchase left alone); `singleInstance` does not
  break the return from the billing sheet; a tester who is **not** a license tester sees a real price (then cancel).
- **Effort:** 3.5 d.

### WP7 - The trial in the apps (spec: H §8 - blocked until it is written)

- **Scope:** whatever H §8 decides. H must settle (G §7): whether the existing server-side trial may be offered in
  the apps under 3.1.1, or whether it must be a store introductory offer; that a store offer cannot apply the "account
  at least 7 days old" rule; that a player must not get two trials; what the paywall says while a grant is running.
- **Constraints from this plan:** the trial is offered only to binaries that advertise `store-subscription` (so its
  end leads to a purchase inside the app); `start_free_trial` leaves the D5 guard only in the form H specifies, and
  the canary is updated in the same change; the trial is in the builds both reviewers see (D7).
- **Depends on:** H §8, 4a. **Effort:** 1.5 d (placeholder).

### WP8 - Billing consoles (Jan, checklist: H §19)

- **Scope:** Apple - Paid Apps agreement, tax, bank; Small Business Program enrolment (now: when it takes effect
  after enrolling is **[U]**); subscription group and the two products at web prices, 6 locales, review screenshots;
  grace period; notification URLs (sandbox host first, production before G-TF); In-App Purchase key into Infisical;
  sandbox Apple Accounts. Google - payments profile; subscription with monthly and yearly base plans at web prices;
  Cloud project, Pub/Sub topic and push subscriptions (production and sandbox host); service account with the two
  permissions; license testers = Jan + every closed tester.
- **Acceptance:** both test notifications arrive (WP2 part 2); products load in both components with the expected
  prices in CZK, EUR and USD - if exact parity is not offered as a price point, Jan picks the closest (H §5).
- **Effort:** Jan 4-5 h, agent 1 d (texts in 6 locales, screenshots of the paywall).

### WP9 - Billing end to end, and the runbook

- **Scope:** the full matrix on the sandbox host, then a short pass on production; a runbook
  (`docs/features/mobile-apps/billing-runbook.md`): "paid but not a member", paid twice, refund, deleted account still
  billed by Apple, how to refuse sandbox purchases, how to read the admin page.
- **Matrix:** both stores × {buy monthly, buy yearly, renew, cancel, expire, grace, refund or revoke, restore after
  reinstall, restore in another account, purchase with the app killed mid-flow, Stripe member, lifetime member,
  trial running, voucher grant running, account deletion with a live subscription, web view of a store subscriber}.
- **Depends on:** WP4-WP8, WP2 part 2. **Acceptance:** every cell passes or has a written, accepted exception; the
  `/admin` counts match the consoles.
- **Effort:** 3 d + Jan 1.5 d. **This is the end of the critical path before submission.**

### WP10 - Paperwork for "the apps sell"

- **Scope:** Terms of Service: membership billed by Apple or Google (who bills, renewal, cancelling in the store,
  refunds through the store), usable as the EULA link; privacy policy: the apps, store purchase data, the ledger kept
  after deletion, the stale items of `privacy-answers.md` P7; rewrite `privacy-answers.md` (Purchases = Yes, Play
  Purchase history = Yes, digital purchases = Yes, the SDK list, P6 live), the review notes, `storyboard.md` (Jan's
  hero accounts; what may show membership), `launch-plan.md` (billing sets the pace; rejection reasoning),
  `releasing.md`, and the README checklist. Minimum age: decided 2026-12-03 (replacing "none" of 12-02) - the Art. 8 GDPR age of digital consent in the EU/EEA (15 CZ, 13-16 elsewhere) and 13 everywhere else; a younger child's account is deleted; organisers may enter younger participants with a parent's or guardian's permission; texts only, no age gate.
- **Files:** docs and store lane; `translations/*` (terms, privacy - 6 locales).
- **Depends on:** WP0 committed. **Parallel:** everything.
- **Acceptance:** no file under `docs/features/mobile-apps/` or `*/fastlane/metadata/` still says the apps sell
  nothing; the paywall's terms and privacy links open pages that mention store billing; the metadata checker passes.
- **Effort:** 1.5 d. **Blocks:** G-TF (terms, privacy), G-AS (the rest).

### WP11 - Native chrome: bar buttons and the More page (E M1-M3)

- **Scope:** bridge foundation (`@hotwired/hotwire-native-bridge`; our own small `button` component per platform -
  copy the MIT source with attribution or write it, no JitPack dependency; fall back to the pinned library only if
  copying proves messy); native bar buttons per tab root as in E §9; the web header is not rendered when the shell
  advertises `button`; `/native/{locale}/more` holds everything the hamburger, top bar and footer held (Explore,
  Account, About incl. privacy, terms, delete account, language, feedback, app version).
- **Parts:** 11w web 2 d · 11i iOS 0.75 d · 11a Android 0.75 d. **Depends on:** WP0 (the UX agent holds
  `base.html.twig`). **Parallel:** WP4; inside the shell lanes it runs before WP5/WP6.
- **Acceptance:** screenshots of the 5 tab roots on both platforms show no web header; every button opens the right
  screen signed in and signed out; every link of the old menu and footer is on the More page (a test compares the
  lists); a shell **without** `button` still gets the slim web header; the canary covers the More page.
- **Effort:** 3.5 d.

### WP12 - Native basics and crash hardening (E M4-M6, M8)

- **Scope:** forced light appearance and brand-tinted bars on both platforms; white launch screen with the logo;
  our own localized error view (friendly text, Retry) and localized alert buttons in 6 locales; the error view sends
  a small beacon (URL, status, app version) to our own endpoint - **no Sentry SDK in v1** (reversed 2026-12-09, decision #8);
  `NSMicrophoneUsageDescription` in 6 locales; camera permission granted to our own host without a second prompt;
  link previews off; the app-only CSS layer (tap highlight, no selection on chrome, bottom-sheet modals and menus,
  repeated H1 hidden on tab roots, safe-area padding); `PrivacyInfo.xcprivacy`; rotation stays enabled.
- **Parts:** 12w 1 d · 12i 1 d · 12a 0.5 d. **Parallel:** WP4, WP11 (different files except registration lines).
- **Acceptance:** dark-mode phone → light bars; cold-start video without a colour flash; airplane mode in `cs` and
  `ja` → localized error with a working Retry, and a beacon line on the server; a `confirm()` in `ja`; choosing "take
  video" in the add-result photo field on iOS does not crash; the first scan asks for the camera once; the upload to
  App Store Connect produces no privacy-manifest warning.
- **Effort:** 2.5 d.

### WP13 - No dead taps (E M7, M9, S8)

- **Scope:** one path-configuration property (`open_externally`) and one small route handler per shell that opens
  such URLs in the **system browser**; `EXTERNAL_ROUTES` in `NativePathConfiguration` built from the router for the
  Turbo-less pages (displays, embeds, print sheets, analytics studio, asset recovery); signed-in downloads (exports,
  CSVs) reach the browser with a single-use 60-second ticket (the hand-off store pattern of D8) - if that proves
  wrong on a device, fall back to E's native download handler; share on Android (links through a `share` component,
  the result image through a small own component); "Open in browser for offline use" on the live entry page; one pass
  over the `data-turbo="false"` and `target="_blank"` links.
- **Parts:** 13w 1 d · 13i 0.5 d · 13a 1 d. **Depends on:** WP11's bridge foundation.
- **Acceptance:** a test fails when a controller answers with `Content-Disposition: attachment` or renders a layout
  without Turbo and is in neither list; on both phones every export produces a file, every listed page opens in the
  browser, no error screen; a ticket cannot be used twice or after 60 seconds or for another URL; sharing a puzzle, a
  profile and a result image opens the native sheet on both platforms.
- **Effort:** 2.5 d.

### WP14 - Robustness: redirects, freshness, old versions

- **Scope:** (1) **Hotwire iOS #274**: list the GETs reachable by a tap in the apps that do something and then
  redirect (logout, anything consuming a flash message, hint and notification links, the sign-in link if WP16 ships)
  and make each safe to repeat; the sign-in link check becomes idempotent for a browser already signed in as that
  account. (2) **#276**: a test that every layout the apps can visit sets `turbo-cache-control: no-cache`; the
  snapshot cache stays off (E's S7 is forbidden while iOS is pinned to 1.3.1). (3) Stale reload after 15 minutes
  hidden and Mercure reconnect in the apps (E M11). (4) **Native contract test** (§5.3). (5) A server-side "this
  version is too old" page keyed on the user-agent version, off by default. (6) The app version as a tag on Sentry PHP
  events.
- **Acceptance:** on the iPhone: save a result → the success message shows (not swallowed by a repeated redirect);
  sign out; tap a notification - server log shows no harmful double effect; background 20 minutes → fresh page, bell
  and chat live; the contract test fails when a `/native/tab/*` route, a path-configuration property or a component
  name is renamed.
- **Effort:** 1.5 d. **Parallel:** all (web-chrome lane after WP11w).

### WP15 - Account deletion completeness

- **Scope:** store the Sign in with Apple refresh token at sign-in and revoke it in `DeletePlayerHandler` (Apple:
  "should" **[R]**; best effort for identities created before); the store-subscription notice lives in 4d; the web
  deletion URL for Play's Data safety; deletion reachable in two taps from the More page.
- **Depends on:** 4d (same handler), WP0. **Acceptance:** tests with a fake Apple endpoint (revoked on delete; a
  failing revoke never blocks deletion); deleting an account with a live Apple subscription shows the notice, the
  manage link and "delete now"; with a live Play subscription the cancel call is made.
- **Effort:** 1 d.

### WP16 - Links and quick actions (should - cut line)

- **Scope:** `/.well-known/apple-app-site-association` and `/.well-known/assetlinks.json` (Play App Signing
  SHA-256), Associated Domains, an Android intent filter with a **short allow-list** of path prefixes (puzzle, player
  profile, result, the sign-in link); every `#[NotInNativeApp]` route, vouchers and the membership page excluded on
  both platforms, pinned by a test that derives the exclusions from the attribute; incoming URLs routed into the
  selected tab; four quick actions through `/native/shortcut/{name}` redirects.
- **Cut line:** it ships in 1.0 only if it is device-verified when WP9 ends. Otherwise 1.1. It never delays a
  submission.
- **Except the social sign-in callback (Jan 2026-12-02): MUST before the public launch, never cut to 1.1.** The
  verified https callback of the social sign-in hand-off (the App Links / Associated Domains part above + the Auth
  Tab's https redirect + ASWebAuthenticationSession `.https`) closes the client-impersonation risk
  (`social-sign-in.md` threat model); the confirmation page covers the closed test only. The apps must never lose
  social sign-in.
- **Acceptance:** a link from Mail and from a messenger opens the right screen in the app; a voucher link and a
  checkout link stay in the browser; the e-mailed sign-in link signs the app in exactly once and shows no error;
  `adb shell pm get-app-links` shows the domain verified; both association files are fetched through the bot-blocker.
- **Effort:** 2 d.

### WP17 - Haptics (should)

- Success after a saved time, scanner hit and miss, stopwatch start and stop; one helper that uses the bridge when
  advertised and `navigator.vibrate` otherwise. **Effort:** 0.5 d. Same cut line as WP16.

### WP18 - Listings, screenshots, demo accounts

- **Scope:** final screenshots from the release builds in 6 locales with Jan's hero accounts - every other real
  player visible in a frame has consented or is not in the frame; no price in any frame; box art only as Jan decides
  (§7); two demo accounts on production (a non-member who can buy in the sandbox, a member), both eligible for the
  bot-blocker trust cookie; Notes for Review and Play's App access text; App Privacy and Data safety filled from the
  rewritten `privacy-answers.md`; age rating.
- **Depends on:** WP10, WP11, WP12, the visuals agent. **Effort:** 1.5 d + Jan 3 h.

### WP19 - Device walks and submissions (Jan leads)

- **Scope:** two full rounds of §6 on both phones on release builds; one closed-test update a week with real release
  notes (Play asks what changed; "insufficient tester engagement" extends the test **[R]**); the production-access
  application; the App Store submission; answering reviewers within a day.
- **Effort:** agent 2 d (fixes, notes, answers), Jan about half a day per round plus the console work.

### WP20 - Push notifications (v1.1, D11)

- Device-token table, APNs and FCM senders, per-type preferences from the e-mail settings, our own
  `notification-token` component, permission asked after the first saved time, tap opens the notification's URL.
- **Starts** after the submissions; pulled into 1.0 only if Apple rejects under 4.2. **Effort:** 5-6 d.

### Summary and critical path

| WP | What | Effort (agent days) | Lane | Must / should |
|---|---|---|---|---|
| 0 | In-flight work lands | - | several | must |
| 1 | Merge-ready + library-only bundle | 0.5 | Android, web | must |
| 2 | Bot-blocker and edge | 1 | sidecar | must |
| 3 | Play setup, closed test starts | 0.25 + Jan | Jan | must |
| 4 | Billing server (4a-4d) | 11.5 | billing | must |
| 5 | iOS billing component | 3 | iOS | must |
| 6 | Android billing component | 3.5 | Android | must |
| 7 | Trial in the apps | 1.5 | billing | must |
| 8 | Billing consoles | 1 + Jan | Jan | must |
| 9 | Billing end to end + runbook | 3 + Jan | all | must |
| 10 | Paperwork for "the apps sell" | 1.5 | docs | must |
| 11 | Native chrome | 3.5 | web, iOS, Android | must |
| 12 | Native basics and hardening | 2.5 | web, iOS, Android | must |
| 13 | No dead taps | 2.5 | web, iOS, Android | must |
| 14 | Robustness, old versions | 1.5 | web | must |
| 15 | Account deletion completeness | 1 | billing | must |
| 16 | Links and quick actions | 2 | all | should |
| 17 | Haptics | 0.5 | web, shells | should |
| 18 | Listings, screenshots, demo accounts | 1.5 + Jan | docs | must |
| 19 | Device walks and submissions | 2 + Jan | Jan | must |
| 20 | Push (1.1) | 5-6 | all | after v1 |

**v1 total: about 44 agent days (41.25 must + 2.5 should; billing is 23.5 of them: WP4-WP9), plus about 8-10 days
of Jan's own time** (consoles, device
walks, reviews of what agents build) spread over five to six weeks.

**Critical path:** WP0 → WP1 → merge → **WP4a → (4b ‖ 4c ‖ 4d) → WP9 → G-TF build → device walks → submissions →
reviews → L**, with WP5/WP6 (after their lane's WP12/WP11/WP13 parts), WP7, WP8 and WP2 part 2 feeding WP9. The Play
clock (WP3 → B → B+14 → access) runs beside it and must start within days so that it is not the last thing to finish.
Slack: WP10-WP15 and WP18 have a week or more; WP16/WP17 have a cut line. The scarcest resource is Jan, not agents.

## 5. Rules that outlive v1

### 5.1 Server gates only narrow (becomes D7)

See the decision text in §8. In short: the server may hide or refuse; it never switches on a capability or a business
behaviour a reviewed binary did not show at review; a component and its server side go live together; nothing is
keyed on who is looking.

### 5.2 Sandbox purchases on production

Accepted, stored as `environment = sandbox`, entitlement follows the sandbox expiry, excluded from statistics,
referral and revenue e-mails, counted on `/admin`. A server switch can refuse them, never the reverse. From the first
build with billing, TestFlight external is by invitation only. On Android only listed license testers buy for free.

### 5.3 The native contract (frozen from 1.0)

`/native/tab/{home,puzzles,add,community,profile}` · `/native/path-configuration/{ios,android}_v1.json` and the
meaning of each property · the user-agent format (`MySpeedPuzzling iOS|Android/<version>;`, since 2026-12-03 optionally followed by
`build/<digits>;`, `bridge-components: [...]`)
· each bridge component's name and message shapes · `com.myspeedpuzzling.app:/native-auth` · the store product ids ·
the attach and restore endpoints. A breaking change gets a new name, never a changed meaning. One test pins the list.

### 5.4 Old versions

They stay installed for years. The server keeps serving the contract; the "too old" page (WP14) is the emergency
brake and needs no native code.

## 6. The device walk (acceptance for G-TF, G-AS, G-PP)

Real iPhone and real Android phone, release builds, signed out and signed in, English and one of `cs` / `ja`.

1. Cold start: no flash, Home renders, each tab loads, re-tap returns to the tab's root. First launch offline, then
   online.
2. Sign in from the Add tab with password, with the e-mailed code, with Google and with Apple → every tab shows the
   signed-in state; sign out → every tab resets. Android: force-stop right after signing in, reopen → still signed in.
3. Add a result with a photo from the camera and from the library (iOS: try the video option); edit it; delete it
   with the native confirm. **On the oldest iPhone available:** take the photo with other apps open - the form must
   still hold what was typed.
4. The success message after saving shows. Redirect-after-POST forms in a sheet and on a pushed screen behave.
5. Stopwatch: start, lock 2 minutes, unlock → the time is right; the screen stays on.
6. Scanner: one permission prompt; scan 10 boxes on each phone; deny the permission → a helpful message.
7. Membership: non-member → paywall with store prices → buy → member here and on the web; restore after reinstall;
   manage; a Stripe member sees status only; the trial as H §8 says; delete an account with a live subscription.
8. Every export gives a file; every display, embed and print page opens in the browser; no error screen anywhere.
9. Share a puzzle, a profile and a result image.
10. Airplane mode → localized error, Retry works when back online.
11. Background 20 minutes → fresh page; bell and chat receive events.
12. Dark-mode phone → light bars. 200% font size. **Landscape**: tab bar, a sheet, the stopwatch, a wide table.
13. External links open the in-app browser and come back.
14. More page: privacy, terms, delete account, language, feedback, sign out.
15. iPhone-only build on an iPad simulator: launch, sign in, photo picker, share sheet, paywall.
16. Links and quick actions, if WP16 is in the build.

## 7. Decisions for Jan - confirm or change

| # | Question | Recommendation | Why (one line) |
|---|---|---|---|
| 1 | Is the first Android bundle (this week) library-only, with the paywall as an update inside the closed test? | **Yes** | It starts the 14-day clock now and unlocks product creation; the UI is three weeks away |
| 2 | One launch day for both stores, planned for Tue 2027-01-12? | **Yes** | One message and one support wave; the date leaves a week for a rejection round |
| 3 | Push notifications in 1.1 instead of 1.0? | **1.1** | v1 already shows reviewers StoreKit, native chrome and the camera; push would add a week and Firebase to the critical path. It is the prepared answer to a 4.2 rejection |
| 4 | How does the trial work in the apps? | **Follow H §8** when it lands | It needs a verified reading of 3.1.1 and of intro offers; not a call to make from memory |
| 5 | Accept sandbox purchases on production (TestFlight testers and App Review get membership while it runs)? | **Yes, with invitation-only TestFlight and a refuse-only switch** | App Review buys in the sandbox; the only people who can are those holding our builds |
| 6 | All closed testers become license testers (their test purchases are free)? | **Yes** | Otherwise they are charged real money in a test |
| 7 | Downloads and print pages in the apps open in the system browser (with a one-time ticket for signed-in exports)? | **Yes** | One small native mechanism instead of two; rare organiser tools |
| 8 | No Sentry SDK in the shells for v1 (failed visits reported by a small beacon; crashes from the store consoles)? | **Yes** - **reversed 2026-12-09: Sentry in both shells** (Jan, #708; `crash-reporting.md`: the consoles missed a real crash and a blank-tab freeze testers had to report) | Two SDKs and new privacy-label rows for a few hundred lines of shell code |
| 9 | Keep rotation enabled (landscape tested) instead of locking portrait? | **Keep** - **reversed 2026-12-04: portrait only on phones, both platforms** (Jan; native-chrome.md "Portrait only") | Wide tables read better; the upload validation wanted all orientations anyway (still listed in Info.plist - the lock is in code) |
| 10 | Links into the app and quick actions: in 1.0 only if device-verified when billing is, else 1.1? | **Yes, with that cut line** | Nice to have; never worth a delayed submission |
| 11 | Bar buttons per tab and the More page as in E §9 (Home: search + bell; Puzzles: scan; Community: messages; Profile: share + More)? | **Yes** | Changing them later is a web change |
| 12 | Minimum age for accounts (the placeholder in code says 15)? | **Ask a lawyer; pick before WP10** - **decided 2026-12-03: the Art. 8 GDPR age of digital consent in the EU/EEA (15 CZ, 13-16 elsewhere) and 13 everywhere else; a younger child's account is deleted; organisers may enter younger participants with a parent's or guardian's permission; texts only, no age gate** (12-02's "no minimum age" replaced) | Both stores ask; it sets the Play target audience and the Apple rating answer |
| 13 | Screenshots with production hero accounts: frames show only consenting players (others cropped or replaced)? | **Yes** | The hero's consent does not cover the other names on a leaderboard |
| 14 | Box art of real puzzles in screenshots? | **Only brands that said yes, or pictures without a visible logo** | Other companies' artwork in store marketing |
| 15 | Support addresses (the placeholders name two mailboxes)? | **One address for the stores and the app** - **decided 2026-12-02: support@myspeedpuzzling.com everywhere** (`SupportContact::EMAIL`) | It becomes public through the trader disclosure and gets every billing question |
| 16 | A voucher's free months for a player with a live store subscription? | **Allow** (the grant adds days; the store keeps billing) - or as H §13 says | Simplest rule; nobody loses what they paid for |
| 17 | Referral payouts for store revenue? | None in v1; **since 2026-12-22 10 % like the web** ([referral-program.md](../referral-program.md)) | Payouts were keyed on Stripe invoices |
| 18 | Apple billing grace period 16 days, yearly ranked above monthly, Family Sharing off, no in-app plan switch? | **Yes** (F's defaults, unless H says otherwise) | Mirrors the web's behaviour with the least code |
| 19 | Accountant before the first public sale: how store payouts are booked, and whether the seller on the web matches the individual developer accounts? | **Ask this week** | It does not block the build; it should not be discovered after launch |
| 20 | Enrol in Apple's Small Business Program today? | **Yes** | 15% instead of 30%; it is unlikely to apply backwards |
| 21 | Once the apps sell membership through the stores: may new members-only features reach the apps with a normal web deploy, without a new binary (D7 point 4)? | **Yes** | A subscription gaining benefits is ordinary; the stricter rule was written for apps that sold nothing. It is a reading of 2.5.19, not a quote |
| 22 | Build our own small bridge components (button, share, haptic) instead of adding a third-party package on npm, SPM and JitPack? | **Yes** | Three supply chains for about 300 lines; the fallback is the pinned package |

## 8. Decision texts for the README (paste; the README is not edited by this plan)

**D5 (revised 2026-12-02).** The apps never show the **web's** purchase paths: Stripe checkout, billing portal, plan
switch, voucher redemption and the referral pages carry `#[NotInNativeApp]` and answer 404 to app user agents,
permanently, never a flag; no web price and no word about the website as a place to buy appears in the apps or in the
store listings. The apps sell membership **only through the store's own billing** (D6, D12), on a paywall the server
renders only to a binary that advertises the `store-subscription` bridge component. The free trial is offered in the
apps in the form research H §8 specifies, and only to such a binary. Members who paid on the web keep their benefits
and never see a paywall; their status page says where the membership is managed, without a link.
`NativeAppPurchaseCanaryTest` pins all of it. *Why: Apple 3.1.1 / 3.1.1(a) / 3.1.3(b), Play payments policy.*

**D6 (revised 2026-12-02, Jan).** Both apps sell membership in their **first public release**, monthly and yearly, at
**the web's prices** (closest store price point per currency). The stores remit VAT on in-app sales; the lower net per
sale is accepted. No link-outs to the web checkout until the US rules settle. The first Android bundle carries only
the billing library; the paywall reaches the closed test as an update. *Why: Jan - membership must work in the apps,
same price everywhere.*

**D7 (revised 2026-12-02; point 4 needs Jan's yes - §7 row 21).** **Server gates only narrow.** (1) A server switch may hide or refuse something a
reviewed binary showed; it never turns on a capability or a business behaviour that the binary's review did not see.
(2) A native capability and its server side go live together: before a binary advertising a component reaches
reviewers or testers, the server side is on production. The server may be ahead of the binaries, a submitted binary
never ahead of the server. (3) Nothing is keyed on who is looking - no reviewer, address, date or "version in review"
conditions; only the platform and the advertised components. (4) Ordinary web features, including new members-only
features, ship freely. A new product or price model, another way to pay, a link-out, or a new native capability ships
with a new binary and Notes for Review. (5) The native contract (V1-PLAN §5.3) is frozen from 1.0; a breaking change
gets a new name. *Why: Apple 2.5.19, 2.3.1(a); old versions stay installed.*

**D8 (revised 2026-12-02).** Social sign-in runs in the system browser session (ASWebAuthenticationSession / Auth
Tab) with a single-use hand-off bound to a WebView cookie ([social-sign-in.md](social-sign-in.md)); buttons only for a
shell that advertises `social-sign-in`; Sign in with Apple is offered wherever the other providers are (4.8), and its
token is revoked when the account is deleted. The e-mailed sign-in link opens the app through universal links / App
Links when V1-PLAN WP16 ships (1.0 if verified in time, else 1.1); until then the six-digit code signs players in
without leaving the app. The association files exclude every purchase route.

**D11 (new 2026-12-02; proposed - needs Jan's yes, §7 row 3).** **Push notifications ship in 1.1**, built right after the v1 submissions: APNs and FCM, our
own `notification-token` component, permission asked after the first saved time, per-type preferences taken from the
e-mail settings, never needed for the app to work and never marketing without opt-in (4.5.4). Pulled into 1.0 only as
the answer to a 4.2 rejection. *Why: v1's native surface is already strong; push would put a week and the first
third-party SDK on the critical path.*

**D12 (new 2026-12-02; in-house is Jan's decision, the sandbox clause needs his yes - §7 row 5; details follow H).**
Store billing is built **in-house** (no RevenueCat): StoreKit 2 + App Store Server
Notifications v2 + App Store Server API; Play Billing Library 9 + Real-time developer notifications + `subscriptionsv2`.
Build spec: research H. Rules: **entitlement is written only after our server has read the subscription from the
store's API** - a notification or a client message never writes membership by itself; a `store_subscription` ledger maps purchases to players through
`player.store_account_token` and projects onto the existing `membership` columns, so the read side is unchanged; one
writer per membership row (Stripe or the store, never both); access once taken away is never handed back; management
follows the billing source; Google purchases are acknowledged by the server; Apple billing cannot be stopped by us, so
account deletion warns and links to the subscription settings (what happens to a subscription that outlives its
account: H §17); sandbox purchases are accepted on production, marked, and refusable by a switch.
