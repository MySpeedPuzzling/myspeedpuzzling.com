# Revenue

The admin section **Revenue** (`/admin/revenue` + tabs: Store subscriptions, Vouchers, Referrals, Free trial & modals)
shows the whole revenue model in one place: web subscriptions (Stripe), iPhone and Android subscriptions (App Store,
Google Play) and one-off gift vouchers. Built 2026-12-19 (Jan's request: "how many per day, which day and which type,
MRR and the month's revenue, like Stripe's dashboard").

Decisions (Jan, 2026-12-19): amounts in **CZK**; Stripe's own conversion for the web, the Czech National Bank's rate for
the stores; days are **Prague days**; everything about revenue lives under the new section.

Decisions (Jan, 2026-12-29): **every amount is net**, "always calculate with what reaches our account"; what players paid may
stand small beside it, never as the main number. **Somebody who cancelled but is paid up counts in the MRR until it really
ends**, "of it X won't renew" stands under the number.

## Dashboard

- **MRR now** (net), by platform; its change since the month began in amount and percent, made of "N started paying" and "N ended"
  (and "free months" when it is not 0); last month's change by the same day and hour; "of it N won't renew" with the amount.
- **The revenue of a span** (`?period=` today (default) / yesterday / this month / last month / last 30 days / this year / all
  time), by platform and by its parts: New ("of it N came back"), Renewals ("of it N plan changes"), One time (gift vouchers),
  Money back, Stripe's own invoices. "Players paid CZK …" is the one amount before tax and fees.
- **Four small cards**: New subscriptions (paid at once / free trials) and Ended in the span; Paying now (won't renew, payment
  trouble, free months) and Free trials now.
- **Month by month**, 24 months, the older ones folded: the MRR at the month's end and its change, the revenue and its parts as a
  bar and in numbers. ARR (MRR × 12) stands in its head.
- **A month by day** (`?month=YYYY-MM`, ‹ › to browse, never past this month): new subscriptions per day stacked by
  platform; revenue per day stacked by platform + gift vouchers.
- **Over 24 months**, one measure per chart (no second axis): MRR, paying subscribers, new vs ended, revenue by its parts.
- **The list** under the months, two tabs: **New subscriptions** (open first, Jan 2026-12-19: more
  interesting than payments) - everything that started in the period, the stores' free trials included, with the plan,
  how it stands now (free trial until …, paying, free months, won't renew, trouble, ended) and what one period of it brings, the
  same rows the card counts, the newest 100; **Payments** - the newest 30. Both show when and where the player signed up, like the store
  subscriptions list (`admin/_registered_from.html.twig`): "joined June 2025 · web", with the day in the running month - how
  long somebody was here before they paid is the useful part. The device is `player.registered_from` (iOS app, Android app,
  web on iPhone / Android / a computer; set once by the sign-up). It is empty for accounts older than the sign-in log; the
  apps are public since 14 December 2026, so an account from before says "web" and only a later one "unknown" (Jan read
  "signed up: unknown" as a bug, 2026-12-29). The website's own free trial (`membership.trial_*`) is no subscription and is not here (Free trial tab).
- Platform colours of the charts (checked for colour-blind separation in this stack order): vouchers `#d6589a`, web `#e8912a`,
  iOS `#4e54c8`, Android `#3aa76d`; the signs beside numbers are grey. The parts of the revenue have the charts' colours by
  name: New `--chart-other`, Renewals `--chart-ink`, One time `--chart-rest`.
- Amounts are whole crowns, written in full like every price and number (`|price_in`, `|plain_number`).

## The rules

All of them live in `GetRevenueDashboard`; `GetRevenueDashboardTest` has a case for each.

### Net
Net = `amount_czk` − `tax_czk` − `fee_czk`, for every row of the ledger; money given back gives its tax and fee back too.
- **Web:** Stripe's own CZK and its fee. We charge no VAT on the web today, so the tax is 0. It is read from each invoice
  (`total` against `total_excluding_tax`): once Stripe adds VAT to the invoices, the net follows. If our web prices come to hold
  VAT that no invoice names, `StripeApiRevenueReader::taxShare()` has to learn it, or the net is too high without a word.
- **App Store and Google Play: an estimate.** A payment says neither its tax nor the store's share. `StoreVat` takes the
  country's standard rate out of the price (none in the US and Canada, where the tax comes on top; none for a country without a
  known rate, with an info log), then `StoreShare` takes the store's percent of the rest. `StoreShare::PERCENT` is **the one
  setting**, with the day each percent counts from. It says 15 % for Apple because we suppose that we are in its Small Business
  Program; Jan is not sure of it (2026-12-29). To correct it: change the constant, then run
  `myspeedpuzzling:revenue:sync --full` once - it works out every kept store payment again (`EstimateStoreShares`).
- Google's API document says that its price "does not include taxes"; the prices it sends are the whole prices of the store's
  page, so it is treated like Apple's. Google's order API (`orders.batchget`) names the exact tax and our share: the next step.
- Referral payouts are not taken off.

### Who pays
From the first payment until it is over. Web: `active`, `past_due`; stores: `active`, `grace`, `billing_retry`. In the
last ones the store still tries to charge, so they count and are named "with payment trouble". A free trial, `unpaid`, `paused`,
`pending` do not pay and are in no card. One that does not pay and has no end is over when its last paid period was.

**Free months of a voucher** begin when the paid period is over (Stripe calls it a trial from the claim on). Until then the
player counts; during them they do not and are named in "Paying now"; afterwards they do again. That is neither an end nor a
new start. The months come from the voucher (`free_period_starts_at` / `_ends_at`, kept since 2026-09-17), for older ones
from Stripe's trial end after a payment.

### New, renewal, came back
**New = the first payment of a subscription, by the order of payments**, whatever the ledger's `kind` says: after a free trial
Stripe calls the first payment a renewal. Came back = new, and the player had paid for an earlier subscription.
- A Google plan change makes a new token that names the old one (`linked_store_key`): one subscription, its payment is a
  renewal and a plan change.
- Apple keeps one row for a subscription that ended and began again. A payment later than the period + 60 days (Apple tries that
  long to charge) starts a new one, the old one ended with its paid period.
- **Not yet seen in real data** (2026-12-29): a Google plan change, and a second payment of a store subscription at all. Both
  rules rest on the stores' documents and made-up cases; look at the first real ones.

### The MRR
A subscription's price of a month (a yearly one a twelfth) × the net share of its last payment. Web: today's price after its
discount, at the newest rate; stores: the price of the last payment. **No old prices are kept**: past months take today's prices
and rates, so a change of a price or a rate is no part of the change, and the page says so at its foot.

Change = started − ended ± free months, exactly: the card, the months and the chart ask one condition (`paying()`), and
`WholeCrowns` gives the crown that rounding loses to the largest part.

Stripe's own dashboard shows less: it leaves out who won't renew, and it knows nothing of fees.

## Where the numbers come from - the page never calls Stripe

- `revenue_payment` - the ledger, one row per money movement: `external_id` unique (Stripe balance transaction id,
  `apple:<transactionId>`, `google:<orderId>`, `…:refund`), `kind` new / renewal / change / voucher / other / refund /
  dispute, `amount` + `currency` as paid, `amount_czk`, `tax_czk`, `fee_czk` in haléře, `country` (stores), player, subscription.
- `stripe_subscription_record` - Stripe's subscriptions mirrored (status, price after discount, interval, trial,
  cancelling, ended).
- `store_subscription` - the store ledger that already exists (production rows, not marked as test).
- `exchange_rate` - the Czech National Bank's fixings we kept.

`SyncRevenue` writes them (`HandledOutsideTransaction`: it reads Stripe and the bank, then writes through
`RecordStripeSubscriptions`, `RecordRevenuePayments`, `RecordExchangeRates` - only these short writes are
`SerializedByLock`. The sync itself never is: it can run for minutes. On 2026-12-19 it was, and Stripe's webhook
requests waited for the first backfill; since then queueing a message never takes its lock, LockUntilCommittedMiddleware):
- cron `myspeedpuzzling:revenue:sync` every 10 minutes (lily.srv), `--full` = read all of Stripe's history (the backfill);
- every Stripe webhook about a subscription, invoice, charge or checkout queues it for that subscription;
- every store subscription sync queues it.
A re-run changes nothing (upsert by `external_id`).

**One answer** (`RevenueNumbers`, 2026-12-29): the page keeps its numbers until the ledger changes, so a new payment shows
at the next load.
- What does not depend on the chosen period (the MRR card, "Month by month") is counted once, at one moment, for all
  periods; the period's own numbers take the same moment. Kept per period it told two amounts for "Last month by the 29th":
  each was asked at its own minute, and last month a subscription had ended between the two.
- `GetRevenueDashboard::version()` is made of the rows themselves. Their times have whole seconds: of two batches of a sync
  written in one second only the first was noticed, and the page stayed half old until the next sync.
- The version is asked again after counting: written meanwhile = counted again (three times at most), so no page is half
  from before a write.

First load after a change: about 1 s with 14,000 made-up payments of 2,500 subscriptions (0.4 s before the rules above).

### Web (Stripe)
Balance transactions (`expand data.source`) give Stripe's CZK amount, fee and net. The invoice of the payment intent
says new (`subscription_create`), renewal (`subscription_cycle`) or change. A charge without an invoice whose payment
intent is a `voucher_purchase` is a gift voucher. Refunds and disputes are negative rows that take the subscription
of their charge and its share of the tax. Stripe's own charges billed apart from a payment (`stripe_fee`: Billing usage fee, post-payment
invoices) are `fee` rows: no money in, only `fee_czk`, a part of the revenue of its own, never in the MRR or the payments list.
Payouts and transfers are skipped.

Checked read-only against Stripe's dashboard before the merge (2026-12-19). No subscription carried a coupon - the promo plans
are prices of their own.

### iOS / Android
The latest paid transaction in `store_subscription.last_snapshot` (Apple `transaction.price` in thousandths, Google
`recurringPrice` units + nanos; a free trial is no payment). Google's payment day = expiry minus one period. The first
payment of a subscription is new, later ones renewal. A revoked one gets a `:refund` row. The country comes from Apple's
`transaction.storefront` or Google's `regionCode`; tax and share: "Net" above.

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
- once: `myspeedpuzzling:revenue:sync --full` (all Stripe history), then compare with Stripe's dashboard.
- the release of 2026-12-29 (net) needs nothing by hand: the short sync works out the newest payment of every store subscription
  again, and no store subscription had a second one yet (if one has by the deploy, run `--full` once). `--full` is for a later correction
  of a tax rate or a share.
