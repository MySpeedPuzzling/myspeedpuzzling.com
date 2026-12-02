# F - Selling membership inside the apps (in-app purchase)

Research done 2026-12-02, after Jan's call that "the membership must work too - buying through the app will have
different conditions than buying through the web". It answers whether in-app purchase ships in v1, what it costs to build
and run, and what changes in D5/D6. It builds on [C](C-store-policy-payments.md) (policy and fees, 2026-12-01) and
[V](V-verification.md) (its verification). Where this file repeats a fact from C, it cites C's tag, for example "C [A1]".
New sources carry their own tags (list at the end).

How sources are tagged:
- **(F)**: the page was fetched and read.
- **(S)**: only a search snippet was seen.
- **(secondary)**: press or forum, not the store.
- **(inference)**: my own reading, with no source that says it outright.

This is not legal advice.

## TL;DR

- **Recommendation: sell through the stores' own billing on both platforms (option B), built in-house, not with
  RevenueCat.**
  - iOS: StoreKit 2 + App Store Server Notifications v2 + App Store Server API.
  - Android: Play Billing Library 9 + Real-time developer notifications + `purchases.subscriptionsv2`.
  - One `membership` row stays the entitlement, fed by a new `store_subscription` ledger.
  - No link-outs to web checkout yet (option C), until the US fee is settled.
- **iOS v1 should ship with in-app purchase.** C rated "no purchase UI" a medium risk; the new evidence points the
  same way, a little more strongly:
  - 3.1.3(b) covers web-bought access only "provided those items are also available as in-app purchases", C [A1].
    MSP's members-only features are exactly that case.
  - One May 2026 developer-forum report (unanswered, so a single data point) shows an app with **no purchase UI at all**
    rejected under 3.1.1, because the reviewer's account had a web-paid plan [P16].
  - Apple keeps tying 3.1.3(b) apps to IAP: in the EU, an app that offers any alternative "must offer Apple In-App
    Purchase and/or alternative payment processing within the app" [P2].
- **Android may launch without billing.** Consumption-only apps are explicitly allowed, C [G4]. Play Billing can follow in
  the first update.
  - Put the Play Billing Library into the **first closed-test build** anyway: Play lets you create subscription products
    only after a build containing the library is published to any track [Q3].
- **Fees:**
  - Apple: 15% (Small Business Program, from day one) C [A9], [P20]. Google: 10% + 5% billing fee in the EEA/UK/US, C [G1].
  - The stores collect and remit VAT [P21][Q13]. Stripe costs about 2-4% plus 6.50 Kč a payment [R10].
  - At the same headline price, an in-app sale nets roughly **7-12% less** than a web sale. At about **+1 €/$ a month
    (+15-17%)** it nets about the same or more (see the fee examples).
- **Effort:** about **20-22 focused working days** for the in-house build:
  - server ~10-11 days, iOS ~3, Android ~3.5, store setup + end-to-end testing + review ~3-4;
  - calendar about 5-7 weeks including reviews.
  - RevenueCat would save about 8 days, but brings a US-only sub-processor chain, a second source of subscription truth
    and lock-in. Our server would still need the same membership, web, deletion and guard work.
- **D5 changes, it does not go away.**
  - Stripe checkout, billing portal, plan switch, vouchers, the free trial and referrals stay out of the apps.
  - Store billing is shown only on a paywall that the server renders **only to a binary that advertises the
    `store-subscription` bridge component**. A reviewed build without IAP can never be switched to selling, which
    satisfies Apple 2.5.19 / 2.3.1(a) (V).

## 1. What the stores allow today (2026-12-02)

### Apple

| Storefront | IAP (StoreKit) | Link to the web checkout | Plain "membership is managed on the website" text | Nothing |
|---|---|---|---|---|
| **All** | Allowed, and 3.1.1 says unlocking features "must use in-app purchase" C [A1] | see rows below | Outside the US it counts as a "call to action ... to purchasing mechanisms other than in-app purchase" only if it directs users to buy. A neutral status line is fine; "buy it on the website" is not, C [A1] | Status only, no IAP = D5 today. **Rejection precedent in 2026 [P16]** (see below) |
| **EU storefronts** | Allowed. EU IAP 26%, or 15% for small business, C [A4] | Allowed with the **StoreKit External Purchases or Offers entitlement**. Under "Alternative payment option requirements", a 3.1.3(b) app that offers alternatives "must offer Apple In-App Purchase and/or alternative payment processing within the app" [P2], so a link alone is not enough. IAP must be "displayed at least as prominently as any other payment option" [P2]. The choice is locked "for 12 months" [P2]. iOS 26.2+, system disclosure sheet (`ExternalPurchaseCustomLink`), parental gate 13-17 and no link-outs for under-13s, monthly reporting, 15%/10% on sales "within 7 days of the link tap" [P2] | as above | as above |
| **US** | Allowed | Buttons and links allowed ("not required ... in their United States storefront apps") C [A1]. Commission 0% while the Epic v. Apple remand runs. Apple proposed 15/10/5%; SCOTUS argument on 11 Jan 2027; no fee ruling in Nov-Dec 2026 [P19] (secondary) | allowed, even "cheaper on the web" | as above |
| **Japan** | Allowed | Entitlement-based link-out, 15%/10%, C [A5] | | |
| **Rest of world** | Allowed | **Not allowed** (3.1.1(a)) | only neutral | as above |

Two open questions stay open:
- **US: link-out without IAP.** V's conclusion still holds. 3.1.1 ("you must use in-app purchase") and DPLA Schedule 2
  §3.11 ("Subscription services purchased within Licensed Applications must use In-App Purchase") [P3] have no US
  exception. The US carve-out lifts only the anti-steering ban. No newer Apple statement was found.
- **EU: Stripe checkout inside the WKWebView.** Whether it would count as "alternative payment processing within the app"
  under Attachment 14 was not found. Do not plan on it: it brings 20%/10% commission, our own VAT handling and reporting
  [P2].

**Why "no purchase at all" stays a real iOS risk (C: medium; F: medium to high):**
- 3.1.3(b) only covers web-bought access "provided those items are also available as in-app purchases", C [A1].
- Apple's EU page repeats the IAP condition for 3.1.3(b) apps that offer alternatives [P2]. It is a condition of the
  alternative-payment terms, not a new standalone duty, but it shows how Apple reads 3.1.3(b).
- Developer forum, May 2026 [P16] (F, secondary, a single report): a freemium SaaS whose iOS app had "NO purchase UI, NO
  prices, NO plan/tier names, NO upgrade buttons" was rejected under 3.1.1 because the app lets users "access
  subscriptions or premium content". The reviewer's account had a web-paid plan. The thread has no reply and no
  resolution.
- HEY (2020) was approved without IAP only after adding a free 14-day account [P22] (secondary).
- MSP has members-only features in the app (Insights, members-only modal targets, benefits list), so the reviewer sees
  exactly this.

### Google Play

| Region | Play Billing | Link to web checkout | Neutral info without a link | Nothing |
|---|---|---|---|---|
| **All** | Allowed. 10% + 5% billing fee in EEA/UK/US/AU/JP; 15% elsewhere, C [G1], [Q15] | not allowed outside programmes, C [G3] | **explicitly allowed** for consumption-only apps, C [G4] | allowed, C [G4] |
| **EEA/UK** | as above | Billing choice programme: links or alternative billing **alongside** Play Billing, 10%, C [G6] | | |
| **US** | as above | Since 29 Oct 2025 Google "will not require the use of Google Play Billing" and does not prohibit links to transactions [Q16]. The compliance path is the "external content links" programme, 10% on subscriptions, reporting and fees since 1 Oct 2026, C [G5]. Whether linking works without enrolment is **not clear** from [Q16] | | |

The brief's "Google 15% for subscriptions" is out of date for the EEA/UK/US. It is now 10% service + 5% billing fee,
and 15% only in the rest of the world [Q15].

### What the apps may show, per option

- **A. No purchase:** status page only (today's `membership/native.html.twig`). Android: fine. iOS: rejection risk
  (above).
- **B. Store billing only:** a paywall with store prices, "Restore purchases" and links to terms and privacy. No word
  about the web as a place to buy. Allowed everywhere on both stores.
- **C. Store billing + link-out where allowed:**
  - US: link to the Stripe checkout from both apps (Google needs programme enrolment and reporting).
  - EU iOS: an entitlement-gated link next to IAP, 12-month lock, reporting.
  - Everywhere else: as B.
  - The native shell must report the **store country** (StoreKit `Storefront`, Play `regionCode`), because the server
    cannot infer it.
- **D. Store billing through RevenueCat:** what users see is the same as B. Only the plumbing differs.

## 2. Options compared

| | A: no purchase in apps | B: store billing, in-house | C: B + link-outs (US, EU iOS) | D: store billing via RevenueCat |
|---|---|---|---|---|
| iOS review risk | **Medium to high**: 3.1.1 / 3.1.3(b), C [A1], [P16] | Normal IAP review risks (§5) | B + entitlement and disclosure rules. US IAP-alongside question unresolved | as B |
| Google policy | fine | fine | US enrolment + reporting; EEA programme | fine |
| Fee per in-app sale | 0 | Apple 15%, Google 15% | link-out US: Apple 0% today (5-15% pending), Google 10% + Stripe; EU: Apple 10% + Stripe, 12-month lock | as B + RevenueCat 1% above US$2.5k MTR [R1] |
| Conversion in app | none (players must remember the website) | one-tap purchase | as B, plus a web option where allowed | as B |
| Build effort | 0 (done) | ~20-22 days | B + ~4-6 days (storefront detection, entitlement, disclosure sheet, Google reporting API, monthly reports) | ~12-13 days |
| Running cost | 0 | store fees; Pub/Sub free tier [Q10] | B + monthly reports to Apple (EU) and Google (US) | B + 1% MTR (free under US$2.5k/month) |
| Data / privacy | none new | purchases stay between the store and our server | as B | RevenueCat gets app user id, transactions, IP, device ids; all sub-processors in the USA; no EU residency mentioned [R3] |
| Lock-in | none | none (store subscriptions are portable to any backend) | 12-month lock on the EU choice [P2] | leaving needs a support-prepared export, with a risk of a gap [R5]; avoidable if our server stores every transaction id and token from day one |
| Fits the repo | yes | yes: same "webhook as trigger, store API as truth, handler under lock" pattern as Stripe | adds a second set of rules per region | adds a vendor in the money path; RevenueCat's state and ours can disagree [R8] |
| **Verdict** | not for iOS | **recommended** | later, for the US only, once the fee is known | fallback if time matters more than ownership |

**Why in-house rather than RevenueCat** (it is close for a solo developer, so here is the reasoning):
- **RevenueCat removes only the store-protocol layer.** That is Apple JWS verification, Google API calls and their state
  mapping: about 5-6 of the ~11 server days.
- **The rest has to be built either way:** the membership mapping, the web membership page for store subscribers,
  refusing a Stripe checkout next to a store subscription, account deletion, the D5 guard and canary, translations, and
  the paywall.
- **Both stores now provide authoritative state on demand.** Apple has Get All Subscription Statuses [P11]; Google says
  `subscriptionsv2.get` "is considered the source of truth" [Q5]. So our handler can do what the Stripe integration
  already does (docs/features/stripe.md): treat a notification only as a trigger and re-read the live state. That avoids
  most ordering and edge-case bugs that make hand-rolled IAP painful.
- **The protocol libraries are light:**
  - Apple's JWS chain check fits in ~150 lines of PHP with `openssl_x509_verify`, the pinned Apple root and the two
    Apple OIDs. Apple's official libraries (Swift, Java, Python, Node, no PHP [P12]) and
    `hoels/app-store-server-library-php` (a port of the Python one with OID + OCSP checks, built on `firebase/php-jwt`,
    which the repo already has [R9]) are the references.
  - Google needs only the official `google/auth` (service-account token and ID-token verification; depends on
    firebase/php-jwt + guzzle) [R9], plus Symfony HttpClient for the `androidpublisher` calls. `google/apiclient` is in
    maintenance mode and pulls 200+ services [R9]. Skip it.
- **Bridge component templates exist.** PurchaseKit's MIT-licensed Hotwire Native components (iOS ~9 KB Swift, Android
  ~27 KB Kotlin) show the bridge shape [P23]. Joe Masilotti's Jan 2026 write-up uses the same `appAccountToken` design
  [P23].
- **Precedents and cost.**
  - Data points: one indie developer reported ~3 weeks for their own backend, of which ~2 days went on Apple JWS, ~1 day
    on the Google API and ~3 days on state mapping [R7] (secondary).
  - Volume: in-app revenue starts at zero, and RevenueCat's threshold counts only the revenue it tracks (store revenue,
    as long as Stripe stays unconnected). It will likely stay under the free threshold for a long time, so money is not
    the argument for RevenueCat. Ownership, privacy and one source of truth
    are the arguments against it.
- **If Jan prefers speed:**
  - Use D with RevenueCat as a validator + webhook only. Our `store_subscription` ledger still stores every
    `originalTransactionId` / purchase token, so leaving later loses nothing.
  - **Never connect the Stripe account to RevenueCat.** Stripe revenue would then count toward the 1% [R2].

## 3. Fees and prices

**Fee rules:**
- **Apple:**
  - Small Business Program members "receive 85% starting on the first day" [P20]. Jan qualifies (≤ US$1M proceeds), but
    must **enrol** (C [A9]; not recorded as done in STATUS).
  - Proceeds are the "purchase price minus the European Union's value added tax (VAT) and minus Apple's commission"
    [P21].
  - Payout "within 45 days of the last day of the fiscal month" [P20].
- **Google:**
  - 10% + 5% billing fee in EEA/UK/US [Q15]. For EU buyers "Google is responsible for determining, charging, and
    remitting VAT" [Q13].
  - Payout "around the 15th of the following month" [Q14].
  - Whether the 15% is taken on the VAT-exclusive price was **not verified**. The examples below assume it is, as with
    Apple.
- **Stripe (CZ account):**
  - standard EEA cards 1.5% + 6.50 Kč, premium EEA 2.8% + 6.50 Kč, UK 2.5%, international 3.15% + 6.50 Kč, +2% when
    currency is converted;
  - Billing 0.7% of billing volume [R10].
- **VAT on the web side:**
  - The web checkout does not use Stripe Tax (no `automatic_tax` in the code).
  - How VAT on web sales is handled today was **not checked**. It is a question for Jan's accountant.
  - The web column below assumes the web price includes VAT that MSP remits. If it does not, add the VAT back to the web
    column. The store columns do not change.

**Net per payment (rounded; 6.50 Kč ≈ €0.26 ≈ $0.28):**

| Market, plan | Web today (Stripe, standard card) | App at the same price | App at +1 €/$ (+15-17%) |
|---|---|---|---|
| Germany (19% VAT), monthly | €6 → ~€4.65 | €5.99 → €4.28 | €6.99 → **€4.99** |
| Germany, yearly | €60 → ~€48.84 | €59.99 → €42.85 | €69.99 → **€49.99** |
| Czechia (21% VAT), monthly | 150 Kč → ~114 Kč | 149 Kč → 105 Kč | 179 Kč → **126 Kč** |
| USA (stores add sales tax on top), monthly | $6 → ~$5.49 (international card; ~$5.37 if converted) | $5.99 → $5.09 | $6.99 → **$5.94** |
| USA, yearly | $60 → ~$57.41 | $59.99 → $50.99 | $69.99 → **$59.49** |

**Reading the numbers:**
- At the same price, a store sale nets 7-12% less than a web sale.
- About +1 €/$ a month (and +10 on the year) roughly equalises it, keeping the "2 months free" ratio.
- Different prices per platform are normal practice, and nothing in the guidelines requires parity (inference).
  Inside the app the web price must not be mentioned, except in the US (and in the EU only with the link-out
  entitlement) [P2], C [A1].
- Apple has "800 price points" and suggests comparable prices for all 175 storefronts [P14]. Pick the nearest points
  (€6.99/€69.99, $6.99/$69.99, 179/1,790 Kč or Apple's nearest CZK points) and review the country list once.
- **Apple will not move auto-renewable subscription prices** for tax or exchange-rate changes. They stay as set until we
  change them [P14].
- Cannibalisation:
  - A player who would have paid on the web and now pays in the app costs MSP the difference above.
  - The higher in-app price limits that.
  - The web stays the place where vouchers, the free trial and referrals work. Outside the US we are not allowed to say so
    in the app; e-mail and the newsletter may, C [A1] (3.1.3: "communications outside of the app").

## 4. Recommended architecture

### 4.1 Shape

```
Web page (Twig paywall, Stimulus "store-subscription" controller)
   │  bridge messages: products · purchase(productId, accountToken) · restore · manage
   ▼
Native component (iOS: StoreKit 2 · Android: Play Billing 9 / billing-ktx)
   │  result: iOS signed transaction (JWS) · Android purchaseToken
   ▼
POST /native/store/{apple,google}/purchases   (session + CSRF; fast path, gives the page an answer)
App Store Server Notifications v2 → POST /webhooks/app-store       (JWS; the source path)
Pub/Sub push (RTDN)               → POST /webhooks/google-play     (OIDC bearer token)
   │  verify → dispatch SyncStoreSubscription(store, id)   [HandledOutsideTransaction: calls the store API]
   ▼
store API read (Get All Subscription Statuses / subscriptionsv2.get; Google: acknowledge)
   │  dispatch RecordStoreSubscriptionState (own transaction, lock store-subscription-{id})
   ▼
store_subscription (ledger)  ──projection──►  membership (entitlement; read side unchanged)
```

- **Notifications are the source path; the in-page POST is only a fast path.** If the app dies mid-purchase, Apple's
  SUBSCRIBED notification or Google's RTDN `PURCHASED` still reaches the server and is mapped by the account token.
- **Google needs server-side acknowledgement.** "If you don't acknowledge a new subscription purchase within three days,
  the user automatically receives a refund" [Q5]. The server acknowledges (`purchases.subscriptions.acknowledge`), so a
  crashed app never causes a refund. That includes purchases made in the Play Store outside the app [Q5].
- **iOS client.** It calls `transaction.finish()` after StoreKit's own verification and after handing the JWS to the
  page. A `Transaction.updates` listener started at launch finishes any leftovers. The server learns about them from
  notifications.

### 4.2 Data model (generated migrations; Jan runs them)

- **`player.store_account_token`** (UUID, random, nullable, created on first paywall view).
  - It is the iOS `appAccountToken` and the Android `obfuscatedAccountId`.
  - It is not the player id (no internal id shared with the stores) and can be rotated.
  - Apple requires a UUID (`InvalidAppAccountTokenUUIDError` otherwise) and echoes it on renewals [P11]. Google returns it
    as `externalAccountIdentifiers.obfuscatedExternalAccountId` [Q8].
- **New entity `StoreSubscription`** (the ledger):
  - Fields: id, player (nullable once the player is deleted), store (`app_store` | `google_play`), store key (Apple
    `originalTransactionId` / Google purchase token, unique, plus `linkedPurchaseToken` for chains), product id,
    environment (`production` | `sandbox`), state, expires_at, auto_renew, grace_expires_at, revoked_at,
    last_synced_at, created_at.
  - It answers "whose is this?" for every notification. It answers support questions. It is the export if we ever
    change tooling.
- **`membership.platform` is replaced by `membership.store`** (nullable enum `app_store` | `google_play`; null = Stripe
  or no paid subscription).
  - The device enum `Platform` (web/ios/android) describes the viewer, not who bills, which is why A judged the column
    wrong.
  - It was never written except with its default, so dropping it needs no backfill.
  - `isManagedByAppStore/PlayStore/Stripe()` follow the new column.
- **The projection writes the existing subscription columns, so every read-side query and check that uses
  `GREATEST(COALESCE(ends_at, billing_period_ends_at), granted_until)` stays untouched.** One writer at a time owns
  them (§4.3).

  | Store state | `billing_period_ends_at` | `ends_at` |
  |---|---|---|
  | active, auto-renew on | expiry | null |
  | auto-renew off (cancelled) | null | expiry (like Stripe `cancel()`) |
  | Apple grace period / Play `IN_GRACE_PERIOD` | grace expiry | null (access continues) |
  | billing retry after grace / Play `ON_HOLD` / `PAUSED` | unchanged | now (like Stripe `past_due`) |
  | `EXPIRED` | unchanged | expiry |
  | `REFUND` / `REVOKE` / Play `REVOKED`, voided purchase | unchanged | now. **Never hand back access** that was taken (the same rule as `Membership::cancel()`) |

  `granted_until` (trial, vouchers, admin, lifetime) is never written by store code, as with Stripe.
- **Events.**
  - `MembershipStarted`, `MembershipSubscriptionRenewed` and `MembershipSubscriptionCancelled` are recorded by the same
    entity methods, so e-mails keep working. The texts must not say "manage on the website" to a store subscriber.
  - The renewal dedup uses the store's expiry, as `renewedBillingPeriodEnd` does for Stripe.

### 4.3 Rules the server enforces (the store cannot see Stripe, Stripe cannot see the store)

**One writer per membership row.** `ends_at`, `billing_period_ends_at` and `renewed_billing_period_end` are written by
exactly one billing source at a time: Stripe while `membership.store` is null, the store projection while it is set.
- **A store purchase is projected only when no Stripe subscription is alive.** "Alive" is decided the way checkout
  decides it today:
  - our row, plus `LiveSubscriptionGuard` for a row that looks ended but still names a `stripe_subscription_id`;
  - a `past_due` subscription in its retry period counts as alive.
  - Only then is `store` set and the projection takes over.
- **When the store takes over:**
  - Stripe display fields that would mislead are cleared: `stripe_price_lookup_key`, `scheduled_price_*`,
    `stripe_discount_coupon_id`. That keeps `planSwitchTarget()` and the plan labels quiet.
  - `stripe_subscription_id` stays as history.
- **While `store` is set, Stripe webhooks for the old subscription do not touch the columns** (logged at info). This is
  the same idea as today's "old subscription webhooks are ignored" rule. A late `customer.subscription.deleted` is
  harmless that way.
- **A Stripe `invoice.payment_succeeded` while `store` is set means two paid sources.** It is a warning, and the columns
  are not touched.
- **Double paid source** (both alive, by a race or a store purchase made outside our paywall):
  - The current writer keeps the columns, so access follows that source. The other is recorded (a ledger row, or the
    Stripe event in the log) with a warning, and Jan refunds or cancels one by hand.
  - When the writer's subscription ends while the other is still alive, the daily reconcile (§4.6) hands the columns to
    the remaining source.
  - Until then, access can end early only if Jan cancels the writing source first. The runbook says: cancel the source
    that is *not* writing.
- **`MembershipManagement::getMembershipPaymentUrl()`** checks `store` before anything else and refuses with a
  store-specific message, so a store subscriber is never sent to the Stripe portal. `PlayerMembership::planSwitchTarget()`
  returns null while `store` is set.

| Situation | Rule |
|---|---|
| Player with a living Stripe subscription opens the app (including `past_due` in the retry period, per `LiveSubscriptionGuard`) | Status page only, no paywall. A retrying payment shows a neutral "payment pending" status, with no link to the web |
| Player with a lifetime grant | No paywall, ever |
| Player in the web free trial or a voucher's free months (`granted_until` in the future, no paid sub) | Paywall shown, with "your free days run until …; a subscription bought here starts billing today". **Jan decides** (§7) whether to hide it instead. Stripe can turn remaining days into a trial; the stores cannot |
| Store subscriber on the web | Membership page: status + "Billed by the App Store / Google Play - manage or cancel there", with the store's management link (`https://apps.apple.com/account/subscriptions` [P15]; `https://play.google.com/store/account/subscriptions?sku=…&package=com.myspeedpuzzling.app` [Q6]). No Stripe portal, no plan switch |
| Store subscriber starts a Stripe checkout | Refused: `MembershipManagement::getMembershipPaymentUrl()` throws `PlayerAlreadyHaveMembership` while `membership.store` is set and the row is alive (extends today's guard) |
| A store purchase arrives while a Stripe subscription is alive (race, or bought before the page refreshed) | Recorded in the ledger (the player paid); Stripe stays the writer (see "One writer" above). A **warning** goes to Sentry, and Jan refunds or cancels one by hand. No automatic cancellation |
| Purchase or restore whose account token belongs to **another** MSP account (one Apple ID / Google account, two MSP accounts) | Not moved. The page says "This subscription belongs to another MySpeedPuzzling account". The subscription stays with the account that bought it |
| Purchase with no account token (offer code redeemed in iOS Settings, resubscribe from the store) | Apple: the ledger maps renewals by `originalTransactionId`. A truly new out-of-app purchase is attached at the next "Restore purchases" in the app, and the server then calls **Set App Account Token** (added 2025-06-09, "for a purchase the customer makes outside of your app") [P11]. Google: `outOfAppPurchaseContext` carries the previous `obfuscatedAccountId` [Q5] |
| Free-months voucher claimed by a store subscriber | Adds to `granted_until` (days overlap; the store keeps billing). **Jan decides**: allow, or refuse while a store subscription is alive. Percentage vouchers: refused (no store equivalent) |
| Referral payouts | None for store revenue in v1 (payouts are keyed on Stripe invoices, `referral-program.md`) |
| Early-adopter promo prices | Stripe-only; no store equivalent |
| Plan switch monthly ↔ yearly | In the store, not on our page (see §4.5) |

### 4.4 Paywall (web-rendered, store-priced)

- **Template.** A new `membership/native_store.html.twig` is rendered by `MembershipController` instead of `native.html.twig`
  **only when the user agent advertises the `store-subscription` bridge component**. Both shells append
  `bridge-components: [...]` to the user agent (V, row 2c).
  - Today only the client side reads it (`assets/native_bridge.js` gates `barcode-scanner`).
  - Reading it on the server is **new work**: a `PlatformDetector` method plus tests with both real user agents.
  - Older binaries keep the status page. Selling can never be switched on for a build that was reviewed without it.
  - Required: a new binary + Notes for Review (D7).
- **Prices come from the store, never from our templates.** The Stimulus controller asks the native component for the
  products and renders each `displayPrice`, period and title. That satisfies "Full renewal price, shown clearly and
  prominently, and localized" [P4].
  - `MembershipController`'s hard-coded 150 Kč / 6 prices are web-only.
- **Required content.** Apple: 3.1.2(c), Schedule 2 §3.8(b) [P3], "Auto-renewable subscriptions" [P4]. Google:
  Subscriptions policy [Q11]. The page must have:
  - subscription name and length, and what members get (`_benefits.html.twig` stays THE list);
  - the full renewal price per period, as the most prominent price element ("must be the most prominent pricing
    element" [P4]). No "per month" figure for the yearly plan bigger than its actual price: Google names "showing only
    monthly pricing for an annual plan" as a violation [Q11];
  - that it renews automatically until cancelled, and how to cancel (store settings);
  - **"Restore purchases"** ("All apps that offer Apple In-App Purchases need to support restoring purchases" [P8]).
    Google also requires restore support [Q5];
  - **functional links to Terms of Use (EULA) and the Privacy Policy** in the app, **and** in the App Store metadata
    [P4]. The most quoted 3.1.2 rejection is about exactly these links [P18] (secondary);
  - a "Manage subscription" entry for existing subscribers (iOS `showManageSubscriptions`, Android the Play deep link
    [Q6]).
- **Not on the page:** any web price, the website as a place to buy, vouchers, the free trial, referral (D5 stays for
  those).
- **Translations:** all 6 locales. The store product names and descriptions are entered in both consoles in 6 locales
  too.

### 4.5 Lifecycle details

- **Products:**
  - Apple: one subscription group "Membership" with `com.myspeedpuzzling.membership.monthly` and `.yearly`. New ids; the
    prototype's `premium.*` ids were never live. Product ids cannot be reused.
  - Google: one subscription `membership` with base plans `monthly` and `yearly` ("An offer is always linked to a single
    base plan" [Q2]).
- **Upgrades and downgrades:**
  - Apple: rank yearly **above** monthly. An upgrade then "goes into effect immediately" with a prorated refund, and a
    downgrade applies "on their next renewal date" [P13]. That mirrors the web's switch rules.
  - Google: within one subscription only `CHARGE_FULL_PRICE` and `WITHOUT_PRORATION` are valid [Q6].
  - **v1 offers no switch button.** iOS users switch in Apple's management sheet; Android users cancel and buy the other
    plan. An in-app switch is v1.1 if anyone asks.
- **Grace period and retry:**
  - Apple retries billing "for 60 days". Billing Grace Period is opt-in, "3, 16, or 28 days" [P4]. **Turn it on** (16
    days suggested).
  - Google's grace period is on by default; account hold is "60 days minus any grace period duration" [Q5].
  - During grace: access continues. During retry or hold: access pauses (like Stripe `past_due`).
- **Refunds:**
  - Apple decides refunds itself. Answering its `CONSUMPTION_REQUEST` is optional and needs the customer's consent
    [P4][P10]. Skip it in v1.
  - Google: `voidedPurchaseNotification`; chargeback reviews want an answer "within 24 hours" via the ReviewRefund API
    [Q7]. Ignore it in v1; the default applies.
  - Both end access now.
- **Family Sharing:** opt-in and "can't be undone" [P4]. **Leave it off.**
- **Introductory offers (store free trial):** "one introductory offer per subscription group" per person [P4]; Google
  trials 3 days to 3 years [Q2].
  - Recommendation: **no store intro offer in v1.** The web trial (10 days, no card, account at least 7 days old) stays
    web-only.
  - A store trial would be a second trial for the same player, and it auto-converts to paid.
  - Revisit with data. **Jan decides.**
- **Offer codes / promo codes:** none in v1. Vouchers stay web-only. Offer codes redeemed outside the app are covered by
  Set App Account Token (above).
- **Account deletion:**
  - **Apple:** the deletion flow must "notify them that billing will continue through Apple and ask them to cancel their
    subscription before continuing", linking to `showManageSubscriptions` or the subscriptions URL. Scheduling deletion
    for the subscription's end is allowed "as long as there's also an option to delete the account immediately" [P15].
    The App Store Server API has **no cancel endpoint** for ordinary apps (only the Advanced Commerce API, by
    application, for large catalogues) [P11]. `DeletePlayerHandler` therefore cannot stop Apple billing. It shows the
    notice and, after deletion, ignores further notifications for that ledger row (logged at info).
  - **Google:** `subscriptionsv2:cancel` exists [Q8]. On deletion, cancel with `DEVELOPER_REQUESTED_STOP_PAYMENTS`.
    It "cannot be restored", which fits an account that no longer exists. `USER_REQUESTED_STOP_RENEWALS` can be undone
    by the user. Check in testing that the paid period still runs out without a refund; [Q8] was read through a
    summariser. This matches today's Stripe cancel on deletion. Google's deletion policy only asks that extra steps such as
    cancelling are "clearly outlined" [Q12].
- **Sandbox transactions on production:**
  - "App Review evaluates your In-App Purchases in the same sandbox environment you use for testing" [P7].
  - "Apps that you download from TestFlight always run in the sandbox environment" [P8].
  - **So production must accept sandbox-signed transactions (inference; Apple documents this only for the old receipt
    endpoint [P7]).** They are stored with `environment = sandbox`.
  - The reviewer's and TestFlight testers' accounts then get real membership while the sandbox subscription runs
    (TestFlight renews "daily, up to 6 times" [P8]). That is acceptable; Jan decides.
  - App Store Server Notifications: "You may use the same URL for both the production and the sandbox environments"
    [P10].
    - During development, point the **sandbox** URL at `sandbox.myspeedpuzzling.com`.
    - Before submitting for review, point it at production, so App Review and TestFlight purchases notify the server
      they use.
  - Google: one RTDN topic per app, but a topic can have **two push subscriptions**, production and sandbox host. Each
    ignores tokens it does not know (inference from Pub/Sub's model). Test purchases carry `testPurchase` [Q8].

### 4.6 Server components (repo idiom)

- **Controllers** (single action):
  - `AppStoreNotificationController`: verify JWS, dispatch.
  - `GooglePlayNotificationController`: verify the OIDC bearer token per [Q10] (`aud`, `email` = the push service
    account, `email_verified`, `iss`), dedupe `messageId` [Q7], dispatch.
  - `AttachAppStorePurchaseController`, `AttachGooglePlayPurchaseController`: signed-in player, CSRF; check the token
    matches `player.store_account_token`.
  - `RestoreStorePurchasesController`.
  - Webhooks are not under `/native/` (the stores call them); the attach routes are, and are app-only.
- **Services:**
  - `AppStoreJwsVerifier`: x5c chain → pinned Apple root, intermediate OID `1.2.840.113635.100.6.2.1`, leaf OID
    `1.2.840.113635.100.6.11.1`, signature, dates [P10][P12].
  - `AppStoreServerApi`: ES256 JWT with the In-App Purchase key, `aud: appstoreconnect-v1`, at most 60 min [P11];
    Symfony HttpClient; production + sandbox base URLs.
  - `GooglePlayDeveloperApi`: `google/auth` service-account token, `subscriptionsv2.get` / `:cancel`, `acknowledge`.
- **Messages:**
  - `SyncStoreSubscription`: `HandledOutsideTransaction`, reads the store, like `CheckOnlineFinishPhoto`.
  - `RecordStoreSubscriptionState`: writes the ledger + membership projection, in its own transaction, locked on
    `store-subscription-{key}`, the way Stripe locks `stripe-subscription-{id}`.
- **Secrets in Infisical:** the Apple In-App Purchase key (.p8), its key id, issuer id and bundle id; the Google service
  account JSON; the Pub/Sub push audience.
- **D5 guard changes:**
  - Stripe, voucher, trial and referral routes stay `#[NotInNativeApp]`.
  - The new attach and restore routes carry a new `#[OnlyInNativeApp]` (404 on the web), or a plain UA check.
  - `NativeAppPurchaseCanaryTest` is extended:
    - an app UA **without** `store-subscription` gets the status page and no store markup;
    - an app UA **with** it gets the paywall, which contains terms + privacy + restore and **no** web price, `/membership`
      plan link or Stripe URL;
    - a store subscriber on the web gets no Stripe portal or plan switch.
- **Monitoring:**
  - A store subscription whose state the server could not sync is logged at warning.
  - A double paid source (Stripe + store) is a warning.
  - A daily `myspeedpuzzling:store:reconcile` re-reads every ledger row with `expires_at` in the last or next 3 days.
    This is a safety net for missed notifications: Apple's sandbox retries only once [P8], and production retries at
    1/12/24/48/72 h [P10].
  - A count on `/admin` (store subscribers by store and environment).

### 4.7 Native components

- **iOS (Swift, StoreKit 2, `BridgeComponent` named `store-subscription`):**
  - `Product.products(for:)` → reply with id, `displayPrice`, period and title.
  - `product.purchase(options: [.appAccountToken(uuid)])` → reply with `jwsRepresentation`, or cancelled/pending.
  - `AppStore.sync()` + `Transaction.currentEntitlements` for restore.
  - `showManageSubscriptions(in:)`.
  - A `Transaction.updates` task started at launch.
  - Shape after PurchaseKit's `PaywallComponent.swift` [P23]. Note that StoreKit 2 needs a recent iOS (PurchaseKit
    requires 16+); check the shell's deployment target.
- **Android (Kotlin, `billing-ktx:9.1.0`, a `store-subscription` component):**
  - `enableAutoServiceReconnection()` [Q2], `queryProductDetailsAsync`.
  - `launchBillingFlow` with `setObfuscatedAccountId(token)` and the offer token of the chosen base plan.
  - `PurchasesUpdatedListener` → reply with the purchaseToken; `queryPurchasesAsync` for restore.
  - The Play subscription deep link for "manage".
  - Library deadlines: v8 is allowed for new apps until 31 Aug 2027, v9 until 31 Aug 2028, and v7 is already past [Q1].
    Start on 9.1.

## 5. Review risk (IAP apps)

| Risk | Source | Mitigation |
|---|---|---|
| 2.1 App Completeness: IAP cannot be found or does not work. "over 40% of unresolved issues are related to guideline 2.1" | [P17]; 2.1(b) "If any configured in-app purchase items cannot be found or reviewed in your app, explain the reason in your review notes" C [A1] | Submit both subscriptions **with the app version** ("Your first auto-renewable subscription must be submitted with a new app version" [P5]). Review notes say where the paywall is. The demo account has **no** membership, so the reviewer can buy. A second demo account is a member. Production accepts sandbox purchases (§4.5). Paid Apps agreement active ("Paid In-App Purchases won't function in review until this agreement is active" [P7]) |
| 3.1.2: missing EULA / privacy links, unclear terms | [P3][P4][P18] | Paywall content list in §4.4. Terms link also in the App Store description (or a custom EULA in App Store Connect) |
| Missing restore | [P8] | A "Restore purchases" button on the paywall and on the native status page |
| 3.1.1(a) / 3.1.3: steering to the web | C [A1] | The paywall and every app template carry no web price or web purchase link (canary). The listing and screenshots are silent about the web |
| Review screenshot missing per subscription | "App Review Screenshot" is required for auto-renewable subscriptions [P6] | A simulator screenshot of the paywall per product |
| 3.1.2(b) "should not be able to inadvertently subscribe to multiple variations" | C [A1] | One group, server-side checks in §4.3 |
| 2.5.19 / 2.3.1(a): selling switched on after review | V | The paywall is tied to the binary's bridge component, never to a server flag |
| Google: subscription disclosures, cancel access | [Q11] | Same paywall content; a Play management link |

## 6. Rollout, effort and order

### 6.1 Effort (focused working days; Claude writes, Jan reviews)

Neither shell has run on a simulator or emulator yet, and JDK/Android tools are still to install (STATUS). So these
estimates assume phase 1 of the README is done.

| Part | In-house (B) | RevenueCat (D) |
|---|---|---|
| Store setup: products ×2 stores ×6 locales, keys, notification URLs, GCP project + Pub/Sub + service account, sandbox and license testers | 1.5 | 2 (+ RevenueCat project, entitlements, offerings) |
| Server: ledger + migrations, Apple verifier + API + webhook + attach/restore | 3.5 | 1.5 (webhook + `GET /subscribers`) |
| Server: Google auth + subscriptionsv2 + acknowledge + RTDN | 2.5 | (in the line above) |
| Server: web membership page for store subscribers, checkout refusal, vouchers, deletion notice / Google cancel, guard + canary, paywall template, 6 locales | 2.5 | 2.5 |
| Server tests: JWS with a test CA chain, state-mapping table per notification type, Google JSON fixtures per state, OIDC verify, conflict rules | 2 | 1.5 |
| iOS component + Swift tests (StoreKitTest) + sandbox/TestFlight run | 3 | 1.5 |
| Android component + tests + license-tester run (test cards, Play Billing Lab) | 3.5 | 1.5 |
| End-to-end checklist, review notes, screenshots, one review round | 2 | 2 |
| **Total** | **~20-22 days** | **~12-13 days** |

### 6.2 Test strategy

- **PHP (CI, no store access needed):**
  - **Apple JWS verifier:** a test CA chain generated in the test (root → intermediate with OID
    `1.2.840.113635.100.6.2.1` → leaf with `1.2.840.113635.100.6.11.1`), injected in place of the pinned Apple root.
    Cases: valid; wrong root; missing OID; expired leaf; tampered payload.
  - **State mapping:** one test per notification type and subtype [P10] and per `subscriptionState` [Q8]. Each checks
    the resulting `membership` columns from the table in §4.2. Includes refund after cancel ("never hand back access")
    and late or out-of-order notifications.
  - **Google RTDN:** the OIDC check with a locally signed token (wrong `aud`, wrong `email`, `email_verified` false); a
    duplicate `messageId` is processed once.
  - **Handlers for the §4.3 rules:** Stripe alive + store purchase (no projection, warning); `store` set + late Stripe
    webhook (columns untouched); token of another player (refused); store subscriber's Stripe checkout (refused);
    deletion (Apple: notice only; Google: cancel called).
  - **Canary** (`NativeAppPurchaseCanaryTest`, extended as in §4.6), plus a paywall-content test: terms, privacy and
    restore present; no web price or Stripe URL.
  - The store APIs are faked behind their service interfaces. Recorded JSON fixtures come from real sandbox calls made
    once during P2/P3.
- **Native unit tests:**
  - iOS: `StoreKitTest` / `SKTestSession` with a StoreKit configuration file for the bridge component (product loading,
    purchase, cancel, pending, restore).
  - **Xcode-configuration transactions are "signed by Xcode", not by the App Store [P8].** They fail the server's
    Apple-root check by design, so they test the UI and bridge only, never the server.
  - Android: the component with a fake `BillingClient`.
- **End to end:**
  - iOS on TestFlight with sandbox Apple Accounts against `sandbox.myspeedpuzzling.com`, then against production before
    review.
  - Android with license testers on the closed track (test cards, Play Billing Lab).
  - The checklist is in §6.4, phases P2 and P3. Apple's "Request a Test Notification" endpoint checks that the
    notification URL and the verifier work in each environment (App Store Server API [P11]).

### 6.3 Dependencies on the calendar

- **Google: products need a published build with the library.** "you must publish a version of your app that includes
  the Google Play Billing Library" on any track (internal counts) before billing features are enabled [Q3]. License
  testers need the app on a track and the products published [Q4].
  - **Put `billing-ktx` into the first closed-test build**, even before the component exists, so Jan can create the
    products during the 14 days. This is fine for Google; Apple's 2.5.19 concern is about iOS.
- **Google closed testers:** "Users incur actual charges for their test track purchases unless the user is a license
  tester" [Q4]. Add the closed testers to License testing if they are to try buying. Whether adding billing changes the
  12-tester/14-day clock was **not found**; nothing in [Q17] suggests a new upload resets it.
- **Apple: the first subscription travels with an app version** [P5]. So IAP either ships in v1 or in a v1.x
  submission. The Paid Apps agreement is active (STATUS); **Small Business Program enrolment** and tax/banking must be
  confirmed done before submission.

### 6.4 Order options

| Order | Risk | Verdict |
|---|---|---|
| **1. Both apps v1 without IAP, IAP in v1.1** | iOS v1 may be rejected under 3.1.1 [P16][P2]; if so, IAP is built under time pressure. Android fine | Only if iOS v1 must ship before ~4 weeks of IAP work |
| **2. Both apps v1 with IAP** | Android production waits for billing it does not need | No |
| **3. Android v1 consumption-only now, iOS v1 with IAP; Play Billing in the first Android update** | Android launches without selling for a few weeks; iOS launch waits for the server + iOS component | **Recommended.** The Play clock runs meanwhile, the iOS first review avoids the 3.1.1 argument, and the server is shared |

**Recommended phases** (replacing README phase 8):
- **P1, server (about 2 weeks):**
  - ledger, Apple + Google sync, webhooks, web-side rules, paywall template behind the bridge-component check;
  - deployed dark: no shell advertises the component yet, so nothing changes for anyone. The canary proves it.
  - The Apple sandbox notification URL points at `sandbox.myspeedpuzzling.com`.
- **P2, iOS component + TestFlight (about 1 week):**
  - sandbox purchase, renewal ×6, cancel, expiry, grace (sandbox account settings [P9]), refund (sandbox), restore after
    reinstall, restore in another MSP account, Stripe member sees no paywall;
  - then switch the sandbox notification URL to production and submit v1 with both subscriptions.
- **P3, Android component** (once the Play listing has the products):
  - test cards approve / decline / slow / charge-back, accelerated renewals ("1 month | 5 minutes" [Q4]), grace and hold
    via Play Billing Lab;
  - ship as the first update after production access, or in v1 if production access comes later than P3.
- **Later:** US link-out (option C) once the Apple US fee is decided; an in-app plan switch; a store intro offer if the
  data argues for it.

## 7. Jan's decisions

1. **In-app prices.** Recommendation: monthly €6.99 / $6.99 / 179 Kč, yearly €69.99 / $69.99 / 1,790 Kč (nearest Apple
   price points), i.e. about +1 a month over the web. Or the same price as the web, accepting ~7-12% less per in-app
   sale (§3).
2. **In-house (B) or RevenueCat (D).** Recommendation: B.
3. **iOS v1 waits for IAP** (order 3) or ships first without it (order 1, rejection risk).
4. **Store free trial / intro offer:** none in v1 (recommendation) or N days.
5. **Paywall during a web trial or voucher grant:** show with the note (recommendation) or hide until the grant ends.
6. **Free-months vouchers for store subscribers:** allow (days overlap) or refuse.
7. **Referral payouts for store revenue:** none (recommendation).
8. **Sandbox purchases on production** grant membership while they run (App Review, TestFlight testers): accept
   (recommendation).
9. **Apple grace period length:** 16 days (recommendation; 3 / 16 / 28).
10. **Yearly ranked above monthly** in the Apple group, so upgrades apply at once (recommendation).
11. **Store product names** in 6 locales (e.g. "MySpeedPuzzling Membership - Monthly").
12. **VAT on web sales** (for the accountant, not for this build): needed to compare web and app net honestly.

## 8. What Jan clicks in the consoles

**Apple (App Store Connect):**
- [ ] Business: confirm Paid Apps agreement, tax forms and bank are complete; **enrol in the Small Business Program**
  (developer.apple.com/app-store/small-business-program).
- [ ] App → Monetization → Subscriptions:
  - group "Membership";
  - products `com.myspeedpuzzling.membership.monthly` and `.yearly` (ids are permanent), yearly ranked above monthly;
  - price per product (pick a base country, review the suggested 175 storefront prices);
  - display name + description in 6 locales;
  - review screenshot + review note per product.
- [ ] Subscriptions → Billing Grace Period: on (16 days). Family Sharing: leave off.
- [ ] App Information → App Store Server Notifications: Production URL `https://myspeedpuzzling.com/webhooks/app-store`,
  Sandbox URL (sandbox host during development, production before review), Version 2.
- [ ] Users and Access → Integrations → In-App Purchase → Generate key. Download the .p8 once → Infisical, with the key
  id + issuer id.
- [ ] Users and Access → Sandbox → create 2-3 sandbox Apple Accounts (one per scenario). Set the renewal rate in each
  account's settings.
- [ ] App Privacy: add "Purchases" (purchase history) linked to the user, not for tracking.
- [ ] Version page: add both subscriptions to the version. Notes for Review: where the paywall is, the demo accounts
  (non-member + member), "membership can also be bought on our website; existing web members keep access".
  Description: a link to the Terms of Use.

**Google (Play Console + Google Cloud):**
- [ ] Play Console → Settings → Payments profile: create/link the merchant (payments) profile ("To sell paid apps and
  in-app purchases … set up a profile in the Google Payments Center … link that profile" [Q3]).
- [ ] Upload a build containing `billing-ktx` to the internal or closed track (§6.3).
- [ ] Google Cloud:
  - a project with the Google Play Android Developer API and Pub/Sub enabled;
  - a topic `play-rtdn`; grant `google-play-developer-notifications@system.gserviceaccount.com` **Pub/Sub Publisher**
    [Q3];
  - a push subscription to `https://myspeedpuzzling.com/webhooks/google-play` with **authentication on** (OIDC token,
    a push service account, an audience we choose) [Q10];
  - optionally a second push subscription to the sandbox host.
- [ ] Google Cloud: a service account for the API, JSON key → Infisical. Play Console → Users and permissions → invite
  its e-mail with "View financial data, orders, and cancellation survey responses" and "Manage orders and
  subscriptions" [Q9].
- [ ] Play Console → Monetize → Monetization setup: RTDN topic `projects/<id>/topics/play-rtdn`, then "Send test
  message" [Q3].
- [ ] Products → Subscriptions:
  - `membership` with base plans `monthly` and `yearly`, auto-renewing;
  - prices (Play shows tax-inclusive prices in the EU [Q13]);
  - grace period on, account hold default, resubscribe on;
  - activate.
- [ ] Settings → License testing: Jan's and the closed testers' Google accounts.
- [ ] Data safety: add "Purchase history".

## 9. Proposed new decision text (README)

**D5 (revised).** The apps never show the web's purchase paths: Stripe checkout, billing portal, plan switch, voucher
redemption, free trial and referral pages stay `#[NotInNativeApp]`, permanently, not a server toggle. The apps sell
membership **only through the store's own billing**:
- on a paywall the server renders only to a binary whose user agent advertises the `store-subscription` bridge
  component;
- with prices taken from the store;
- with Restore, Terms and Privacy links;
- with no word about web prices or the website as a place to buy (in every storefront until option C is decided).

Older binaries and builds without the component get the status page. `NativeAppPurchaseCanaryTest` pins both. Members who
paid on the web keep their benefits and never see a paywall.

**D6 (revised).** Store billing on both platforms, built in-house:
- StoreKit 2 + App Store Server Notifications v2 + App Store Server API;
- Play Billing Library 9 + RTDN (Pub/Sub push) + `subscriptionsv2`.

Rules:
- A store notification is a trigger and the store API is the truth.
- A `store_subscription` ledger maps purchases to players through `player.store_account_token` (`appAccountToken` /
  `obfuscatedAccountId`) and projects onto the existing `membership` columns, so the read side is unchanged.
  `membership.platform` becomes `membership.store`.
- One living paid subscription per player across Stripe and the stores, enforced on our side.
- Management follows the billing source.

Shipping:
- iOS v1 ships with both subscriptions.
- Android may launch consumption-only and adds Play Billing in its first update; the library is in the build from the
  first closed test.
- Link-outs (US) wait for the Apple US fee decision.

Fees: Apple 15% (Small Business Program), Google 10% + 5% (EEA/UK/US). In-app prices are set per store by Jan and may
differ from the web.

## Sources (2026-12-02)

C's tags (C [A1] etc.) refer to the source list in [C](C-store-policy-payments.md).

Apple:
- [P1] App Review Guidelines (Last Updated 16 Oct 2026) - https://developer.apple.com/app-store/review/guidelines/ (F)
- [P2] Payment options on the App Store in the EU (3.1.3(b) "must offer Apple In-App Purchase and/or alternative payment
  processing", 12 months, prominence, entitlement, iOS 26.2, parental gates, reporting) -
  https://developer.apple.com/support/payment-options-on-the-app-store-in-the-eu/ (F, the key sentences re-read
  2026-12-02). The old `/support/storekit-external-entitlement-eu/` page is gone.
- [P3] Apple Developer Program License Agreement, Schedule 2 (§3.8(b) disclosures, §3.11 subscriptions must use IAP) -
  https://developer.apple.com/support/terms/apple-developer-program-license-agreement/ (F)
- [P20] Small Business Program members "receive 85% starting on the first day"; payment "within 45 days of the last day
  of the fiscal month" (F by the research agent; exact pages not recorded, and not found again in the saved copies of
  the Small Business Program page. Re-check in Apple's Small Business Program page and Schedule 2 §3.4 before relying
  on them)
- [P4] Auto-renewable subscriptions (sign-up screen content, restore, billing retry 60 days, grace 3/16/28, Family Sharing
  opt-in, intro offers, refunds) - https://developer.apple.com/app-store/subscriptions/ (F)
- [P5] Offer auto-renewable subscriptions ("first auto-renewable subscription must be submitted with a new app version") -
  https://developer.apple.com/help/app-store-connect/manage-subscriptions/offer-auto-renewable-subscriptions (F)
- [P6] In-App Purchase information (review screenshot) -
  https://developer.apple.com/help/app-store-connect/reference/in-app-purchases-and-subscriptions/in-app-purchase-information ;
  required properties table https://developer.apple.com/help/app-store-connect/reference/app-information/required-localizable-and-editable-properties (F)
- [P7] Configure In-App Purchases for review (App Review uses the sandbox; Paid Apps agreement) -
  https://developer.apple.com/help/app-review/before-submitting-for-review/configure-in-app-purchases (F); receipt
  validation production → sandbox on 21007 (old receipts only) -
  https://developer.apple.com/documentation/storekit/validating-receipts-with-the-app-store (F)
- [P8] Testing in-app purchases with sandbox (TestFlight always sandbox; restore requirement; sandbox notifications sent
  once) - https://developer.apple.com/documentation/storekit/testing-in-app-purchases-with-sandbox ;
  https://developer.apple.com/documentation/storekit/testing-at-all-stages-of-development-with-xcode-and-the-sandbox ;
  TestFlight renewals https://developer.apple.com/help/app-store-connect/test-a-beta-version/testing-subscriptions-and-in-app-purchases-in-testflight (F)
- [P9] Sandbox Apple Account settings (1 month = 5 min, up to 12 renewals) -
  https://developer.apple.com/help/app-store-connect/test-in-app-purchases/manage-sandbox-apple-account-settings (F)
- [P10] App Store Server Notifications v2: notification types, JWS header x5c / OIDs, retries 1/12/24/48/72 h, same URL
  allowed for both environments -
  https://developer.apple.com/documentation/appstoreservernotifications/notificationtype ,
  https://developer.apple.com/documentation/appstoreservernotifications/jwsdecodedheader ,
  https://developer.apple.com/documentation/appstoreservernotifications/responding-to-app-store-server-notifications (F, JSON endpoints)
- [P11] App Store Server API: Get All Subscription Statuses, ES256 JWT auth (60 min), Set App Account Token (changelog 1.16,
  2025-06-09), appAccountToken UUID rule, no cancel endpoint (Advanced Commerce API only) -
  https://developer.apple.com/documentation/appstoreserverapi (F, JSON endpoints)
- [P12] Apple's official server libraries: app-store-server-library-{swift,java,python,node}, no PHP -
  `gh api orgs/apple/repos` (F); leaf/intermediate OIDs in the Python/Node verifiers (F)
- [P13] Auto-renewable subscription information (upgrade immediate, downgrade at renewal, crossgrade) -
  https://developer.apple.com/help/app-store-connect/reference/in-app-purchases-and-subscriptions/auto-renewable-subscription-information (F)
- [P14] Manage pricing for auto-renewable subscriptions (800 price points, 175 storefronts, Apple does not adjust
  subscription prices) - https://developer.apple.com/help/app-store-connect/manage-subscriptions/manage-pricing-for-auto-renewable-subscriptions (F)
- [P15] 5.1.1(v) account deletion with an active subscription -
  https://developer.apple.com/help/app-review/guideline-reference/5-1-1-account-deletion (F)
- [P16] Developer forum, May 2026: 3.1.1 rejection of an app with no purchase UI whose reviewer account had a web-paid
  plan - https://developer.apple.com/forums/thread/828238 (F, secondary, no replies)
- [P17] App Review ("over 40% of unresolved issues ... 2.1") - https://developer.apple.com/distribute/app-review/ (F)
- [P18] Developer forum, 3.1.2 rejection wording (EULA / privacy links) - https://developer.apple.com/forums/thread/719788
  (F via summariser, secondary)
- [P19] Epic v. Apple status, Nov 2026: Epic's merits brief 13 Nov, argument 11 Jan 2027 -
  https://9to5mac.com/2026/11/13/epic-formally-asks-scotus-to-uphold-contempt-ruling-against-apple/ (F via summariser,
  secondary); document-sample order 24 Nov, fee still "proposed" - https://appdook.com/news/apple-epic-document-sample-order
  (secondary, unknown site)
- [P21] Apple pricing/tax help: proceeds = "purchase price minus the European Union's value added tax (VAT) and minus
  Apple's commission" (F by the research agent; exact URL not recorded, re-check in App Store Connect help "Tax
  information")
- [P22] HEY approved with a free 14-day account (2020) -
  https://www.macrumors.com/2020/06/22/apple-approves-hey-with-free-14-day-accounts/ (S, secondary)
- [P23] Joe Masilotti, "Hotwire Native deep dive: in-app purchases" (22 Jan 2026, appAccountToken via a Stimulus
  controller) - https://newsletter.masilotti.com/p/hotwire-native-deep-dive-in-app-purchases (F, paid post, intro only);
  PurchaseKit MIT bridge components https://github.com/PurchaseKit/purchasekit-ios ,
  https://github.com/PurchaseKit/purchasekit-android (F via gh)

Google:
- [Q1] Play Billing Library deprecation FAQ (v7 past; v8 until 31 Aug 2027; v9 until 31 Aug 2028) -
  https://developer.android.com/google/play/billing/deprecation-faq (F)
- [Q2] Release notes (9.1.0 2026-06-18; 8.0 removals; auto-reconnect) + create a subscription (base plans, offers, trials
  3 days-3 years) - https://developer.android.com/google/play/billing/release-notes ;
  https://support.google.com/googleplay/android-developer/answer/140504 (F)
- [Q3] Getting ready (publish a build with the library first; payments profile; RTDN topic + publisher grant; push
  suggested) - https://developer.android.com/google/play/billing/getting-ready (F)
- [Q4] Testing (license testers, real charges on test tracks otherwise, test cards, accelerated renewals, Play Billing
  Lab) - https://developer.android.com/google/play/billing/test (F); license testing
  https://support.google.com/googleplay/android-developer/answer/6062777 (F)
- [Q5] Subscription lifecycle (subscriptionsv2 is the source of truth; acknowledge within 3 days or refund; grace on by
  default; account hold; out-of-app purchases; restore required) -
  https://developer.android.com/google/play/billing/lifecycle/subscriptions (F)
- [Q6] Subscriptions (replacement modes within one subscription; Play subscription deep links) -
  https://developer.android.com/google/play/billing/subscriptions (F)
- [Q7] RTDN reference (message format, notification types, voided purchases, refund review 24 h, call the API after each
  notification) - https://developer.android.com/google/play/billing/rtdn-reference (F)
- [Q8] purchases.subscriptionsv2 (states, linkedPurchaseToken, obfuscatedExternalAccountId, testPurchase, `:cancel`,
  `:revoke`) - https://developers.google.com/android-publisher/api-ref/rest/v3/purchases.subscriptionsv2 (F via summariser)
- [Q9] Android Publisher API getting started (service account invited in Users and permissions) -
  https://developers.google.com/android-publisher/getting_started (F via summariser)
- [Q10] Pub/Sub push authentication (OIDC JWT in Authorization; check aud, email, email_verified, iss) -
  https://docs.cloud.google.com/pubsub/docs/authenticate-push-subscriptions (F via summariser); free tier 10 GiB/month
  https://cloud.google.com/pubsub/pricing (S)
- [Q11] Subscriptions policy (disclose cost and billing frequency; easy cancel; violation: monthly-only price for annual
  plan) - https://support.google.com/googleplay/android-developer/answer/9900533 (F via summariser)
- [Q12] Account deletion requirements ("If the user needs to take additional steps ... canceling a subscription ... must be
  clearly outlined") - https://support.google.com/googleplay/android-developer/answer/13327111 (F via summariser)
- [Q13] VAT ("Google is responsible for determining, charging, and remitting VAT"; tax-inclusive countries) -
  https://support.google.com/googleplay/android-developer/answer/138000 (F via summariser)
- [Q14] Payouts (around the 15th of the following month) - https://support.google.com/googleplay/android-developer/answer/137997 (F via summariser)
- [Q15] Service fees (10% + 5% billing fee EEA/UK/US since 30 Jun 2026; 15% rest of world) -
  https://support.google.com/googleplay/android-developer/answer/112622 (F via summariser)
- [Q16] US policies after Epic v. Google (29 Oct 2025 changes; programmes from 9 Dec 2025; fees from 1 Oct 2026) -
  https://support.google.com/googleplay/android-developer/answer/15582165 (F via summariser); settlement motion withdrawn
  July 2026 - https://www.macrumors.com/2026/07/15/google-third-party-app-stores/ (F, secondary)
- [Q17] Testing requirements for new personal accounts (12 testers, 14 days) -
  https://support.google.com/googleplay/android-developer/answer/14151465 (F via summariser)

Vendors and tooling:
- [R1] RevenueCat pricing (US$2.5k MTR free, then 1%; MTR = revenue "before the platform cut") -
  https://www.revenuecat.com/pricing/ (F)
- [R2] Stripe revenue counts toward MTR when connected - https://community.revenuecat.com/general-questions-7/mtr-from-stripe-3408 (F, staff reply)
- [R3] RevenueCat DPA (Nov 2026; data categories incl. IP and device ids) and sub-processors (all USA) -
  https://www.revenuecat.com/dpa.md , https://www.revenuecat.com/subprocessors (F)
- [R4] RevenueCat webhooks (static auth header, 5 retries, recommends `GET /subscribers` after each) -
  https://www.revenuecat.com/docs/integrations/webhooks (F)
- [R5] Leaving RevenueCat (support-prepared export; gap risk) -
  https://www.revenuecat.com/docs/revenuecat-support/common-tickets/export-data-or-migrate-away.md (F)
- [R6] Alternatives: Adapty free under $5k MTR then 1% (https://adapty.io/pricing/), Qonversion free to $7k then 0.8%
  (https://qonversion.io/pricing), Apphud free to $10k (https://apphud.com/pricing), Glassfy shut down end of 2024 (S) (F
  except Glassfy)
- [R7] "I built my own IAP backend instead of using RevenueCat" (~3 weeks; 2 d JWS, 1 d Google, 3 d state mapping) -
  https://dev.to/_9848c5582063b42abecb7/i-built-my-own-iap-backend-instead-of-using-revenuecat-what-3-weeks-of-pain-taught-me-1l06 (F, secondary)
- [R8] RevenueCat + Stripe in one user record (CANCELLATION mistaken for EXPIRATION) -
  https://dev.to/anand_rathnas_d5b608cc3de/revenuecat-integration-for-indie-saas-the-apple-tax-nobody-prepares-you-for-1cnk (F, secondary)
- [R9] PHP: hoels/app-store-server-library-php 2.3.0 (2026-09-04; port of Apple's Python library; needs firebase/php-jwt
  ^7, guzzle, phpseclib); readdle/app-store-server-api 3.19.1 (no OID/OCSP checks); google/auth 1.55.3 (official, light);
  google/apiclient 2.20.1 ("maintenance mode", 200+ services) - GitHub/Packagist via gh (F)
- [R10] Stripe pricing, Czech account (1.5% + 6.50 Kč standard EEA cards, 2.8% premium EEA, 2.5% UK, 3.15% international,
  +2% conversion, Billing 0.7%) - https://stripe.com/en-cz/pricing (F, 2026-12-02)
