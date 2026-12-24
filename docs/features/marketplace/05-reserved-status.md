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
- "Reserved" above the price
- For the seller, when it is kept for somebody named: that person's name under the facts, a link to write to them
- For the buyer it is kept for, with an event to pick it up at: the dark badge "Reserved for you · event · date" instead
- Item is still visible and clickable; everybody can still write to the seller, only the buyer it is kept for can tick it

### Seller's Own List

On the seller's sell/swap list, reserved items show:
- The picture grey and pale, "Reserved" above the price, the named person under the facts (the card is the marketplace's without the seller: `sell-swap/_item_card.html.twig`)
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
