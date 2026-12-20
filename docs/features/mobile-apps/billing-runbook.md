# In-app billing - console setup, production configuration and runbook

Spec: [research/H-billing-verification.md](research/H-billing-verification.md) (H). Contract: [store-billing-bridge.md](store-billing-bridge.md).
As built: [STATUS.md](STATUS.md) "Stream: billing". Plan: [V1-PLAN.md](V1-PLAN.md) WP4-WP10.

Jan's decisions (2026-12-02) this file follows: both stores sell in 1.0, in-house; in-app prices = web prices
(150 Kč / 1,500 Kč, €6 / €60, $6 / $60, **£5 / £50**); the trial in the apps is a **1-week store intro offer**, the server
decides eligibility (no trial for a player who already had the web trial or any membership); a **reversed refund gives
the membership back**.

## 1. Console checklist (Jan, earliest first)

Hand the values marked → back to Claude / Infisical. Product ids are permanent - never rename.

### Apple - App Store Connect

1. Business → Agreements, Tax, and Banking: Paid Apps **Active**, tax forms and bank account complete.
2. developer.apple.com/app-store/small-business-program → **Enroll** (15 % instead of 30 %).
3. Users and Access → Integrations → **In-App Purchase** → Generate key. Download the `.p8` once.
   → Infisical: `APP_STORE_SERVER_API_PRIVATE_KEY` (the file's content), `APP_STORE_SERVER_API_KEY_ID`,
   `APP_STORE_SERVER_API_ISSUER_ID`. This one key signs the App Store Server API calls **and** the intro offer
   eligibility JWS - an iOS purchase of a product that has an intro offer needs it even while the trial is off.
4. Apps → MySpeedPuzzling → App Information: the numeric **Apple ID** → `APP_STORE_APP_APPLE_ID` (without it production
   notifications are refused).
5. Monetization → Subscriptions → new subscription group **"Membership"** (display name in en, cs, de, es, fr, ja).
6. In the group, in this order (ranking: yearly level 1, monthly level 2):
   - `com.myspeedpuzzling.membership.yearly` - reference name "Yearly", duration 1 year;
   - `com.myspeedpuzzling.membership.monthly` - reference name "Monthly", duration 1 month.
7. Each subscription:
   - Availability: all countries/regions the app is available in.
   - Price: base **Germany €6.00 / €60.00**, then edit by hand: every euro storefront **€6.00 / €60.00**, United
     States **$6.00 / $60.00**, Czechia **150 / 1,500 CZK**, United Kingdom **£5.00 / £50.00**; the rest through
     "Prices per country" below, never equalized by Apple.
   - Localization (6 locales): display name + description (Claude drafts them).
   - Review information: screenshot of the paywall (Claude takes it on a simulator), note "Me tab → Membership" (the tab was "Profile" before F9, PR #599).
   - Multiseat purchases **off**. Family Sharing **off** (cannot be undone).
8. Subscriptions → Billing Grace Period: **on, 16 days, all renewals**.
9. Each subscription → Subscription Prices → Introductory Offers → **Free trial, 1 week**, all countries, new
   subscribers, no end date. (Who sees it is decided by our server; `STORE_BILLING_OFFER_TRIAL` stays `0` until the products exist
   and the sandbox spike below passed.)
10. App Information → **App Store Server Notifications**:
    - Production Server URL: `https://myspeedpuzzling.com/webhooks/app-store`, **Version 2**;
    - Sandbox Server URL: **also** `https://myspeedpuzzling.com/webhooks/app-store` - the apps (TestFlight, App
      Review) run against production and buy in the Apple sandbox there (`STORE_BILLING_ACCEPT_SANDBOX=1`). Point it at
      `https://sandbox.myspeedpuzzling.com/webhooks/app-store` only for a test round against the sandbox host.
    - V2 needs **no shared secret**: notifications are JWS signed by Apple and verified against the pinned Apple Root
      CA - G3 (`config/store-billing/AppleRootCA-G3.cer`). Do not generate an app-specific shared secret.
    - After deploying the keys: Claude sends a test notification (`AppStoreServerApi::requestTestNotification`) **for
      Production** (a sandbox one carries no app Apple ID, so only Production proves `APP_STORE_APP_APPLE_ID`) and
      checks it arrived (a `store_notification` row of type `TEST`, outcome `test` - it names no subscription, so it is not on the admin page).
    - **Done 2026-12-14, right after the release:** the Production test notification was accepted and arrived
      (`store_notification`: production, TEST). Sent before the app was live it answered 401.
11. Users and Access → Sandbox → Test Accounts: 3 sandbox Apple Accounts (purchase, billing failure, refund).
12. **Streamlined Purchasing**: turn it **off** once an approved binary contains the
    purchase-intent listener (StoreKit `PurchaseIntent`, `PurchaseIntentRouter.swift`, store-billing-bridge.md "Outside the
    page") - then every purchase starts in the signed-in app and carries our appAccountToken. Apple refuses the
    switch until such a binary is approved.
13. App Privacy: Purchases → Purchase History - linked to the user, not used for tracking.
14. Version 1.0 at submission: add the group and both subscriptions to the version; Notes for Review (where the
    paywall is, the demo account with an ended membership - `notes.txt`); the Terms of Use link (requires
    `LEGAL_TEXTS_V2=1`): on the paywall, and since 2026-12-07 on the last line of every App Store description (Apple
    3.1.2 wants it in the metadata; the License Agreement field keeps Apple's standard EULA).

### Google - Google Cloud + Play Console

1. Play Console → **trader status** declaration (due 1 Feb 2027).
2. Google Cloud: the existing Firebase project **`myspeedpuzzling-a161d`** (no project of its own); enable **Google
   Play Android Developer API** and **Cloud Pub/Sub**.
3. Pub/Sub → topic `play-rtdn`; grant `google-play-developer-notifications@system.gserviceaccount.com` the
   **Pub/Sub Publisher** role on the topic.
4. IAM → service accounts:
   - `play-api` → create a JSON key → Infisical `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` (the file's content);
   - `pubsub-push` (signs the push tokens, no key; the Pub/Sub service agent needs **Service Account Token Creator**
     on it) → its e-mail → `GOOGLE_PLAY_PUSH_SERVICE_ACCOUNT_EMAIL`.
5. Pub/Sub → subscription `play-rtdn-prod` on `play-rtdn`:
   - delivery **Push** to `https://myspeedpuzzling.com/webhooks/google-play`;
   - **Enable authentication** (OIDC): service account `pubsub-push`, audience
     `https://myspeedpuzzling.com/webhooks/google-play` → `GOOGLE_PLAY_PUSH_AUDIENCE` (the same string);
   - retry policy exponential 10 s - 600 s; expiration **never**; retention 7 days;
   - its full name `projects/myspeedpuzzling-a161d/subscriptions/play-rtdn-prod` → `GOOGLE_PLAY_PUBSUB_SUBSCRIPTION`
     (optional: then only this subscription is accepted).
   - Optional for testing: `play-rtdn-sandbox` pushing to the sandbox host with its own audience.
6. Play Console → Settings → **Payments profile** (when identity verification clears).
7. Play Console → Users and permissions → invite the `play-api` e-mail with the app permissions "View app information",
   "View app quality information", "View financial data, orders, and cancellation survey responses" and "Manage
   orders and subscriptions".
8. Monetize → Products → Subscriptions → **`membership`**:
   - base plan `monthly` (auto-renewing, 1 month) and `yearly` (1 year); prices entered **tax-inclusive per country**:
     every euro country €6.00 / €60.00, CZ 150 / 1,500 Kč, US $6.00 / $60.00, **UK and Gibraltar £5.00 / £50.00**; the
     rest converted from €6 / €60 without VAT;
   - grace period on (default), account hold default, pause **off**, resubscribe on;
   - on **each** base plan an offer (`monthly-trial`, `yearly-trial`): eligibility **Developer determined**, tag
     **`trial`**, one phase **free trial, 1 week**;
   - names and descriptions in 6 locales; **Activate** the base plans and the offers.
9. Monetize → Monetization setup → Real-time developer notifications: topic
   `projects/myspeedpuzzling-a161d/topics/play-rtdn`, content **subscriptions + voided purchases** → **Send test
   notification** (lands as a `store_notification` row with outcome `test`; it names no subscription).
10. Settings → **License testing**: Jan + every closed tester (otherwise their test purchases are real charges) - as
    e-mail lists.
11. Policy → App content → Data safety: Financial info → Purchase history (collected, linked, not shared).

### As configured (2026-12-02/03)

What is set up in the consoles - non-secret values only. Keys and passwords live in Infisical or Jan's private notes,
never here.

**Apple - App Store Connect**

- App Apple ID `6841723655`. In-App Purchase key id `H2HHJ23ZWS`, issuer `19c826f5-2897-4595-9858-ec91681754a2`
  (the `.p8` in Infisical).
- App price **free**. Availability **174 countries/regions**: China mainland excluded (its ICP filing needs a Chinese
  entity).
- Subscription group **"Membership"** (id `22655774`, display name in the 6 locales):
  - `com.myspeedpuzzling.membership.yearly` - Apple ID `6842197781`, level 1;
  - `com.myspeedpuzzling.membership.monthly` - Apple ID `6842199654`, level 2.
- Prices: base Germany €60 / €6; every euro storefront €60 / €6; US $60 / $6; Czechia 1,500 / 150 CZK; UK £50 / £5;
  the rest equalized by Apple.
- Each subscription: names and descriptions in the 6 locales, multiseat **off**, Family Sharing **off**, introductory
  offer **free 1 week** from 2026-12-02, no end date.
- Billing Grace Period **16 days**, all renewals, production + sandbox.
- App Store Server Notifications V2: Production **and** Sandbox URL `https://myspeedpuzzling.com/webhooks/app-store`
  (the apps run against production). The Production test notification passed on 2026-12-14 (it answered **401** before the app was live) -
  re-run Apple step 10 after the release.
- **Streamlined Purchasing is off** since 2026-12-14 (Apple step 12), with the approved 1.0.
- Three sandbox testers (storefronts CZ, DE, US); their details are in Jan's private notes.

**Google - Google Cloud (project `myspeedpuzzling-a161d`, the existing Firebase project)**

- Service accounts: `play-api@myspeedpuzzling-a161d.iam.gserviceaccount.com` (JSON key in Infisical as
  `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON`) and `pubsub-push@myspeedpuzzling-a161d.iam.gserviceaccount.com` (no key; the
  Pub/Sub service agent has Token Creator on it).
- Topic `projects/myspeedpuzzling-a161d/topics/play-rtdn`, Pub/Sub Publisher granted to
  `google-play-developer-notifications@system.gserviceaccount.com`.
- Push subscription `play-rtdn-prod` → `https://myspeedpuzzling.com/webhooks/google-play`, OIDC with audience equal to
  that URL, retry backoff 10-600 s, never expires.

**Google - Play Console**

- Real-time developer notifications **on** (subscriptions + voided purchases); the test notification arrived on
  production as a `store_notification` row with outcome `test`.
- `play-api` invited with the app permissions: view app information, view app quality information, view financial
  data, manage orders and subscriptions.
- License testing: only the e-mail list "MSP team" since 2026-12-17 ("MSP closed testers" would buy for free in the public app).
- Subscription **`membership`**: base plans `monthly` and `yearly`, offers `monthly-trial` and `yearly-trial`
  (developer determined, tag `trial`, 1 week), all active, 175 countries; pause **off**.
  - Prices entered tax-inclusive per country: the 23 euro countries €6 / €60, CZ 150 / 1,500 Kč, US $6 / $60, UK and
    Gibraltar £5 / £50; the rest converted from €6 / €60 without VAT.
  - Listing in the 6 locales: name, 4 benefits and a description.
- Merchant profile: public name **MySpeedPuzzling**, statement descriptor **SPEEDPUZZLING**.

### Prices per country

Jan, 2026-12-19: about **€6 / €60 everywhere**. Until then only EUR, USD (US), CZK and GBP were entered by hand and the
stores converted the rest: Apple took German VAT off (a year for €48 in Australia, €43 in Switzerland), Google then added
each country's own tax (€77 in Hungary). Now every currency has its amount in `tools/store-metadata/membership_prices.json`,
the same in both stores; Apple gets its nearest price point. The US keeps $6 / $60, the other dollar countries have $6.40 / $64.

- **Change or check:** GitHub Actions → **Store prices**, mode `dry-run`: every price now and after, with its distance from
  €60 at today's rate; `write` changes the live prices, the discounted memberships (`.d5` - `.d20`) with them. First with
  `only` one country. It refuses a price more than 8 % away: correct the amount in the JSON.
- **Check after a write:** mode `list` prints every live and planned price as the store holds it.
- **Subscribers keep their price.** Google does that by itself (never *end the legacy price cohort*), Apple by
  `preserveCurrentPrice`. Apple gives a *lower* price to its subscribers too, at their next renewal.
- Apple starts a new price on a day (`start`, default in 2 days), Google at once.
- `play-ci` needs the store presence permission for a `write` (in-app-discounts.md), off again afterwards.
- The run never leaves a discounted membership above its price: Google gets the cheaper discounts first, then the standard
  membership, then the dearer discounts; a repeated Apple run joins the start day of the first one.
- Apple keeps one planned price per country. To correct an amount before its day, delete the planned price in App Store
  Connect first; the run lists them and writes nothing.
- A new country or a currency the JSON does not have stops the run: add it. Look at the dry run about twice a year.

### Then, per store, before it sells

- Products loaded on the sandbox host with the switch on there, one sandbox / license-tester purchase attached and
  visible on `/admin/store-subscriptions` → then `STORE_BILLING_ENABLED_IOS=1` / `STORE_BILLING_ENABLED_ANDROID=1` on
  production. Until then the apps show the members' status page as before.

### Then, before the trial is switched on

- **Apple sandbox spike (H §13.3)** on a real device with iOS 17/18: a purchase signed with
  `allowIntroductoryOffer: false` is charged without the trial, one with `true` gets it. Only then
  `STORE_BILLING_OFFER_TRIAL=1`. If `false` is ignored on iOS 17-18, keep the trial Android-only (Claude switches the
  iOS paywall's trial line off).

## 2. Production configuration

| Env var | Value | Note |
|---|---|---|
| `APP_STORE_BUNDLE_ID` | `com.myspeedpuzzling.app` | default in `.env` |
| `APP_STORE_APP_APPLE_ID` | `6841723655` | Apple step 4 |
| `APP_STORE_SERVER_API_KEY_ID`, `..._ISSUER_ID`, `..._PRIVATE_KEY` | In-App Purchase key `H2HHJ23ZWS`, issuer `19c826f5-2897-4595-9858-ec91681754a2` | Apple step 3, Infisical, never print the private key |
| `GOOGLE_PLAY_PACKAGE_NAME` | `com.myspeedpuzzling.app` | default in `.env` |
| `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` | `play-api` JSON key content | Google step 4, Infisical, never print |
| `GOOGLE_PLAY_PUSH_AUDIENCE` | `https://myspeedpuzzling.com/webhooks/google-play` | must equal the subscription's audience |
| `GOOGLE_PLAY_PUSH_SERVICE_ACCOUNT_EMAIL` | `pubsub-push@myspeedpuzzling-a161d.iam.gserviceaccount.com` | |
| `GOOGLE_PLAY_PUBSUB_SUBSCRIPTION` | `projects/myspeedpuzzling-a161d/subscriptions/play-rtdn-prod` | optional |
| `STORE_BILLING_ENABLED_IOS` | `0` → `1` after the App Store products exist and a sandbox purchase passed | off = no paywall in the iOS app, purchase endpoints 404 (feature_flags.md); sells only with `LEGAL_TEXTS_V2=1` |
| `STORE_BILLING_ENABLED_ANDROID` | `0` → `1` after the Play products exist and a license-tester purchase passed | the same for Android |
| `STORE_BILLING_DISCOUNTS_IOS` / `_ANDROID` | empty → `5,10,15,20` once those products can be bought | [in-app-discounts.md](in-app-discounts.md) "Adding a level" |
| `STORE_BILLING_DISCOUNTS_PREVIEW_PLAYERS` | empty; player ids during App Review and test purchases | sees every discount before the lists above, only with a voucher |
| `STORE_BILLING_ACCEPT_SANDBOX` | `1` | App Review and TestFlight buy in the sandbox; `0` refuses (refuse-only) |
| `STORE_BILLING_OFFER_TRIAL` | `0` → `1` after the spike | `docs/features/feature_flags.md` |
| `LEGAL_TEXTS_V2` | `1` before any selling build reaches review | the paywall links the Terms; the store section is in the draft |

The sandbox host uses the same variable names. Apple's Sandbox Server URL points at production (Apple step 10), so the
sandbox host gets App Store notifications only while it is switched there for a test round; Google: its own Pub/Sub
subscription (optional `play-rtdn-sandbox`).

**Edge (lily, done in the D114 rollout):** production's Traefik router `myspeedpuzzling-store-webhooks` serves
`PathPrefix(/webhooks/)` without the bot-blocker (CrowdSec bans and a rate limit only, no body-buffer middleware - the
controllers read only the raw body and the `Authorization` header, nothing the middleware added). The sandbox host's
`SandboxGate` lets both webhook paths through (they come without the gate's cookie).

**Cron (lily, in place since the D114 rollout):** `myspeedpuzzling:store:reconcile` runs hourly at minute `:46` from
`cron.d/myspeedpuzzling` on lily.srv. The row is inert until somebody runs
`touch /var/lib/myspeedpuzzling/store-reconcile.on` on lily **after the billing deploy**; `rm` that file stops it again.
The command never fails the run on a store outage; it sums failures into one Sentry warning. **Both stores since 2026-12-14** (the App
Store release); before it ran with `--store=google_play` only, because Apple's production API refuses the key until the app is
live.

**One store only: `--store=google_play`** (repeatable, `google_play` / `app_store`; without it every store). The run then
reads, warns about and marks warned only that store's rows, and asks Apple's notification history only when `app_store`
is included - so one store can be reconciled while the other is paused. Google needs it from the first Android
sale: a failed acknowledge (a Sentry warning "Google Play acknowledge / revoke failed for now") is retried only by the
next sync of the row, Google refunds an unacknowledged purchase after 3 days, and the 48 h warnings come only from this
command. While the App Store is paused, the cron row runs
`bin/console myspeedpuzzling:store:reconcile --store=google_play` (and the `.on` marker exists); after the App Store
release drop the option. An unknown store fails the run (exit 2), so a typo never falls back to every store.

**Migrations on deploy:** `Version20261202014003` (the ledger), `Version20261202092117` (`oauth_identity.apple_refresh_token`)
and `Version20261202131104` (ledger owner history, warn-once, longer store keys, the notification index).

## 3. Where to look

- `/admin/store-subscriptions` (admin menu "Store subscriptions"), real purchases only:
  - **Tiles**, each split by App Store / Google Play: **Paying** (paid period running; "N won't renew" = auto-renew
    off), **Free trial** (access, not paid yet), **Payment trouble** (pending, failed with or without grace, paused),
    **Ended** (expired, refunded, replaced), **Needs a look** (a conflict, Family Sharing, or a Google purchase with
    access not acknowledged - the same condition as its filter).
  - **Rows**: store icon, player, plan, one status with the one date that matters for it ("Renews on", "First payment
    on", "Access until", "No access since", "Ended on", "Refunded on") and the flags. The legend at the bottom explains
    every status and flag. The status comes from `StoreSubscriptionAdminStatus` (state + auto-renew + free trial).
  - **Test purchases (N)**: environment `sandbox` (App Review, TestFlight, license testers) or **marked as a test by
    hand** (`store_subscription.marked_as_test_at`: a real card used for a test, which the store calls production), yellow
    **TEST** badge (a hand icon = marked by hand), never in the real counts (a warning about a paid subscription without
    a player may point to one). The mark is display only: access, membership, reconcile and acknowledgement ignore it.
  - **A row's page**: who, store, plan, access now (and why not), whether it drives the membership, flags with what to
    do, **Re-sync now** (reads the store's API again through the same path as a notification), **Mark as test
    purchase** / **Not a test** (`MarkStoreSubscriptionAsTest`), Assign / move to a player, the store's notifications in plain words, then all stored fields and the last raw store answer, folded.
- Sentry warnings (H §12.8): two paid sources (Stripe + store), Google purchase unacknowledged after 48 h (Google
  refunds after 3 days), a Google acknowledge / revoke that failed for now (the next sync retries it - check that the
  reconcile runs for Google Play), a paid subscription without a player after 48 h, pending after 48 h, the store API
  failing after retries, Family Sharing / one-time charges / consent revoked.

## 4. Runbook

| Case | What to do |
|---|---|
| "I paid in the app but I am not a member" | Find the player's rows on `/admin/store-subscriptions` (newest first, with the player's name). No row: ask them to open Membership in the app and tap **Restore purchases** (attaches what the store account owns). A row with `other_account`: the subscription belongs to another MSP account of theirs - tell them which (it was bought while signed in there). A row in `pending`: the store has not charged yet (Ask to Buy, bank). Otherwise **Re-sync now**. |
| Paid twice (Stripe + store) | The row shows `stripe_alive`. Google: refunded and revoked automatically. Apple: we cannot refund - they request it at reportaproblem.apple.com; or they cancel the Stripe subscription on the web and the store one takes over at once. |
| Paid in both stores | `other_store_alive`: the second one is recorded, never gives access; Google's unacknowledged purchase is refunded by Google after 3 days; Apple: reportaproblem.apple.com. |
| Refund | The store tells us (Apple REFUND, Google voided purchase) → access ends at the refund time. A refund Apple **reversed** (REFUND_REVERSED) gives the membership back (Jan 2026-12-02). |
| Deleted account, Apple still bills | We cannot stop Apple's billing. The ledger row stays without a player; the person cancels in their Apple ID → Subscriptions, and asks Apple for a refund. A new account cannot claim the old row (`other_account`) - moving it is a manual admin case. |
| Refuse sandbox purchases | `STORE_BILLING_ACCEPT_SANDBOX=0` + deploy: sandbox rows stop giving access at their next sync; new ones are recorded, never projected. |
| Webhooks not arriving | Apple: the reconcile catches up from Apple's notification history (48 h window by default; `--history-hours=720` once for a long outage). Google: Pub/Sub redelivers for 7 days; the reconcile re-reads every row near its expiry. Check the edge first (bot-blocker / CrowdSec). |
| Store subscriber in billing retry wants to pay on the web | The web checkout is refused while the store still retries (up to 60 days on Apple). The way out: cancel in the store, then subscribe on the web (Stripe takes over once the store row ended). |
| Paid in the app with a second MySpeedPuzzling account on the same Apple Account | Handled by itself since review B1: a resubscribe carrying another living player's account token moves the ledger row to that player (`owner_history` on the detail page), the previous owner's access from it ends. A paid row of a deleted account with an unknown token raises a warning - use **Assign to player** on the row's page. |
| "A genuine App Store notification failed our app check" (Sentry warning) | `APP_STORE_BUNDLE_ID` / `APP_STORE_APP_APPLE_ID` do not match the app - every production notification is refused until fixed. |
| The reconcile warns "could not be read again" | A store API outage or wrong credentials. Nothing changed for those rows; the next run retries. Persisting for a day: check the keys in Infisical. |
