<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217142720 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE online_entry_device (has_camera BOOLEAN NOT NULL, has_controls BOOLEAN NOT NULL, has_sound BOOLEAN NOT NULL, roles_at_ms BIGINT NOT NULL, last_seen_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, id UUID NOT NULL, device_id VARCHAR(64) NOT NULL, online_entry_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_CA38918BE002008A94A4C7D4 ON online_entry_device (online_entry_id, device_id)');
        $this->addSql('CREATE INDEX IDX_CA38918BE002008A ON online_entry_device (online_entry_id)');
        $this->addSql('CREATE TABLE online_pairing_code (used_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, used_by_device_id VARCHAR(64) DEFAULT NULL, id UUID NOT NULL, code_hash VARCHAR(64) NOT NULL, token_hash VARCHAR(64) NOT NULL, device_id VARCHAR(64) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, participant_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_2C8AF565E7530879 ON online_pairing_code (code_hash)');
        $this->addSql('CREATE INDEX IDX_2C8AF5659D1C3019 ON online_pairing_code (participant_id)');
        $this->addSql('ALTER TABLE online_entry_device ADD CONSTRAINT FK_CA38918BE002008A FOREIGN KEY (online_entry_id) REFERENCES online_entry (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_pairing_code ADD CONSTRAINT FK_2C8AF5659D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_entry_device DROP CONSTRAINT FK_CA38918BE002008A');
        $this->addSql('ALTER TABLE online_pairing_code DROP CONSTRAINT FK_2C8AF5659D1C3019');
        $this->addSql('DROP TABLE online_entry_device');
        $this->addSql('DROP TABLE online_pairing_code');
    }
}
