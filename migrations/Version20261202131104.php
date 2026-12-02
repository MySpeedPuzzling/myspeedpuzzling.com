<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261202131104 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE store_notification ALTER store_key TYPE VARCHAR(1024)');
        $this->addSql('CREATE INDEX store_notification_store_key ON store_notification (store, store_key)');
        $this->addSql('ALTER TABLE store_subscription ADD owner_history JSONB DEFAULT NULL');
        $this->addSql('ALTER TABLE store_subscription ADD warned_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE store_subscription ALTER linked_store_key TYPE VARCHAR(1024)');
        $this->addSql('ALTER TABLE store_subscription ALTER store_key TYPE VARCHAR(1024)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX store_notification_store_key');
        $this->addSql('ALTER TABLE store_notification ALTER store_key TYPE VARCHAR(255)');
        $this->addSql('ALTER TABLE store_subscription DROP owner_history');
        $this->addSql('ALTER TABLE store_subscription DROP warned_at');
        $this->addSql('ALTER TABLE store_subscription ALTER linked_store_key TYPE VARCHAR(255)');
        $this->addSql('ALTER TABLE store_subscription ALTER store_key TYPE VARCHAR(255)');
    }
}
