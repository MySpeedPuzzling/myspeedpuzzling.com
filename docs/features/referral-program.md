# Referral Program

## Overview

Members can earn 10% of subscription revenue from people they refer. No discounts for end users — everyone pays the same price. The affiliate earns for as long as the referred subscriber stays active.

## Business Rules

- **Members only** — only players with active membership can join the referral program
- **Self-service** — one-click join from `/referral-program`, no admin approval needed
- **Referral code = player code** — no separate code, if player changes their code the referral link changes too (info alert warns about this)
- **No discounts** — referral program works alongside existing voucher system, if user has a discount the payout is 10% of the discounted price
- **10% payout** — calculated per payment, stored per currency (CZK, EUR, USD shown separately)
- **Manual payouts** — admin marks payouts as paid manually (no automated transfers)
- **One referral per subscriber** — a subscriber can only credit one affiliate
- **Self-referral blocked** — players cannot refer themselves
- **Last-touch wins** — a newer `?ref=` link replaces an older one; a typed code beats links
- **Remembered for 30 days** — on the player's account and in the `referral_ref` cookie (httpOnly, SameSite=lax)
- **Everywhere** — web, iOS and Android: links count across devices and store payments pay too
- **Admin can suspend** — button on `/admin/referrals/{playerId}` disables a player's referral without removing their data (via `SuspendFromReferralProgram` / `UnsuspendFromReferralProgram` messages)

## Remembered on the account

Since 2026-12-22 (Jan: "should be connected all together") who sent a player is kept with their **account**
(`PendingReferral`, one row per player), so a link opened on the web counts in the iOS and Android apps, on every other
device, and the other way round.

- **Referral link** (`?ref=CODE`, any URL): the cookie `referral_ref` = `CODE|<time of the click>` for 30 days. Signed in, the
  account remembers it at once; a guest's cookie is copied at sign-in or registration (`ReferralOnLoginSubscriber`, every
  way in) and once more on the membership page and at the checkout (`ReferralCookieToAccount`, safe to repeat). On the web a
  redirect strips `?ref=` and a flash says whose link it was; the apps remember it **silently** (cookie on the page's own
  answer, no redirect, no message).
- **Referral code input** (`ReferralCodeInput` on the membership page): saved on the account when it is applied. The
  player's own code is refused.
- **Which one holds:** a typed code beats links for its 30 days; among links the newest click wins, whichever device brings it
  first; what the player removed stays removed until they open a link again (the row stays, without an affiliate). A cookie
  from before 2026-12-22 has no time and only fills an empty account. Whoever is somebody's supporter already is left alone.
- **The gap that stays:** a guest who opens the link on the web, never signs in there and then installs the app - nothing
  connects the two; they type the code.

## Attribution

Becoming a member turns what the account remembers into a `Referral` (`AttributeReferral`; one affiliate per subscriber):

- **Web:** the checkout success page, then `CreateAffiliatePayout` for the first payment; renewals from the Stripe webhook
  (`invoice.payment_succeeded`). Both are idempotent via the unique `stripe_invoice_id`. The cookie is cleared.
- **Stores:** the store sync that sees the membership start (`StoreRecordResult::$membershipStarted`: free trial included, or
  a start again after a lapse) - never a renewal or a plan change, so a member who opens a link credits nobody, as on the
  web. Production purchases only.

## Store payments

App Store and Google Play payments pay the affiliate the same **10 % of the price the player paid** (Jan 2026-12-22) - the
store's cut and taxes are ours. They come from the revenue ledger ([revenue.md](revenue.md)): after every sync of it
`GetStoreReferralPayoutWork` finds the payments without a share and `BookStoreReferralPayout` books each once, keyed on the
payment's `external_id` (`apple:…` / `google:…`) in `affiliate_payout.stripe_invoice_id`.

- Only payments that reached the ledger once the player was a supporter, and at most 3 days ago: nothing from before the
  referral is ever booked, and from before this was built only those three days. A free trial is no payment.
- **Currency:** CZK, EUR and USD stay as paid; every other currency is converted to EUR through the ledger's CZK amount
  (`StorePayoutAmount`), so payouts by hand stay in three currencies.
- **Refund:** a share still pending is deleted (`TakeBackStoreReferralPayout`); one already paid out stays and a warning goes
  to Sentry - a person decides.

**Gift vouchers** (since 2026-12-10) pay the same 10%: the gift success page attributes the referral the same way, the payout is booked on the gift's Stripe invoice by `GiftVoucherReferralPayout`, and a full refund takes back a pending one - [gift-vouchers.md](gift-vouchers.md) "Referral share".

## Link clicks

The affiliate sees how many people opened their link: `/referral-program` shows a "Link clicks" card with the
all-time total and a bar per day of the last 30 days. Tapping a bar (or `?day=YYYY-MM-DD`) shows that day by the hour,
with previous/next day buttons, so the affiliate can tell when a post or a share worked. Days and hours are in the
affiliate's own time zone (`player.timezone`, UTC while unknown).

**How a click is counted** - no access log, `ReferralCookieSubscriber` already sees every `?ref=` visit: a click counts
at the moment the `referral_ref` cookie gets the affiliate's code (Jan, 2026-12-09), i.e. when all of these hold:
- the code belongs to a player in the program (not suspended), the request is a GET (web or apps),
- the device's `referral_ref` cookie does not already hold this code - opening the link again on the same device, the
  next day too, adds nothing,
- the User-Agent is not a crawler or link-preview fetcher (`Value\LinkPreviewBot`: chat apps fetch the link for the
  preview card without cookies, so every share would count), and not empty,
- the visitor is not the affiliate themself (signed in).

Known quirks of reusing the attribution cookie, accepted on purpose: A → B → A counts A twice (B's link overwrote the
cookie); the cookie is cleared at checkout success and expires after 30 days, after which the device counts again.
Clicks are informational and pay nothing, so a script looping requests with a browser User-Agent could inflate them -
no rate limiting.

Write path: the subscriber dispatches `RecordReferralClick` → `RecordReferralClickHandler` persists a `ReferralClick`
(affiliate + `clickedAt` in UTC; no IP, no User-Agent). A failure is logged (warning) and never breaks the redirect.
Read side: `Query\GetReferralClicks` (`totalCount`, `perDay` zero-filled, `perHour` 0-23), chart built in
`AffiliateDashboardController`, bar clicks via `referral_clicks_chart_controller.js` (eager - it sets `onClick` in
`chartjs:pre-connect`).

## Data Model

No separate affiliate entity — referral program state lives on `Player`:

- `player.referral_program_joined_at` — null = not enrolled, non-null = active
- `player.referral_program_suspended` — admin toggle

Entities:
- **`PendingReferral`** — who a player's account remembers until they become a member (see above)
- **`Referral`** — links subscriber (`Player`) to affiliate (`Player`), with `ReferralSource` (link/code/manual) and timestamps
- **`ReferralClick`** — one counted link click: affiliate (`Player`, cascade delete) + `clicked_at` (see "Link clicks")
- **`AffiliatePayout`** — per-payment record with `stripe_invoice_id` (unique; a store payment's `external_id` for the apps), amounts in cents, currency, `PayoutStatus` (pending/paid)

## Key Files

| Area | Files |
|------|-------|
| Entities | `Entity/Player.php` (referral fields), `Entity/Referral.php`, `Entity/AffiliatePayout.php` |
| Cookie & attribution | `Entity/PendingReferral.php`, `Value/ReferralCookie.php`, `EventSubscriber/ReferralCookieSubscriber.php`, `EventSubscriber/ReferralOnLoginSubscriber.php`, `MessageHandler/RememberReferralHandler.php`, `MessageHandler/AttributeReferralHandler.php` |
| Payout | `MessageHandler/BookStoreReferralPayoutHandler.php`, `Query/Revenue/GetStoreReferralPayoutWork.php`, `MessageHandler/CreateAffiliatePayoutHandler.php`, `Services/StripeWebhookHandler.php` |
| Join | `MessageHandler/JoinReferralProgramHandler.php` |
| Dashboard | `Controller/AffiliateDashboardController.php`, `templates/affiliate_dashboard.html.twig` |
| Link clicks | `Entity/ReferralClick.php`, `Message/RecordReferralClick.php`, `MessageHandler/RecordReferralClickHandler.php`, `Value/LinkPreviewBot.php`, `Query/GetReferralClicks.php`, `assets/controllers/referral_clicks_chart_controller.js` |
| Code input | `Component/ReferralCodeInput.php`, `templates/components/ReferralCodeInput.html.twig` |
| Profile supporters | `Controller/PlayerProfileController.php`, `Query/GetAffiliateSupporters.php` |
| Admin | `Controller/Admin/ReferralsOverviewController.php`, `Controller/Admin/ReferralDetailController.php`, `Controller/Admin/SuspendAffiliateController.php`, `Controller/Admin/UnsuspendAffiliateController.php`, `Query/GetAdminReferralsOverview.php`, `Query/GetAdminReferralDetail.php`, `templates/admin/referrals.html.twig`, `templates/admin/referral_detail.html.twig` |
| Stripe metadata | `MessageHandler/CreatePlayerStripeCustomerHandler.php` (`referral_player_id`) |

## UI Locations

- **User dropdown menu** — "Referral Program" link with NEW badge
- **Player profile dropdown** — same link (own profile only)
- **Player profile page** — referral link copy + supporters list (own profile only for the link, supporters visible to all)
- **Membership page** — referral code input card (always visible when not subscribed)
- **`/referral-program`** — join CTA or dashboard with stats, referral link, link clicks chart (per day / per hour), supporters
- **`/admin/referrals`** — commissions overview: per-currency unpaid/paid totals + all affiliates sorted by unpaid commission (in admin topbar dropdown)
- **`/admin/referrals/{playerId}`** — affiliate detail: contact info, per-currency totals, referred players (with subscription status), full commission list per Stripe invoice, suspend/unsuspend button (the former `/admin/affiliates` page was consolidated into this section)
- **Flash message** — shown on `?ref=` visit after redirect

## In the apps

Links, codes and store payments count in every app version ("Remembered on the account" above). What a player **sees** in an
app is new business, so it comes with a reviewed version (D7, [README.md](mobile-apps/README.md)): Twig
`shows_referral_program()` = the web, or an app that sells membership from version
`PlatformDetector::REFERRAL_PROGRAM_APP_VERSION` (1.3.1) on. There:

- the paywall has the code field "Know someone who sent you here?" under the plans. It changes no price and unlocks nothing.
- the menu (You page), the profile's ⋯ menu and the own supporters section lead to `/referral-program`; the link is shared
  with the system share sheet instead of the copy button. "Become a member" there opens the paywall.
- Never a web price, a discount or the website as a place to buy; no reward for installing the app or rating it (Apple
  3.2.2, 5.6.3).

An older app gets 404 for the page (`#[NotInNativeApp(exceptReferralProgramApps: true)]`) and for the live component
(`NativeAppPurchaseGuardSubscriber::REFERRAL_PROGRAM_LIVE_COMPONENTS`) and no link to them.
`ReferralProgramInTheAppsTest`, `NativeAppPurchaseCanaryTest`.

## Race Condition: First Payment

The Stripe webhook (`invoice.payment_succeeded`) fires before the user returns to checkout success. So `CreateAffiliatePayout` from the webhook finds no referral yet and skips. To fix this, `CreateAffiliatePayout` is also dispatched from `StripeCheckoutSuccessController` after `AttributeReferral`. The handler is idempotent — duplicate dispatches are safe.
