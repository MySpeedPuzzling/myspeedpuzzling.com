# Gift vouchers (buy 3 / 6 / 9 / 12 months of membership)

Status: **built 2026-12-09** (branch `feature/gift-vouchers`), live once the Stripe setup below is done on production.

A signed-in player buys membership months as a gift with a one-time Stripe payment. They get the vouchers right away:
an e-mail with links to the printable voucher picture in 4 colours, and a list on their membership page that shows
whether each voucher has been redeemed. A voucher can be redeemed for **3 years** after the purchase.

## Decisions (Jan, 2026-12-09)

- **Prices** follow the yearly plan's "pay 10, get 12", tax included, no VAT booking (Jan is not a VAT payer - revisit
  the multi-purpose-voucher rules, EU 2016/1065, if that changes):

  | Months | Pays for | EUR / USD | CZK |
  |---|---|---|---|
  | 3 | 3 | 18 | 450 |
  | 6 | 5 | 30 | 750 |
  | 9 | 7.5 | 45 | 1 125 |
  | 12 | 10 | 60 | 1 500 |

  No gift is cheaper per month than the yearly plan (`GiftVoucherOfferTest`), so buying for yourself never undercuts it.
- **Quantity** 1-10 per purchase. **Account required** to buy (the gift page itself is public).
- **Validity 3 years** from the purchase.
- **Delivery = the voucher picture (PNG)**, no PDF: flat colours + text are smaller as PNG (146 kB) than JPG (287 kB),
  and ImageMagick's policy blocks the PDF coder anyway (Ghostscript hardening - keep it).
- **Strip** on the membership page in the Christmas season only (15 Nov - 6 Jan, `GiftVoucherSeason`); a small "Buy a
  gift voucher" link stays all year.
- **Referral share** (Jan 2026-12-10): a gift purchase pays the buyer's affiliate 10% like a subscription payment - see "Referral share" below.

## How it works

| Piece | Where |
|---|---|
| Offers, prices, lookup keys, validity, max quantity | `Value\GiftVoucherOffer`; currency per page locale `Value\GiftVoucherCurrency` (`cs` = CZK, else EUR) |
| Gift page `/en/gift-membership` (public, web only) | `GiftMembershipController`, `gift_membership.html.twig`, previews `public/img/gift-voucher-preview-1..4.webp` |
| Buy (POST + CSRF `gift_voucher_checkout`, `data-turbo="false"`) | `BuyGiftVoucherController` → `Services\GiftVoucher\GiftVoucherCheckout` |
| Success page `/en/gift-voucher-purchased/{sessionId}` | `GiftVoucherPurchasedController` - fulfils if the webhook has not yet, shows that checkout's vouchers to its buyer only, "payment still processing" otherwise |
| Fulfilment | `FulfilGiftVoucherPurchase` (outside a transaction: reads the session from Stripe) → `RecordGiftVoucherPurchase` |
| Voucher picture `/gift-voucher/{id}/voucher-{1-4}.png` | `GiftVoucherImageController` - **signed** (`UriSigner`, `GiftVoucherLinks`), `private, no-store`, `noindex`; redeemed / expired / revoked → 410 page |
| E-mail to the buyer | event `GiftVouchersPurchased` (async) → `NotifyWhenGiftVouchersPurchased`, `emails/gift_vouchers_purchased.html.twig` |
| Membership page | link in the offer card, card `gift_voucher/_purchased.html.twig` (`GetPurchasedGiftVouchers`), FAQ item |
| Refund / lost dispute | `RevokeGiftVouchersOfPayment` |
| Stripe product + prices | `myspeedpuzzling:stripe:sync-gift-voucher-prices [--dry-run]` → `SyncGiftVoucherPricesHandler` |

**Checkout** (`mode: payment`): the buyer's Stripe customer (created if missing), the price found by lookup key
`gift_voucher_{3,6,9,12}m`, quantity, `currency` = the page's currency (the buyer pays exactly what the page showed),
`invoice_creation` on (Stripe sends receipt + invoice), Checkout in the page's locale, `metadata` `{msp_purpose:
gift_voucher, player_id, months, quantity, locale}` on the session **and** the payment intent (refunds and disputes
arrive with the payment). A claimed discount voucher is never applied - it is for the player's own subscription.

**Fulfilment** runs from two sides: the webhook (`checkout.session.completed` - a card pays at once;
`checkout.session.async_payment_succeeded` - SEPA etc.) and the success page. `FulfilGiftVoucherPurchaseHandler`
re-reads the session from Stripe and acts only on `metadata.msp_purpose = gift_voucher` and `payment_status = paid`
(subscription checkouts fire the same events and are ignored without a log line). An amount that differs from
`GiftVoucherOffer` is still fulfilled (paid is paid) with a warning. `RecordGiftVoucherPurchaseHandler` creates the
`voucher_purchase` row (unique `stripe_checkout_session_id`) and `quantity` ordinary single-use **FreeMonths** vouchers
(12-character codes, `valid_until` = paid + 36 months, note "Gift purchase …", `voucher.purchase_id`). The lock plus the
unique session id make the second caller a no-op; if both race past the check, the loser fails on the unique index and
Stripe retries the webhook into the no-op.

**Redeeming** is the existing claim page (`ClaimVoucherHandler`): no difference to a voucher we hand out, every
membership state works (running subscription → `trial_end` pushed, grant, store subscription, lifetime refused). The
picture says "N months of membership" (not "free") for a bought voucher.

**The buyer's list** never says who redeemed a voucher (private profiles, blocklist) - only when.

## Announcement modal (Jan 2026-12-10)

Gift vouchers before Christmas are announced by a **one-time modal**, not by banners. Jan loved the lava-lamp promo card
(#730) but it was way too big, especially on phones - so the same day the card and the older membership-page strip were
removed from Home, the own profile and the membership page, and the look moved into the modal. What stays all year: the
gift page, the small "Buy a gift voucher" link in the membership page's offer card, the gift FAQ item.

- **How:** an announcement modal (docs/features/announcement-modals.md): `AnnouncementModal::GiftVoucher`
  (`gift_voucher`), `GiftVoucherAnnouncementRule`, `templates/modals/announcements/_gift_voucher.html.twig`, styles
  `.gift-announcement` in `_gift-voucher.scss`. Once per player ever, web only, never in the middle of something, at
  least 14 days after another announcement modal.
- **Look:** the top of the modal is a clean Christmas scene in the brand's coral (Jan + Simona 2026-12-10, after the
  lava lamp was too busy): slowly falling snow (still with reduced motion), a few green fir trees on a snowy line that
  runs into the white body, a white circle with the coral gift icon, the title and the line in white, × top right.
  Below on white: three points (right away by e-mail, 4 colours, valid 3 years), "Gift a voucher" → `gift_membership`,
  "Maybe later".
- **Who:** every signed-in player - members too (they buy gifts as well) - who registered at least 3 days ago
  (`GiftVoucherAnnouncementRule::MINIMUM_ACCOUNT_AGE_DAYS`, Jan 2026-12-14), and only before Christmas,
  15 Nov - 20 Dec (`GiftVoucherSeason::isBeforeChristmas()`): whoever has not seen it by then keeps it for next year.
  Ahead of the free trial offer, behind the XP launch reveal and Puzzled 2026.
- **Released** to everyone on production 2026-12-10 (Jan, after checking it in the sandbox); its switch
  `GIFT_VOUCHER_ANNOUNCEMENT` was removed the same day (docs/features/feature_flags.md "Retired").
- **Text (6 locales):** "The perfect gift for a puzzler doesn't exist…" / "Oh wait, here it is: MySpeedPuzzling
  membership." (`gift_voucher.promo.*`, the points `gift_voucher.points.*`).
- **Retired:** `HintType::GiftVoucherStrip` and `GiftVoucherPromo` stay in the enum only because `dismissed_hint` rows
  of both exist.

## Admin

`/admin/vouchers` filters All / Bought / Issued (`?origin=`, `VoucherOrigin` - bought = `voucher.purchase_id` set). A
bought row shows the price of one voucher, the buyer, the payment date, "1 of N" and a refund. A revoked voucher cannot be
redeemed, so it counts under "Expired / revoked", never as available (`GetAllVouchers`).

## Referral share

`GiftVoucherReferralPayout` books an `AffiliatePayout` (10% of the amount paid, `CreateAffiliatePayoutHandler::PAYOUT_PERCENTAGE`) when the
buyer has a referral and the affiliate is in the program (not suspended) - the subscription rule. Its unique key
(`affiliate_payout.stripe_invoice_id`) is the gift's Stripe invoice (`voucher_purchase.stripe_invoice_id`, from the
session's `invoice` - `invoice_creation` makes one for every checkout), else the payment intent. Booked when the purchase
is recorded and again from the success page: like after a subscription checkout, the page turns a referral link's cookie
or a typed code into the buyer's `Referral` (`AttributeReferral`, cookie cleared) and dispatches
`BookGiftVoucherReferralPayout` - the webhook may have recorded the purchase before the referral existed.
`RecordGiftVoucherPurchase` and `BookGiftVoucherReferralPayout` are `SerializedByLock` on the checkout session (lock
held until the commit). The webhook's `invoice.payment_succeeded` of the gift's invoice has no subscription and books
nothing there (`StripeWebhookGiftVoucherTest`), so no share twice. A full refund deletes the payout while pending; a
payout already paid stays and the refund logs a warning.

## Santa Claus achievement

A gift voucher bought in December earns its buyer the secret single-tier achievement Santa Claus, once for ever
(`docs/features/badges.md` "Santa Claus"; `AwardSantaClausWhenGiftVouchersPurchased` on `GiftVouchersPurchased`).
Nothing on the gift pages mentions it - the catalogue only hints.

## Refunds and disputes

- Refund in the Stripe Dashboard → `charge.refunded` → `RevokeGiftVouchersOfPayment(paymentIntent, wholePayment =
  charge.refunded)`. Whole payment: unused vouchers get `revoked_at` (the claim page says "no longer valid because its
  payment was refunded", the picture answers 410), the purchase gets `refunded_at`. A voucher already redeemed stays -
  warning, Jan decides. A partial refund revokes nothing (warning).
- Lost dispute (`TerminateMembershipDueToDisputeHandler`): a charge without a subscription goes the same way by its
  payment intent; only when that finds no gift purchase does the old "could not be traced" warning stay.
- The gift page's FAQ promises a refund for an unused voucher on request.

## Data model

`voucher_purchase`: `id`, `player_id` → player **ON DELETE SET NULL** (a gift outlives the buyer's account),
`stripe_checkout_session_id` unique, `stripe_payment_intent_id` (indexed), `months`, `quantity`, `amount_total` (minor
units), `currency`, `locale`, `paid_at`, `refunded_at`. `voucher` gained `purchase_id` and `revoked_at`.

## Stripe setup (production needs Jan's OK in chat for each step)

1. Deploy (the handlers must exist before the events arrive - an unknown event type logs an error).
2. `php bin/console myspeedpuzzling:stripe:sync-gift-voucher-prices --dry-run`, then without `--dry-run`: product
   "MySpeedPuzzling membership - gift voucher" (metadata `msp_purpose=gift_voucher`, the membership product's tax code)
   + 4 one-time prices, EUR default with CZK and USD `currency_options`, `tax_behavior: inclusive`. Re-running is a
   no-op; a changed amount creates a new price that takes over the lookup key and archives the old one.
3. Webhook `we_1TsUZOAR0XvmV1UJe0FZNKpe`: add `checkout.session.completed`, `checkout.session.async_payment_succeeded`,
   `checkout.session.async_payment_failed`, `charge.refunded` - **re-send all 7 existing events too** (the list is
   replaced as a whole).
4. One real 3-month purchase, check e-mail + membership page + picture, refund it in the Dashboard, check it shows
   "Cancelled (refunded)".

Sandbox first (test mode, test cards, `test+location_CZ@…` for CZK).

## Native apps

Nothing sold or listed in the apps (D5): the gift page, buy and success routes `#[NotInNativeApp]` (the signed picture redeems nothing, like `voucher_image`) (in `NativeAppPurchaseCanaryTest`), the
strip, the link, the FAQ item and the bought card behind `is_web()`. `membership/native.html.twig` is unchanged.

## Tests

`GiftVoucherPurchaseTest` (record, idempotent, redeem, e-mail in Czech, refund full/partial, fulfilment only of paid
gift sessions), `GiftVoucherPagesTest` (prices EUR/CZK, guest vs signed in, signed pictures, 410, buyer's list without
the redeemer, success page, strip season + dismiss), `StripeWebhookGiftVoucherTest`, `GiftVoucherOfferTest`,
`TerminateMembershipDueToDisputeHandlerTest` (one-off dispute).
