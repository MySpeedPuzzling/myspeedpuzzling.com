# 13 - Marking as sold with copies, and photos on a listing

Part of the home collection (S5). The design and the as-built details live in
`docs/features/collections/home-collection/README.md` - "Selling and swapping" and "Photos of your copy" → "On a
listing"; this page is the marketplace's view of it.

## The sold dialog

`MarkAsSoldSwappedController` (`/sell-swap/{itemId}/mark-sold`, modal or a page of its own) - what it says depends on
the seller's copies of the puzzle (`GetCollectionItems::ownedCopies()` - the largest `copies` over their items):

| Seller has | Dialog | After "Confirm" |
|---|---|---|
| no copy | the listing leaves the list | as before: sale recorded, listing gone, wishlist entry gone |
| 1 copy | switch "Also remove it from my collection" (on) | on: the items go, one "Previously owned" entry keeps comment, own fields, photos, collection names · off: the puzzle stays, nothing kept aside |
| N > 1 copies | "You have N copies - N-1 stay in your collection." | one copy less on every item holding N, an entry with a copy of the item's comment and own fields (no photos) |

A "Sell or swap" listing also asks "What happened?" (sold / swapped, sold preselected) - stored on the entry. The bulk
action ("Mark as sold/swapped" on the sell/swap list) and "Mark as sold to {name}" (chat, sell/swap request) take the
defaults: one copy less, or the last copy removed into "Previously owned", "sold" for a sell-or-swap listing.

Every handler that sells or deletes a listing calls `ListingRequestCloser::listingsGoing()` and
`ListingPhotosGoing::listingsGoing()` before the delete (`ListingPhotosGoingCoverageTest`).

### What the sale keeps of the listing (AI-92, 2026-12-12)

The listing row is deleted; the `sold_swapped_item` row is the only trace. It is created in one place,
`MarkPuzzleAsSoldOrSwappedHandler::recordSale()` - reached from the sold dialog and "Mark as sold to {name}"
(`MarkPuzzleAsSoldOrSwapped`) and from the bulk action (`MarkPuzzlesAsSoldOrSwapped`). Besides the seller, buyer,
listing type and `sold_at` it copies from the listing:

- `price` - the listing's price at that moment (as before; there is **no separate final price** - the dialog does not
  ask for one, so asking vs. final price cannot be told apart);
- `listed_at` - the listing's `added_at` (time on the market = `sold_at - listed_at`);
- `condition` - the listing's condition;
- `currency` (2026-12-26, Jan's pick `scur` b) - the currency of the seller's list at that moment, next to a price only:
  `SellSwapListSettings::shownCurrency()`, what the seller typed before what they chose, as on the marketplace. The migration
  gave the sales from before the currency their seller used that day (it can be wrong for somebody who changed it); a seller
  with none set, or a deleted account = null, a bare number. Shown as "20 EUR" (`|price_in`) in "Previously owned" and the
  history of sales, and in the data export. The AI export still reads the seller's setting of today.

`listed_at` and `condition` are nullable: sales recorded before 2026-12-12 stay null (their listings are gone, nothing to
backfill). Nothing shows them to players; they feed the AI export `market` (internal-api.md "AI exports"). Tests:
`MarkPuzzleAsSoldOrSwappedHandlerTest`, `SelectedListPuzzlesHandlersTest`, `AiExportsInternalApiTest`.

## Photos on a listing

Free for every seller. The add / edit listing form of a puzzle the seller owns lists their own photos of it ("Show on
the listing", none ticked). A ticked photo is copied to a public key `players/<playerId>/listing-<listingId>-<random>.jpg`
(`sell_swap_list_item_photo`); unticking, removing or selling the listing deletes the public copy after the commit. The
private photo is never published or touched.

- Seller's sell/swap list: a "📷 N" badge and a strip of 56 px thumbnails (lightGallery, full size on tap).
- Marketplace card: the badge only (`photo_count` - a subquery on the page's rows, no statement more). The catalogue
  picture stays the card image.
- API v1 `/me/sell-swap`, `/players/{id}/sell-swap`: `photos` - absolute URLs through the images host, in order
  (additive).
- A secret puzzle (`hide_image_until` ahead): no photos anywhere - list, card count, API - like its picture.

Guarded by `ListingPhotosCanaryTest` (no private key, presigned URL or caption anywhere; the public key only after it
is ticked; none while the puzzle's picture is embargoed).
