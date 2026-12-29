# Revenue

The admin section **Revenue** (`/admin/revenue` + tabs: Store subscriptions, Vouchers, Referrals, Free trial & modals)
shows the whole revenue model in one place: web subscriptions (Stripe), iPhone and Android subscriptions (App Store,
Google Play) and one-off gift vouchers. Built 2026-12-19 (Jan's request: "how many per day, which day and which type,
MRR and the month's revenue, like Stripe's dashboard").

Decisions (Jan, 2026-12-19): amounts in **CZK**; Stripe's own conversion for the web, the Czech National Bank's rate for
the stores; store money = **the price the player paid**, the store's cut shown as a second line; days are **Prague days**;
everything about revenue lives under the new section.

## Dashboard

- **Period cards** (`?period=` today (default) / yesterday / this month / last month / last 30 days / this year / all
  time): New subscriptions (how many began with a free trial), Revenue (after fees, vouchers), Payments (money back),
  Ended. Each card shows the total and Web · iOS · Android.
- **Right now**: MRR (+ ARR), Active subscribers (+ the ones paid up that won't renew), Free trials, Payment trouble.
  MRR and active subscribers follow Stripe's own dashboard: paying (active or past due) and renewing - Stripe showed
  1,068 when 1,095 were active, 28 of them cancelling, 1 past due. A yearly price counts as 1/12 per month.
- **A month by day** (`?month=YYYY-MM`, ‹ › to browse, never past this month): new subscriptions per day stacked by
  platform; revenue per day stacked by platform + gift vouchers.
- **Over 24 months**, one measure per chart (no second axis): MRR, paying subscribers, new vs ended, revenue.
  A past month's MRR uses today's prices and rates (the record keeps no price history).
- **The list** right under the period cards, two tabs: **New subscriptions** (open first, Jan 2026-12-19: more
  interesting than payments) - everything that started in the period, the stores' free trials included, with the plan,
  how it stands now (free trial until …, paying, won't renew, trouble, ended) and the price, the same rows the card
  counts, the newest 100; **Payments** - the newest 30. Both show when and where the player signed up, like the store
  subscriptions list (`admin/_registered_from.html.twig`): "joined June 2025 · web", with the day in the running month - how
  long somebody was here before they paid is the useful part. The device is `player.registered_from` (iOS app, Android app,
  web on iPhone / Android / a computer; set once by the sign-up). It is empty for accounts older than the sign-in log; the
  apps are public since 14 December 2026, so an account from before says "web" and only a later one "unknown" (Jan read
  "signed up: unknown" as a bug, 2026-12-29). The website's own free trial (`membership.trial_*`) is no subscription and is not here (Free trial tab).
- Platform colours (checked for colour-blind separation in this stack order): vouchers `#d6589a`, web `#e8912a`,
  iOS `#4e54c8`, Android `#3aa76d`. The web's sign beside a number is darker, in the orange of words (`.text-warning`).
- Amounts are written like every price and number (`|price_in`, `|plain_number`), shortened from 10000 in the help lines and the
  platforms line (12.4k, 1.2M).

## Where the numbers come from - the page never calls Stripe

- `revenue_payment` - the ledger, one row per money movement: `external_id` unique (Stripe balance transaction id,
  `apple:<transactionId>`, `google:<orderId>`, `…:refund`), `kind` new / renewal / change / voucher / other / refund /
  dispute, `amount` + `currency` as paid, `amount_czk` + `fee_czk` in haléře, player, subscription.
- `stripe_subscription_record` - Stripe's subscriptions mirrored (status, price after discount, interval, trial,
  cancelling, ended).
- `store_subscription` - the store ledger that already exists (production rows, not marked as test, not a replaced
  Google token).
- `exchange_rate` - the Czech National Bank's fixings we kept.

`SyncRevenue` writes them (`HandledOutsideTransaction`: it reads Stripe and the bank, then writes through
`RecordStripeSubscriptions`, `RecordRevenuePayments`, `RecordExchangeRates` - only these short writes are
`SerializedByLock`. The sync itself never is: it can run for minutes. On 2026-12-19 it was, and Stripe's webhook
requests waited for the first backfill; since then queueing a message never takes its lock, LockUntilCommittedMiddleware):
- cron `myspeedpuzzling:revenue:sync` every 10 minutes (lily.srv), `--full` = read all of Stripe's history (the backfill);
- every Stripe webhook about a subscription, invoice, charge or checkout queues it for that subscription;
- every store subscription sync queues it.
A re-run changes nothing (upsert by `external_id`). The page caches its numbers under `GetRevenueDashboard::version()`
(newest write of every table), so a new payment shows at the next load and the page is never stale.

### Web (Stripe)
Balance transactions (`expand data.source`) give Stripe's CZK amount, fee and net. The invoice of the payment intent
says new (`subscription_create`), renewal (`subscription_cycle`) or change. A charge without an invoice whose payment
intent is a `voucher_purchase` is a gift voucher. Refunds and disputes are negative rows that take the subscription
of their charge. Stripe's own charges billed apart from a payment (`stripe_fee`: Billing usage fee, post-payment
invoices - about CZK 1,050 in November 2026) are `fee` rows: no money in, only `fee_czk`, never in the payments list.
Payouts and transfers are skipped.

Checked read-only against production Stripe before the merge (2026-12-19): 1,095 active, 28 cancelling, 1 past due =
1,068 active subscribers like Stripe's dashboard; MRR ≈ CZK 134.7k at a rough euro rate (Stripe: CZK 132.9k);
November 67 new, 518 renewals, 6 changes; December's 10 "other" charges = the 10 gift voucher purchases. No
subscription carries a coupon - the promo plans are prices of their own.

### iOS / Android
The latest paid transaction in `store_subscription.last_snapshot` (Apple `transaction.price` in thousandths, Google
`recurringPrice` units + nanos; a free trial is no payment). Google's payment day = expiry minus one period. The first
payment of a subscription is new, later ones renewal. A revoked one gets a `:refund` row. The store's cut is estimated
at 15 % (Small Business Program; subscriptions after a year are 15 % anyway).

### Exchange rates - the bank is often down
`CnbExchangeRates` reads `daily.txt?date=` (timeout 5 s). A conversion takes, in this order: a kept fixing at most
4 days old → the bank's fixing of that day (kept) → the newest kept fixing of any age → `FallbackExchangeRates`
(rounded constants, December 2026). The fixing holds only some 30 currencies; any other (Chilean pesos) is read from the
bank's monthly list of other currencies (`otherCurrenciesOn()`, the list of the month before the payment; kept, so asked
once a month). The bank being down is an info log, never an error; the dashboard reads only kept
rates with the fixed ones under them, so it never waits for the bank. Tests: `CnbHttpMock` (fixed file or down),
`FakeStripeRevenueReader` - no test leaves the process.

## After deploy
- cron in lily.srv `apps/myspeedpuzzling/cron.d`: `*/10 * * * * myspeedpuzzling:revenue:sync`;
- once: `myspeedpuzzling:revenue:sync --full` (all Stripe history), then compare with Stripe's dashboard (MRR, active
  subscribers).
