<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Partial index for the bell's number: unread news about the reader (docs/features/notifications.md "The bell's count").
 *
 * GetNotifications::bellForPlayer() runs on every page a signed-in player opens. Its number leaves out the finishes of
 * puzzlers the reader follows - 99.7 % of the table - and custom_notification_unread does not hold the type, so every
 * unread row of the reader was read from the heap: 0.1 ms for a typical player, p50 1 ms / max 16 ms for the 54 active
 * players with more than 1,000 unread (production, 2026-12-17). 4,616 rows of 2.05M are in this index.
 *
 * Custom (Doctrine cannot map a partial index): the custom_ prefix keeps CustomIndexFilteringSchemaManagerFactory from
 * ever generating a DROP for it, and tests/bootstrap.php mirrors it. Registry: docs/database-indexes.md.
 *
 * Plain CREATE INDEX: the boot migrations run --all-or-nothing, so CONCURRENTLY is not available. The build holds a SHARE
 * lock - reads go on, writes to notification wait for the length of the build. It reads the whole table (619 MB), like
 * custom_notification_unread did (Version20260930163000: 0.22-0.33 s on 4.17M rows, 524 MB). lock_timeout caps the wait
 * for transactions already writing.
 */
final class Version20261217061748 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add partial index for the bell number: unread notifications about the reader';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql("CREATE INDEX IF NOT EXISTS custom_notification_unread_about_you ON notification (player_id) WHERE read_at IS NULL AND type <> 'SubscribedPlayerAddedTime'");
        $this->addSql('SET LOCAL lock_timeout = DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS custom_notification_unread_about_you');
    }
}
