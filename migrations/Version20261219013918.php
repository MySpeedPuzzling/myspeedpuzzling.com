<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261219013918 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Leagues: which league division an event division is (league_division_event_division) + league_division.short_name';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE league_division_event_division (id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, league_id UUID NOT NULL, league_division_id UUID NOT NULL, competition_division_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX league_division_event_division_unique ON league_division_event_division (league_division_id, competition_division_id)');
        $this->addSql('CREATE UNIQUE INDEX league_event_division_unique ON league_division_event_division (league_id, competition_division_id)');
        $this->addSql('CREATE INDEX IDX_265D192A58AFC4DE ON league_division_event_division (league_id)');
        $this->addSql('CREATE INDEX IDX_265D192A4C89C107 ON league_division_event_division (league_division_id)');
        $this->addSql('CREATE INDEX IDX_265D192A69243DF7 ON league_division_event_division (competition_division_id)');
        $this->addSql('ALTER TABLE league_division_event_division ADD CONSTRAINT FK_265D192A58AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_division_event_division ADD CONSTRAINT FK_265D192A4C89C107 FOREIGN KEY (league_division_id) REFERENCES league_division (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_division_event_division ADD CONSTRAINT FK_265D192A69243DF7 FOREIGN KEY (competition_division_id) REFERENCES competition_division (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_division ADD short_name VARCHAR(12) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE league_division_event_division DROP CONSTRAINT FK_265D192A58AFC4DE');
        $this->addSql('ALTER TABLE league_division_event_division DROP CONSTRAINT FK_265D192A4C89C107');
        $this->addSql('ALTER TABLE league_division_event_division DROP CONSTRAINT FK_265D192A69243DF7');
        $this->addSql('DROP TABLE league_division_event_division');
        $this->addSql('ALTER TABLE league_division DROP short_name');
    }
}
