# C - Store policy and payments for the iOS and Android apps

Research done 2026-12-01 from official sources fetched that day (Apple's App Review Guidelines say "Last Updated:
October 16, 2026" [A1]). Every claim carries a source tag; the source list is at the end. **(unconfirmed)** means
the claim comes only from secondary reporting, or the official page could not be read by machine.
This is not legal advice. Fees are changing quickly in 2026, so check them again before a launch.

## TL;DR

- **v1 is "consumption-only": no purchase UI in either app, in every storefront.** Members who paid through Stripe keep
  their features because membership is tied to the account.
  - **Android:** this is explicitly allowed [G4].
  - **iOS:** it is common practice but has **no clean exemption**. 3.1.3(b) "Multiplatform" only covers items that are
    "also available as in-app purchases within the app" [A1]. Rejection risk is **medium**, mostly on the first review
    (see Q1).
  - **In the apps, hide** prices, plan buttons, the free trial, voucher redemption, referral pages and every "become a
    member" call to action. Treat locked features neutrally.
- **Make the gating permanent, never remote-toggled.** Guideline 2.5.19 (16 Oct 2026) names apps "adding features or
  functionality that weren't included in the version... submitted to App Review" as bait-and-switch [A2]. A
  server-driven shell must not switch a purchase UI on after approval. Selling in the apps later means a new review.
- **Later (v1.x), the cheapest step is a US-only web link-out:**
  - **Google US stands alone:** "external content links", 10% on auto-renewing subscriptions since 1 Oct 2026, allowed
    "in lieu of or alongside" Play Billing [G5].
  - **Apple US is conditional:**
    - Commission is 0% today [A6][A7]. Apple proposed 15% / 10% (subscriptions, renewals) / 5% (Small Business) in Aug
      2026; the court has not approved it [A7][A8].
    - Whether IAP must also be offered next to the link is **unconfirmed** [A10][A11]. If it must, iOS US means building
      IAP first.
  - The native shell must report the store country, because the server cannot infer the storefront.
- **Later, in all other countries, sell through IAP and Play Billing only if numbers justify it:**
  - **Apple:** 15% with the Small Business Program [A9]; in the EU 15% for small business / subscriptions after year 1
    [A4].
  - **Google:** 10% service fee + 5% billing fee in EEA/UK/US; 15% elsewhere until the new rates roll out [G1][G2].
  - **EU web link-outs:** Apple charges 10% (small business) + Stripe, against 15% for IAP [A4]. That is a few points
    cheaper, but it brings a 12-month lock-in, a monthly report, your own VAT handling and parental gates [A4].
    Whether IAP is also needed next to the link was not read (Apple's "Payment options in the EU" article was not
    fetched). Not worth it at MSP's volume.
- **One entitlement, three sources.** The `membership` row stays the only truth. Add a `source` (stripe/app_store/play),
  fed by Stripe webhooks, App Store Server Notifications v2 and Play RTDN.
  - Never render a store purchase button to someone with a living membership; the server already decides this.
  - RevenueCat is free under US$2.5k monthly tracked revenue, then 1% [R1]. It is worth it for a solo developer only
    when store billing is built (not in v1).
- **Start now:**
  - Google Play needs: account + identity verification (days) → closed test with **12 testers opted in for 14
    consecutive days** → production application (≤7 days review) [G7]. That is about 4 weeks of calendar time even with
    the app ready.
  - EU **DSA trader status** publishes your address and phone number on both stores [A12][G8].

## Q1 - Ship v1 with no purchase UI?

### What the rules say

| Store | Rule | Consequence for MSP v1 |
|---|---|---|
| Apple, all | 3.1.1: "If you want to unlock features or functionality within your app... you must use in-app purchase. Apps may not use their own mechanisms to unlock content or functionality, such as license keys..." [A1] | Membership unlocks features. Web-bought access is tolerated in practice, but the text does not exempt it. |
| Apple, all | 3.1.3(b): access to subscriptions acquired "on other platforms or your web site... provided those items are also available as in-app purchases within the app" [A1] | **No IAP = outside 3.1.3(b) as written.** 3.1.3(a) "Reader" covers only magazines, newspapers, books, audio, music and video. 3.1.3(f) covers only VoIP, cloud storage, e-mail and hosting [A1]. Neither fits. |
| Apple, non-US | 3.1.3 intro: apps "cannot, within the app, encourage users to use a purchasing method other than in-app purchase, except for apps on the United States storefront" [A1]; 3.1.1(a): "apps and their metadata may not include buttons, external links, or other calls to action that direct customers to purchasing mechanisms other than in-app purchase" outside the US [A1] | No price, no "buy on our website", no link to `/membership` plans, no trial or referral CTAs, including in the App Store description and screenshots. |
| Apple, US | 3.1.1(a): entitlements "are not required for developers to include buttons, external links, or other calls to action in their United States storefront apps" [A1] | A link to the web is allowed in the US. Whether IAP must also be offered is **(unconfirmed)**: one law firm says "must offer IAP alongside any external links" [A10], and Apple has not answered the forum question [A11]. |
| Apple, all | 3.1.3: "Developers can send communications outside of the app to their user base about purchasing methods" [A1] | E-mail and newsletter may keep promoting web membership. |
| Google | "Google Play allows any app to be consumption-only, even if it is part of a paid service"; consumption-only apps "may choose to provide additional information about purchasing options without direct links" [G4] | **Explicitly allowed.** A neutral sentence such as "Membership is managed in your account on myspeedpuzzling.com" is OK on Android, without a link. |
| Google | Payments §4: apps "may not lead users to a payment method other than Google Play's billing system", including "webviews, buttons, links" [G3]; the ban covers "directly linking to a webpage that could lead to an alternate payment method" [G4] | **A Stripe checkout reachable inside the Android webview is a Play violation**, not only an Apple risk. |

### Rejection risk if the membership page is reachable in the webview

- **High if it shows prices or a working Stripe button** (Apple 3.1.1(a); Play §4).
- **Medium if it only shows a benefits list without a way to buy.** A reviewer who sees "members only" may ask "how do
  I buy this?" and cite 3.1.1, because the literal 3.1.3(b) needs IAP.
- **Low once membership pages are neutral.** "Your membership is active until …" for members; a plain "members-only
  feature" for others; most of the app free; the App Review note says: "No digital goods are sold in this app.
  Membership is an existing web service; the app shows no prices or purchase links."
- Supply a demo account (2.1 [A1]), preferably one with an active membership, so the reviewer sees both states.
- Many reader-style and SaaS apps ship like this. Count on one possible rejection round and keep IAP as the fallback
  answer. (unconfirmed: based on general practice, not an Apple statement)

### Per-storefront handling

- **iOS non-US:** nothing that hints at buying.
- **iOS US:** buttons and links are allowed. In v1, still show nothing: the server cannot know the storefront, since the
  StoreKit `Storefront` (country) lives only in the native shell (unconfirmed: Apple docs page not machine-readable).
- **Android everywhere:** neutral information without a link is allowed [G4].
- The simplest v1 is **one rule for both apps: hide everything**.

### What the repo renders inside the apps today (from `is_web()`/`is_ios()`/`is_android()`)

| Surface | Where | Today in the apps | v1 needs |
|---|---|---|---|
| Plan picker with prices + store button | `templates/membership/_subscription_plans.html.twig` | renders prices and a `native-billing#purchase` button for stub products `com.myspeedpuzzling.premium.*` / `premium_*` → **priced dead button** | do not render in apps |
| "Have a voucher code?" / "Redeem voucher" | `_subscription_plans.html.twig`, `membership.html.twig` (non-lifetime members) | shown | hide on iOS (3.1.1 forbids own unlock mechanisms "such as license keys" [A1]); hide on Android too for simplicity |
| Manage button for a **Stripe** member | `membership.html.twig` (`has_management = … or is_ios() or is_android()`) | links to App Store / Play subscriptions, wrong for a Stripe payer | show status + "active until" only; no billing portal link (non-US iOS) |
| Members-only modal CTA | `base.html.twig` `#membersExclusiveModal` → `path('membership')` | trial part gated by `is_web()`, the "membership" CTA is not | neutral "This is a members' feature" without a CTA in apps |
| Free trial (offer, modal, one-time modal) | `membership.html.twig`, `base.html.twig`, `_free_trial_status.html.twig` | already `is_web()` only (free-trial D7) | keep; an in-trial status is fine |
| Referral program (menu item, dashboard, code input, `?ref=` flash) | `base.html.twig:500` (menu item has no platform check - read), `affiliate_dashboard`, `ReferralCodeInput` (not read) | menu shown | hide in apps: it rewards paid web subscriptions and sits on the purchase page |
| Insights lock | `insights/_lock.html.twig` | trial gated by `is_web()`, the `path('membership')` CTA button is not | neutral lock text in apps |
| ~30 links to `path('membership')` | across `templates/` | open the plan picker | in apps, `membership` for non-members = neutral page (benefits without prices, no CTA) or hide the links |
| Closing call / sticky "Choose a plan" bar | `membership.html.twig` | depends on `is_active` | hide in apps |

## Q2 - Options for selling in the apps (later)

### Costs, 2026-12-01

| Path | Apple | Google |
|---|---|---|
| **(a) Store billing (IAP / Play Billing)** | Standard 30%; Small Business Program 15% (≤US$1M proceeds the prior year, new developers qualify, needs the Paid Apps agreement) [A9]. **EU storefronts from 1 Oct 2026:** 26% standard, 15% for small business and for subscriptions after year 1 [A3][A4]. **Japan:** 21% / 10% + 5% payment processing [A5]. | **US/EEA/UK since 30 Jun 2026 (AU/JP 30 Sep 2026):** auto-renewing subscriptions 10% service fee + 5% billing fee [G1][G2]. **Rest of world until its rollout (30 Sep 2027 [G2]):** subscriptions 15% [G1]. |
| **(b) Web link-out, US** | 0% today; Ninth Circuit allowed "some" fee, remanded; Apple proposed 15/10/5% on 13 Aug 2026; Supreme Court granted cert (contempt question) [A7][A8]. Nothing charged until the court approves (unconfirmed: secondary sources only). | "External content links": subscriptions 10%, first US$1M 10%; transactions within 24 h of the link; reporting and fees from 1 Oct 2026; allowed "in lieu of or alongside Google Play Billing"; needs enrolment + external-links APIs (info screen, reporting) [G5]. |
| **(b) Web link-out, EU** | 15% standard / 10% small business on sales within **7 days** of the tap; monthly report within 15 days; payment options kept **12 months**; parental gate for 13-17-year-olds, no link-outs for under-13s; entitlement comes with the updated DPLA (Attachment 14), old EU addenda and the Core Technology Fee replaced; CTC 5% applies only to apps distributed outside the App Store [A3][A4]. | **Billing choice program** (EEA/UK since 30 Jun 2026): alternative billing or web links **alongside** Play Billing (user choice); 10% subscriptions, no 5% billing fee; report within 24 h [G6]. The older **EEA external offers** program: links **without** Play Billing, 10% subscriptions from 4 Jun 2026 [G9]; whether it still takes new enrolments is (unconfirmed). |
| **(b) Rest of world** | Not allowed (3.1.1(a)) except entitlement regions such as Japan: link-out 15% / 10% [A5][A1]. | Not allowed outside program regions [G3]. **Japan and Australia** joined the billing choice program on 30 Sep 2026 (links alongside Play Billing) [G6]; the old Japan external payments program closed to new apps [G10]. |
| **(c) Alternative in-app billing** (own PSP inside the app) | EU 20% / 10% [A4]. | US alternative billing program; EEA/UK billing choice 10% [G6]. |

**Reading for MSP** (EU-based, worldwide audience, already paying Stripe fees and handling VAT itself; the exact
Stripe rate was not checked):
- Store billing at 15% buys conversion convenience. Apple and Google collect and remit sales tax/VAT for store sales
  (general knowledge, unconfirmed here; the EU page says you handle taxes yourself only for alternative payments
  [A4]).
- Apple's standard non-small-business IAP rate of 30% is implied by [A7] (30% → 15% for link-outs) and [A9].
- An EU link-out at 10-15% plus Stripe fees plus a 12-month lock-in is worse than IAP.
- The US link-out is the only path that is clearly cheaper today, and it may become 5-10% after the court decides.

### What each path needs technically

- **Apple IAP:**
  - Paid Apps agreement + tax + bank [A13].
  - Subscription group with monthly/yearly products, plus a restore mechanism (3.1.1 [A1]).
  - StoreKit 2 purchase in the shell, passing `appAccountToken` = the player's UUID so transactions map to the account
    (unconfirmed: Apple docs not machine-readable [A14]).
  - Server: App Store Server Notifications v2 (signed JWS) to a webhook, and App Store Server API for status (needs an
    In-App Purchase key).
- **Google Play Billing:**
  - Merchant/payments profile.
  - Play Billing Library in the shell, with `obfuscatedAccountId` = hashed player id [G11].
  - Real-time developer notifications via Cloud Pub/Sub, then always `purchases.subscriptionsv2.get` for full state:
    RTDN "tell you only that the purchase state changed" [G11].
- **US link-outs:**
  - Apple: a button to the existing web checkout (from the US storefront only).
  - Google: enrolment + external-links APIs + transaction reporting [G5].
- **RevenueCat:**
  - Wraps both store SDKs and both server notification streams into one entitlement and one webhook.
  - Can also mirror Stripe Billing subscriptions [R2].
  - Price: free to start, 1% of tracked revenue above US$2.5k per month [R1].
  - For a solo developer it removes the edge cases (grace periods, refunds, upgrades, price changes, sandbox
    receipts).
  - Keep the existing Stripe integration as it is, and let RevenueCat's webhook write `membership` rows with
    `source = app_store|play`.

### Coexisting with Stripe (one entitlement, no double subscriptions)

- The **membership row stays the single answer** (`GREATEST(ends_at/billing_period_ends_at, granted_until)` -
  `docs/features/stripe.md`). Add a `source` and a store transaction id next to `stripe_subscription_id`.
- **Server decides what the plan picker shows.** A living membership from any source → status only, no purchase
  button. `MembershipManagement::getMembershipPaymentUrl()` already refuses a second checkout on the web. Extend the
  same check to store purchases (the store can't see Stripe, and Stripe can't see the store).
- **Management follows the source, not the device.** A Stripe payer on iOS sees no App Store link. An App Store payer on
  the web sees "Manage in the App Store" instead of the Stripe portal.
- **Free trial and vouchers:** web days do not carry into a store subscription (free-trial D7). Store introductory
  offers would be a separate decision later.
- **Referral payouts are computed from Stripe invoices** (`referral-program.md`). Store revenue would need its own
  rule, or stays outside the programme.
- **Account deletion:**
  - Apple: tell store subscribers that "billing will continue through Apple" and ask them to cancel first [A15].
  - Google: Play requires a web deletion link in the Data safety form [G12].

## Q3 - Other review requirements that bite web-wrapper apps

- **4.2 Minimum functionality (Apple):**
  - Apps must "elevate it beyond a repackaged website"; 4.2.2 rules out "web clippings, content aggregators, or a
    collection of links" [A1].
  - Since Jun 2026, 4.3(b) also rejects apps "indistinguishable from what's already widely available" [A16].
  - **Google** "do[es] not allow apps that only have limited functionality and content" [G13] and calls site wrappers
    built to drive traffic "webview spam" [G14]. The policy section on webviews could not be fetched (unconfirmed for
    current text).
  - Mitigation, for team A/B: native tab bar, push notifications, native barcode scanner/camera, offline stopwatch,
    share sheet, a native welcome screen.
- **4.8 Sign in with Apple:**
  - The rule wants, next to Google/Facebook/Microsoft, an "equivalent option" that limits data to name and e-mail,
    lets users hide their e-mail, and does not track for ads [A1]. **Sign in with Apple meets all three**, so the
    existing Apple button satisfies 4.8 if it is shown in the iOS app.
  - **Gotcha: Google blocks OAuth in embedded webviews** (WKWebView / Android WebView → `403 disallowed_useragent`) [G15].
    Google (and best practice for all providers) must run in `ASWebAuthenticationSession` / Custom Tabs and hand the
    session back to the webview.
  - Hide-my-email users need the sending domain registered with Apple's private relay. It is probably done already,
    since Apple login has been live since 2026-09-29; verify it (general knowledge, no source fetched).
- **5.1.1(v) Account deletion:**
  - "If your app supports account creation, you must also offer account deletion within the app" [A1].
  - Apple accepts a link to the website deletion page and confirmation "by entering a code from an email" [A15]. The
    existing edit-profile → e-mailed link → confirm flow works inside the webview.
  - **Check:** Apple asks apps that use Sign in with Apple to call its **revoke tokens** REST API on deletion [A15].
    `OauthIdentity` stores only the provider user id and e-mail, with no Apple refresh token, and `DeletePlayerHandler`
    has no Apple call. Revoking would first need the token stored at sign-in. Decide whether that is worth doing
    ("should", not "must").
  - Google requires an in-app path **and** a web deletion URL declared in Data safety [G12].
- **Guest access:**
  - 5.1.1(v): "If your app doesn't include significant account-based features, let people use it without a login" [A1].
  - Browsing without login is planned, so this fits. Do not force sign-in on the welcome screen.
- **1.2 UGC (Apple):**
  - Required: filtering of objectionable material, reporting with "timely responses", blocking abusive users, published
    contact info [A1].
  - Jun 2026: "It is your responsibility to remove content that violates this guideline" [A16]. Oct 2026 adds
    nonconsensual intimate imagery [A2].
  - **Google UGC policy:** users accept terms before posting, "robust, effective, and ongoing UGC moderation", "in-app
    system for reporting and blocking", and DMs "must provide an in-app functionality for blocking users" [G16].
  - The repo has the player blocklist, `Messaging/BlockUserController` + `ReportConversationController`, photo and
    comment reports and moderators.
  - **Check:** there is a report entry point on every UGC surface (profiles, photos, marketplace listings, comments,
    chat), and terms acceptance at sign-up.
- **Privacy:**
  - Privacy policy URL is required in App Store Connect and in the app [A1][A17].
  - App Privacy "nutrition label" covers SDKs too [A17]. Play Data safety form [G12].
  - Declare: account data, user content, photos, purchase history (Stripe), Sentry crash/diagnostics, analytics.
    Tracking = no, if there are no ad SDKs.
- **Age rating:**
  - Apple's new questionnaire (4+/9+/13+/16+/18+) had to be answered by 31 Jan 2026 [A18][A19].
  - Answer it honestly for UGC, messaging and an unrestricted webview. The likely result is 13+ or above
    (unconfirmed: depends on the answers).
  - Google uses an IARC questionnaire in Play Console (general knowledge, no source fetched).
- **Export compliance:** HTTPS/OS crypto only → set `ITSAppUsesNonExemptEncryption = NO` (unconfirmed: Apple page not
  machine-readable [A20]).
- **Build floors:**
  - Apple: Xcode 26 / iOS 26 SDK since 28 Apr 2026; minimum deployment iOS 13 [A18].
  - Google: new apps target API 36 (Android 16) since 31 Aug 2026 [G17].

## Q4 - Account setup lead times

| Item | Fact | Lead time |
|---|---|---|
| **Play developer account** | US$25 one-time fee, not refunded if identity fails [G18]. **Personal:** government ID; legal name, country and e-mail are public, plus the full address when you monetise [G8]. **Organization:** D-U-N-S mandatory ("can take up to 30 days") + org documents [G8]. New Play developers must verify identity before publishing (Android developer verification 2026) [G19]. | Payment verification up to 5 days [G8]; D-U-N-S up to 30 days |
| **Closed-test rule** | Personal accounts created after 13 Nov 2023: "At least 12 testers... opted in continuously for the preceding 14 days", then "Apply for production"; review "usually takes seven days or less" [G7]. Organization accounts are not covered by that article. | **About 3-4 weeks** after the first test build |
| Personal vs Organization | If Jan has an IČO (sole trader), an organization account avoids the 12/14 rule but needs D-U-N-S (unconfirmed whether D&B issues one to a CZ sole trader quickly). | decide this week |
| **EU DSA trader status** (both stores) | Apple publishes address, phone and e-mail on the EU product page; apps without status were removed from EU storefronts from 17 Feb 2025 [A12][A18]. Play asks for trader status too [G8]. A paid web service is very likely "trader". | Apple verification can take days or weeks (a forum report shows weeks) [A12] |
| **Apple Paid Apps agreement + tax + banking** | Not needed for a free app. **Needed before any IAP** and for Small Business Program enrolment [A9][A13]. | Days. Do it with the SBP enrolment once IAP is on the roadmap |
| **App Store Connect API key** | For CI uploads/TestFlight (team key, Admin/App Manager). The App Store Server API uses a separate In-App Purchase key (not fetched; App Store Connect → Users and Access → Integrations). | minutes |
| **Bundle ID / applicationId** | The prototype uses `com.myspeedpuzzling.app` (Android `applicationId`) and IAP ids `com.myspeedpuzzling.premium.monthly/yearly`. Keep one id on both platforms; it cannot be changed once the app record exists (general store behaviour, unconfirmed). | now |
| Apple age-rating / privacy / UGC answers | Questionnaires in App Store Connect and Play Console. | 1 h each |

## Start-now checklist

1. [ ] Decide **Play account type**. Personal is immediate but brings the 12-tester/14-day test. Organization needs a
   D-U-N-S, up to 30 days. Register and pay US$25 [G18].
2. [ ] Recruit **15+ Android testers** from the community (Google accounts, real devices) to stay above 12 for 14 days
   [G7].
3. [ ] Declare **DSA trader status** in App Store Connect and Play Console. Expect the address and phone to become
   public; consider a business address [A12][G8].
4. [ ] Confirm whether the Apple Developer account is **Individual or Organization**: the seller name shown on the
   store follows it.
5. [ ] Register the bundle id `com.myspeedpuzzling.app` (iOS) and create the App Store Connect app record; create an
   **App Store Connect API key** for CI.
6. [ ] Write the in-app **"no purchase UI" gating** (Q1 table), permanent and not remote-toggled (2.5.19 [A2]), plus the
   App Review note and a demo member account.
7. [ ] Make Google (and other OAuth) sign-in run in the **system auth session**, not the webview [G15]. Check that Apple
   private-relay e-mails reach players.
8. [ ] Decide on **Apple token revocation** at account deletion (needs the refresh token stored first) [A15]. Confirm
   deletion is reachable in the app in 2 taps.
9. [ ] Audit **report + block** on every UGC surface and terms acceptance at sign-up [A1][G16].
10. [ ] Prepare the **privacy label / Data safety** answers and the **age-rating** answers [A17][G12][A19].
11. [ ] Later, before any IAP: sign the **Paid Apps agreement**, tax and bank, enrol in the **Small Business
    Program** [A9][A13], set up the Google payments profile, and decide RevenueCat vs. direct integration.
12. [ ] Watch: the US Apple link-out fee decision (Epic v. Apple remand + Supreme Court No. 25-1311) [A7][A8]; Google
    rest-of-world fee rollout 30 Sep 2027 [G2].

## Sources (2026-12-01)

Pages were fetched and read unless they are marked "(search snippet)". A snippet comes from a search result, not from
reading the page.

- [A1] App Review Guidelines (Last Updated 16 Oct 2026) - https://developer.apple.com/app-store/review/guidelines/
- [A2] Apple news 16 Oct 2026, NCII + bait-and-switch (2.5.19) - https://developer.apple.com/news?id=vvzx6cul
- [A3] Apple newsroom 18 Aug 2026, EU changes - https://www.apple.com/newsroom/2026/08/apple-announces-changes-for-apps-in-the-european-union/ ; developer news https://developer.apple.com/news/?id=gmws0jgp
- [A4] Changes for apps in the EU (rates, 7-day window, 12 months, parental gates) - https://developer.apple.com/support/apps-in-the-eu/
- [A5] Apple newsroom Dec 2025, iOS in Japan - https://www.apple.com/newsroom/2025/12/apple-announces-changes-to-ios-in-japan/
- [A6] Ninth Circuit summary (contempt upheld, commission ban narrowed) - https://scl-llp.com/ninth-circuit-upholds-apple-contempt-finding-but-narrows-scope-of-remedial-relief/ (secondary) (search snippet)
- [A7] MacRumors 13 Aug 2026, Apple's proposed 15/10/5% - https://www.macrumors.com/2026/08/13/app-store-fees-apple-link-outs/ (secondary)
- [A8] Supreme Court docket 25-1311 filings - https://www.supremecourt.gov/DocketPDF/25/25-1311/424150/20260914154510009_2026-09-14%20No.%2025-1311%20Apple-Epic%20Merits%20Opening%20Brief.pdf ; status Nov 2026 https://9to5mac.com/2026/11/17/epic-accuses-apple-of-withholding-122000-documents-seeks-daily-fines/ (secondary) (search snippet)
- [A9] App Store Small Business Program - https://developer.apple.com/app-store/small-business-program/ (still mentions the superseded EU "alternative terms": page lags the 1 Oct 2026 single terms)
- [A10] Law-firm update 4 Aug 2026 ("must offer IAP alongside any external links") - https://www.legal500.com/intelligence/united-states/media-telecoms-it-entertainment/update-your-app-external-purchase-developments-for-apple-google (secondary)
- [A11] Apple forum, US web-only checkout question, no answer - https://developer.apple.com/forums/thread/841132
- [A12] App Store Connect help, EU DSA trader requirements - https://developer.apple.com/help/app-store-connect/manage-compliance-information/manage-european-union-digital-services-act-trader-requirements ; removal notice https://developer.apple.com/news/?id=einwn76m (search snippet)
- [A13] App Store Connect help, sign agreements (Paid Apps needed for IAP) - https://developer.apple.com/help/app-store-connect/manage-agreements/sign-and-update-agreements (via search snippet)
- [A14] App Store Server Notifications v2 - https://developer.apple.com/documentation/appstoreservernotifications/app-store-server-notifications-v2 (page not machine-readable)
- [A15] Offering account deletion in your app - https://developer.apple.com/support/offering-account-deletion-in-your-app/
- [A16] MacRumors 9 Jun 2026, guideline changes 4.3(b) / 1.2 - https://macrumors.com/2026/06/09/app-store-guidelines-low-quality-apps/ (secondary)
- [A17] App privacy details - https://developer.apple.com/app-store/app-privacy-details/
- [A18] Apple upcoming requirements - https://developer.apple.com/news/upcoming-requirements/
- [A19] Updated age ratings - https://developer.apple.com/news/?id=ks775ehf (search snippet)
- [A20] Complying with encryption export regulations - https://developer.apple.com/documentation/security/complying-with-encryption-export-regulations (page not machine-readable)
- [G1] Play service fees - https://support.google.com/googleplay/android-developer/answer/112622
- [G2] Lower service fees / rollout dates - https://support.google.com/googleplay/android-developer/answer/16954621 ; blog 24 Jun 2026 https://android-developers.googleblog.com/2026/06/play-expanded-billing.html (fee tables flattened in fetch; only the subscription rates are corroborated across pages)
- [G3] Payments policy - https://support.google.com/googleplay/android-developer/answer/9858738
- [G4] Understanding the Payments policy (consumption-only) - https://support.google.com/googleplay/android-developer/answer/10281818
- [G5] External content links program (US) - https://support.google.com/googleplay/android-developer/answer/16470497
- [G6] Billing choice program - https://support.google.com/googleplay/android-developer/answer/17161464
- [G7] Testing requirements for new personal accounts - https://support.google.com/googleplay/android-developer/answer/14151465
- [G8] Required information to create a developer account - https://support.google.com/googleplay/android-developer/answer/13628312
- [G9] EEA external offers program - https://support.google.com/googleplay/android-developer/answer/14372887
- [G10] Japan external payments program - https://support.google.com/googleplay/android-developer/answer/16787536
- [G11] RTDN reference - https://developer.android.com/google/play/billing/rtdn-reference
- [G12] Account deletion requirements / Data safety - https://support.google.com/googleplay/android-developer/answer/13327111 (search snippet)
- [G13] Minimum functionality - https://support.google.com/googleplay/android-developer/answer/9898783
- [G14] Play common policy issues: webview spam (2020) - https://android-developers.googleblog.com/2020/10/developer-tips-and-guides-common-policy.html (search snippet)
- [G15] Google OAuth blocked in embedded webviews - https://developers.googleblog.com/en/upcoming-security-changes-to-googles-oauth-20-authorization-endpoint-in-embedded-webviews/ (search snippet)
- [G16] User generated content policy - https://support.google.com/googleplay/android-developer/answer/9876937
- [G17] Target API level requirements - https://support.google.com/googleplay/android-developer/answer/11926878 (search snippet)
- [G18] Registration fee US$25 - https://support.google.com/googleplay/android-developer/answer/6112435 (search snippet)
- [G19] Android developer verification for Play Console developers - https://developer.android.com/developer-verification/guides/google-play-console (search snippet)
- [R1] RevenueCat pricing - https://www.revenuecat.com/pricing/
- [R2] RevenueCat Stripe integration - https://www.revenuecat.com/docs/web/integrations/stripe
