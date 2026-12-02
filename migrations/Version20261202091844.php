<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261202091844 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE push_device (id UUID NOT NULL, installation_id VARCHAR(64) NOT NULL, platform VARCHAR(255) NOT NULL, token TEXT NOT NULL, environment VARCHAR(255) NOT NULL, app_version VARCHAR(32) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, last_seen_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_229567AE167B88B4 ON push_device (installation_id)');
        $this->addSql('CREATE INDEX IDX_229567AE99E6F5DF ON push_device (player_id)');
        $this->addSql('CREATE INDEX IDX_229567AE5F37A13B ON push_device (token)');
        $this->addSql('CREATE TABLE push_settings (categories JSONB NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (player_id))');
        $this->addSql('ALTER TABLE push_device ADD CONSTRAINT FK_229567AE99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE push_settings ADD CONSTRAINT FK_81154D9F99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE push_device DROP CONSTRAINT FK_229567AE99E6F5DF');
        $this->addSql('ALTER TABLE push_settings DROP CONSTRAINT FK_81154D9F99E6F5DF');
        $this->addSql('DROP TABLE push_device');
        $this->addSql('DROP TABLE push_settings');
    }
}
