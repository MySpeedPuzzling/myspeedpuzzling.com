<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\NotificationType;

/**
 * An unread line "from your wishlist" about an offer (docs/features/quiet-notices.md)
 */
trait ToldOfferSeeding
{
    private static function seedToldOffer(string $readerId, string $listingId): void
    {
        $database = self::getContainer()->get(Connection::class);
        $line = Uuid::uuid7()->toString();
        $database->insert('notification', ['id' => $line, 'player_id' => $readerId, 'type' => NotificationType::WishlistOffers->value, 'notified_at' => TestClock::FROZEN_NOW]);
        $database->executeStatement(
            'INSERT INTO told_wishlist_offer (id, player_id, seller_id, puzzle_id, listing_id, notification_id, told_at)
             SELECT :id, :reader, player_id, puzzle_id, id, :line, :now FROM sell_swap_list_item WHERE id = :listing',
            ['id' => Uuid::uuid7()->toString(), 'reader' => $readerId, 'line' => $line, 'now' => TestClock::FROZEN_NOW, 'listing' => $listingId],
        );
    }
}
