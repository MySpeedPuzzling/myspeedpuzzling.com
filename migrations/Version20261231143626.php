<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261231143626 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE live_card_token (id UUID NOT NULL, installation_id VARCHAR(64) NOT NULL, card_id VARCHAR(64) NOT NULL, token TEXT NOT NULL, environment VARCHAR(255) NOT NULL, secret_hash VARCHAR(64) DEFAULT NULL, last_seen_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_37BC36A14ACC9A20 ON live_card_token (card_id)');
        $this->addSql('CREATE INDEX IDX_37BC36A199E6F5DF ON live_card_token (player_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_37BC36A1167B88B44ACC9A20 ON live_card_token (installation_id, card_id)');
        $this->addSql('ALTER TABLE live_card_token ADD CONSTRAINT FK_37BC36A199E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE live_card_token DROP CONSTRAINT FK_37BC36A199E6F5DF');
        $this->addSql('DROP TABLE live_card_token');
    }
}
