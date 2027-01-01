# 01 - Marketplace Browsing & Search

## Overview

A centralized marketplace page where all active sell/swap listings are displayed. Users can search, filter, and sort to find puzzles they want to buy, swap, or get for free.

## Access Rules

- **Browsing/searching**: Available to all users (including anonymous)
- **Creating listings**: Requires active membership (existing behavior)
- **Contacting sellers (chat)**: Available to all registered users (no membership required)
- **Viewing seller profiles**: Public (existing behavior)

## URL Structure

```
/en/marketplace                          # Main marketplace page
/en/marketplace?search=ravensburger&pieces_min=1000  # With filters in query string
/en/puzzle/{puzzleId}/offers             # All offers for a specific puzzle (existing route, currently /en/sell-swap-offers/{puzzleId})
```

## Search & Filtering

### Filter Fields

All filters are persisted in the URL query string so users don't lose their search when refreshing.

**As built since 2026-12-24** (Jan's picks of 2026-12-23, `docs/design-system/filters.md`): the search alone on top, every filter
a pill, "Filters" with all of them in one sheet (a small panel on a computer), the count and the order in the line below.

- The offer is Sell, Swap or Free. **An offer to sell or swap is found by both Sell and Swap** (`GetMarketplaceListings::filters()`);
  "Sell / Swap" is no choice of its own any more, and an old address with `listingType=both` shows every offer.
- **The player's own filters come first** (2026-12-26): "On my wishlist", then "Ship to my country" (only with a country in the
  profile, never under an event), then Pieces, Brand, Price … A guest's row starts with Pieces. "My offers" is a filter only
  without a membership: members have "Manage my offers" beside the title, and an old address with `myOffers=1` shows them every offer.
  The sheet lists the filters in the order of the pills.
- The line about ticking puzzles of several sellers stands under the offers, for the signed-in, only while there are offers
  and none of them is ticked (`data-listing-selection-hint`).
- What the choices do not know (a brand without a published listing, a typed country) is dropped before the query
  (`MarketplaceListing::normalizePieces()`), so an address never gives an empty page without a visible reason.
- Under an event the shipping filters are neither pills nor lines. "Clear all" leaves the search, the order and the one puzzle the
  page is about. `tests/Component/MarketplaceListingFiltersTest.php`.

| Filter | Type | Description |
|--------|------|-------------|
| `search` | Text input | Free-text search across puzzle name, alternative name, EAN, identification number (reuse `SearchPuzzle` scoring logic) |
| `manufacturer` | Select dropdown | Filter by manufacturer/brand (populated from manufacturers that have active listings) |
| `pieces_min` | Number input | Minimum piece count |
| `pieces_max` | Number input | Maximum piece count |
| `listing_type` | Choices | Sell / Swap / Free / Any - Sell and Swap both include "Sell / Swap" |
| `price_min` | Number input | Minimum price |
| `price_max` | Number input | Maximum price |
| `condition` | Select | Like New / Normal / Not So Good / Missing Pieces / All |
| `ships_to` | Select (country) | Only show sellers who ship to selected country. Pre-filled with logged-in user's country |
| `sort` | Select | Newest first (default), Price low→high, Price high→low, Search relevance (when search term present) |
| `difficulty[]` | Chips (members) | Difficulty tiers, `0` = not rated yet - members only, ignored for anybody else; members also see the tier on each card's image (2026-10-03, `docs/features/list-difficulty-and-my-list-filter.md`) |

### Implementation: Symfony UX Live Component

**Component**: `MarketplaceListing` (extends `AbstractController`, uses `DefaultActionTrait`)

```
src/Component/MarketplaceListing.php
templates/components/MarketplaceListing.html.twig
```

**Behavior**:
- All `#[LiveProp]` properties map to URL query parameters
- On mount, read query parameters from the request to restore filter state
- URL is updated via Stimulus controller that syncs LiveProp changes to `history.replaceState()`
- Debounced text search (300ms) to avoid excessive re-renders
- "Show more" brings only the next 21 offers (`marketplace_offers`, 2026-12-31), so a tap costs the same however long the list is
  by then. The answer is made by the component itself from the filters in the address (`MarketplaceListing::openNextOffers()`,
  `marketplace/_offers.html.twig`), so it knows no rule of its own; `puzzle_load_more_controller.js` puts the offers under the
  shown ones, leaves out what stands there already (an offer that moved a place, the event's divider) and starts after the
  offers that are there and those that came again: new ones at the top move the rest down, and a tap never brings nothing. The
  address names its list (`list`); when the viewer has another one by now (signed out in another tab) the answer is 409 and the
  component draws its own list. Any render of the component - a filter, the order, the search - takes them away with the list.
  Back brings as many as were shown (`data-kept-rows`, up to 200) with the page's first answer
  (`MarketplaceOffersTest`: page after page is the list asked for at once; `PuzzleLoadMoreScriptTest`)

**Query**: New `GetMarketplaceListings` query class

```
src/Query/GetMarketplaceListings.php
src/Results/MarketplaceListingItem.php
```

The query joins:
- `sell_swap_list_item` (active listings)
- `puzzle` (puzzle details)
- `manufacturer` (brand name)
- `player` (seller info, country, avatar)
- Player's `sell_swap_list_settings` JSON (currency, shipping countries)

Filtering by `ships_to` uses a JSON containment check on the seller's shipping countries setting (new field, see [04-shipping-settings.md](04-shipping-settings.md)).

### Performance Considerations

- Index on `sell_swap_list_item.listing_type` for type filtering
- Reuse existing trigram GIN indexes on puzzle name for text search
- The query should use the same `immutable_unaccent()` + trigram matching as `SearchPuzzle`
- Pagination: 24 items per page (grid of 4x6 or 3x8 depending on screen)
- Count query separate for pagination header ("Showing X of Y results")

## UI Design

### Marketplace Page Layout

```
┌─────────────────────────────────────────────────────┐
│ Marketplace                                    [🔍] │
├─────────────────────────────────────────────────────┤
│ Filters bar (collapsible on mobile):                │
│ [Search...] [Brand ▼] [Pieces: min-max]            │
│ [Type ▼] [Price: min-max] [Condition ▼]            │
│ [Ships to ▼] [Sort: Newest ▼]                      │
├─────────────────────────────────────────────────────┤
│ Showing 142 results                                 │
├─────────────────────────────────────────────────────┤
│ ┌──────┐ ┌──────┐ ┌──────┐ ┌──────┐               │
│ │Puzzle│ │Puzzle│ │Puzzle│ │Puzzle│               │
│ │Image │ │Image │ │Image │ │Image │               │
│ │      │ │      │ │      │ │      │               │
│ │Name  │ │Name  │ │Name  │ │Name  │               │
│ │1000pc│ │500pc │ │2000pc│ │1500pc│               │
│ │€25   │ │Swap  │ │€15   │ │FREE  │               │
│ │Seller│ │Seller│ │Seller│ │Seller│ RESERVED      │
│ │🇨🇿   │ │🇩🇪   │ │🇬🇧   │ │🇫🇷   │ badge         │
│ └──────┘ └──────┘ └──────┘ └──────┘               │
│ ...                                                 │
│           [Load more] or [1 2 3 ... 6]             │
└─────────────────────────────────────────────────────┘
```

### Listing Card Content

As built (`marketplace/_listing_card.html.twig`, styles `_offer-card.scss`), from top to bottom:

- The puzzle, one link to its page: the picture in its own shape (84 px), the name (three lines at most) with the **price on the
  right**, pieces and brand, the facts in plain words - condition, "Swap too" for sell or swap, a camera with the number of the
  seller's photos ([13-sold-and-listing-photos.md](13-sold-and-listing-photos.md)).
- On the picture only a heart (on the viewer's wishlist) and, for members, the difficulty.
- No label says "Sell": a price does. Swap only and free show their badge in the price's place, a sale without a price "Price not
  defined". "Reserved" stands above the price ([05-reserved-status.md](05-reserved-status.md)); the price then floats and comes
  before the name in the markup, so the pieces follow right under a name of one line.
- The price is written the way the page's language writes it, for the currencies of the list settings; a currency the seller typed is
  text behind the number (`_offer_price.html.twig`).
- For members their own time and the difficulty, then "Bringing to …" ([11-events.md](11-events.md)) over the card's whole width.
- The seller's comment in quotation marks (`<q>`, so each language has its own), cut after 80 characters with "Show more".
- **Cards side by side (from 768 px) stay even:** the event and the comment are one line each and only there when the offer has
  them. The event's name is cut, the words around it and the days are not; the whole text is in the `title`. "Show more" stands at
  the end of the comment's line - `offer_comment_controller.js` adds it to a comment of up to 80 characters that does not fit - and
  opening it may make that card taller. On a phone both wrap. The script measures all cards that came together in one round (every
  width is read before anything changes, `OfferCommentScriptTest`) and nothing at all on a phone: card by card the browser worked
  out the whole page again for each of them, and "Show all" stood still.
- **Two cards in a row from 768 px, three from 992 px, fewer with large letters**: under 62rem of the reader's own letters two,
  under 40rem one (`_offer-card.scss`, the grey shapes too). Else a card at 200 % holds about ten letters in a line.
- **On a phone (below 576 px) the offers run edge to edge** (DESIGN.md "The Edge to Edge Rule", mixin `list-edge-to-edge` with
  `$gap` on `.offer-grid`): no side gap, border or round corners, a grey gap between two offers. Not a line: an offer has one of
  its own under the puzzle, so a line would not say where it ends.
- The seller: face, name (their list; one line, the whole of it in the `title`), the rating under it (their ratings) or "New seller". On the right a small report flag and
  "Message"; on one's own offer the menu. A guest has neither.
- The parts `_offer_picture`, `_offer_price`, `_offer_facts`, `_offer_comment` and `_offer_contact` take plain values, no result object.
- The reserve / remove reservation streams hand over the listing alone, so the card must render without difficulty, estimates,
  event and return address. What each state says: `MarketplaceListingCardTest`.

### Navigation Integration

Add "Marketplace" link to the main navigation menu, prominently placed.

## Controller

**`MarketplaceController`** (`src/Controller/Marketplace/MarketplaceController.php`)
- Route: `/en/marketplace`
- Single action controller with `__invoke()`
- Renders the Live Component with initial filter state from query parameters

## Related Files to Create

```
src/Controller/Marketplace/MarketplaceController.php
src/Component/MarketplaceListing.php
src/Query/GetMarketplaceListings.php
src/Results/MarketplaceListingItem.php
templates/marketplace/index.html.twig
templates/components/MarketplaceListing.html.twig
templates/marketplace/_listing_card.html.twig
assets/controllers/marketplace_filter_controller.js  (URL sync)
```
