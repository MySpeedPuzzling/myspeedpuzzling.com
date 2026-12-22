# H - In-app membership billing: verification of F and the build spec

Written 2026-12-02. Input: [F](F-in-app-purchases.md) (the claims checked here), [C](C-store-policy-payments.md),
[README](../README.md) D5-D7, the membership code on branch `mobile-apps`, and Jan's binding decisions of 2026-12-02.
This file is the build spec for store billing on iOS and Android. Where it and F disagree, this file wins.

This is not legal advice.

**Source tags.**
- **(R)**: the raw page text was read (curl / JSON endpoint / full page), and the quote is verbatim.
- **(F)**: the page was fetched through a summarising fetcher. The meaning is reliable, the wording may not be verbatim.
- **(S)**: only a search snippet was seen.
- **(2nd)**: secondary source (press, forum).
- **(inf)**: our own inference, no source says it outright.

All sources were read on 2026-12-02 unless a row says otherwise.

## 0. Jan's binding decisions (2026-12-02) and what they replace in F

| # | Decision | Replaces in F |
|---|---|---|
| J1 | Store billing **in v1 on both platforms**, everything at once, built in-house (no RevenueCat) | F §6.4 order 3 (Android launches without billing). F's "RevenueCat as fallback" is dropped |
| J2 | **In-app prices = web prices** (fairness): 150 Kč / 1,500 Kč, €6 / €60, and the USD price the web charges, each mapped to the closest store price point | F §3 / §7.1 (+1 €/$ a month). The net per sale drops - §7 |
| J3 | **The free trial exists in the apps too.** Options compared in §8 | F §4.5 "no store intro offer in v1" and D5's "free trial stays web-only" |
| J4 | **VAT:** Jan does not charge VAT on web sales today; if he must one day, he keeps the price and accepts the lower margin. The stores remit VAT on in-app sales | F §3 "VAT on web sales - a question for the accountant" is dropped. §7 keeps only what follows legally from selling through the stores |
| J5 | The account token is a UUID **derived from the player id** | F §4.2 (random, rotatable token). Derivation and why: §10.1 |

## 1. Summary

- **Billing in v1 on both platforms is feasible. Nothing blocks it.** The constraints are about order (§4):
  - Google lets products be created only after a build with the Play Billing Library is **published** to a track. The
    internal track is enough. A linked payments profile is needed first, and that waits on Jan's pending identity
    verification.
  - Apple's first subscription group must travel with the v1 version.
  - App Review buys in the sandbox against our **production** server, so the billing server must be live (dark)
    before submission.
- **F is mostly right.** Its main errors and gaps (§3):
  - the Small Business Program rate does not start on day one;
  - the notification lists are incomplete;
  - multiseat is on by default;
  - App Review wants a demo account with an *expired* subscription;
  - Google prices are entered tax-exclusive;
  - server-controlled intro-offer eligibility and Google deferral exist;
  - Google's 2027 trader and marketplace dates were missing;
  - the code needs store guards in more places than F listed.
- **Jan's decisions are built in.** Same prices as the web, the free trial in the apps, the VAT position and the
  derived token:
  - recommended (**Jan decides**, §8): the in-app trial becomes the stores' **intro offer, granted by the web's own
    trial rule**. That trial needs a card and converts on its own, unlike the cardless web trial;
  - at web prices a store sale nets about **25 % less in Europe** and **5-9 % less in the US** than a web sale (§6);
  - the one VAT duty that follows from the stores is the Czech *identifikovaná osoba* registration (§7).
- **Spec:** §10-§18. **Jan's clicks:** §19. **Work packages:** §20, about **22.5 focused days**, roughly 3-4 calendar
  weeks with two agents in parallel.

## 2. Verification table

Verdicts: **confirmed**, **wrong**, **partly**, **unverifiable**, **new** (F did not have it). "R" = raw text read,
"F" = summarising fetch, see the tags above. Full URLs are in the source list at the end.

### Apple

| ID | Claim (F) | Verdict | Primary source | Consequence |
|---|---|---|---|---|
| A1 | 3.1.1: unlocking subscriptions / premium content "must use in-app purchase"; apps "may not use their own mechanisms to unlock content or functionality" | confirmed | Guidelines, last updated 16 Oct 2026 (R) | IAP in v1 |
| A2 | 3.1.1(a): outside the US no "buttons, external links, or other calls to action" to other purchase methods; US exempt | confirmed | Guidelines (R) | Paywall and app pages never mention the web as a place to buy |
| A3 | Sign-up screen: name + duration + what is included; "Full renewal price, shown clearly and prominently, and localized"; "A way for current subscribers to sign in or restore purchases"; "your app and App Store metadata must include links to your Terms of Use and Privacy Policy"; the billed amount "must be the most prominent pricing element"; free trial: say how long and the price after it | confirmed (nuance: "sign in **or** restore") | Subscriptions page (R); 3.1.2(c) (R); DPLA Schedule 2 §3.8(b) "Title … Length … Price … price per unit if appropriate. Links to Your Privacy Policy and Terms of Use" (F) | §16 paywall list; terms-of-service text needs a store section (§13.1) |
| A4 | 3.1.3(b): web-acquired access is allowed "provided those items are also available as in-app purchases within the app" | confirmed literally | Guidelines (R) | Web members may use the app because IAP exists. A neutral "you are a member" status has no text either way (unverifiable) - keep it neutral, no CTA |
| A5 | 2.5.19 / 2.3.1(a) forbid switching selling on after review | partly: 2.5.19 ("Don't include any hidden, dormant, or undocumented features") **only exists since 16 Oct 2026**; 2.3.1(a) now asks that new features "be described with specificity in the Notes for Review" | Guidelines (R); Apple news 16 Oct 2026 (F) | Paywall tied to the binary's bridge component, never a server flag; Notes for Review describe the paywall |
| A6 | "Your first auto-renewable subscription must be submitted with a new app version" | confirmed; also the first **group** must travel with the version; later subscriptions can go alone "as long as your app has at least one approved app version"; App Review screenshot required per subscription; status "Ready to Submit" no longer exists (now Prepare for Submission → Ready for Review) | Offer auto-renewable subscriptions (R); Submit an In-App Purchase (R); required properties table (F); IAP statuses (F) | v1 binary + group + both subscriptions in one draft submission |
| A7 | Small Business Program: 85 % "starting on the first day" | **wrong** | SBP page (R): "Your proceeds will be adjusted fifteen (15) days after the end of the fiscal calendar month in which your enrollment is approved" | **Enrol now**, before the first sale; until then 30 % |
| A8 | StoreKit 2: `purchase(options: .appAccountToken)`, `Transaction.updates`, `AppStore.sync`, `currentEntitlements` | confirmed; `purchase(confirmIn:options:)` is Apple's recommendation for UIKit apps (UIScene variant iOS 17); `AppStore.sync()` "only in response to an explicit user action"; `currentEntitlements(for:)` needs iOS 18.4 (avoid) | StoreKit docs (F) | §15.3 |
| A9 | `appAccountToken` must be a UUID and comes back on renewals | confirmed / partly: UUID required (`InvalidAppAccountTokenUUIDError`); reuse per customer explicitly allowed ("reuse the same appAccountToken value for every transaction that belongs to the same customer"); renewal info carries "the token that applies to the upcoming renewal transaction" | App Store Server API, Set App Account Token, JWSRenewalInfoDecodedPayload (F) | Derived per-player token is fine (§10.1) |
| A10 | (F: one intro offer per group, Apple decides) | **new**: `Product.PurchaseOption.introductoryOfferEligibility(compactJWS:)` lets our server sign `allowIntroductoryOffer` true/false per purchase (claims `productId`, `allowIntroductoryOffer`, `transactionId` = any customer transaction or `appTransactionID`; ES256 with the In-App Purchase key; listed from iOS 15) | StoreKit purchase option + "Generating JWS to sign App Store requests" (R) | One trial rule across web and stores (§8, §13.3) |
| A11 | ASSN V2 notification types (F listed a subset) | partly: **24 types** today incl. `UNCLAIM_SEATS` (2026-11-03), `PRICE_CHANGE`, `RESCIND_CONSENT`, seat subtypes `INCREASE_QUANTITY`, `DECREASE_QUANTITY`, `SEATS` | notificationType + subtype pages (R) | §11.3 table; unknown types must not fail |
| A12 | JWS: x5c → Apple root, intermediate OID `1.2.840.113635.100.6.2.1`, leaf `1.2.840.113635.100.6.11.1` | confirmed; exactly 3 certificates, ES256; OCSP optional in Apple's library; dates checked at `signedDate` when offline; root = Apple Root CA - G3 (Apple's library takes the roots as input; the PKI page lists G3) | Apple's Python/Node verifiers (F); `AppleRootCA-G3.cer` downloaded, fingerprint in §12.2 (R) | §12.2 |
| A13 | Retries 1/12/24/48/72 h; one URL for both environments | confirmed; success = any 200-206; sandbox sends once; Get Notification History keeps 180 days (production) / 30 (sandbox); Apple posts from `17.0.0.0/8`, TLS 1.2+ | Responding to / Enabling notifications, Get Notification History (F) | Reconcile pulls history (§12.7); bot-blocker allow-list |
| A14 | Get All Subscription Statuses is the truth | confirmed; accepts "Any originalTransactionId, transactionId or appTransactionId"; statuses 1-5 | API docs (F) | §11 |
| A15 | (not in F) | **new**: sandbox notifications have no `appAppleId` (production requires it); Apple's own libraries lag the docs on new types | data object (F); Python library source (F) | §12.2 step 6; tolerant enum handling |
| A16 | API base `api.storekit.itunes.apple.com` | **outdated**: since 2026-05-05 Apple recommends `api.storekit.apple.com` / `api.storekit-sandbox.apple.com` (old ones still work) | API changelog (F) | §12.4 |
| A17 | Production must accept sandbox transactions (F: inference) | confirmed as a necessity; Apple gives **no guidance on gating** them: "App Review evaluates your In-App Purchases in the same sandbox environment"; TestFlight uses sandbox; API: call production, on `4040010` call sandbox | Configure IAP for review (R/F); environment page, API overview (F) | Production accepts and records `environment = sandbox` (§12.2). **Exposure (inf):** only people who can run a sandbox purchase against our production app can produce one - App Review, our sandbox Apple Accounts, and TestFlight testers. Each purchase gives membership for its compressed sandbox life (TestFlight: renews daily, at most 6 times, so about a week), and it can be repeated. **Jan decides** to accept this; then: no public TestFlight link, testers invited by e-mail only, sandbox rows visible in admin |
| A18 | Set App Account Token (2025-06-09) for purchases outside the app | confirmed and broader: also "updates its value in an existing transaction"; not for `FAMILY_SHARED` | API changelog 1.16 (F) | Restore of a token-less purchase, admin "assign to player" |
| A19 | One intro offer per group per person; offer codes | confirmed; free-trial durations "3 Days. 1 or 2 Weeks. 1, 2, 3, or 6 Months. 1 Year." (**no 10 days**); offer codes up to 1M redemptions per quarter | Intro offers / offer codes help (F); subscriptions page (R: "Customers can redeem one introductory offer per subscription group") | §8 |
| A20 | No cancel endpoint for ordinary apps | confirmed: no refund or cancel endpoint (only Advanced Commerce API, for very large catalogues); `beginRefundRequest` in-app; `REFUND_REVERSED` → "needs to reinstate" | API topic list (F); notificationType page (R) | Deletion = notice only on Apple (§17); double payment on Apple = manual |
| A21 | Grace 3/16/28 days; retry 60 days | confirmed | Subscriptions page (R): "a duration of 3, 16, or 28 days"; "Apple attempts to recover it for 60 days" | 16 days recommended |
| A22 | Family Sharing opt-in, cannot be undone | confirmed | Family Sharing help (F): "you can't turn it off" | leave off |
| A23 | (not in F) | **new**: "multiseat purchases are enabled by default for subscriptions in App Store Connect" (22 Oct 2026); with multiseat on, the in-app refund sheet does not work | Apple developer news "Offer your subscriptions to businesses and schools" (R, RSS) | **Turn multiseat off** on both subscriptions (§19) |
| A24 | Account deletion: notify that billing continues through Apple, ask to cancel; scheduling deletion at expiry allowed if immediate deletion is also offered | confirmed | 5.1.1(v) guideline reference page (R) | §17 |
| A25 | EU: plain IAP needs nothing | confirmed, **plus a 12-month lock**: "Your election when the Application is first distributed … remains in effect for twelve (12) months", across all EU storefronts; EU IAP commission 26 %, 15 % for Small Business Program members (unified terms from 1 Oct 2026) | EU payment-options page (F); DPLA Attachment 14 §3.1(D) (R) | No EU link-out for the first 12 months - fine, none is planned |
| A26 | US link-outs: commission unsettled; we don't need them | confirmed that nothing requires them ("not required", "may"); Ninth Circuit (11 Dec 2025) allows a cost-based commission; Supreme Court No. 25-1311 argued 11 Jan 2027 | Guidelines (R); court documents (F) | No link-outs in v1 |
| A27 | Demo account: member + non-member | **new requirement**: "provide a demo account with an expired subscription to enable review of the entire purchase flow" | App Review "Complete review" page (R) | Demo account = an MSP account whose membership has ended (§19) |
| A28 | Upgrade immediate with prorated refund, downgrade at renewal | confirmed; crossgrade to a different duration counts as downgrade (next renewal), same duration as upgrade | notificationType/subtype (R); subscription information help (F) | Rank yearly above monthly |
| A29 | Apple collects and remits VAT | confirmed; Apple acts as "commissionaire"; "The default pricing … is inclusive of applicable taxes that Apple collects and remits" | DPLA Schedule 2 Exhibits A/B (F); subscriptions page (F) | §7 |
| A30 | 800 price points; round prices possible | partly: CZK steps of 10 up to 2,000 with endings X0/X9/X90 (150, 1,500 fit); EUR/USD/GBP steps of 0.10 to 9.99 and 1 to 199.99 with X.00 endings (6.00, 60.00, 5.00, 50.00 fit) | Apple 2022 price-point table (F); manage pricing help (F) | §5; Jan confirms in "See Additional Prices" |
| A31 | Sandbox: 1 month = 5 min, renews up to 12×; TestFlight renews daily up to 6× | confirmed | Sandbox account settings (F); TestFlight renewal rate (F) | §18 |
| A32 | Xcode StoreKit-configuration transactions are "signed by Xcode" | confirmed; Apple's library skips verification for the Xcode environment, so our verifier must reject them in production | Testing at all stages (F); library source (F) | §18 |
| A33 | Forum report P16 (no-IAP app rejected) | secondary, single report | (2nd) | moot: v1 has IAP |
| A34 | Proceeds = price minus VAT minus commission | confirmed in substance (Schedule 2 commission on the tax-exclusive price; "Customer price is inclusive of any applicable taxes") | DPLA Schedule 2 §3.4 (F); price glossary (F) | §6 |

### Google Play

| ID | Claim (F) | Verdict | Primary source | Consequence |
|---|---|---|---|---|
| G1 | Play Billing required for subscriptions; consumption-only allowed; US programmes | confirmed; **US part corrected**: since 29 Oct 2025 Google "will not require the use of Google Play Billing" for US users; all programmes (user choice, external offers) are opt-in | Payments policy 9858738, 10281818 (F); US page 15582165 (F) | Play Billing everywhere, no programme; pages in the app must not "eventually lead to an alternate payment method" (D5 stays) |
| G2 | PBL 9.1; v8 until 31 Aug 2027, v9 until 31 Aug 2028 | confirmed (9.1.0 of 2026-06-18) | Getting ready, deprecation FAQ (R); release notes (F) | `billing-ktx:9.1.0` |
| G3 | `obfuscatedAccountId` | confirmed: no PII, "use either encryption or a one-way hash", "limited to 64 characters"; echoed as `externalAccountIdentifiers.obfuscatedExternalAccountId` | BillingFlowParams.Builder reference (F) | UUIDv5 token (§10.1) |
| G4 | Acknowledge within 3 days or auto-refund | confirmed; server path `purchases.subscriptions.acknowledge` (v1, **not** deprecated); license testers: 5 minutes | Lifecycle page (R); API reference (F); test page (F) | Server acknowledges (§12.6) |
| G5 | `outOfAppPurchaseContext` | confirmed | subscriptionsv2 resource (F) | §12.5 |
| G6 | subscriptionsv2 is the source of truth | confirmed: "You must call the Google Play Developer API after receiving Real-time developer notifications" | RTDN reference (R/F) | §11 |
| G7 | Pub/Sub push with OIDC token; check aud/email/email_verified/iss | confirmed; acks = 102/200/201/202/204; retention 7 days default; **a subscription expires after 31 days without activity by default**; tokens "may be up to an hour old" | Pub/Sub authenticate-push, push, subscription-properties (F) | Set expiration "never" (§19) |
| G8 | RTDN types | partly: F missed types 17-22 and `pendingRefundReviewNotification`; `subscriptionNotification` no longer carries `subscriptionId` | RTDN reference (R) | §11.4 |
| G9 | Grace on by default; hold = 60 days minus grace | confirmed; during grace Play "dynamically extends the expiryTime"; grace + hold must total 30-60 days; exact console options not on a primary page | Lifecycle page (R); monetization.subscriptions API (F) | §11.2 |
| G10 | Within one subscription only `CHARGE_FULL_PRICE` and `WITHOUT_PRORATION` | confirmed; a plan change creates a new token with `linkedPurchaseToken` ("invalidate the token"); plan change blocked while acknowledgement is pending | Subscriptions page (F); lifecycle (F) | `replaced` state; v1 has no in-app switch |
| G11 | Products only after a build with the library is published to a track | confirmed: "publish to any track, including the internal test track"; payments profile must be linked first. Whether a saved-but-not-rolled-out release counts: unverifiable | Getting ready (R) | **Upload a build with `billing-ktx` to internal testing as soon as identity verification clears** |
| G12 | 12 testers / 14 days unaffected by billing | unverifiable (no text either way); new uploads during the test are expected ("Updating your app in closed testing before releasing to production"); an internal tester "is no longer eligible to receive an open or closed test" | 14151465, 3131213 (F) | Keep closed testers out of the internal track; ship billing builds as closed-track updates |
| G13 | Fee 10 % + 5 % billing fee (EEA/UK/US), 15 % elsewhere | confirmed: from 30 Jun 2026 (EEA, UK, US) and 30 Sep 2026 (AU, JP) auto-renewing subscriptions "10% + 5% billing fee"; elsewhere "15% for automatically renewing subscription products … regardless of revenue" | Service fees 112622 (R) | §6 |
| G14 | Testing: license testers, test cards, accelerated renewals | confirmed: 1 month → 5 min, max 6 renewals; "Users incur actual charges for their test track purchases unless the user is a license tester"; `testPurchase` only in subscriptionsv2 (not in RTDN) | Test page (F) | All closed testers who may buy = license testers |
| G15 | Trials 3 days - 3 years; developer-determined eligibility | confirmed: "Free trials must be between 3 days and 3 years"; "Developer determined … Google Play does not evaluate any eligibility criteria" | 140504, 12154973 (R) | §8 |
| G16 | `subscriptionsv2:cancel` with `DEVELOPER_REQUESTED_STOP_PAYMENTS` | confirmed ("cannot be restored"); "Cancelling a subscription doesn't issue a refund"; v1 cancel deprecated 19 May 2026 | API reference (F); manage purchases (F) | §17 |
| G17 | Account deletion: extra steps "clearly outlined" | confirmed; no duty to cancel server-side | 13327111 (F) | §17 |
| G18 | Data safety: add "Purchase history" | partly (inference): payment data handled by Play need not be declared; purchase history our server stores should be | 10787469 (F) | Declare it |
| G19 | Subscriptions policy | confirmed: disclose cost, billing frequency, renewal terms; violation "Annual subscriptions that most prominently display their pricing in terms of monthly cost"; in-app access to cancel ("A link to Google Play's Subscription Center") | 9900533 (F) | §16 |
| G20 | (not in F) | **new**: `subscriptionsv2:defer` - "as little as one day and up to a year per API call", user keeps full access, not charged, triggers `SUBSCRIPTION_DEFERRED` | API reference, manage purchases, lifecycle (F) | Free-months voucher for Play subscribers can defer billing (§13.4) |
| G21 | Google remits VAT; Play shows tax-inclusive prices | confirmed that Google charges and remits EU VAT; **prices are entered tax-exclusive**: "Enter the tax-exclusive price … tax will be added for tax-inclusive jurisdictions, and then the price is charmed"; per-country entry: "Taxes will be applied automatically after entering a price" | VAT 138000 (F); create a subscription 140504 (R) | €6.00 to the buyer needs a per-country net price (§5) |
| G22 | (not in F) | **new**: trader-status declaration due **1 Feb 2027**; Play moves to an "online marketplace model" in the EEA/UK on **1 Mar 2027** ("Your developer/trader name will replace Google in the 'Offered by' field") | 17594752 (R) | Declare trader now; re-read Google's in-app seller terms before 1 Mar 2027 (§7) |
| G23 | `latestOrderId` | deprecated → `lineItems[].latestSuccessfulOrderId` | subscriptionsv2 (F) | §10.2 |
| G24 | Restore support | confirmed: `queryPurchasesAsync` "when your app is launched or comes to the foreground" | Integrate page (F) | §15.3 |
| G25 | Manage deep link `…/subscriptions?sku=…&package=…` | confirmed | Subscriptions page (F) | §13.2 |
| G26 | `showInAppMessages` for declined payments | new, recommended "whenever the user opens the app" | Subscriptions page (F) | Android shell calls it at launch |

### EU and Czech law, both stores

| ID | Claim | Verdict | Primary source | Consequence |
|---|---|---|---|---|
| L1 | Stores are the deemed supplier and remit VAT | confirmed: Art. 9a Reg. 282/2011 (a store that "authorises the charge" or "sets the general terms" cannot name another supplier); Apple commissionaire; Google "responsible for determining, charging, and remitting VAT" | EUR-Lex (F); DPLA (F); 138000 (F) | No OSS for store sales (§7) |
| L2 | 14-day withdrawal for digital content is the store's job | confirmed for Apple (AMS terms: "Right of withdrawal … within fourteen (14) days", Apple has a "Withdraw Transaction" function); Google EEA terms: contract with Google Commerce Ltd (until 28 Feb 2027 certain, after that unverifiable, G22) | AMS terms IE (F); Play terms EU (F) | No consent checkbox or withdrawal button in the paywall |
| L3 | (not in F) | **new, web side**: Czech Act 159/2026 Sb. adds §1830a Civil Code - a "withdraw from contract" button for online contracts, **from 1 Jan 2027**; it applies to Jan's own Stripe checkout, not to store sales | zakonyprolidi.cz (F) | Separate task for the web (not this spec) - flagged to Jan |
| L4 | Czech rule on notices before renewal / trial conversion | not found by keyword search (§1820(1)(o) disclosure of auto-renewal terms; §1814 i) unfair terms) | Civil Code, Consumer Protection Act (F) | Nothing extra in v1 |
| L5 | Prices include VAT; monthly cost | confirmed: CRD Art. 6(1)(e) "the total price shall also mean the total monthly costs"; Czech §1820(1)(e) "jedno zúčtovací období, kterým je vždy jeden měsíc" | EUR-Lex, zakonyprolidi (F) | The yearly plan shows its monthly equivalent **subordinate** to the yearly price (A3, G19 allow it) |
| L6 | No price-parity / MFN clause | confirmed: none in the DPLA; Google DDA §3.3 "prices You establish in Your sole discretion" | DPLA (F, searched); DDA (F) | Prices may differ - here they match anyway (J2) |
| L7 | Purchases tied to the store account | confirmed (AMS licence "nontransferable"; Play transfers only between accounts of the same owner when Google enables it) | AMS, Play terms (F) | Restore across MSP accounts refused (§12.5) |
| L8 | (J4: drop the accountant item unless a legal duty follows) | **a duty follows (inference from the statute)**: a Czech non-VAT-payer who supplies a service to Apple Distribution International / Google Commerce Ltd (Ireland) becomes an *identifikovaná osoba* "ode dne poskytnutí služby s místem plnění v jiném členském státě" (§6i, §9(1), §14(2)(b) of 235/2004 Sb.) | zakonyprolidi.cz (F); Google 138000 "supply … of your app to Google" (F) | §7: register as identified person and file the recapitulative statements - the one item that stays for the accountant |

### F's claims about our code

| ID | Claim (F) | Verdict | Source | Consequence |
|---|---|---|---|---|
| R1 | Reading `bridge-components` on the server "is new work" | **outdated**: `PlatformDetector::hasBridgeComponent()` + Twig `native_bridge_component()` exist (social sign-in) | `src/Services/PlatformDetector.php` | Gating is a one-liner |
| R2 | `membership.platform` never written except its default | confirmed, but **read** by `GetRunningStripeSubscriptionIds` (`AND platform = 'web'`) | `src/Query/GetRunningStripeSubscriptionIds.php` | Replace with `store_subscription_id IS NULL` when the column is dropped |
| R3 | Only `getMembershipPaymentUrl()` needs a store guard | partly: four more places write membership columns or show Stripe-only texts | code, §13.1 | §13.1 |
| R4 | Webhooks under a lock like Stripe | partly: the Stripe lock is per subscription; the store and Stripe writers can still race on one membership row | `UpdateMembershipSubscription::lockKey()` | Shared `membership-player-{id}` lock (§12.4) |

## 3. What F got wrong, missed, or is now out of date

Most of F holds. These are the corrections, most important first.

1. **Small Business Program does not start "on the first day"** (A7). The 15 % applies from 15 days after the end of the
   fiscal month in which enrolment is approved. Enrol now.
2. **Apple's notification list is longer than F's and still growing** (A11): 24 types, seat-related subtypes, and
   `UNCLAIM_SEATS` added on 3 Nov 2026. Google has types 17-22 and `pendingRefundReviewNotification`, and
   `subscriptionId` is gone from RTDN (G8). The receivers must accept unknown values.
3. **Multiseat purchases are on by default** for new Apple subscriptions since 22 Oct 2026 (A23). Turn them off.
4. **App Review wants a demo account with an expired subscription** (A27), not "member + non-member".
5. **Server-controlled intro-offer eligibility exists on both stores** (A10, G15). F's "Apple decides eligibility"
   no longer holds, which is what makes one trial rule across web and stores possible (§8).
6. **Google prices are entered tax-exclusive** (G21). "Play shows tax-inclusive prices" is true for buyers, but €6.00
   needs a per-country net price.
7. **Google deferral exists** (`subscriptionsv2:defer`, up to a year per call, G20), so a free-months voucher can push
   a Play subscriber's next charge out. F said vouchers can only overlap.
8. **Apple API domains changed** on 2026-05-05 (A16), and sandbox notifications have no `appAppleId` (A15).
9. **EU 12-month lock**: shipping IAP-only fixes that choice for 12 months in all EU storefronts (A25). This is harmless
   for us but was missing.
10. **Google trader status is due 1 Feb 2027, and Play becomes an "online marketplace" in the EEA/UK on 1 Mar 2027**
    (G22). Who is the seller of an in-app purchase after that date is not yet published.
11. **US Play Billing**: Google no longer requires it for US users (G1). This changes nothing for us.
12. **Code facts**:
    - the bridge-component check on the server already exists (R1);
    - `membership.platform` is read by one query (R2);
    - four more Stripe code paths need store guards (R3, §13.1);
    - Stripe's lock does not protect the membership row against a second writer (R4).
13. **A Czech VAT duty follows from selling through the stores** (L8: *identifikovaná osoba*). J4 drops the general
    accountant question, but this specific duty stays.
14. **Superseded by Jan's decisions (not errors):**
    - F's order 3 (Android without billing) is replaced by J1;
    - +1 €/$ prices are replaced by J2;
    - "no store trial in v1" is replaced by J3;
    - the random rotatable token is replaced by J5;
    - the VAT question for web sales is replaced by J4.
15. **Smaller ones:**
    - 2.5.19 is only 7 weeks old; it was in 2.3.1 before (A5);
    - the "inadvertently subscribe to multiple variations" text is 3.1.2(b), not (a);
    - "Ready to Submit" is no longer an App Store Connect status;
    - `latestOrderId` is deprecated (G23);
    - a Pub/Sub subscription expires after 31 idle days unless set to never expire (G7).

## 4. Blockers and the earliest feasible sequence

**No blocker for "billing on both platforms in v1."** The constraints are ordering ones.

| Constraint | Source | Effect |
|---|---|---|
| Play products need a **published** build containing the Play Billing Library (internal track is enough) and a linked payments profile | G11 | The first internal-track upload must contain `billing-ktx`, even before the component exists. Gated by Jan's pending Play identity verification (STATUS) |
| Personal account: 12 testers opted in for 14 consecutive days before production access | G12 | Start the closed test as early as possible with any build; billing arrives as closed-track updates. Nothing found says an update resets the clock. Closed testers must not also be internal testers |
| Apple: the first subscription group and subscription travel with an app version | A6 | v1 is submitted together with the group and both subscriptions |
| App Review buys in the sandbox against **our production server** | A17 | The billing server must be **deployed to production** (dark) and the Apple sandbox notification URL must point to production before submitting |
| Small Business Program: 15 % only from mid next fiscal month after approval | A7 | Enrol now |
| Google trader status by 1 Feb 2027 | G22 | Already on Jan's list; do it now |

**Earliest sequence** (calendar; focused effort in §20):

| When | Jan (consoles) | Build |
|---|---|---|
| Week 0 (now) | Apple: SBP enrolment, tax/bank check, In-App Purchase key, subscription group + 2 products, multiseat off, grace 16 d. Google: identity verification (waiting), payments profile, trader status, GCP project + Pub/Sub. Recruit testers | Android shell gets the `billing-ktx` dependency now (no component yet) |
| As soon as Play identity clears | Internal track upload, and at once the same build to the closed track for 12+ testers → **14-day clock starts**. Then the subscription and base plans (+ trial offer if §8 (c)), the RTDN topic and the license testers | - |
| Weeks 1-3 | - | WP1-WP7 (§20); server deployed to production **dark** (no shell advertises `store-subscription`, so nothing changes; canary proves it) |
| Week 3-4 | Apple sandbox URL → production; sandbox testers; TestFlight | WP8: TestFlight sandbox run and Play license-tester run, both against production; closed-track update with billing |
| Week 4 | Submit iOS v1 (version + group + 2 subscriptions, Notes for Review, demo account) | - |
| Day 14+ of the closed test, billing build in it | Apply for Play production access; production release = the billing build | - |

The iOS launch is gated by the build (about 3-4 weeks). The Android launch is gated by the later of the build and
"14 days + Google's review of the access application". If the closed test starts this week, the build is the critical
path on both platforms.

## 5. Prices (J2: same as the web)

What the web charges today: `MembershipController` shows **150 Kč / 1,500 Kč** (Czech locale) and **€6 / €60**
everywhere else. `docs/features/stripe.md` names **$6** for the US, and referral payouts exist in CZK, EUR and USD, so
the Stripe prices carry those three currencies. **There is no GBP price on the web**; the GBP row below is a proposal
for Jan to confirm, not a copy of a web price.

| Market | Web | App Store (per-storefront price, tax included except US) | Google Play: **target = the price the buyer sees** |
|---|---|---|---|
| Czechia | 150 / 1,500 Kč | **150 / 1,500 Kč** (CZK points go in steps of 10 up to 2,000 with X0 endings, A30) | **150 / 1,500 Kč** (likely entry 123.97 / 1,239.67 = ÷ 1.21) |
| Euro countries | €6 / €60 | **€6.00 / €60.00** set by hand in every euro storefront (generated prices differ by VAT rate, A30) | **€6.00 / €60.00** in every euro country (likely entry €6 ÷ (1 + local VAT), e.g. DE 5.04 / 50.42, AT and FR 5.00 / 50.00) |
| United States | $6 / $60 | **$6.00 / $60.00** (sales tax added on top by the store, as everywhere in the US) | **$6.00 / $60.00** before US sales tax |
| United Kingdom | none (UK buyers pay €6) | proposal **£5.00 / £50.00** (round; ≈ €5.75) - Jan decides | same proposal (likely entry £4.17 / £41.67 = ÷ 1.20) |

The Google "likely entry" values follow from Play's help text: the bulk price is entered "tax-exclusive", and for a
single country "Taxes will be applied automatically after entering a price" (G21). Our Google check could **not**
confirm whether that per-country field is net or gross. So the instruction is the target: set the country, save, read
the buyer price in the preview, and adjust until it shows exactly the target.
| Rest of world | € / $ via Stripe | Apple's generated prices from the US base ($6) | Play's conversion of the USD default (charmed) |

- Exact point availability is confirmed only from Apple's published step rules (A30). Jan checks each value in App
  Store Connect ("See Additional Prices") and Play's price preview **after** saving, because Play "charms" converted
  prices (G21). A per-country value Play changes on save is fixed by editing that country again.
- Apple never moves subscription prices for tax or currency changes (A30). A VAT change in a euro country later needs a
  manual Play re-entry to keep €6.00.
- The paywall never shows our numbers. It shows the store's `displayPrice` (§16).

## 6. Fees and net per sale (at the same price)

Both stores take **15 %** on our subscriptions:
- Apple Small Business Program, after enrolment takes effect (A7, A34);
- Google 10 % + 5 % billing fee in the EEA/UK/US and 15 % elsewhere (G13).

The commission is on the price **without** VAT. That is stated for Apple (Schedule 2); for Google it is an inference.
Web figures are F's Stripe rates (Czech account): standard EEA card 1.5 % + 6.50 Kč, international 3.15 % + 6.50 Kč,
+2 % currency conversion, Billing 0.7 %. They assume no VAT is remitted on web sales (J4).

| Market, plan | Web net (Stripe) | Store net (either store) | Store vs web |
|---|---|---|---|
| CZ monthly 150 Kč | ~140 Kč | 150 ÷ 1.21 × 0.85 = **105 Kč** | −25 % |
| CZ yearly 1,500 Kč | ~1,460 Kč | **1,054 Kč** | −28 % |
| DE monthly €6 | ~€5.61 | 6 ÷ 1.19 × 0.85 = **€4.29** | −24 % |
| DE yearly €60 | ~€58.42 | **€42.86** | −27 % |
| US monthly $6 | ~$5.37 | 6 × 0.85 = **$5.10** | −5 % |
| US yearly $60 | ~$56.21 | **$51.00** | −9 % |

- In Europe, about a quarter of the price goes on VAT plus the store fee, because the web price includes no VAT today.
  If web sales ever carry VAT (J4: Jan keeps the price), the gap shrinks to about −8 % (CZ monthly web: 150 ÷ 1.21 −
  fees ≈ 114 Kč against 105 Kč).
- Accepted by Jan as the price of fairness (J2). The web keeps vouchers, promo prices and referrals. Outside the US the
  app may not say so; e-mails and the newsletter may (3.1.3: "communications outside of the app").
- Payout timing: Apple pays within 45 days of the end of the fiscal month; Google around the 15th of the following
  month. These are F's figures, not re-verified here; they are not load-bearing.

## 7. VAT and accounting (J4)

- **In-app sales:** Apple (commissionaire) and Google charge and remit VAT to the buyer's country (L1, A29). Jan does
  not register for OSS for them and issues no invoices to buyers. Store statements are the accounting records.
- **The one legal duty that follows (L8, inference from the statute, the least certain point here):**
  - Jan supplies a service to an Irish company (Apple Distribution International / Google Commerce Ltd).
  - Under §6i of the Czech VAT act, that makes a non-VAT-payer an **identifikovaná osoba** "ode dne poskytnutí
    služby" - from the first payout period, with no threshold.
  - Consequence: register at the tax office, then file a summary report (souhrnné hlášení) for the months with
    supplies.
  - Whether it is §6i (supply to the store) or §6h (receiving the store's fee as a service) depends on how each store
    words it. Google's EU text says "supply … of your app to Google" (§6i).
  - Either way he becomes an identified person. **This is the item for the accountant** (J4 keeps it because it is a
    duty, not a choice). Check it before the first payout month ends.
- **Google after 1 Mar 2027 (G22):** the "Offered by" field shows Jan in the EEA/UK. The VAT position should not
  change: Art. 9a makes a store that authorises the charge the deemed supplier (L1). But Google has not published the
  new seller terms for in-app purchases. **Re-read them in February 2027**, in case withdrawal handling moves to the
  developer.
- **Not a store matter, flagged because it is close:** the Czech "Odstoupit od smlouvy" button (§1830a, from
  **1 Jan 2027**) applies to Jan's own web Stripe checkout (L3).

## 8. Free trial in the apps (J3)

Today: a 10-day web trial, no payment method, once per player (eligibility = no `membership` row), account at least 7
days old, never auto-converts; `StartFreeTrial` is `#[NotInNativeApp]`.

| | (a) Web trial startable in the app | (b) Store intro offer (free trial) | (c) Both: web trial on the web, store trial in the apps, one eligibility rule |
|---|---|---|---|
| Apple | **No primary text allows it.** 3.1.1: apps "may not use their own mechanisms to unlock content or functionality"; 3.1.2(a): "Auto-renewable subscription apps may offer a free trial period … by providing the relevant information set forth in App Store Connect"; the only non-IAP trial wording is for "Non-subscription apps" (and even that one uses a free IAP item). Unverifiable, review risk (A1, A19) | Allowed (3.1.2(a)). Durations 3 days, 1 or 2 weeks, 1/2/3/6 months, 1 year (no 10 days). Starts the paid subscription, billed at trial end. One per subscription group per Apple Account, **but our server can sign eligibility per purchase** (A10) | as (b) in the app; a trial **started on the web** may be used in the app (3.1.3(b), acquired on the web site, IAP available) |
| Google | Probably allowed (the payments policy covers "requiring or accepting payment"; a free grant takes none - inference). Conversion must still go through Play | Allowed; 3 days - 3 years (10 days possible); **developer-determined eligibility** (G15) | as (b) |
| Payment method | none | required by the store, auto-converts (Apple: "they won't be billed until the offer duration ends"); Google: not stated on a primary page | - |
| Eligibility conflicts | none new (one rule) | store rule alone would allow a web-trial user a second trial | solved: one rule decides both |
| Build | small (lift the guard on 2 routes) | intro offer in both consoles + eligibility signing | (b) + reuse of `FreeTrial` rules |

**Recommendation: (c).**
- **On the web:** nothing changes.
- **In the apps:** the trial is the store's free-trial intro offer, shown and granted by the web's existing rule
  (no membership row, account ≥ 7 days old):
  - Apple: `introductoryOfferEligibility(compactJWS:)` with `allowIntroductoryOffer` = our rule;
  - Google: a developer-determined offer whose token is passed only when our rule allows it.
- **(a) is not recommended on iOS.** No Apple text allows a server-side unlock started in a subscription app, and two
  texts point the other way. On Android alone it would split the apps' behaviour for little gain.

**Length (Jan decides):** Apple cannot do 10 days. Recommendation: **1 week on both stores.** The store trial asks for
a card and converts on its own, so it is shorter than the free web trial, and both stores then show the same offer.
Alternative: 2 weeks on Apple and 10 days on Google.

**Eligibility conflicts, resolved by the one rule:**

| Player | Web | Apps |
|---|---|---|
| Never had membership, account ≥ 7 days | web trial offered | store trial offered (Apple: also only when StoreKit's `isEligibleForIntroOffer` is true) |
| Account < 7 days | "trial unlocks on {date}" | can subscribe, no trial line |
| Used the web trial (row exists), trial still running | - | paywall without a trial; note "Your free days run until {date}; a subscription bought here is billed from today" |
| Used the web trial, ended | checkout without trial | paywall without a trial (Apple JWS `false`, Google base-plan token) |
| Took the store trial (row created with `trial_*` + source `app_store_offer` / `google_play_offer`) | no web trial (row exists); checkout refused while the store subscription is alive; after it ends, a normal checkout | - |
| Apple ID already redeemed the group's intro offer under another MSP account | - | Apple's own check: no trial line, full price |
| Google account had a Play trial under another MSP account | - | developer-determined offers are not checked by Google, so a second MSP account (≥ 7 days old) could get a second trial - the same exposure the web has today; accepted |
| Lifetime / voucher / admin grant | as today | no paywall (lifetime) or no trial (row exists) |

**Trial-ending reminder:**
- Optional, recommended. It is a separate small message and query over ledger rows with `offer_phase = free_trial`
  and `offer_ends_at` in 3 days. It does not reuse the web cron, whose query and texts are built on `trial_ends_at`.
- Its own e-mail says: "Your trial becomes a paid subscription on {date} unless you cancel it in your App Store /
  Google Play subscriptions."
- No Czech rule requires it (L4). The EU Digital Fairness Act proposal of 11 Nov 2026 points this way (S).

**This is Jan's decision, not settled.** (c) means the app trial needs a card and converts on its own, which differs
from the cardless web trial he has today. If he prefers to keep the app trial cardless, the only path is (a), which on
iOS carries the review risk described above.

**Before building on (c):** the day-one sandbox spike of §13.3 confirms that `allowIntroductoryOffer: false` really
suppresses the offer on iOS 17.

---

# Implementation spec

## 10. Data model

All schema changes go through generated migrations (`doctrine:migrations:diff`); Jan runs them. Nothing below is hand
written SQL.

### 10.1 `player.store_account_token` (J5)

- `uuid`, nullable, **unique**. Filled by the handler that renders the paywall for the first time
  (`EnsureStoreAccountToken`, idempotent), never by a migration backfill.
- **Derivation:** `Uuid::uuid5(STORE_ACCOUNT_TOKEN_NAMESPACE, $player->id->toString())`, where
  `STORE_ACCOUNT_TOKEN_NAMESPACE` is a fixed UUID constant in `Value\StoreAccountToken` (generated once, committed,
  never changed).
  - Deterministic: the same player gets the same token on every device and every reinstall, so a purchase made on any
    device maps to the same account without a round trip.
  - One-way (SHA-1 name-based): Apple and Google never see the internal player id. Google asks for exactly this: the
    obfuscated account id should be a one-way hash, not the raw id (verification row G3).
  - It is still stored, because the notification receivers must go **token → player** by a unique-index lookup, and
    because the ledger must keep mapping after the player is deleted (§10.2, §17).
  - Valid for both stores: Apple requires a UUID for `appAccountToken`; Google accepts a string up to 64 characters for
    `obfuscatedAccountId` (rows A9, G3). The same value is used on both.
- The token is **never accepted from the client as an identity**: the server renders it into the paywall for the
  signed-in player and later compares what the store echoes with the stored value.

### 10.2 New entity `StoreSubscription` (table `store_subscription`) - the ledger

One row per store subscription chain (Apple) or per purchase token (Google). It survives account deletion.

| Column | Type | Notes |
|---|---|---|
| `id` | uuid PK | `Uuid::uuid7()` |
| `player_id` | uuid, nullable, FK `player` | set to null by `DeletePlayerHandler` (entity method `detachDeletedPlayer()`), never cascaded |
| `account_token` | uuid, nullable | what the store echoed (`appAccountToken` / `obfuscatedExternalAccountId`); kept after deletion |
| `store` | varchar(16) enum `StoreKind`: `app_store`, `google_play` | |
| `environment` | varchar(16) enum `StoreEnvironment`: `production`, `sandbox` | Apple `environment`; Google: `sandbox` when `testPurchase` is present |
| `store_key` | varchar(255) | Apple `originalTransactionId`; Google purchase token. **Unique together with `store`** |
| `linked_store_key` | varchar(255), nullable | Google `linkedPurchaseToken` (plan change, resubscribe) |
| `replaced_by_id` | uuid, nullable, FK self | Google: the row of the newer token that superseded this one |
| `product_id` | varchar(128) | Apple product id / Google product id |
| `base_plan_id` | varchar(64), nullable | Google base plan (`monthly`, `yearly`) |
| `plan` | varchar(16) enum `MembershipPlan` (`monthly`, `yearly`) | derived from the product/base plan; the existing enum |
| `state` | varchar(24) enum `StoreSubscriptionState` | see §11.1 |
| `auto_renew` | bool | Apple `autoRenewStatus`; Google `autoRenewingPlan.autoRenewEnabled` |
| `expires_at` | timestamptz, nullable | Apple `expiresDate` of the latest transaction; Google `lineItems[0].expiryTime` |
| `grace_expires_at` | timestamptz, nullable | Apple `gracePeriodExpiresDate`; Google: `expires_at` while `IN_GRACE_PERIOD` (the line item expiry moves to the grace end - verify with a test purchase) |
| `revoked_at` | timestamptz, nullable | Apple `revocationDate`; Google voided purchase / `REVOKED` time |
| `revocation_reason` | varchar(32), nullable | |
| `ended_seen_at` | timestamptz, nullable | first sync that saw a no-access state; clamps `ends_at` (§11.2) |
| `offer_phase` | varchar(24), nullable | `free_trial` while a store intro offer runs (Apple `offerType`/`offerDiscountType`; Google line item `offerPhase`) |
| `offer_ends_at` | timestamptz, nullable | end of that offer phase |
| `last_snapshot` | jsonb, nullable | the last decoded store state, for the admin detail page only |
| `started_at` | timestamptz | Apple `originalPurchaseDate`; Google `startTime` |
| `latest_transaction_id` | varchar(64), nullable | Apple `transactionId`; Google `latestOrderId` |
| `last_event_signed_at` | timestamptz, nullable | ordering guard for logs only; the state always comes from a fresh API read |
| `last_synced_at` | timestamptz | |
| `conflict` | varchar(24) enum, nullable: `stripe_alive`, `other_account`, `unknown_account` | admin visibility, §14 |
| `created_at`, `updated_at` | timestamptz | |

Indexes: unique (`store`, `store_key`); `player_id`; `account_token`; partial index on `expires_at` for the reconcile
cron.

### 10.3 New entity `StoreNotification` (table `store_notification`) - idempotency and audit

| Column | Notes |
|---|---|
| `id` uuid PK | |
| `store` | `StoreKind` |
| `notification_id` varchar(128) | Apple `notificationUUID`; Google Pub/Sub `message.messageId`. **Unique together with `store`** |
| `type`, `subtype` | varchar(48) each; Google: the numeric type mapped to its name |
| `environment` | |
| `store_key` | nullable (TEST notifications have none) |
| `signed_at` | Apple `signedDate`; Google `eventTimeMillis` |
| `received_at`, `processed_at` | |
| `outcome` | varchar(24): `synced`, `ignored_unknown`, `ignored_deleted_player`, `ignored_wrong_app`, `test`, `failed` |

A cron prunes rows older than 400 days (one year of support history plus margin).

### 10.4 `membership` changes

- **Drop `membership.platform`.** It describes the viewer's device (the `Platform` enum), was only ever written with
  its default `web`, and needs no backfill. `isManagedByAppStore() / isManagedByPlayStore() / isManagedByStripe()` move
  to the new relation below.
- **Add `membership.store_subscription_id`** (uuid, nullable, unique, FK `store_subscription`, `ON DELETE SET NULL`):
  the store chain that currently **writes** the subscription columns. This is the "one writer" switch:
  - null → Stripe (`UpdateMembershipSubscriptionHandler`, `CancelMembershipSubscriptionHandler`,
    `TerminateMembershipDueToDisputeHandler`) owns `ends_at`, `billing_period_ends_at`, `renewed_billing_period_end`;
  - set → only the store projection (§11.3) writes them, and every Stripe handler leaves them alone (§13).
- **Unchanged:** `granted_until` (trial, vouchers, admin, lifetime) is never written by store code;
  `trial_*` columns keep their meaning (`trial_converted_at` is also set by the first store projection).
- The read side keeps `GREATEST(COALESCE(ends_at, billing_period_ends_at), granted_until)` - no query changes.
- `Results\PlayerMembership` gains `billingSource` (`stripe` / `app_store` / `google_play` / `none`), read through a
  left join, so the web page and e-mails can choose their texts without another query.

## 11. State machine

**Principle (same as Stripe today, `docs/features/stripe.md`): a notification is only a trigger. The state always
comes from a fresh read of the store API, and the membership columns are a pure function of that state.** So order,
duplicates and missed notifications do not matter: the last sync wins, and every sync computes the same result from the
same store state. Both stores tell us to do exactly this: Google calls `subscriptionsv2.get` the source of truth
(row G6), and Apple's Get All Subscription Statuses returns the status "as of" now (row A14).

### 11.1 Our states (`StoreSubscriptionState`)

| State | Access | Apple status (Get All Subscription Statuses) | Google `subscriptionState` |
|---|---|---|---|
| `pending` | no | - (a pending purchase - Ask to Buy, SCA - has no transaction yet) | `SUBSCRIPTION_STATE_PENDING` |
| `active` | yes | 1 Active | `ACTIVE`; also `CANCELED` while `expiryTime` is in the future (auto-renew off, paid period still running) |
| `grace` | yes | 4 Billing Grace Period | `IN_GRACE_PERIOD` |
| `billing_retry` | no | 3 Billing Retry | `ON_HOLD` (account hold) |
| `paused` | no | - | `PAUSED` (pause is switched off in the console, §19; kept for completeness) |
| `expired` | no | 2 Expired | `EXPIRED`, `PENDING_PURCHASE_CANCELED`, `CANCELED` with `expiryTime` in the past |
| `revoked` | no | 5 Revoked (refund, Family Sharing revoked) | `EXPIRED` + a `SUBSCRIPTION_REVOKED` / voided-purchase notification seen for the token (`revoked_at` set) |
| `replaced` | no | - | the token was superseded by a newer token whose `linkedPurchaseToken` points here (plan change, resubscribe) |

`auto_renew` is stored next to the state (Apple `renewalInfo.autoRenewStatus`; Google
`lineItems[].autoRenewingPlan.autoRenewEnabled`).

### 11.2 Projection onto `membership` (only for the writer row, `membership.store_subscription_id`)

| Ledger state | `billing_period_ends_at` | `ends_at` |
|---|---|---|
| `active`, auto-renew on | `expires_at` | null |
| `active`, auto-renew off | null | `expires_at` |
| `grace` | Apple: `grace_expires_at`; Google: `expires_at` (Google "dynamically extends the expiryTime value until the grace period has expired", row G9) | null |
| `billing_retry`, `paused` | unchanged | `min(max(expires_at, grace_expires_at), ended_seen_at)` - in the past, so access is off; resumes on its own when the store recovers |
| `expired` | null | `min(max(expires_at, grace_expires_at), ended_seen_at)` |
| `revoked` | null | `min(revoked_at, expires_at)` |
| `pending` | never projected: a row that has never been `active`/`grace` creates no membership row, records no event and uses up no trial eligibility |
| `replaced` | not projected - the newer row becomes the writer in the same transaction |

- **`ended_seen_at`** (extra ledger column, timestamptz, nullable): set the first time a sync sees the row in a
  no-access state, cleared when it is active again. It clamps access, because no source says that Google moves
  `expiryTime` back when a subscription is revoked or charged back. Without the clamp, an `expiryTime` still in the
  future would keep access running.
- **`revoked_at`** is the store's revocation date (Apple `revocationDate`) or, on Google, the `eventTimeMillis` of the
  first `SUBSCRIPTION_REVOKED` / voided-purchase notification for the token. It is never moved later.

- **Deterministic, never "now".** Every value comes from the ledger row, so re-running a sync is a no-op.
- **Difference to Stripe on purpose:** Stripe's `Membership::cancel()` never hands back access, because Stripe webhooks
  arrive out of order and carry stale objects. Store syncs read the live state, so when the store says active again
  (Apple `REFUND_REVERSED` - "If your app revoked content or services as a result of the related refund, it needs to
  reinstate them" (R, notificationType page); `BILLING_RECOVERY`; Google `RECOVERED` / `RESTARTED`) the projection
  gives access back. The projection lives in its own entity method `Membership::projectStoreSubscription(
  StoreProjection $p, DateTimeImmutable $now)`; `cancel()` and `updateStripeSubscription()` stay Stripe-only.
- `granted_until` is never written. `trial_converted_at` is set by the first projection when `trial_ends_at` is set and
  `trial_converted_at` is null. That is a player who had the **web** trial; the funnel counts store conversions too.
- A store purchase that reaches `active`/`grace` for a player **without** a membership row creates one
  (`new Membership(...)`, which records `MembershipStarted` as the Stripe path does) with `store_subscription_id` set.
- Store trials do **not** write the `trial_*` columns. Those columns feed `isInFreeTrial()`, `isEndedFreeTrialOnly()`,
  the reminder cron, `GetFreeTrialStatistics`, the profile and the activity summary, all built for the cardless web
  trial. The store trial lives on the ledger (`offer_phase` = `free_trial`, `offer_ends_at`, two extra columns). The
  membership row's existence is what blocks a second trial anywhere (§13.3).

**Domain events come from the state diff, not from the notification type** (one place, so a missed notification
cannot lose an e-mail and a duplicate cannot send two):

| Diff (before → after, writer row) | Event (existing) |
|---|---|
| membership row created by the projection | `MembershipStarted` (constructor) |
| `active`/`grace` and `expires_at` moved past `renewed_billing_period_end`, and the row was already `active`/`grace`/`billing_retry` before (not the first purchase) | `MembershipSubscriptionRenewed`; `renewed_billing_period_end = expires_at` |
| auto-renew on → off while `active`, or `active`/`grace` → `expired`/`revoked` without an earlier auto-renew-off | `MembershipSubscriptionCancelled` (same "only once" rule as `cancel()`: record when `ends_at` was null) |

The e-mail handlers get a store variant of their texts (§13.6).

### 11.3 Apple: every notification type → action

Source: the raw `notificationType` and `subtype` pages (24 types, read 2026-12-02, R). The receiver handles **unknown
types and subtypes without failing** (log info, answer 200): Apple added `UNCLAIM_SEATS` on 2026-11-03 and its own
libraries lag the docs (row A15).

| Type | Subtypes | Meaning (Apple) | Our action | Resulting state (from the API read) |
|---|---|---|---|---|
| `SUBSCRIBED` | `INITIAL_BUY`, `RESUBSCRIBE` | first purchase in the group / resubscribe (also offer-code and win-back redemptions) | sync; map by `appAccountToken`, create the ledger row if new | `active` |
| `DID_RENEW` | none, `BILLING_RECOVERY` | renewed / recovered after a failure | sync | `active` (renewal event by diff) |
| `DID_CHANGE_RENEWAL_STATUS` | `AUTO_RENEW_DISABLED`, `AUTO_RENEW_ENABLED`, none (cancel after a price-increase notice) | auto-renew off/on, also off after an in-app refund request | sync | `active`, `auto_renew` flips (cancel event by diff) |
| `DID_CHANGE_RENEWAL_PREF` | `UPGRADE`, `DOWNGRADE`, none (downgrade undone), `INCREASE_QUANTITY`, `DECREASE_QUANTITY` | plan change: upgrade at once with prorated refund, downgrade at next renewal; seat changes (n/a) | sync; store the new `product_id`/`plan` from the latest transaction (upgrade) or nothing (downgrade: `autoRenewProductId` only, shown as "moves to monthly on …") | `active` |
| `OFFER_REDEEMED` | none, `UPGRADE`, `DOWNGRADE` | an active subscriber redeemed an offer | sync | `active` |
| `DID_FAIL_TO_RENEW` | `GRACE_PERIOD`, none | billing failed; with grace "continue to provide service", without it "you can stop providing" | sync | `grace` / `billing_retry` |
| `GRACE_PERIOD_EXPIRED` | - | grace over, still retrying (60 days) | sync | `billing_retry` |
| `EXPIRED` | `VOLUNTARY`, `BILLING_RETRY`, `PRICE_INCREASE`, `PRODUCT_NOT_FOR_SALE`, none | expired | sync | `expired` |
| `REFUND` | none, `SEATS` | refunded; `revocationDate`/`revocationReason` set | sync; store `revoked_at`, `revocation_reason` | `revoked` |
| `REFUND_REVERSED` | - | refund reversed; "needs to reinstate"; renewal date unchanged | sync | whatever the API says (usually `active`/`expired`) - access comes back |
| `REFUND_DECLINED` | - | refund request declined | log info, no sync needed (sync anyway: harmless) | unchanged |
| `CONSUMPTION_REQUEST` | - | Apple asks for consumption data (optional, needs customer consent, 12 h) | **v1: log info, do not answer** (Apple then decides without our data) | unchanged |
| `REVOKE` | - | lost access through Family Sharing / a group | sync (cannot happen with Family Sharing off; if it does: warning) | `revoked` |
| `PRICE_INCREASE` | `PENDING`, `ACCEPTED` | price-increase notice / consent | sync (no state change); log info | unchanged |
| `RENEWAL_EXTENDED` | - | a renewal date was extended (only if we call Extend) | sync | `active`, later `expires_at` |
| `RENEWAL_EXTENSION` | `SUMMARY`, `FAILURE` | mass extension progress | log info | unchanged |
| `TEST` | - | answer to Request a Test Notification | record `outcome = test`, log info | - |
| `ONE_TIME_CHARGE` | - | consumable / non-consumable purchase | not sold; log **warning** (misconfiguration) | - |
| `EXTERNAL_PURCHASE_TOKEN` | `CREATED`, `ACTIVE_TOKEN_REMINDER`, `UNREPORTED` | external-purchase APIs only | not used; log info | - |
| `METADATA_UPDATE`, `MIGRATION` (changelog: `MIGRATE`), `PRICE_CHANGE` | - | Advanced Commerce API only | not used; log info | - |
| `RESCIND_CONSENT` | - | parent withdrew consent for a child's app usage (`appData` payload, no transaction) | log **warning** (a person decides) - no automatic action in v1 | - |
| `UNCLAIM_SEATS` | - | group subscription seats (developer-hosted invitations) | not used; log info | - |

`inAppOwnershipType` other than `PURCHASED` (`FAMILY_SHARED`, `ASSIGNED`) is never projected (warning), because
Family Sharing stays off and no group subscription exists.

### 11.4 Google: every notification → action

Source: the raw RTDN reference (R). `subscriptionNotification` carries only `version`, `notificationType` and
`purchaseToken` (no `subscriptionId` any more); the receiver reads everything else from `subscriptionsv2.get`.

| # | Type | Meaning (Google) | Our action | Resulting state |
|---|---|---|---|---|
| 1 | `SUBSCRIPTION_RECOVERED` | recovered from account hold or resumed from pause | sync | `active` |
| 2 | `SUBSCRIPTION_RENEWED` | active subscription renewed | sync | `active` (renewal event by diff) |
| 3 | `SUBSCRIPTION_CANCELED` | "voluntarily or involuntarily cancelled" | sync | `active` with auto-renew off until `expiryTime`, then `expired` |
| 4 | `SUBSCRIPTION_PURCHASED` | new purchase | sync; map by `obfuscatedExternalAccountId`; **acknowledge** (§12.4); if `linkedPurchaseToken` is set, mark that row `replaced` and move the writer | `active` / `pending` |
| 5 | `SUBSCRIPTION_ON_HOLD` | account hold | sync | `billing_retry` |
| 6 | `SUBSCRIPTION_IN_GRACE_PERIOD` | grace period | sync | `grace` |
| 7 | `SUBSCRIPTION_RESTARTED` | restored from Play > Subscriptions before expiry | sync | `active`, auto-renew on |
| 8 | `SUBSCRIPTION_PRICE_CHANGE_CONFIRMED` | deprecated | sync, log info | unchanged |
| 9 | `SUBSCRIPTION_DEFERRED` | recurrence extended (only if we call defer) | sync | `active`, later `expires_at` |
| 10 | `SUBSCRIPTION_PAUSED` | paused | sync | `paused` |
| 11 | `SUBSCRIPTION_PAUSE_SCHEDULE_CHANGED` | pause schedule changed | sync | unchanged |
| 12 | `SUBSCRIPTION_REVOKED` | "revoked from the user before the expiration time" | set `revoked_at` = event time; sync | `revoked` |
| 13 | `SUBSCRIPTION_EXPIRED` | expired | sync | `expired` |
| 17 | `SUBSCRIPTION_ITEMS_CHANGED` | item in a bundle changed (n/a) | sync | unchanged |
| 18 | `SUBSCRIPTION_CANCELLATION_SCHEDULED` | installment plans only (n/a) | sync | unchanged |
| 19 | `SUBSCRIPTION_PRICE_CHANGE_UPDATED` | price change details updated | sync, log info | unchanged |
| 20 | `SUBSCRIPTION_PENDING_PURCHASE_CANCELED` | pending transaction cancelled | sync | `expired` (never had access) |
| 21 | `SUBSCRIPTION_PLAN_TRANSITION_UPDATED` | scheduled plan transition updated (retention offer) | sync | unchanged / new plan later |
| 22 | `SUBSCRIPTION_PRICE_STEP_UP_CONSENT_UPDATED` | price step-up consent (regions that require it) | sync, log info | unchanged |
| - | `voidedPurchaseNotification` | refund / chargeback voided the purchase (`purchaseToken`, `orderId`, `refundType`) | set `revoked_at`; sync | `revoked` |
| - | `pendingRefundReviewNotification` | a chargeback request we may answer via `ReviewRefund` | v1: log **warning** (Jan may answer in the console); no automatic answer | unchanged |
| - | `oneTimeProductNotification` | one-time products (not sold, not enabled) | log warning | - |
| - | `testNotification` | "Send test notification" in the console | `outcome = test`, log info | - |
| - | any unknown type number | Google adds types (17-22 are recent) | sync anyway (it is only a trigger), log info | from the API |

## 12. Server endpoints, verification, idempotency, ordering, logging

### 12.1 Routes

| Route | Controller (single action) | Called by | Auth |
|---|---|---|---|
| `POST /webhooks/app-store` | `AppStoreNotificationController` | Apple (production and sandbox URL may be the same, row A13) | JWS signature (§12.2) |
| `POST /webhooks/google-play` | `GooglePlayNotificationController` | Pub/Sub push | OIDC bearer token (§12.3) |
| `POST /native/store/apple/purchases` | `AttachAppStorePurchaseController` | the paywall page after a purchase or restore (fast path) | session + CSRF `store_purchase`; **app-only** |
| `POST /native/store/google/purchases` | `AttachGooglePlayPurchaseController` | same | same |

- The two webhooks are not under `/native/` (the stores call them), are CSRF-exempt, stateless, excluded from the
  bot-blocker / CrowdSec challenge (check on lily: Apple posts from `17.0.0.0/8`, row A13; Pub/Sub from Google ranges),
  and must answer within seconds.
- The attach routes carry a new `#[OnlyInNativeApp]` (404 on the web, the mirror of `#[NotInNativeApp]`) and require
  the `store-subscription` bridge component in the user agent.
- No separate restore route: restore posts the restored JWS / tokens to the same attach routes, one call per item.

### 12.2 Apple: JWS verification (`AppStoreSignedDataVerifier`)

Port of Apple's official `SignedDataVerifier` (Python/Node, row A12), ~150 lines on `openssl_x509_verify` +
`firebase/php-jwt` (already a dependency), or `hoels/app-store-server-library-php` 2.3.0 (MIT, 2026-09-04, adds
guzzle + phpseclib + an OCSP package). Recommendation: **own port** (no guzzle, no phpseclib), with the Python file as the
reference and its test vectors ported.

1. Header: `alg` must be `ES256`; `x5c` must have **exactly 3** certificates (leaf, intermediate, root).
2. The root in `x5c` must equal the pinned **Apple Root CA - G3** (`https://www.apple.com/certificateauthority/AppleRootCA-G3.cer`,
   SHA-256 `63:34:3A:BF:B8:9A:6A:03:EB:B5:7E:9B:3F:5F:A7:BE:7C:4F:5C:75:6F:30:17:B3:A8:C4:88:C3:65:3E:91:79`,
   valid to 2039-04-30, downloaded and checked 2026-12-02), committed to the repo.
3. Chain: intermediate signed by the root, leaf signed by the intermediate; intermediate has OID
   `1.2.840.113635.100.6.2.1`, leaf has OID `1.2.840.113635.100.6.11.1`.
4. Validity dates checked at the payload's `signedDate` (Apple's library does this when online checks are off). OCSP:
   off in v1 (the library makes it optional); revisit if Apple ever revokes a signing certificate.
5. Signature of the JWS with the leaf's public key.
6. Payload checks: `bundleId == com.myspeedpuzzling.app`; `environment` is `Production` or `Sandbox`; in Production
   `appAppleId` must equal the app's Apple ID (it is absent in sandbox notifications, row A15).
7. The same verifier decodes the nested `signedTransactionInfo` and `signedRenewalInfo` (each its own JWS with its own
   chain) and every JWS the app posts.

Apple's own libraries reject a payload whose environment differs from the verifier's (`INVALID_ENVIRONMENT`), so a
server that accepts both needs two instances. Ours takes the environment from the verified payload and records it.

### 12.3 Google: Pub/Sub push verification

- `Authorization: Bearer <JWT>`: a Google-signed OIDC token. Verify with `google/auth`'s ID-token verifier (or
  `firebase/php-jwt` + Google's JWKS `https://www.googleapis.com/oauth2/v3/certs`, cached in a cache pool):
  signature, `exp`, `iss` ∈ {`accounts.google.com`, `https://accounts.google.com`}, `aud` = our configured audience
  (`https://myspeedpuzzling.com/webhooks/google-play`), `email` = the push service account configured on the
  subscription, `email_verified = true` (row G7).
- Body: `{"message": {"data": "<base64 DeveloperNotification>", "messageId": "...", "publishTime": "..."},
  "subscription": "projects/.../subscriptions/..."}`. Check `packageName == com.myspeedpuzzling.app` and the
  subscription name.
- Ack semantics: a 2xx (102/200/201/202/204) acknowledges; anything else makes Pub/Sub redeliver with the subscription's
  retry policy (set exponential backoff 10 s - 600 s) for up to the retention (7 days default) (row G7).

### 12.4 Processing (both stores)

```
Webhook controller (only verifies and dispatches - CLAUDE.md: controllers contain no logic, no native SQL)
  verify (§12.2 / §12.3)             -- invalid → 401/400, log info, nothing stored
  dispatch ReceiveStoreNotification(store, notificationId, type, subtype, storeKey, signedAt, environment)
     -- SerializedByLock 'store-notification-{store}-{notificationId}'; handler:
        repository findOne(store, notificationId):
          exists with outcome 'synced'/'ignored_*'/'test'  → done (duplicate), controller answers 200
          exists with outcome 'failed', or outcome null and received_at older than 5 min (crashed mid-way) → retry
          missing → persist a new row (outcome null)
  dispatch SyncStoreSubscription(store, storeKey, notificationId)      -- HandledOutsideTransaction
     → store API read (Apple: Get All Subscription Statuses by originalTransactionId;
                       Google: subscriptionsv2.get by token)
     → dispatch RecordStoreSubscriptionState(store, storeKey, StoreSnapshot, notificationId)
          -- SerializedByLock 'store-subscription-{store}-{storeKey}'; own transaction
          → ledger upsert, mapping (§12.5), membership row loaded FOR UPDATE, writer resolution (§13.2),
            projection (§11.2), events, conflict flags, notification outcome
     → Google only, after the commit: acknowledge if needed (§12.6)
  answer 200 (Apple) / 204 (Google)
On a store API failure (timeout, 5xx, 429): the notification row gets outcome 'failed', answer 503 → the store retries
(Apple 1/12/24/48/72 h, Pub/Sub backoff); the daily reconcile catches anything left.
```

- **Why `HandledOutsideTransaction`:** the store call takes up to seconds; holding a transaction across it holds locks
  (CLAUDE.md, `CheckOnlineFinishPhoto` → `RecordOnlineMediaCheck`).
- **One writer, safely:** the Symfony lock keys are per subscription (`stripe-subscription-{id}`,
  `store-subscription-…`), so a Stripe handler and a store handler of the **same player** do not serialize on them. A
  lock taken inside a handler would not help either, because it is released before the middleware commits (the
  `SerializedByLock` docblock).
  - So every handler that writes the subscription columns loads the membership row with a **database row lock**:
    a new repository method `MembershipRepository::getByPlayerIdForUpdate()` (Doctrine
    `LockMode::PESSIMISTIC_WRITE`, ORM only, no native SQL).
  - It is held until that handler's transaction commits, so the second writer waits and then reads the committed
    state.
  - The handlers that use it: `UpdateMembershipSubscriptionHandler`, `CancelMembershipSubscriptionHandler`,
    `TerminateMembershipDueToDisputeHandler` and `RecordStoreSubscriptionState`.
  - The "is the other source alive?" checks run after that lock is taken.
- **Idempotency:** unique (`store`, `notification_id`) plus the per-notification lock; the API-read design makes a
  reprocessed notification a no-op.
- **Ordering:** irrelevant by design (live read). `last_event_signed_at` is stored for support only.
- **Replay safety:** a replayed Apple payload is still a validly signed, old notification - harmless, because we never
  act on its contents, only on the live API read it triggers. Same for Google (the token is re-read).
- **Access tokens** for the store APIs (Apple ES256 JWT, ≤ 60 min; Google OAuth2 service-account token) are cached in a
  Symfony cache pool with a TTL a few minutes under expiry - **never in instance properties** (FrankenPHP worker mode;
  or the service implements `ResetInterface`).
- **Apple base URLs:** `https://api.storekit.apple.com` and `https://api.storekit-sandbox.apple.com` (Apple changed the
  recommended domains on 2026-05-05; the old `*.itunes.apple.com` still work, row A16). The environment is known from
  the verified JWS; when it is not (an admin re-sync by id), call production first and on `4040010
  TransactionIdNotFoundError` call sandbox, exactly as Apple's API page says (row A17).

### 12.5 Mapping a store subscription to a player

1. **Existing ledger row** (same `store` + `store_key`): its `player_id` wins. A player change happens only by an admin
   action (§14).
2. **Google, token with `linkedPurchaseToken`:** the linked row's `player_id` wins (plan change / resubscribe keeps the
   owner); the old row becomes `replaced`.
3. **New row:** `account_token` → `player.store_account_token` (unique index). Google also checks
   `outOfAppPurchaseContext.expiredExternalAccountIdentifiers` for a resubscribe from the Play Store (row G5).
4. **Attach fast path:** the signed-in player posting the purchase must own the echoed token. If the token belongs to
   **another** player: no change, page says "This subscription belongs to another MySpeedPuzzling account",
   `conflict = other_account`, log info. If the purchase has **no** token (Apple: offer code redeemed in Settings,
   purchase started on the App Store), the signed-in player who restores it in the app gets it: Apple
   `Set App Account Token` (`PUT /inApps/v1/transactions/{originalTransactionId}/appAccountToken`, row A18) writes our
   token onto the subscription so renewals map by themselves; Google: the ledger row's `player_id` is set (the obfuscated
   id cannot be changed after purchase).
5. **Nothing matches:** row stored with `player_id = null`, `conflict = unknown_account`, log info; the reconcile cron
   logs a **warning** for such a row still unmapped after 48 h. Google: it is **not acknowledged**, so Google refunds it
   automatically after 3 days (the right outcome for a purchase we cannot deliver).

### 12.6 Google acknowledgement

- After a successful `RecordStoreSubscriptionState` for a token with `acknowledgementState =
  ACKNOWLEDGEMENT_STATE_PENDING`, mapped to a player, and with no `stripe_alive` conflict: call
  `purchases.subscriptions.acknowledge` (row G4). The **server** acknowledges, never the app, so a crashed app cannot
  cause a refund and an unmapped purchase can still be refunded by not acknowledging.
- **Double paid source on Google** (a Stripe subscription alive): do not acknowledge; call `subscriptionsv2.revoke`
  with a full refund at once, as Google recommends for purchases you will not honour ("don't wait for the
  acknowledgment window to expire; withhold acknowledgment and immediately revoke and refund", R, lifecycle page). Log a
  warning; the page tells the player they were not charged.
- A failed acknowledge is retried by the reconcile cron (every row with `acknowledgementState` pending and `created_at`
  older than 10 minutes); still pending after 48 h → warning.

### 12.7 Reconcile cron `myspeedpuzzling:store:reconcile` (daily, plus hourly for the first weeks)

- Re-syncs (dispatching `SyncStoreSubscription`) every ledger row whose `expires_at` is within the last or next 3
  days, every row in `pending`, `grace` or `billing_retry`, and every row with a failed notification.
- Apple: pulls `Get Notification History` (production, `startDate` = last run - 1 day; history keeps 180 days in
  production, 30 in sandbox) and processes anything not in `store_notification` (row A13).
- Google: stops re-reading a token 60 days after expiry (the purchase token is valid "until 60 days after expiration",
  R, lifecycle page).
- Lands as a lily.srv cron row (`feedback_handle_lily_crons_myself`).

### 12.8 Log levels (warning and above become Sentry issues)

| Case | Level |
|---|---|
| Invalid signature / OIDC token, wrong bundle or package, unknown type, TEST, sandbox transaction on production, deleted player's subscription, `other_account` refusal, Advanced-Commerce-only types | info |
| Store API transient error that will be retried | info |
| Store API failed after retries (answering 503), acknowledge failed for 48 h, an `unknown_account` row unmapped after 48 h | warning |
| Double paid source (Stripe + store), `ONE_TIME_CHARGE`, `FAMILY_SHARED`/`ASSIGNED` ownership, `RESCIND_CONSENT`, `pendingRefundReviewNotification` | warning |
| A JWS signed by a valid Apple chain whose payload fails our checks in an unexpected way (bug) | error |

Exceptions are logged as `'exception' => $e`. Payload contents (tokens, transaction ids) go into the context, never
the message.

## 13. Conflict rules: Stripe, trial, vouchers, referrals

The store cannot see Stripe and Stripe cannot see the store, so our server enforces **one living paid subscription per
player** and **one writer per membership row** (§10.4).

### 13.1 Code that must change (found in the current code, not in F)

| Where | Today | Change |
|---|---|---|
| `MembershipManagement::getMembershipPaymentUrl()` | refuses only when `stripeSubscriptionId !== null` and the row is alive | refuse first when `store_subscription_id` is set and its row is `active`/`grace`/`billing_retry`/`pending` (`PlayerAlreadyHaveMembership`, page says "billed by the App Store / Google Play") |
| `UpdateMembershipSubscriptionHandler` | falls back to `getByPlayerId()` and writes Stripe state onto whatever row the player has | when the row has a living store writer: **do not write**, log warning "two paid sources" (§13.2); when the store row is ended: clear `store_subscription_id` (handover to Stripe) and continue as today |
| `CancelMembershipSubscriptionHandler`, `TerminateMembershipDueToDisputeHandler` | write `ends_at` | skip the column writes while a store row is the writer (log info) |
| `Membership::isManagedByAppStore/PlayStore/Stripe()` | read `platform` | read the writer relation |
| `GetRunningStripeSubscriptionIds` (`myspeedpuzzling:stripe:refresh-subscriptions`) | `AND platform = 'web'` | `AND store_subscription_id IS NULL` (the column is dropped) |
| `PlayerMembership::planSwitchTarget()` | Stripe plan switch | null while a store row is the writer |
| `PlayerMembership::isEndedFreeTrialOnly()` | "trial, never anything else" = `trialEndsAt` set and `stripeSubscriptionId` null | also requires that the player never had a store subscription (`billingSource` history: any ledger row that reached `active`) |
| `DeletePlayerHandler` | removes the membership row, cancels Stripe | also detaches the ledger and cancels Google (§17) |
| `CreateAffiliatePayoutHandler` | keyed on `stripe_invoice_id` | unchanged: no payouts for store revenue in v1 (§13.5) |
| Terms of service (`terms_of_service` texts, 6 locales) | Stripe-only: "redirected to the Stripe payment gateway", refunds by us, Stripe portal | add a section "Membership bought in the iOS or Android app": billed by Apple / Google under their terms, cancel and refunds through the store, price shown in the app (needed because the paywall must link working Terms of Use, row A3) |
| E-mails `membership_subscribed`, `subscription_renewed`, `membership_cancelled` | "manage your subscription, cancel membership, or download invoices … on the membership page" | store variants: "Your membership is billed by the App Store / Google Play. Manage or cancel it in your Apple account / Google Play subscriptions." (e-mail may name both stores; it is outside the app). `subscription_payment_failed` is Stripe-only and stays so: the stores tell the customer themselves |

### 13.2 Rules

| Situation | Rule |
|---|---|
| Stripe subscription alive (incl. `past_due` in its retry period, `LiveSubscriptionGuard`) | no paywall in the app; status page. A store purchase that arrives anyway (race, Play Store outside the app): ledger row with `conflict = stripe_alive`, not the writer while Stripe is alive (handover row below). **Google:** revoke with full refund at once (§12.6). **Apple:** no refund API (row A20): warning to Sentry; the page tells the player "You already have a membership; request a refund at reportaproblem.apple.com"; Jan answers support |
| Store subscription alive, player opens the web membership page | status + "Billed by the App Store / Google Play - manage or cancel there" with the store's management link (`https://apps.apple.com/account/subscriptions`; `https://play.google.com/store/account/subscriptions?sku=membership&package=com.myspeedpuzzling.app`). No checkout, no portal, no plan switch |
| Store subscription alive, player starts a Stripe checkout (old tab) | refused (§13.1) |
| Store row ended (`expired`/`revoked`), player subscribes on the web | allowed; Stripe takes over the columns (handover) |
| Stripe ended, player buys in the app | allowed; the projection takes over (`store_subscription_id` set; the Stripe display fields `stripe_price_lookup_key`, `scheduled_price_*`, `stripe_discount_coupon_id` cleared; `stripe_subscription_id` stays as history) |
| **Writer handover, both directions** | One resolver, `MembershipBillingWriter::resolve()`, runs at the end of every store record, every Stripe update/cancel/dispute handler and the daily reconcile. It runs under the membership row lock (§12.4). If the current writer is ended (store row `expired`/`revoked`/`replaced`; Stripe row ended and `LiveSubscriptionGuard` finds nothing alive) and another source of the player is alive (a ledger row `active`/`grace`/`billing_retry`, including one flagged `stripe_alive`; or a living Stripe subscription), that source becomes the writer and the columns are re-projected. Example: an Apple subscription bought next to a living Stripe one starts giving access the moment Stripe ends. The player is never paying while having no access |
| Lifetime grant | no paywall, ever |
| One Apple ID / Google account, two MSP accounts | the subscription belongs to the account that bought it (`other_account`, §12.5). Moving it is an admin action |
| Player in a web trial or voucher days (`granted_until` in the future) buys in the app | allowed; the store bills from today (stores cannot turn our days into a trial); `granted_until` stays, so access is `GREATEST(...)` and nothing is lost. The paywall says so: "Your free days run until {date}. A subscription bought here is billed from today." |

### 13.3 Free trial and store intro offers

**Option (c) is a recommendation awaiting Jan's call** (§8). It changes the trial *inside the apps* from a cardless
10-day trial to a card-backed one that converts on its own. Implementation rules if he picks it:
- **Eligibility is one rule on both stores and the web: the player has no `membership` row** (the existing web rule)
  and the account is old enough (`FreeTrial::MINIMUM_ACCOUNT_AGE_DAYS` - 7 days when this was written, 0 since
  2026-12-02: no waiting period on the web).
- A store purchase that starts in a free-trial offer phase (Apple `offerType = 1` with a free-trial discount; Google
  `offerPhase` = free trial) creates the membership row when it becomes `active`, as any store purchase does (§11.2).
  The trial facts stay on the ledger (`offer_phase`, `offer_ends_at`), not in `trial_*`. The row's existence blocks a
  second trial everywhere.
- **Day-one spike (WP5, before anything else is built on it):** in the Apple sandbox on an iOS 17 device, a purchase
  with `allowIntroductoryOffer: false` must be charged without the trial, and one with `true` must get it. If `false`
  is ignored on iOS 17-18, the fallback is to offer the store trial only through Google and to show no trial line on
  iOS.
- **Apple:** the paywall always passes `introductoryOfferEligibility(compactJWS:)` signed by our server with
  `allowIntroductoryOffer` = our rule (claims `productId`, `allowIntroductoryOffer`, `transactionId` = the device's
  `AppTransaction.appTransactionID`; header `typ` "introductory-offer-eligibility"; ES256 with the In-App Purchase key,
  row A10). The trial line is shown only when our rule says yes **and** StoreKit's `isEligibleForIntroOffer` is true
  (Apple does not document whether `true` overrides its one-offer-per-group rule).
- **Google:** the free-trial offer is created with **developer-determined eligibility** and an offer tag `trial`; the
  app passes that offer's token only when the page says the player is eligible, otherwise the base plan's token (row
  G15).
- No `StartFreeTrial` in the apps: the web trial stays web-only (`#[NotInNativeApp]` unchanged). A web trial that is
  running is simply membership in the app (3.1.3(b), row A4).

### 13.4 Vouchers

- Voucher redemption stays web-only (`#[NotInNativeApp]`).
- **Free-months voucher, Google Play subscription alive:** `subscriptionsv2:defer` by N months (up to a year per call,
  full access, no charge, `SUBSCRIPTION_DEFERRED` follows; row G20) - the exact equivalent of today's Stripe
  `trial_end` push. The voucher is marked used only after the defer call succeeded.
- **Free-months voucher, App Store subscription alive:** Apple's Extend Subscription Renewal Date allows at most 90
  days, twice a year, only after a paid period, "doesn't count toward the one year of paid service", and Apple frames
  it as compensation for outages (App Store Server API, "Extending the renewal date for auto-renewable subscriptions",
  F) - not a voucher tool. So the days are added *after* the paid store period: `granted_until = max(now, store expires_at) + N months`.
  The claim page says "Your membership is billed by the App Store. The free months start when your paid period ends -
  turn off renewal in your Apple subscriptions so you are not charged during them." **Jan decides** (alternative:
  refuse free-months vouchers while an App Store subscription runs).
- **Percentage voucher:** stays on `player.claimed_discount_voucher` and applies only to a Stripe checkout. Store
  subscribers are told it applies to a web subscription.
- **Lifetime voucher, store subscription alive:** grant lifetime as today. Google: cancel the subscription
  (`subscriptionsv2.cancel`, stop renewals, paid period runs out). Apple: no cancel API - the e-mail and the page tell
  the player to turn off renewal in Apple settings (with the management link).

### 13.5 Referrals and promo prices

- **Superseded 2026-12-22 (Jan): store payments pay the affiliate too, 10 % of the price paid** -
  [referral-program.md](../../referral-program.md) "Store payments". The decision for v1 was:
- Referral payouts stay keyed on Stripe invoices: **no payout for store revenue in v1** (the stores do not tell us who
  referred whom, and the revenue arrives net of fees a month later). The referral page text "10 % of subscription
  revenue" gets "from subscriptions on the website" (6 locales).
- Early-adopter promo prices are Stripe-only.

### 13.6 Membership page and e-mails by billing source

`PlayerMembership::billingSource` picks the text. In the **apps**, the status page never names the website as a place
to buy, and the iOS app never names Google Play (guideline 2.3.10: no "names, icons, or imagery of other mobile
platforms", R). An Android subscriber in the iOS app sees "Your membership is billed outside this app" and vice versa.

## 14. Admin visibility

- `/admin/store-subscriptions` (new, admin only): ledger rows with player, store, environment, state, plan,
  auto-renew, `expires_at`, conflict, last notification; filters by conflict and environment.
- Detail page: the row's `store_notification` history (type, subtype, signed/received/processed, outcome), the last
  raw store snapshot (JSON, stored on the row as `last_snapshot`, admin-only), and actions:
  - **Re-sync now** (dispatches `SyncStoreSubscription`);
  - **Assign to player** (support moves a subscription between MSP accounts; Apple also calls Set App Account Token);
  - **Google: refund and revoke** (`subscriptionsv2.revoke` with full refund) and **cancel** (`subscriptionsv2.cancel`).
  Every action goes through a message handler and is logged.
- The existing member counts gain a split by billing source (Stripe / App Store / Google Play / grant / trial), with
  sandbox rows counted separately.
- Sentry warnings from §12.8 are the alerting; no extra Loki rule in v1.

## 15. Bridge component contract (web ↔ native)

Component name **`store-subscription`** on both platforms; the shells add it to the user agent's
`bridge-components: [...]` list only in builds that contain it. Web side: `assets/controllers/store_subscription_controller.js`
extends `BridgeComponent` from `@hotwired/hotwire-native-bridge` (as `native_social_sign_in_controller.js` does).

### 15.1 Page → component data (rendered by Twig on the paywall element)

`data-store-subscription-*`: `account-token` (the player's UUID token), `products` (JSON: `[{plan, appleProductId,
googleProductId, googleBasePlanId, googleTrialOfferTag}]`), `trial-eligible` (bool, our rule), `intro-eligibility-url`
(Apple JWS endpoint, below), `attach-url`, `csrf-token`, `return-url` (the status page).

One more app-only route: `GET /native/store/apple/intro-eligibility?productId=…&appTransactionId=…` returns the signed
compact JWS for the signed-in player (§13.3). Short-lived (exp 5 min).

### 15.2 Messages

| Event (web → native) | Data sent | Reply (native → web) |
|---|---|---|
| `connect` | `{products: [...ids]}` | `{store: "app_store"\|"google_play", canMakePayments: bool, products: [{plan, productId, basePlanId?, displayName, displayPrice, price: "6.00", currency: "EUR", period: "P1M"\|"P1Y", introOffer: {type: "free_trial", period: "P2W", offerToken?} \| null, offerToken (Android base plan)}], appTransactionId? (iOS)}` |
| `purchase` | `{plan, productId, accountToken, offerToken? (Android), introEligibilityJws? (iOS)}` | `{status: "purchased", jws (iOS) \| purchaseToken (Android), productId}` · `{status: "pending"}` (Ask to Buy, SCA, slow card) · `{status: "cancelled"}` · `{status: "failed", code, message}` |
| `restore` | `{}` | iOS: `{status: "ok", jws: [...]}` from `AppStore.sync()` then `Transaction.currentEntitlements`; Android: `{status: "ok", purchases: [{purchaseToken, productId}]}` from `queryPurchasesAsync(SUBS)` |
| `manage` | `{productId?}` | iOS `AppStore.showManageSubscriptions(in:)`; Android opens the Play deep link. Reply `{status: "closed"}` → the page reloads its status |

Codes for `failed`: `not_allowed` (iOS `canMakePayments` false / parental controls), `network`, `store_unavailable`,
`product_unavailable`, `already_owned` (Android `ITEM_ALREADY_OWNED` → run restore), `unknown`.

### 15.3 Flows

**Purchase.**
1. The paywall renders the plans with skeleton prices and sends `connect`. Prices shown are only the store's
   `displayPrice` (never our numbers). No reply within 8 s → "The store is not available right now" + retry.
2. Tap → `purchase`. iOS: `product.purchase(confirmIn: scene, options: [.appAccountToken(token),
   .introductoryOfferEligibility(compactJWS:)])` (`confirmIn` is Apple's recommendation for UIKit apps, row A8).
   Android: `launchBillingFlow` with `setObfuscatedAccountId(token)` and the chosen `offerToken`.
3. Native replies with the signed transaction (iOS: `VerificationResult.jwsRepresentation`, after StoreKit's own
   verification passed) or the purchase token. iOS then calls `transaction.finish()` at once - the server learns about
   the purchase from the notification even if the next step fails, so finishing early loses nothing. **Android never
   acknowledges** (the server does, §12.6).
4. The page POSTs it to the attach route; the server verifies, reads the store API, records, projects, and answers
   `{result: "active" | "pending" | "other_account" | "stripe_alive" | "failed"}` with a translated message.
5. `active` → Turbo visit to the status page ("Welcome, member"). Network error on step 4 → "Your purchase went through.
   It will show here within a few minutes." + a retry button (notification path covers it).

**Restore** ("Restore purchases" on the paywall and on the status page): `restore` → each JWS / token is posted to the
attach route → the page shows the result (`active`, nothing found, or `other_account`).

**Updates outside the page.** iOS: a `Transaction.updates` task started at launch finishes every verified transaction
(renewals, Ask to Buy approvals, offer codes); the server learns from notifications. Android: a
`PurchasesUpdatedListener` registered at app start forwards nothing to the server (RTDN does it) and never acknowledges.
`StoreKit.Message` (billing-issue sheets) is left at its default (shown by the system).

### 15.4 Native implementation notes

- iOS: StoreKit 2 only (no original StoreKit), deployment target stays 17.0 (`ios/project.yml`); everything used exists
  since iOS 15 except `confirmIn: UIScene` (17.0) and `AppTransaction` (16.0). A `.storekit` configuration file in the
  repo for local runs (§18).
- Android: `com.android.billingclient:billing-ktx:9.1.0` (the current version on the getting-ready page, R),
  `enableAutoServiceReconnection()`, one `BillingClient` per process.
- Both: the component never decides eligibility or ownership; it only executes what the page asks and reports what the
  store says.

## 16. Paywall content per store, and gating

### 16.1 Gating (D5 narrowed)

`MembershipController` renders, in this order:
1. Web (`PlatformDetector::isWeb()`): today's `membership.html.twig`, with the store-subscriber branch of §13.2.
2. App **with** `store-subscription` in the user agent (`hasBridgeComponent('store-subscription')`), signed in, no
   lifetime grant, no living Stripe subscription (row + `LiveSubscriptionGuard`), no living store subscription:
   **`membership/native_store.html.twig`** (the paywall).
3. Any other app request (older binaries, members, Stripe subscribers, lifetime): `membership/native.html.twig`
   (status), extended with "Manage subscription" (bridge `manage`) for a subscriber of **this** app's store and
   "Restore purchases" when the component is present.

- Stripe checkout, billing portal, plan switch, vouchers, web trial start and referral routes keep `#[NotInNativeApp]`
  **permanently**.
- New routes (attach, intro eligibility) carry `#[OnlyInNativeApp]`.
- Members-only locks in the app (Insights, members modal) may link to the paywall **only** when the component is
  advertised. Otherwise they keep today's no-button lock. Twig: `native_bridge_component('store-subscription')`.
- Selling can never be switched on for a reviewed binary without the component: the gate is the binary's user agent,
  never a server flag (A5, D7).

### 16.2 Required content (both stores; one template)

| Element | Apple | Google | How |
|---|---|---|---|
| Subscription name and length; what members get | A3 ("Subscription name and duration, and the content or services") | G19 ("clearly and explicitly disclosing your offer terms") | Store `displayName` + period; `_benefits.html.twig` stays THE list (CLAUDE.md rule) |
| Full price per period, localized, **the billed amount the most prominent price** | A3 | G19 (violation: annual plan shown most prominently as monthly cost) | `displayPrice` from the store, large; the yearly plan's monthly equivalent only small and below (L5 allows it) |
| Auto-renewal and how to cancel | Schedule 2 §3.8(b) | G19 ("automatic renewal terms", "online method to cancel" incl. a link to Play's Subscription Center) | Fixed text: "Renews automatically until you cancel. Cancel any time in your App Store / Google Play subscriptions." + Manage link (Android: Play deep link) |
| Free trial: length and the price after it | A3 ("clearly indicate how long the free trial lasts and the price billed once the free trial is over") | G19 (violation: trial without its end price) | "{trial length} free, then {displayPrice} per month" - only when eligible (§8, if a store trial is chosen) |
| Restore | A3 ("sign in or restore") | G24 | "Restore purchases" button |
| Terms of Use (EULA) and Privacy Policy links | A3 - in the app **and** in App Store metadata | - (policy asks for clear terms) | Links to `terms_of_service` (with the new store section) and `privacy_policy`; App Store description carries the Terms link (or set a custom EULA in App Store Connect) |
| A way to dismiss the paywall | - | G19 (violation: missing dismiss) | Normal back/close navigation; the paywall is a page, not a modal trap |
| Localization | A3 ("localized") | G19 (incomplete localisation is a violation) | All 6 locales; product names and descriptions in both consoles in 6 locales |

**Never on the paywall or any app page:** a web price, the website as a place to buy, vouchers, referral, promo prices,
the web trial button, "cheaper on the web" (A2, G1). Nor, on iOS, the name of Google Play (2.3.10).

`NativeAppPurchaseCanaryTest` is extended:
- an app UA **without** the component gets the status page and no store markup;
- an app UA **with** it gets the paywall, which contains the Terms, Privacy and Restore links and no web price, no
  `/membership` plan link and no Stripe URL;
- a store subscriber on the web gets no Stripe portal or plan switch;
- the attach routes answer 404 on the web.

## 17. Account deletion

| | App Store subscription alive | Google Play subscription alive |
|---|---|---|
| Before deleting (web and app deletion page) | Notice: "Your membership is billed by Apple and will continue until you cancel it. Please cancel it first." + Manage button (app: bridge `manage` → `showManageSubscriptions`; web: `https://apps.apple.com/account/subscriptions/`). Buttons "Delete now" and, optionally, "Delete when my subscription ends" (Apple allows scheduling only "as long as there's also an option to delete the account immediately", A24) | Notice: "Your Google Play subscription will be cancelled. You keep nothing after deletion; no refund is issued." (G17 asks only that extra steps are "clearly outlined") |
| `DeletePlayerHandler` | Nothing can stop Apple's billing (A20). Detach: ledger `player_id = null` (row kept), `membership` row removed as today (`store_subscription_id` FK set null) | `subscriptionsv2:cancel` with `DEVELOPER_REQUESTED_STOP_PAYMENTS` ("cannot be restored"; no refund), then detach as on Apple. A failed cancel is a warning, as for Stripe today |
| Later notifications | `outcome = ignored_deleted_player`, info | same |

- v1 builds "Delete now" only; scheduled deletion is optional (Jan decides) and needs a deferred-deletion job.
- The ledger keeps no personal data beyond the store ids and the token. Rows of deleted players are pruned 400 days
  after `expires_at`, the same horizon as `store_notification`.
- The README pre-submission item "revoke the Sign in with Apple token on deletion" is unrelated and unchanged.

## 18. Test plan

### 18.1 PHP unit / integration tests (CI, no store access)

- **`AppStoreSignedDataVerifierTest`**: a test PKI generated in the test (root → intermediate with OID
  `1.2.840.113635.100.6.2.1` → leaf with `1.2.840.113635.100.6.11.1`, P-256), the pinned root replaced by the test root
  through the constructor. Cases:
  - valid;
  - wrong root;
  - missing intermediate OID;
  - missing leaf OID;
  - 2 or 4 certificates;
  - `alg` not ES256;
  - leaf expired at `signedDate`;
  - tampered payload;
  - wrong `bundleId`;
  - production without `appAppleId`;
  - sandbox without `appAppleId` (accepted);
  - an Xcode-environment payload (rejected).

  Plus **Apple's own test vectors** from `app-store-server-library-python/tests/resources` (signed with Apple's test
  certificates), ported as fixtures.
- **Signed fixture payloads**: a fixture builder that signs `responseBodyV2DecodedPayload` / transaction / renewal-info
  JSON with the test PKI. One fixture per row of §11.3 (every type + subtype) → expected ledger state and expected
  membership columns from §11.2.
- **Google**: OIDC verification with a locally signed JWT and a fake JWKS: valid; wrong `aud`; wrong `email`;
  `email_verified=false`; wrong `iss`; expired. RTDN fixtures for every type of §11.4, with `subscriptionsv2` JSON
  fixtures for each `subscriptionState`, including:
  - `linkedPurchaseToken`;
  - `testPurchase`;
  - `outOfAppPurchaseContext`;
  - a pending acknowledgement.
- **Projection and events** (`Membership::projectStoreSubscription` unit tests):
  - each state → columns;
  - renewal event only once per period;
  - cancel event only once;
  - `REFUND_REVERSED` gives access back;
  - `trial_converted_at` is set;
  - `granted_until` is untouched.
- **Handlers** (store APIs faked behind interfaces `AppStoreServerApi` / `GooglePlayDeveloperApi`; recorded JSON from
  one real sandbox call each, made during WP8):
  - duplicate notification → processed once;
  - API failure → 503 and `outcome = failed`, then a retry succeeds;
  - out-of-order notifications → same final state;
  - unknown account → unmapped, not acknowledged;
  - other account → refused;
  - Stripe alive + Google purchase → revoked with refund;
  - Stripe alive + Apple purchase → ledger only + warning;
  - store writer + late Stripe webhook → columns untouched;
  - Stripe checkout while store alive → refused;
  - free-months voucher → Google defer called / Apple grant after period end;
  - lifetime voucher → Google cancel called;
  - deletion → Google cancel called, ledger detached, Apple notice only.
- **Trial**:
  - eligibility JWS claims (`allowIntroductoryOffer` follows the no-row + 7-days rule);
  - store trial creates a row with `trial_*` and source;
  - web trial refused afterwards.
- **Canary and paywall content** (§16.2), with both real app user agents with and without the component.
- **Lock**: `RecordStoreSubscriptionState` and `UpdateMembershipSubscription` for the same player serialize (the shared
  `membership-player-` key).

### 18.2 Native unit tests

- **iOS**: `StoreKitTest` / `SKTestSession` with `MySpeedPuzzling.storekit` (both products, the intro offer). Cases:
  - products load;
  - purchase → reply carries a JWS;
  - cancel;
  - pending (Ask to Buy via `askToBuyEnabled`);
  - failure;
  - restore;
  - `Transaction.updates` finishes renewals.

  Xcode-signed transactions test the component only, never the server (A32).
- **Android**: the component against a fake `BillingClient` wrapper:
  - product details;
  - `launchBillingFlow` params (obfuscated id, offer token);
  - `ITEM_ALREADY_OWNED` → restore path;
  - pending;
  - user cancel;
  - service disconnect.

### 18.3 Store sandboxes (against production, dark)

- **Apple** (TestFlight build, sandbox Apple Accounts; renewals 1 month = 5 min, up to 12; billing failure by turning
  off "Allow Purchases & Renewals"; refunds through `beginRefundRequest` with "DECLINE" / "GRANT_PRORATED"):
  - purchase;
  - 3 renewals (renewal e-mail sent once each);
  - auto-renew off (cancel e-mail) and on;
  - expiry;
  - grace → recovery;
  - grace → billing retry → expired;
  - refund → access off;
  - refund declined;
  - upgrade monthly → yearly (immediate) and downgrade (at renewal);
  - restore after reinstall;
  - restore under another MSP account (refused);
  - intro offer eligible / not eligible (JWS false);
  - Request a Test Notification for both environments;
  - Get Notification History pull.
- **Google** (closed track, license testers, test cards; renewals 1 month → 5 min, max 6; Play Billing Lab for grace and
  hold):
  - always-approves purchase → acknowledged within seconds;
  - always-declines;
  - slow card → pending → purchased;
  - approves-then-chargeback → voided → revoked;
  - 3 renewals;
  - cancel → expiry;
  - restart before expiry;
  - grace → recovery;
  - hold → expired;
  - plan change monthly → yearly (`CHARGE_FULL_PRICE`), new token linked, old `replaced`;
  - trial offer eligible / not (base plan token);
  - defer (voucher);
  - deletion cancel;
  - unmapped purchase made from the Play Store → not acknowledged → refunded after 3 days (5 min for testers);
  - "Send test notification" from Play Console.

### 18.4 End-to-end checklist before submitting

- [ ] Production deployed with billing, the canary green; no reviewed shell advertises the component yet.
- [ ] Apple production + sandbox notification URLs → `https://myspeedpuzzling.com/webhooks/app-store` (V2); test
  notification received in both environments.
- [ ] Pub/Sub push → production endpoint; the console test message received; subscription expiry "never".
- [ ] Bot-blocker / CrowdSec let `17.0.0.0/8` and Google push requests through to the two webhooks (checked on lily).
- [ ] A full purchase → renewal → cancel → expiry cycle on each store against production, membership page and e-mails
  correct in 2 locales.
- [ ] Paywall screenshot per subscription (App Review screenshot); Notes for Review written; demo account with an
  **ended** membership (A27) + one active member account.
- [ ] Terms of service store section live in 6 locales; App Store description links the Terms.
- [ ] `/admin/store-subscriptions` shows the test rows with environment `sandbox`.

## 19. Console checklist for Jan (click order, earliest first)

STATUS already has: Apple Individual account, Paid Apps agreement accepted 2026-12-02, app record created; Play
personal account created, identity verification submitted (waiting). Each step names the result to hand back to
Claude, if any.

**Apple (App Store Connect), can all be done now:**
1. Business → Agreements, Tax, and Banking: Paid Apps = Active; tax forms and bank account complete.
2. developer.apple.com/app-store/small-business-program → Enroll (Account Holder; no associated accounts). Approval
   date → STATUS.
3. Users and Access → Integrations → **In-App Purchase** → Generate key. Download the `.p8` once → Infisical, with key
   ID and issuer ID. (This key signs API calls **and** the intro-eligibility JWS, A10.)
4. Apps → MySpeedPuzzling → App Information: note the **Apple ID** of the app (numeric, for `appAppleId`).
5. Monetization → Subscriptions → create group **"Membership"** (display name in 6 locales).
6. In the group: subscription **`com.myspeedpuzzling.membership.yearly`** (reference name "Yearly"), duration 1 year;
   then **`com.myspeedpuzzling.membership.monthly`**, duration 1 month. Product ids are permanent and never reusable.
   Ranking: **yearly level 1 (top), monthly level 2**.
7. For each subscription:
   - availability: all storefronts;
   - price per §5: set the US base, then edit Czechia, every euro storefront and the UK by hand, checking "See
     Additional Prices" for the exact points;
   - display name + description in 6 locales;
   - **App Review screenshot** (the paywall on a simulator);
   - review note: "Membership page in the Profile tab → Membership" (since F9 the tab is "Me": "Me tab → Membership", `ios/fastlane/metadata/review_information/notes.txt`).
8. Each subscription → **Multiseat purchases: off** (A23). Family Sharing: leave **off** (cannot be undone, A22).
9. Subscriptions → Billing Grace Period: **on, 16 days, all renewals**.
10. Only if Jan picks trial option (c), §8: each subscription → Subscription Prices → Introductory Offers → **Free
    trial** (length per §8), all storefronts, new subscribers.
11. App Information → App Store Server Notifications:
    - Production URL `https://myspeedpuzzling.com/webhooks/app-store`, Version 2;
    - Sandbox URL: `https://sandbox.myspeedpuzzling.com/webhooks/app-store` during development, switched to the
      production URL before TestFlight testing against production (§18.4).
12. Users and Access → Sandbox → Test Accounts: 3 sandbox Apple Accounts (purchase / billing-failure / refund
    scenarios); set the renewal rate per account on the device.
13. App Privacy: add **Purchases → Purchase History**, linked to the user, not used for tracking.
14. Version 1.0 page (at submission):
    - add the subscription group and both subscriptions to the submission;
    - Notes for Review: where the paywall is, that membership can also be bought on our website by existing users
      (multiplatform, 3.1.3(b)), the demo accounts;
    - App Review Information: demo account with an ended membership;
    - Description: link to the Terms of Use (or set the custom EULA).

**Google (Play Console + Google Cloud):**
1. Now: Play Console → **trader status** declaration (due 1 Feb 2027; address and phone become public, G22).
2. Now: Google Cloud console:
   - new project `myspeedpuzzling-play`;
   - enable the **Google Play Android Developer API** and **Cloud Pub/Sub**;
   - topic `play-rtdn`, grant `google-play-developer-notifications@system.gserviceaccount.com` the **Pub/Sub
     Publisher** role on it.
3. Now: Google Cloud → IAM → service accounts:
   - `play-api` (for API calls): create a JSON key → Infisical;
   - `pubsub-push` (signs push tokens): no key needed.
4. Now: Pub/Sub → subscription `play-rtdn-prod` on `play-rtdn`:
   - push to `https://myspeedpuzzling.com/webhooks/google-play`;
   - **Enable authentication**: service account `pubsub-push`, audience
     `https://myspeedpuzzling.com/webhooks/google-play`;
   - retry policy exponential 10 s - 600 s;
   - **expiration: never** (G7);
   - retention 7 days.

   Optionally `play-rtdn-sandbox` → the sandbox host.
5. When identity verification clears: Play Console → Settings → **Payments profile**: link the merchant profile (G11).
6. Play Console → Users and permissions → invite the `play-api` service account e-mail with "View financial data,
   orders, and cancellation survey responses" and "Manage orders and subscriptions".
7. Testing → **Internal testing**: upload the first AAB that contains `billing-ktx` (built by Claude; the component may
   come later), testers = Jan only, **roll out** (do not leave it as a saved draft, G11 unverifiable).
   - Before uploading, Claude checks that the merged manifest (`build/intermediates/merged_manifests/…`) contains
     `com.android.vending.BILLING`. The library normally adds it; Play Help 1153481 asks for it.
8. Testing → **Closed testing**, right away (the clock should not wait for the product setup below):
   - the same build to the 12+ testers;
   - **not** the internal testers: an internal tester "is no longer eligible to receive an open or closed test", G12;
   - this starts the 14-day clock;
   - later builds with the billing component go to this track as updates.
9. Monetize → Products → Subscriptions → create **`membership`**:
   - base plan `monthly`: auto-renewing, 1 month, prices per §5;
   - base plan `yearly`: auto-renewing, 1 year, prices per §5;
   - grace period on (default), account hold default, **pause off**, resubscribe on;
   - only if Jan picks trial option (c): an offer on each base plan, **Developer determined**, tag `trial`, phase free
     trial (length per §8);
   - names and descriptions in 6 locales;
   - **activate**.
10. Monetize → Monetization setup:
    - RTDN topic `projects/myspeedpuzzling-play/topics/play-rtdn`;
    - notification content: subscriptions + voided purchases;
    - **Send test notification**.
11. Settings → **License testing**: Jan + every closed tester who should be able to buy (otherwise their purchases are
    real charges, G14).
12. Policy → App content → **Data safety**: add Financial info → Purchase history (collected, linked to the user, not
    shared).
13. After 14 days with ≥ 12 opted-in testers: apply for production access; the production release is the billing build.

## 20. Work packages and effort

Focused working days (Claude builds, Jan reviews). This assumes the shells already run on a simulator and an emulator
(README phase 1).

| WP | Content | Depends on | Effort |
|---|---|---|---|
| WP1 Core server | `StoreSubscription`, `StoreNotification`, `player.store_account_token` + `StoreAccountToken`, drop `membership.platform`, `store_subscription_id`, `Membership::projectStoreSubscription()`, state-diff events, shared membership lock, Stripe-path guards (§13.1 incl. `GetRunningStripeSubscriptionIds`), migrations generated | - | 3 |
| WP2 Apple server | JWS verifier (own port + test PKI + Apple vectors), App Store Server API client (JWT cache, statuses, transaction info, set token, notification history, test notification), intro-eligibility JWS signer, webhook + attach controllers, mapping rules | WP1 | 3 |
| WP3 Google server | OIDC push verification, `subscriptionsv2` get / acknowledge / cancel / revoke / defer client (service-account token cache), webhook + attach, `replaced` chains, ack retry | WP1 | 2.5 |
| WP4 Web UI + texts | paywall template + `store_subscription_controller.js`, status page by billing source (§13.6), web membership page for store subscribers, gating (§16.1), members-only locks link to paywall when advertised, e-mail store variants, trial reminder store text, terms-of-service store section, voucher / lifetime / referral texts, deletion notice, 6 locales, canary + paywall-content tests | WP1 | 3.5 |
| WP5 iOS component | `StoreSubscriptionComponent.swift` (connect / purchase / restore / manage, intro eligibility, `Transaction.updates` at launch), `.storekit` file, StoreKitTest tests, UA advertising | contract §15 | 2.5 |
| WP6 Android component | `billing-ktx` 9.1.0 (dependency lands **first**, day 0), `StoreSubscriptionComponent.kt` (offers by tag, obfuscated id, restore, manage deep link, `showInAppMessages`), fake-client tests, UA advertising | contract §15 | 3 |
| WP7 Ops + admin | reconcile cron (+ lily cron row), `/admin/store-subscriptions` + actions, voucher defer/grant + lifetime cancel, deletion Google cancel, log levels, Infisical wiring | WP2, WP3 | 2 |
| WP8 E2E + review | §18.3 runs on both stores against production, recorded fixtures back into tests, screenshots, Notes for Review, fixes from the runs | all | 3 |
| **Total** | | | **~22.5 days** |

- Parallelism: WP2 ∥ WP3 ∥ WP4 after WP1; WP5 ∥ WP6 any time after the contract. With two agents in parallel, about
  2.5-3 calendar weeks plus reviews.
- Against F's 20-22 days:
  - +1 day for the trial through intro offers and eligibility signing;
  - +0.5 for the Stripe-path guards F did not list;
  - −0.5 because the server-side bridge-component check already exists (R1).
- Each WP lands as its own PR. WP1-WP4 + WP7 deploy dark. WP5/WP6 change behaviour only in new binaries (D7).

## 21. Proposed D5 / D6 text (for the README, not applied here)

**D5 (revised).** The apps never show the web's purchase paths. Stripe checkout, billing portal, plan switch, voucher
redemption, web free-trial start and referral pages stay `#[NotInNativeApp]`, permanently, never a server toggle.

The apps sell membership **only through the store's own billing**:
- on a paywall the server renders only to a binary whose user agent advertises the `store-subscription` bridge
  component;
- with prices from the store (equal to the web prices, set by hand per storefront);
- with Restore, Terms and Privacy links;
- with no word about the web as a place to buy.

If Jan picks §8 option (c), the free trial in the apps is the store's intro offer, granted by the web's trial rule. Older binaries get the status
page. Members who paid on the web keep their benefits and never see a paywall. `NativeAppPurchaseCanaryTest` pins all
of this.

**D6 (revised).** Store billing on both platforms in v1, built in-house:
- iOS: StoreKit 2 + App Store Server Notifications V2 + App Store Server API;
- Android: Play Billing Library 9 + RTDN (Pub/Sub push, OIDC-verified) + `purchases.subscriptionsv2`.

A notification is a trigger; the store API is the truth.

A `store_subscription` ledger maps purchases to players:
- through `player.store_account_token`, a UUIDv5 of the player id (`appAccountToken` / `obfuscatedAccountId`);
- it projects onto the existing `membership` columns through `membership.store_subscription_id` (one writer:
  Stripe or one store chain);
- the read side is unchanged.

One living paid subscription per player across Stripe and the stores. Management follows the billing source. Fees: 15 %
on both stores (Apple Small Business Program, Google 10 % + 5 % / 15 %). Design of record:
[research/H-billing-verification.md](research/H-billing-verification.md).

## Sources

All read on 2026-12-02. (R) = raw text read, (F) = read through a summarising fetcher, (S) = search snippet.

**Apple**
- App Review Guidelines, "Last Updated: October 16, 2026": https://developer.apple.com/app-store/review/guidelines/ (R)
- Auto-renewable subscriptions (sign-up screen, grace 3/16/28, 60-day retry, intro offers, offer codes, Family Sharing):
  https://developer.apple.com/app-store/subscriptions/ (R)
- Small Business Program: https://developer.apple.com/app-store/small-business-program/ (R)
- Account deletion (5.1.1(v) reference): https://developer.apple.com/support/offering-account-deletion-in-your-app/ →
  https://developer.apple.com/help/app-review/guideline-reference/5-1-1-account-deletion (R)
- Offer auto-renewable subscriptions: https://developer.apple.com/help/app-store-connect/manage-subscriptions/offer-auto-renewable-subscriptions (R)
- Submit an In-App Purchase: https://developer.apple.com/help/app-store-connect/manage-submissions-to-app-review/submit-an-in-app-purchase (R)
- Complete review (demo account with an expired subscription): https://developer.apple.com/help/app-review/before-submitting-for-review/complete-review/ (R)
- Configure In-App Purchases for review: https://developer.apple.com/help/app-review/before-submitting-for-review/configure-in-app-purchases (F)
- Required properties (App Review screenshot): https://developer.apple.com/help/app-store-connect/reference/app-information/required-localizable-and-editable-properties (F)
- In-App Purchase statuses: https://developer.apple.com/help/app-store-connect/reference/in-app-purchases-and-subscriptions/in-app-purchase-statuses (F)
- Billing grace period: https://developer.apple.com/help/app-store-connect/manage-subscriptions/enable-billing-grace-period-for-auto-renewable-subscriptions (F)
- Family Sharing: https://developer.apple.com/help/app-store-connect/configure-in-app-purchase-settings/turn-on-family-sharing-for-in-app-purchases (F)
- Introductory offers / offer codes: https://developer.apple.com/help/app-store-connect/manage-subscriptions/set-up-introductory-offers-for-auto-renewable-subscriptions ,
  https://developer.apple.com/help/app-store-connect/manage-subscriptions/set-up-subscription-offer-codes (F)
- Subscription levels (upgrade / downgrade / crossgrade): https://developer.apple.com/help/app-store-connect/reference/in-app-purchases-and-subscriptions/auto-renewable-subscription-information (F)
- Pricing: https://developer.apple.com/help/app-store-connect/manage-subscriptions/manage-pricing-for-auto-renewable-subscriptions (F);
  2022 price-point table https://www.apple.com/newsroom/pdfs/App-Store-Pricing-Update.pdf (F)
- Multiseat on by default, "Offer your subscriptions to businesses and schools", 22 Oct 2026: https://developer.apple.com/news/?id=yfo21auu (R, via the news RSS)
- 2.5.19 news, 16 Oct 2026: https://developer.apple.com/news/?id=92th7e5i , https://developer.apple.com/news/?id=vvzx6cul (F)
- DPLA incl. Schedule 2 (§3.4, §3.8(b), §6.3, Exhibits A/B) and Attachment 14 §3.1(D): https://developer.apple.com/support/terms/apple-developer-program-license-agreement/ (R for the 12-month and commissionaire sentences, F otherwise)
- EU: https://developer.apple.com/support/apps-in-the-eu , https://developer.apple.com/support/payment-options-on-the-app-store-in-the-eu/ (F)
- App Store Server Notifications: notificationType and subtype (R, JSON:
  https://developer.apple.com/tutorials/data/documentation/appstoreservernotifications/notificationtype.json ,
  …/subtype.json); responseBodyV2DecodedPayload, data, JWSRenewalInfoDecodedPayload, JWSTransactionDecodedPayload,
  responding-to-app-store-server-notifications, enabling-app-store-server-notifications (F, https://developer.apple.com/documentation/appstoreservernotifications)
- App Store Server API: overview (production first, then sandbox on 4040010), Get All Subscription Statuses, Get
  Transaction History v2, Set App Account Token, Get Notification History, Request a Test Notification, Extend a
  Subscription Renewal Date, generating JWTs, changelog (2026-05-05 domains; 1.16; 1.19; 1.20 Finish Transaction) (F,
  https://developer.apple.com/documentation/appstoreserverapi)
- StoreKit: `purchase(options:)`, `purchase(confirmIn:options:)`, `appAccountToken(_:)`, `Transaction.updates`,
  `currentEntitlements`, `AppStore.sync()`, `showManageSubscriptions(in:)`, `finish()`, `jwsRepresentation`,
  `isEligibleForIntroOffer`, `Storefront`, `appTransactionID`, `beginRefundRequest(in:)`, `Message` (F,
  https://developer.apple.com/documentation/storekit); `introductoryOfferEligibility(compactJWS:)` and "Generating JWS
  to sign App Store requests" (R, JSON)
- Testing: https://developer.apple.com/documentation/storekit/testing-at-all-stages-of-development-with-xcode-and-the-sandbox ,
  https://developer.apple.com/help/app-store-connect/test-in-app-purchases/manage-sandbox-apple-account-settings ,
  https://developer.apple.com/help/app-store-connect/test-a-beta-version/subscription-renewal-rate-in-testflight (F)
- Apple's server libraries: https://github.com/apple/app-store-server-library-python (`signed_data_verifier.py`, test
  resources), https://github.com/apple/app-store-server-library-node (F, source)
- Apple Root CA - G3: https://www.apple.com/certificateauthority/AppleRootCA-G3.cer (R, downloaded, SHA-256 in §12.2)
- PHP port (reference only): https://github.com/hoels/app-store-server-library-php 2.3.0, 2026-09-04 (R, GitHub/Packagist API)
- Epic v. Apple: Ninth Circuit 11 Dec 2025 https://cdn.ca9.uscourts.gov/datastore/opinions/2025/12/11/25-2935.pdf ;
  Supreme Court No. 25-1311 docket https://www.supremecourt.gov/search.aspx?filename=/docket/docketfiles/html/public/25-1311.html (F)

**Google**
- Getting ready (publish a build with the library; payments profile; PBL 9.1.0): https://developer.android.com/google/play/billing/getting-ready (R)
- Deprecation FAQ (v7 2026, v8 2027, v9 2028): https://developer.android.com/google/play/billing/deprecation-faq (R); release notes https://developer.android.com/google/play/billing/release-notes (F)
- Subscription lifecycle (acknowledge in 3 days, revoke instead of waiting, grace extends expiryTime, hold = 60 days
  minus grace, token valid 60 days after expiry): https://developer.android.com/google/play/billing/lifecycle/subscriptions (R)
- RTDN reference (types 1-22, voided, pending refund review, call the API after each): https://developer.android.com/google/play/billing/rtdn-reference (R)
- Subscriptions (replacement modes, deep links, in-app messaging): https://developer.android.com/google/play/billing/subscriptions (F)
- Testing (license testers, cards, accelerated renewals): https://developer.android.com/google/play/billing/test (F); https://support.google.com/googleplay/android-developer/answer/6062777 (F)
- Integrate / manage purchases (restore, backend cancel, defer): https://developer.android.com/google/play/billing/integrate ,
  https://developer.android.com/google/play/billing/manage-purchases (F)
- API: `purchases.subscriptionsv2` (+ `:cancel`, `:revoke`, `:defer`), `purchases.subscriptions.acknowledge`,
  `monetization.subscriptions`, API deprecations: https://developers.google.com/android-publisher/api-ref/rest/v3/purchases.subscriptionsv2 ,
  https://developer.android.com/google/play/billing/play-developer-apis-deprecations (F)
- BillingFlowParams.Builder (obfuscated ids): https://developer.android.com/reference/com/android/billingclient/api/BillingFlowParams.Builder (F)
- Payments policy and consumption-only: https://support.google.com/googleplay/android-developer/answer/9858738 , /10281818 (F); US: /15582165 (F)
- Service fees: https://support.google.com/googleplay/android-developer/answer/112622 (R)
- Create a subscription (prices tax-exclusive, trial 3 days-3 years, eligibility options): /140504 (R); offer eligibility /12154973 (R)
- Subscriptions policy: /9900533 (F); account deletion: /13327111 (F); data safety: /10787469 (F); VAT: /138000 (F)
- Testing requirements for personal accounts: /14151465 (F); test tracks: /3131213 (F)
- Trader status and the 1 Mar 2027 marketplace model: https://support.google.com/googleplay/android-developer/answer/17594752 (R)
- Pub/Sub: https://docs.cloud.google.com/pubsub/docs/authenticate-push-subscriptions , https://docs.cloud.google.com/pubsub/docs/push ,
  https://docs.cloud.google.com/pubsub/docs/subscription-properties , https://cloud.google.com/pubsub/pricing (F)

**EU / Czech law**
- Directive 2011/83/EU (consolidated) Art. 6(1)(e), 14(3), 16(a)/(m), 11a: https://eur-lex.europa.eu/legal-content/EN/TXT/HTML/?uri=CELEX:02011L0083-20220528 (F);
  Directive 2023/2673: https://eur-lex.europa.eu/legal-content/EN/TXT/HTML/?uri=CELEX:32023L2673 (F)
- Regulation 1042/2013 (Art. 9a of 282/2011): https://eur-lex.europa.eu/legal-content/EN/TXT/HTML/?uri=CELEX:32013R1042 (F)
- Apple Media Services Terms (IE, 14 Sep 2026): https://www.apple.com/legal/internet-services/itunes/ie/terms.html (F)
- Google Play Terms of Service (EU): https://play.google.com/intl/en_ie/about/play-terms/index.html (F); Developer
  Distribution Agreement: https://play.google.com/intl/en_us/about/developer-distribution-agreement.html (F)
- Czech: Civil Code 89/2012 Sb. (§1814, §1820, §1826a, §1837), Act 159/2026 Sb. (§1830a from 1.1.2027), Consumer
  Protection Act 634/1992 Sb., VAT Act 235/2004 Sb. (§6h, §6i, §9, §14) - https://www.zakonyprolidi.cz (F)

**Repository (branch `mobile-apps`, 2026-12-02)**
- `src/Entity/Membership.php`, `src/Services/MembershipManagement.php`, `src/MessageHandler/UpdateMembershipSubscriptionHandler.php`,
  `src/Services/StripeWebhookHandler.php`, `src/MessageHandler/DeletePlayerHandler.php`, `src/Services/PlatformDetector.php`,
  `src/Query/GetRunningStripeSubscriptionIds.php`, `src/Controller/MembershipController.php`, `templates/membership/native.html.twig`,
  `src/Value/FreeTrial.php`, `translations/emails.en.yml`, the terms-of-service texts in `translations/messages.en.yml`,
  `docs/features/stripe.md`, `docs/features/free-trial/README.md`, `docs/features/referral-program.md`,
  `ios/project.yml` (iOS 17.0), `android/app/build.gradle.kts` (minSdk 28, targetSdk 36)
