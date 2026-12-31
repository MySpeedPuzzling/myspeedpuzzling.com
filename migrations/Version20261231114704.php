<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261231114704 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE event_as_told (known JSONB DEFAULT NULL, waiting_changes VARCHAR(32) DEFAULT NULL, waiting_since TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, changes JSONB DEFAULT \'[]\' NOT NULL, id UUID NOT NULL, notification_id UUID DEFAULT NULL, player_id UUID NOT NULL, competition_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_264E2CC999E6F5DF7B39D312 ON event_as_told (player_id, competition_id)');
        $this->addSql('CREATE INDEX IDX_264E2CC9EF1A9D84 ON event_as_told (notification_id)');
        $this->addSql('CREATE INDEX IDX_264E2CC999E6F5DF ON event_as_told (player_id)');
        $this->addSql('CREATE INDEX IDX_264E2CC97B39D312 ON event_as_told (competition_id)');
        $this->addSql('ALTER TABLE event_as_told ADD CONSTRAINT FK_264E2CC9EF1A9D84 FOREIGN KEY (notification_id) REFERENCES notification (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_as_told ADD CONSTRAINT FK_264E2CC999E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_as_told ADD CONSTRAINT FK_264E2CC97B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE event_as_told DROP CONSTRAINT FK_264E2CC9EF1A9D84');
        $this->addSql('ALTER TABLE event_as_told DROP CONSTRAINT FK_264E2CC999E6F5DF');
        $this->addSql('ALTER TABLE event_as_told DROP CONSTRAINT FK_264E2CC97B39D312');
        $this->addSql('DROP TABLE event_as_told');
    }
}
