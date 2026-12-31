<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Notifications that are nice to have (docs/features/quiet-notices.md): off until the player says yes, offered once in one
 * quiet line where they fit. The values are those of NotificationKind and PushCategory.
 */
enum QuietNotice: string
{
    case WishlistOffers = 'wishlist_offers';
    case MonthReady = 'month_ready';
    case YearAgo = 'year_ago';

    public function kind(): NotificationKind
    {
        return NotificationKind::from($this->value);
    }

    public function line(): NotificationType
    {
        return NotificationType::from($this->name);
    }

    public function push(): PushCategory
    {
        return PushCategory::from($this->value);
    }
}
