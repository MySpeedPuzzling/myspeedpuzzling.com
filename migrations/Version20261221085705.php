<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261221085705 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Online venue door: the venue\'s door policy (empty = Balanced), its QR key seed and "forget all devices", an event\'s own door, how a check-in came in';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition ADD online_door JSONB DEFAULT NULL');
        $this->addSql('ALTER TABLE online_check_in_request ADD via VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE online_venue ADD door JSONB DEFAULT \'{}\' NOT NULL');
        $this->addSql('ALTER TABLE online_venue ADD door_key_seed VARCHAR(32) DEFAULT NULL');
        $this->addSql('ALTER TABLE online_venue ADD devices_forgotten_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition DROP online_door');
        $this->addSql('ALTER TABLE online_check_in_request DROP via');
        $this->addSql('ALTER TABLE online_venue DROP door');
        $this->addSql('ALTER TABLE online_venue DROP door_key_seed');
        $this->addSql('ALTER TABLE online_venue DROP devices_forgotten_at');
    }
}
