<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The switch "New times from puzzlers I follow" (docs/features/notifications.md "Settings"). Additive, a constant default
 * (a catalogue change, no rewrite).
 */
final class Version20261219202705 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'feed_settings.notify_followed_times - new times of followed puzzlers in the bell (docs/features/notifications.md)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE feed_settings ADD notify_followed_times BOOLEAN DEFAULT true NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE feed_settings DROP notify_followed_times');
    }
}
