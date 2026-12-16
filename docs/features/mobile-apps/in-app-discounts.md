# Percentage vouchers in the apps

A percentage voucher gives its discount for as long as the subscription runs. On the web that is a Stripe coupon with
`duration: forever`. The apps (1.1.0 and newer) give the same through the stores. Decided by Jan on 2026-12-15: levels
5, 10, 15 and 20 %, and nobody without a voucher may get the discount.

## Why separate products

Store offers always end (Apple after at most a year, Google after at most 52 payments), so a discount for life has to be a
cheaper product of its own:

| | Standard | Discounted (here 20 %) |
|---|---|---|
| App Store | `com.myspeedpuzzling.membership.monthly` / `.yearly` | the same id + `.d20`, each percentage in its own subscription group |
| Google Play | subscription `membership`, base plans `monthly` / `yearly` | subscription `membership.d20` with the same two base plans |

- A subscription group (Apple) and a subscription (Google) of its own: Apple shows a subscriber every product of their
  group in the iPhone's settings, and Google's documentation does not rule out the same for base plans of one
  subscription. A subscriber at the full price would switch there, be refused and lose the membership they had.
- No trial or other offer on a discounted product.
- The price is the standard price minus the percentage. Where Apple has no such price point, take the nearest lower one.

## Security

The ids are public and a modified app can ask a store for any of them, so **buying a discounted product proves nothing**.

- `StoreSubscription::grantsAccess()` and `isAliveSource()` answer no for a discounted row unless it is tied to a voucher
  claim (`discountClaim`) of its current player with exactly its percentage. Everything that gives membership asks them:
  purchase, restore, renewal, reconcile, a writer handover, an admin's "Assign to player".
- `StoreDiscountAuthorization` ties the claim. It takes the claim already on the row, else one that an earlier
  subscription of the same player had for this percentage, else the voucher the player has ready (not revoked, at most
  7 days past its end - Ask to Buy waits for a parent).
- The percentage comes only from the product id in the store's own answer, never from the app.
- The voucher is used up when its subscription starts to write the membership, so it cannot also feed a Stripe checkout.
- A refused purchase is recorded with the conflict `discount_not_allowed` and logged as a warning. Google: never
  acknowledged, revoked with a full refund. **Apple gives us no way to refund**: the page tells the buyer to cancel and
  ask Apple.
- A refused purchase never marks the subscription before it as replaced.
- Claiming stays on the web (Apple 3.1.1) and is limited to 15 tries an hour per player.

## The paywall

`InAppDiscounts` decides what the page shows - display only, the rules above decide who gets a membership:

| The player's voucher | Page |
|---|---|
| level sold in this store, app 1.1.0+ (also somebody whose discounted in-app subscription ended) | discounted products, the standard price crossed out, no trial |
| level sold in this store, older app | "update the app first", nothing is sold - never the full price without a word |
| level not sold in this store | a note that the prices are full, standard products |

A discounted product the store does not return makes the plan unavailable; the full price never takes its place.

## Adding a level

No app release is needed: the apps accept every `.d1` - `.d99`.

The first switch-on waits until 1.1.0 is out: its test builds iOS 1366 and Android 1462 and older say 1.1.0 but do not know
the discounted products (the paywall then calls the plan unavailable, never the full price).

1. GitHub Actions → **Store discounts**, mode `dry-run`: prints the price of every country (at least the percentage below
   the standard price there; Apple: its highest price point that keeps the promise). Then mode `create`: the two
   products in each store as drafts, with the names and countries of the standard membership (iOS: a new subscription
   group, Android: a new subscription). Running it again completes what is missing.
   By hand afterwards: the App Store review screenshot and "Add for Review"; "Activate" both base plans in Play Console.
   App Review has to find the products in the app: put the player id of the review account into
   `STORE_BILLING_DISCOUNTS_PREVIEW_PLAYERS` and claim a voucher of the new percentage with it. Our own test purchase
   works the same way. Wait until the products can be bought.
2. Add the number to `STORE_BILLING_DISCOUNTS_IOS` / `STORE_BILLING_DISCOUNTS_ANDROID`.

Taking a number out of the setting stops new sales. Subscribers keep their price.
