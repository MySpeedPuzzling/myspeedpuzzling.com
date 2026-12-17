<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217100014 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Event collections: the puzzles people bring to an event or a series';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE event_collection (enabled BOOLEAN NOT NULL, changed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, id UUID NOT NULL, who_can_add VARCHAR(20) NOT NULL, who_can_see VARCHAR(20) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, competition_id UUID DEFAULT NULL, series_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_A4A3BC1D7B39D312 ON event_collection (competition_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_A4A3BC1D5278319C ON event_collection (series_id)');
        $this->addSql('CREATE TABLE event_collection_entry (id UUID NOT NULL, added_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, collection_id UUID NOT NULL, puzzle_id UUID NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_4AC9C6EBD9816812 ON event_collection_entry (puzzle_id)');
        $this->addSql('CREATE INDEX IDX_4AC9C6EB99E6F5DF ON event_collection_entry (player_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_4AC9C6EB514956FDD981681299E6F5DF ON event_collection_entry (collection_id, puzzle_id, player_id)');
        $this->addSql('CREATE INDEX IDX_4AC9C6EB514956FD ON event_collection_entry (collection_id)');
        $this->addSql('CREATE TABLE event_collection_person (id UUID NOT NULL, added_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, collection_id UUID NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_536073E199E6F5DF ON event_collection_person (player_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_536073E1514956FD99E6F5DF ON event_collection_person (collection_id, player_id)');
        $this->addSql('CREATE INDEX IDX_536073E1514956FD ON event_collection_person (collection_id)');
        $this->addSql('ALTER TABLE event_collection ADD CONSTRAINT FK_A4A3BC1D7B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_collection ADD CONSTRAINT FK_A4A3BC1D5278319C FOREIGN KEY (series_id) REFERENCES competition_series (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_collection_entry ADD CONSTRAINT FK_4AC9C6EB514956FD FOREIGN KEY (collection_id) REFERENCES event_collection (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_collection_entry ADD CONSTRAINT FK_4AC9C6EBD9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_collection_entry ADD CONSTRAINT FK_4AC9C6EB99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_collection_person ADD CONSTRAINT FK_536073E1514956FD FOREIGN KEY (collection_id) REFERENCES event_collection (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_collection_person ADD CONSTRAINT FK_536073E199E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE event_collection DROP CONSTRAINT FK_A4A3BC1D7B39D312');
        $this->addSql('ALTER TABLE event_collection DROP CONSTRAINT FK_A4A3BC1D5278319C');
        $this->addSql('ALTER TABLE event_collection_entry DROP CONSTRAINT FK_4AC9C6EB514956FD');
        $this->addSql('ALTER TABLE event_collection_entry DROP CONSTRAINT FK_4AC9C6EBD9816812');
        $this->addSql('ALTER TABLE event_collection_entry DROP CONSTRAINT FK_4AC9C6EB99E6F5DF');
        $this->addSql('ALTER TABLE event_collection_person DROP CONSTRAINT FK_536073E1514956FD');
        $this->addSql('ALTER TABLE event_collection_person DROP CONSTRAINT FK_536073E199E6F5DF');
        $this->addSql('DROP TABLE event_collection');
        $this->addSql('DROP TABLE event_collection_entry');
        $this->addSql('DROP TABLE event_collection_person');
    }
}
