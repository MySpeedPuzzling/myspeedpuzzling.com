<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Marketplace;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\HintType;

/**
 * What goes before the events on the marketplace and on the own sell/swap list is done: "be careful" is closed, the currency
 * and the countries are set, the e-mail is confirmed.
 */
trait NothingBeforeTheEvents
{
    private function nothingBeforeTheEvents(Connection $database, string $playerId): void
    {
        $this->closed($database, $playerId, HintType::MarketplaceDisclaimer);
        $this->sellSwapSettings($database, $playerId, '{"currency": "EUR", "shipping_countries": ["cz"]}');
        $this->emailConfirmed($database, $playerId, true);
    }

    private function closed(Connection $database, string $playerId, HintType $hint): void
    {
        $database->executeStatement(
            'INSERT INTO dismissed_hint (id, player_id, type, dismissed_at) VALUES (:id, :player, :type, ' . TestClock::SQL_NOW . ') ON CONFLICT DO NOTHING',
            ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'type' => $hint->value],
        );
    }

    private function sellSwapSettings(Connection $database, string $playerId, null|string $settings): void
    {
        $database->executeStatement('UPDATE player SET sell_swap_list_settings = :settings WHERE id = :player', ['settings' => $settings, 'player' => $playerId]);
    }

    private function emailConfirmed(Connection $database, string $playerId, bool $confirmed): void
    {
        $database->executeStatement(
            'UPDATE user_account SET email_verified_at = ' . ($confirmed ? 'registered_at' : 'NULL') . ' WHERE user_id = (SELECT user_id FROM player WHERE id = :player)',
            ['player' => $playerId],
        );
        // The reminder waits a few days after registering
        $database->executeStatement("UPDATE player SET registered_at = '2020-01-01' WHERE id = :player", ['player' => $playerId]);
    }
}
