# `store-subscription` bridge component - the web ↔ native contract

The contract between the paywall page (`assets/controllers/store_subscription_controller.js`, WP4) and the native
components (`ios/MySpeedPuzzling/StoreSubscription*.swift`, `android/.../storebilling/*`, WP5/WP6). Source: H §15
([research/H-billing-verification.md](research/H-billing-verification.md)). This file settles what H leaves open and
writes down where the built server already differs from H. **Frozen from 1.0** (V1-PLAN §5.3): a breaking change gets a
new component name, never a changed meaning. Adding an optional field is fine.

Started 2026-12-02 by the native agent. Questions from the web side: append them at the end ("Open questions").

## Which builds carry it

- The component is registered, and so advertised in the user agent's `bridge-components: [...]`, **only** in builds
  with store billing on. The server gates every store surface on that user agent (`OnlyInNativeApp(bridgeComponent:
  'store-subscription')`, H §16.1), never on a flag of its own.
- **Library-only build** (V1-PLAN WP1: the first Android closed-test bundle carries the Play Billing Library but no
  component):
  - Android: `./gradlew bundleRelease -Pmsp.storeBilling=false` → `BuildConfig.STORE_BILLING = false`. The
    `billing-ktx` dependency (and the `com.android.vending.BILLING` permission it merges) stays in; nothing creates a
    `BillingClient`, no component is registered, no in-app messages are shown.
  - iOS: `xcodebuild … MSP_STORE_BILLING=NO` (or `MSP_STORE_BILLING = NO` in `ios/Config/Local.xcconfig`) → Info.plist
    `MSPStoreBilling = NO`. No component, no `Transaction.updates` listener.
  - Default on this branch: **on** for both platforms and both build types.

## Products (allowlists hard-coded in the apps, must match the server)

| Store | Server constant | Monthly | Yearly | Trial |
|---|---|---|---|---|
| App Store | `AppStoreProducts` | `com.myspeedpuzzling.membership.monthly` | `com.myspeedpuzzling.membership.yearly` | the products' introductory offer (free trial), granted only with our signed JWS |
| Google Play | `GooglePlayProducts` | product `membership`, base plan `monthly` | product `membership`, base plan `yearly` | offer tagged `trial` on each base plan, developer-determined eligibility |

**Discounted versions (apps 1.2.0 and newer)** for players with a percentage voucher: the same ids with the percentage
at the end, 1-99 without a leading zero. The apps accept them by this pattern, so a new percentage needs only the store
products and the server's list, no new binary:

| Store | Monthly, 20 % off | Yearly, 20 % off |
|---|---|---|
| App Store | `com.myspeedpuzzling.membership.monthly.d20` | `com.myspeedpuzzling.membership.yearly.d20` |
| Google Play | product `membership`, base plan `monthly-d20` | product `membership`, base plan `yearly-d20` |

- They carry no free trial. The page names the standard and the discounted product of one plan in the same `connect`;
  the reply has two entries with the same `plan`, told apart by `productId` (iOS) / `basePlanId` (Android).
- A product the store does not return is left out of the reply. Apps older than 1.2.0 skip the discounted ids the same
  way, and a `purchase` naming one is `invalid_request` there (Android: through the offer token).
- `purchase` names the discounted `productId` (iOS) or `basePlanId` + its `offerToken` (Android; `basePlanId` left out =
  the standard base plan).
- **The pattern is an allowlist, not a permission.** The ids are public, and a modified app can ask a store for any
  product. Only the server decides whether the player may have the discount, before it gives any membership.

The apps ignore any other product the page names. Changing the pattern needs a new binary.

## Page → component data (Twig, on the paywall element)

As H §15.1: `data-store-subscription-account-token`, `-products` (JSON, below), `-trial-eligible`,
`-intro-eligibility-url`, `-attach-url`, `-csrf-token`, `-return-url`. Only the page uses the URLs and the CSRF token:
**the native side never calls our server** (the session cookie and CSRF token live in the WebView); it only talks to
the store and replies.

## Messages

All messages are request → one reply (Hotwire `reply(to:)`). Keys are camelCase. Optional keys are left out, never
`null`, unless the table says `| null`.

### `connect`

Sent by the page when the paywall (or the status page with Restore / Manage) connects.

Data (web → native) - the same array the page renders in `data-store-subscription-products`:

```json
{"products": [
  {"plan": "monthly", "appleProductId": "com.myspeedpuzzling.membership.monthly", "googleProductId": "membership", "googleBasePlanId": "monthly", "googleTrialOfferTag": "trial"},
  {"plan": "yearly",  "appleProductId": "com.myspeedpuzzling.membership.yearly",  "googleProductId": "membership", "googleBasePlanId": "yearly",  "googleTrialOfferTag": "trial"}
]}
```

Reply (native → web):

```json
{
  "store": "app_store",
  "canMakePayments": true,
  "products": [{
    "plan": "monthly",
    "productId": "com.myspeedpuzzling.membership.monthly",
    "basePlanId": "monthly",
    "displayName": "Membership",
    "displayPrice": "€6.00",
    "price": "6",
    "currency": "EUR",
    "period": "P1M",
    "offerToken": "…",
    "introOffer": {"type": "free_trial", "period": "P1W", "eligible": true, "offerToken": "…"}
  }],
  "appTransactionId": "2000000123456789",
  "owned": [{"productId": "…", "jws": "…"}],
  "error": "store_unavailable"
}
```

| Key | Meaning |
|---|---|
| `store` | `app_store` (iOS) or `google_play` (Android) |
| `canMakePayments` | iOS `AppStore.canMakePayments` (false = parental controls / device restrictions → page says purchases are not allowed on this device). Android: `true` once the billing service is connected and supports subscriptions |
| `products` | Only allowlisted products that the store returned, in the order the page sent (a plan may come twice: standard and discounted). Empty when the store returned nothing (then `error` is set) |
| `products[].basePlanId`, `offerToken` | Android only: the base plan and **its** offer token (the token bought when there is no trial) |
| `displayPrice` | The store's localized price of one period. **The only price the page shows** (H §15.3) |
| `price` | Locale-independent decimal string, `.` separator, no grouping (`"6"`, `"5.99"`, `"1500"`) - for the yearly plan's small monthly equivalent only |
| `currency` | ISO 4217 |
| `period`, `introOffer.period` | ISO 8601 duration: `P1M`, `P1Y`, `P1W`, `P3D`. Day counts divisible by 7 are normalised to weeks on both platforms (StoreKit may report a week as `7 days`) |
| `introOffer` | The free-trial intro offer of that product, or `null` when there is none. `eligible`: iOS = StoreKit's `isEligibleForIntroOffer` for the subscription group; Android = always `true` (developer-determined, Play does not check). **The page shows a trial line only when `data-store-subscription-trial-eligible` is true AND `introOffer.eligible` is true** (H §13.3). Android adds the trial offer's `offerToken` |
| `appTransactionId` | iOS only: `AppTransaction.shared` → `appTransactionID` (digits). Pass it to `intro-eligibility-url?productId=…&appTransactionId=…`. **Left out** when StoreKit could not produce a verified app transaction (offline first launch) - then the page cannot offer an iOS purchase of a product with an intro offer (see `eligibility_required`) and shows "The store is not available right now" + retry |
| `owned` | What this device's store account already owns of our products, without any user prompt. iOS: `Transaction.currentEntitlements` (verified only) as `{productId, jws}`. Android: `queryPurchasesAsync(SUBS)` as `{productId, purchaseToken, state: "purchased" \| "pending"}`. The page may post each `purchased` item to the attach route silently (the paywall is only rendered for players the server does not see as subscribers, so an owned item here is a purchase the server has not attached yet - e.g. the app was killed before the attach POST, or the subscription belongs to another MSP account → `other_account`) |
| `error` | Only when `products` is empty: `store_unavailable`, `network` or `product_unavailable` |

A `connect` without a `products` array asks for both plans. (Every message also carries the `metadata.url` the
web library `@hotwired/hotwire-native-bridge` adds; Hotwire ignores a message without it.)

The page shows skeleton prices until the reply and gives up after 8 s ("The store is not available right now" +
retry, which sends `connect` again).

### `purchase`

Data (web → native):

```json
{"plan": "monthly", "productId": "com.myspeedpuzzling.membership.monthly", "accountToken": "0b5c…-uuid",
 "basePlanId": "monthly (Android)", "offerToken": "… (Android)", "introEligibilityJws": "eyJ… (iOS)"}
```

- `productId` (Android: `basePlanId`) must be an allowlisted id whose plan equals `plan`; `accountToken` must be a UUID (`data-store-subscription-account-token`). Otherwise → `failed` / `invalid_request`.
- **Android** `offerToken`: the product's `offerToken` (no trial) or its `introOffer.offerToken` (trial), as returned by
  the last `connect`. Any other value → `invalid_request`. Left out → the base plan's token. The page passes the trial
  token **only** when it showed the trial line.
- **iOS** `introEligibilityJws`: the `jws` from `intro-eligibility-url` (its JSON answer is `{"eligible": bool, "jws":
  "…"}`). **Required when the product has an `introOffer`** - without it native answers `failed` /
  `eligibility_required` instead of letting Apple's own rule grant a trial our rule refuses (fail closed). Ignored
  for a product without an intro offer.
- iOS buys with `purchase(confirmIn: scene, options: [.appAccountToken(token), .introductoryOfferEligibility(compactJWS:)])`;
  Android with `launchBillingFlow` + `setObfuscatedAccountId(token)` + the chosen offer token.
- One purchase at a time: a `purchase` while one is running is ignored. The page disables the buy buttons until the
  reply.

Reply:

| Reply | When |
|---|---|
| `{"status": "purchased", "productId": "…", "jws": "…"}` | iOS: StoreKit verified the transaction. `jws` = `VerificationResult.jwsRepresentation` → POST `{jws, csrfToken}` to `attach-url` |
| `{"status": "purchased", "productId": "membership", "basePlanId": "monthly", "purchaseToken": "…"}` | Android: `Purchase.PURCHASED` → POST `{purchaseToken, productId, csrfToken}` to `attach-url` |
| `{"status": "pending"}` | Ask to Buy (iOS), slow card / pending payment (Android). Page: "Waiting for approval. Your membership starts when the purchase completes." The server learns about the completion from the store notification |
| `{"status": "cancelled"}` | The user closed the store sheet. Page: no error, buttons enabled again |
| `{"status": "failed", "code": "…", "message": "…"}` | See codes |

Failure `code`s (H §15.2 plus two):

| Code | Cause |
|---|---|
| `not_allowed` | iOS `canMakePayments` false / parental controls; Android `BILLING_UNAVAILABLE` for this account |
| `network` | No connection to the store |
| `store_unavailable` | Store service down / disconnected / not supported on the device |
| `product_unavailable` | The product is not (or no longer) sold in this storefront |
| `already_owned` | Android `ITEM_ALREADY_OWNED` → the page runs `restore` and attaches what it returns |
| `eligibility_required` | iOS: the product has an intro offer and no `introEligibilityJws` was sent (added here) |
| `invalid_request` | The page sent a product, plan, token or offer token outside the allowlist (a page bug; added here) |
| `unknown` | Anything else, including a transaction StoreKit could not verify |

`message` is a short native text in the app's language (en, cs, de, es, fr, ja) for the code. The page should prefer
its own translation by `code` and use `message` only as a fallback.

**After the reply (H §15.3 step 3):** iOS calls `transaction.finish()` right after replying - the server learns about
the purchase from the App Store notification even if the attach POST fails, and a finished transaction is still in
`Transaction.currentEntitlements` (so `restore` and `owned` still return it). **Android never acknowledges**: the
server acknowledges after recording (H §12.6), so an unmapped purchase is refunded by Google.

### `restore`

Data: `{}`. Only on an explicit tap ("Restore purchases"): iOS `AppStore.sync()` may show the Apple Account sign-in.

| Reply | |
|---|---|
| iOS `{"status": "ok", "jws": ["…", "…"]}` | `AppStore.sync()`, then `Transaction.currentEntitlements` (verified, allowlisted). A failed sync other than a cancel still returns what is on the device |
| Android `{"status": "ok", "purchases": [{"purchaseToken": "…", "productId": "membership", "state": "purchased"}]}` | `queryPurchasesAsync(SUBS)`, our product only; `state` is `purchased` or `pending` |
| `{"status": "cancelled"}` | iOS: the user cancelled the sign-in of `AppStore.sync()` |
| `{"status": "failed", "code": "…", "message": "…"}` | codes as for `purchase` |

The page posts each `jws` / each `purchased` token to `attach-url`, one call per item, and shows the result (`active`,
nothing found, `other_account`, …). Empty list → "No purchases to restore on this store account."

### `manage`

Data: `{"productId": "…"}` (optional). iOS: `AppStore.showManageSubscriptions(in:)` (falls back to opening
`https://apps.apple.com/account/subscriptions` when the sheet cannot be shown). Android: opens
`https://play.google.com/store/account/subscriptions?sku=membership&package=<the app's package name>`.

Reply `{"status": "closed"}` when the sheet is dismissed (iOS) or the app is back in front (Android) → the page reloads
its status.

**Plan change monthly ↔ yearly** (H row G10: "v1 has no in-app switch"): not through `purchase`. A store subscriber
gets the status page, not the paywall (H §16.1), and changes plan in the store's subscription management (`manage`).
On Android a `purchase` of the other base plan while one is owned answers `already_owned`; on iOS buying the other
product of the same group would be an Apple upgrade/downgrade, which the page does not offer.

## Attach route (page → server, built in WP2/WP3)

| Store | Route | Body | |
|---|---|---|---|
| Apple | `POST /native/store/apple/purchases` | `{"jws": "…", "csrfToken": "…"}` | CSRF id `store_purchase` |
| Google | `POST /native/store/google/purchases` | `{"purchaseToken": "…", "productId": "membership", "csrfToken": "…"}` | CSRF id `store_purchase` |

Answer `{"result": …}` - **seven** values, not H's five: `active`, `pending`, `inactive`, `other_account`,
`stripe_alive`, `other_store_alive`, `failed` (STATUS "In-app billing - server"). HTTP 400 with `failed` = a rejected
body; 503 with `failed` = try later ("Your purchase went through. It will show here within a few minutes." + retry).

`GET /native/store/apple/intro-eligibility?productId=…&appTransactionId=…` → `{"eligible": bool, "jws": "…"}`;
`appTransactionId` must match `^\d{1,32}$`; 400 on bad input, 503 when signing is unavailable (then the page cannot
buy a product with an intro offer on iOS → show the store-unavailable message + retry).

## Outside the page (no messages)

- **iOS**: a `Transaction.updates` task started at app launch (only in builds with billing on) finishes every verified
  transaction - renewals, Ask to Buy approvals, offer codes, purchases interrupted by a kill. At launch it also
  finishes verified `Transaction.unfinished` ones. The server learns of them from App Store notifications.
  `StoreKit.Message` (billing-issue sheets) stays at the system default.
- **iOS, App Store-initiated purchases** (StoreKit 2 `PurchaseIntent`, iOS 16.4+): a third task of the same launch
  listener reads `PurchaseIntent.intents` - a promoted subscription bought on the App Store page, or any purchase
  started outside the app once Streamlined Purchasing is off in App Store Connect. **The app never buys the intent's
  product itself** (no appAccountToken, maybe no account): `PurchaseIntentRouter` opens
  `/native/membership/open?plan=<monthly|yearly>` (no `plan` for a product outside the allowlist) in the Me tab (`profile`)
  through `openIncoming` (closes a modal; an intent that launched the app waits for the scene to become active). The
  server (`NativeMembershipOpenController`, app-only, not gated on the store switch) redirects once: a signed-in
  player to `membership?plan=…` in their language - the paywall with that plan preselected, or the status page when
  the paywall is not offered (switch off, member, pending purchase); a guest to the Me tab's sign-in gate with
  `next=membership`, whose reload after signing in leads to the same page. The purchase then runs through `purchase`
  as always, with the token. Tests: `PurchaseIntentRouterTests` (iOS), `NativeMembershipOpenTest`,
  `InAppMembershipTest`. Try it in the sandbox with
  `itms-services://?action=purchaseIntent&bundleId=com.myspeedpuzzling.app&productIdentifier=com.myspeedpuzzling.membership.yearly`.
- **Android**: one `BillingClient` per process (`enableAutoServiceReconnection()`, pending purchases enabled). Its
  `PurchasesUpdatedListener` answers the running `purchase` and otherwise forwards nothing (RTDN does it) and never
  acknowledges. `queryPurchasesAsync(SUBS)` runs when the app comes to the foreground (Google's recommendation, H row
  G24) and fills `owned` for the next `connect`. `showInAppMessages(TRANSACTIONAL)` runs once per process when the main
  activity resumes and the billing service is connected (declined-payment fix flow, H row G26). A purchase Play never
  answered is dropped by the next `connect`, so it cannot block later purchases.

## Decisions taken here (H left them open, or the brief and H differ)

1. `connect` carries the page's product objects, not bare ids: Android needs product id + base plan + offer tag.
2. `introOffer.eligible` and the "both must say yes" rule for showing the trial line.
3. `appTransactionId` left out when unavailable; `eligibility_required` fails a purchase closed instead of letting
   Apple's own one-trial-per-group rule grant a trial our rule refuses.
4. `owned` in the `connect` reply, so a purchase whose attach POST never happened is attached on the next visit.
5. `price` format, ISO periods with 7-day → 1-week normalisation.
6. `invalid_request` and `eligibility_required` failure codes; one purchase at a time.
7. **iOS finishes the transaction at once (H §15.3 step 3), not after the server confirms.** The brief for WP5 said
   "finish() only after the server confirms, per H", but H says the opposite and gives the reason (the notification
   path delivers anyway; finished transactions stay in `currentEntitlements`), and the contract has no
   "server confirmed" message. If Jan wants finish-after-confirm, it needs a new `finish` message (page → native,
   `{transactionId}`) and the launch listener must stop finishing - an additive change.
8. No in-app plan change in v1 (H row G10); `manage` instead.

## Where the code is and how it is tested

| | iOS | Android |
|---|---|---|
| Component | `ios/MySpeedPuzzling/StoreBilling/StoreSubscriptionComponent.swift` | `android/.../billing/StoreSubscriptionComponent.kt` |
| Store layer (process-wide) | `StoreKitBilling.swift` (listener started in `AppDelegate`) | `StoreBilling.kt` + `PlayBillingGateway.kt` (in `MspApplication`) |
| Contract (pure) | `StoreSubscriptionContract.swift` | `StoreBillingContract.kt` |
| Registration + flag | `BridgeComponents.swift`, `MSP_STORE_BILLING` | `BridgeComponents.kt`, `-Pmsp.storeBilling` |
| Tests | `MySpeedPuzzlingTests/` (hosted unit tests, `SKTestSession` on `ios/StoreKit/MySpeedPuzzling.storekit`) | `app/src/test/.../billing/` (JVM, fake gateway) |

- **CI runs only `StoreSubscriptionContractTests`**: the `SKTestSession` tests (`StoreKitBillingTests`) load no
  products on GitHub's macOS runner (no Xcode 27 there yet, `SKInternalErrorDomain` 12, 2026-12-02) and are skipped in
  `ios.yml`; run them locally (`xcodebuild … -only-testing:MySpeedPuzzlingTests test`) - all pass with Xcode 27.2
  except `testAForgedEligibilityJwsBuysNoTrial`, which that StoreKit never answers (skipped unless
  `MSP_STOREKIT_FORGED_JWS_TEST=1`; the real check is the H section 13.3 sandbox spike).
- The `.storekit` file is the scheme's Debug run configuration (Xcode → Run uses it) and the unit tests' fixture; it is
  not in the app bundle. Purchase-flow tests run on a copy without the intro offers: Xcode's StoreKit environment
  verifies an `introductoryOfferEligibility` JWS against a key the tests cannot sign with (`invalidOfferSignature`).
- In-App Purchase capability: nothing to add. StoreKit needs no entitlement (the capability is on for every explicit
  App ID and adds no key to the entitlements file); automatic signing in CI covers the profile.
- Hosted unit tests: the app does not start its `Transaction.updates` listener while hosting XCTest, or StoreKit would
  connect before the test's `SKTestSession` exists.

### Verified 2026-12-02 (own simulator / emulator)

Through the real WebView bridge, with a local test page and a temporary harness (not committed):

- **iOS** (iPhone 17 simulator, iOS 27.2, StoreKit test session): the user agent ends in `bridge-components:
  [social-sign-in store-subscription]`; `connect` → both products with `$6.00` / `$60.00`, `P1M` / `P1Y`,
  `appTransactionId` "0" (Xcode environment); `purchase` monthly → `purchased` + a 2 KB JWS; `restore` → 1 JWS;
  foreign product id → `invalid_request`; user cancel → `cancelled`; Ask to Buy → `pending`; `manage` → Apple's
  "Edit Subscription" sheet (with its own monthly ↔ yearly switch; the `closed` reply on dismissal was not driven).

In the committed unit tests only (`StoreKitBillingTests`, same StoreKit session): the JWS carries our
`appAccountToken`; the Ask to Buy approval and a forced renewal are finished by the launch listener; a product with an
intro offer and no JWS → `eligibility_required`; a forged JWS → refused by StoreKit. `MSP_STORE_BILLING=NO` →
Info.plist `NO` (checked on the built app).
- **Android** (own Pixel emulator, API 36 Play image, sideloaded debug build, no Google account): the user agent carries
  `store-subscription`; Play answers `BILLING_UNAVAILABLE` → `connect` `{canMakePayments: false, products: [], error:
  "store_unavailable"}`, `purchase` → `product_unavailable`, a foreign product → `invalid_request`, `restore` →
  `store_unavailable`; `manage` opens the Play Store and answers `closed` on return. `-Pmsp.storeBilling=false` →
  `STORE_BILLING = false`, and the merged release manifest still has `com.android.vending.BILLING`.

- **Joint run, 2026-12-02** (STATUS.md "Joint web ↔ native run"): the branch's real paywall served by a local server
  inside the iOS app with an `SKTestSession` - buy → attach → member, a never-attached purchase recovered through
  `connect`'s `owned`, restore, expiry through the reconcile. Apple's chain and the Server API read were stood in for
  by a dev-only harness; the trial path was not run (local StoreKit cannot verify our eligibility JWS).

### Still to verify with the real stores (WP8)

- **Purchase intents (iOS)**: no `PurchaseIntent` has been delivered yet - only the product → URL mapping and the
  server redirects are tested. On a device with a sandbox account (the `itms-services://?action=purchaseIntent…` URL
  above): app running and cold start (the intent waits for the scene), signed in → paywall with the plan chosen,
  signed out → gate → sign in → membership page.

- **Apple sandbox** (TestFlight, sandbox Apple Account, products in App Store Connect): `allowIntroductoryOffer`
  false / true really decides the trial (H section 13.3 spike, iOS 17 device); the server accepts the sandbox JWS from
  `purchase` / `restore` / `owned`; `appTransactionId` is a real number; `confirmIn` sheet on a device; restore after
  reinstall; Ask to Buy approval reaching the server via notifications; `showManageSubscriptions` dismissal → page
  reload.
- **Google Play** (a build installed from the internal / closed track, a license tester, products `membership` /
  `monthly` / `yearly` with the `trial` offer active): `queryProductDetails` returns both base plans and the trial
  offer (`introOffer.period` normalised); `launchBillingFlow` with the obfuscated account id → `purchased` with a token
  the server attaches **and acknowledges** (no refund after 3 days / 5 minutes for testers); slow test card →
  `pending` → completes via RTDN; `ITEM_ALREADY_OWNED` → restore; `showInAppMessages` after a declined renewal; the
  manage deep link with the production package (the debug build's `.debug` package has no Play listing, so its link
  shows nothing); the `singleTask` main activity returns correctly from the billing sheet.

## Open questions

1. (native → web, 2026-12-02) `connect` replies with `owned` (decision 4), but `store_subscription_controller.js`
   does not read it yet. Without it, a purchase whose attach POST never happened waits for the store notification /
   reconcile instead of being attached on the next paywall visit. Use it (post each `purchased` item silently), or
   say it is not wanted and the field stays unused.

   **Answer (web, 2026-12-02): used.** `store_subscription_controller.js` → `recoverOwned()` with the pure
   `assets/store_owned_purchases.js`. On the paywall's `connect` reply it posts each owned item to the attach route,
   silently, buy buttons disabled meanwhile:
   - iOS every `{jws}`; Android only `state: "purchased"` (or no `state`) as `{purchaseToken, productId}` - a pending
     purchase gives nothing yet; duplicates within one reply are dropped.
   - **Once per item and tab for 30 minutes**: the item (iOS: the JWS payload's `originalTransactionId`, so a renewal of
     the same chain is the same item; Android: the purchase token) is written to `sessionStorage` before the POST
     (memory only when storage throws). A reload, a Turbo visit back to the paywall or a second `connect` reply never
     posts it again within that time - except after `failed` (503 / no network): then the item is released and the
     next paywall visit tries it again.
   - `active` → "Welcome" + one Turbo replace visit to the membership page, which then renders the status page (no
     `connect`, so no loop - and the item is in the ledger anyway). `other_account`, `stripe_alive`,
     `other_store_alive`, `pending` → that message; `inactive` / `failed` → nothing shown (`failed` is retried on the
     next visit; the notification path covers it too).
   - Only the paywall reads `owned`; the status page sends no `connect`.
   - Tested by `tests/StoreOwnedPurchasesScriptTest.php` (node harness `tests/store-owned-purchases-harness.mjs`).

   Also aligned with this doc: `introOffer.eligible` must not be `false` for the trial line, `restore` →
   `cancelled` is silent, Android `restore` / `owned` items with `state: "pending"` are not posted, unknown failure
   codes (`eligibility_required`, `invalid_request`) read as "did not go through".
