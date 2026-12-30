# 05 - Reserved Listing Status

## Overview

Sellers can mark a listing as "reserved" to indicate that a negotiation is in progress. The puzzle remains visible in the marketplace but with a clear visual indicator.

## Entity Changes

### `SellSwapListItem`

Add a new property:

```php
#[Column(type: Types::BOOLEAN, options: ['default' => false])]
private bool $reserved = false;

#[Column(type: 'datetimetz_immutable', nullable: true)]
private ?DateTimeImmutable $reservedAt = null;

#[Column(type: 'uuid', nullable: true)]
private ?UuidInterface $reservedForPlayerId = null;  // Optional: track who it's reserved for

public function markAsReserved(?UuidInterface $reservedForPlayerId = null): void
{
    $this->reserved = true;
    $this->reservedAt = new DateTimeImmutable();
    $this->reservedForPlayerId = $reservedForPlayerId;
}

public function removeReservation(): void
{
    $this->reserved = false;
    $this->reservedAt = null;
    $this->reservedForPlayerId = null;
}
```

## CQRS Commands

| Command | Properties | Description |
|---------|-----------|-------------|
| `MarkListingAsReserved` | `sellSwapListItemId`, `playerId`, `reservedForPlayerId?` | Mark listing as reserved |
| `RemoveListingReservation` | `sellSwapListItemId`, `playerId` | Remove reserved status |

### Handler Logic

**`MarkListingAsReservedHandler`**:
1. Load `SellSwapListItem`
2. Verify the player is the owner
3. Call `markAsReserved()`
4. Emit `ListingReserved` domain event (for potential Mercure notification)

**`RemoveListingReservationHandler`**:
1. Load `SellSwapListItem`
2. Verify the player is the owner
3. Call `removeReservation()`

## Controllers

```
src/Controller/SellSwap/MarkAsReservedController.php      # POST /en/sell-swap/{itemId}/reserve (an address per language, both)
src/Controller/SellSwap/RemoveReservationController.php    # POST /en/sell-swap/{itemId}/unreserve
```

Both are single-action POST controllers that dispatch the command and return a Turbo Stream response to update the UI.

## UI

### Marketplace Listing Card

Reserved items show:
- The puzzle's picture grey and pale; the heart and the difficulty on it keep their colour
- "Reserved" with our `saved` icon above the price, both in quiet grey (Jan, 2026-12-25)
- For the seller, when it is kept for somebody named: that person's name under the facts, a link to write to them
- For the buyer it is kept for: the picture in colour, nothing above the price and a coral label "Reserved for you" beside the picture (`marketplace/_reserved_for_you.html.twig`); with an event to pick it up at "Reserved for you · event · date" over the card's whole width. Coral is what is about you (`docs/design-system/labels.md`)
- Item is still visible and clickable; everybody can still write to the seller, only the buyer it is kept for can tick it

### Seller's Own List

On the seller's sell/swap list, reserved items show:
- The picture grey and pale, a grey "Reserved" above the price, the named person under the facts (the card is the marketplace's without the seller: `sell-swap/_item_card.html.twig`); the buyer it is kept for sees the coral label here too
- "Remove reservation" button in the dropdown menu
- "Mark as sold" button still available

### Sell/Swap Item Dropdown Menu

Add to existing dropdown:
```
- Edit
- Mark as reserved       (if not reserved)
- Remove reservation     (if reserved)
- Mark as sold/swapped
- Remove from list
```

## Migration

Database migration needed to add:
- `reserved` boolean column (default false)
- `reserved_at` timestamp column (nullable)
- `reserved_for_player_id` uuid column (nullable, foreign key to player)
- `reserved_for_name` (nullable, added 2026-12-30, below)

## Marketplace Query

The `GetMarketplaceListings` query includes reserved status in results so the UI can display the badge. Reserved items are NOT hidden from search results — they remain visible but marked.

## Templates

Modify existing:
```
templates/sell-swap/detail.html.twig          # Show reserved badge on items
templates/sell-swap/_stream.html.twig         # Turbo stream for reserve/unreserve
templates/marketplace/_listing_card.html.twig # "Reserved" above the price
```

## Testing

- Test marking as reserved and removing reservation
- Test only owner can reserve
- Test reserved status visible in marketplace and sell/swap list queries
- Test reserved items still appear in search results (not hidden)
- Fixture: Create some reserved items for marketplace display testing

## When the window cannot do it (2026-12-29)

A window swallows a flash, so what it cannot do is said where it can be read (`RefusedOfferWindowTest`):

- **The offer is gone** (sold, swapped or removed in another tab) - Mark as sold, Reserve, Edit, sent or only opened from a list
  that is old by now: the window closes and the page
  under it is loaded again with "This listing is no longer available" at its top (`Services\GoneListingAnswer`). Nothing is left
  to do in the window, and the list shows at once that the offer went. From a page of its own: the own list, from
  "To this puzzler" the conversation. By its address
  the form stays a 404. Before, a "not found" page opened over everything.
- **The membership ended meanwhile** - Edit: said above the form, which stays with what was filled in. Add: the members' notice in
  place of the form, as in lending. An edit window opened after that shows the same notice.
- **A code nobody has** (Mark as sold, Reserve): what starts with # is meant as a player's code, so it is refused under the field
  (`Services\PlayerCodeField`) and the window stays with its switches as they were set. Before, a sale kept the wrong code as the
  buyer's name, and Reserve reserved the offer for nobody. A name written by hand stays allowed.
- **Selling is paused** (the marketplace ban, `07-admin-moderation.md`) - Add: said in place of the form, already when it opens and
  before the members' notice. Before, the finished form ended on an error page.
- **Rating a deal**: `03-ratings.md`.

## A name written by hand (2026-12-30)

The form always asked for "the player's code or name", and a name without a # was thrown away: the offer was reserved for nobody.
Now it is kept in `sell_swap_list_item.reserved_for_name`, beside `reserved_for_player_id` and never together with it
(`SellSwapListItem::markAsReserved()`).

- **The seller alone reads it**, where a reserved player's name stands: on the card of their own list and of their own offer on the
  marketplace (plain text, there is nobody to write to: `sell-swap/_reserved_for_name.html.twig`), and beside "Remove reservation"
  in every ⋯ list. "Mark as sold" comes filled in with it.
- **An offer of a whole box** carries the name in the same way (`BoxOfferPagesTest::testABoxIsReservedForANameWrittenByHand`).
- **Everybody else sees "Reserved"** as before, in the conversations too. The marketplace query reads the name on the viewer's own
  offers only (`:reservationsOf`), the API and the AI export never. `SellSwapListCardTest::testANameTheSellerWroteIsForTheirEyesOnly`.
- It goes with the reservation (removed, given to somebody else, sold, taken off the list, account deleted). A merge of two puzzles
  leaves it on its offer.
- The seller's own data export has it in `reserved_for_name`, the column that held a player's name.

The help under "Reserved for" says who sees what: a written name only the seller, a chosen player "Reserved for you" (the words of the
label on their card, `reserved_for_you`: change both together).
