<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261216221425 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE league_planned_puzzle (id UUID NOT NULL, by_hand BOOLEAN DEFAULT false NOT NULL, league_id UUID NOT NULL, entrant_id UUID NOT NULL, round_id UUID NOT NULL, puzzle_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX league_planned_puzzle_unique ON league_planned_puzzle (entrant_id, round_id)');
        $this->addSql('CREATE INDEX IDX_A6C1F90E58AFC4DE ON league_planned_puzzle (league_id)');
        $this->addSql('CREATE INDEX IDX_A6C1F90E8BFF9D26 ON league_planned_puzzle (entrant_id)');
        $this->addSql('CREATE INDEX IDX_A6C1F90EA6005CA0 ON league_planned_puzzle (round_id)');
        $this->addSql('CREATE INDEX IDX_A6C1F90ED9816812 ON league_planned_puzzle (puzzle_id)');
        $this->addSql('CREATE TABLE league_puzzle_set_item (id UUID NOT NULL, copies SMALLINT NOT NULL, position SMALLINT NOT NULL, league_id UUID NOT NULL, league_division_id UUID DEFAULT NULL, puzzle_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX league_puzzle_set_item_unique ON league_puzzle_set_item (league_id, league_division_id, puzzle_id)');
        $this->addSql('CREATE INDEX IDX_6FF8489658AFC4DE ON league_puzzle_set_item (league_id)');
        $this->addSql('CREATE INDEX IDX_6FF848964C89C107 ON league_puzzle_set_item (league_division_id)');
        $this->addSql('CREATE INDEX IDX_6FF84896D9816812 ON league_puzzle_set_item (puzzle_id)');
        $this->addSql('ALTER TABLE league_planned_puzzle ADD CONSTRAINT FK_A6C1F90E58AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_planned_puzzle ADD CONSTRAINT FK_A6C1F90E8BFF9D26 FOREIGN KEY (entrant_id) REFERENCES league_entrant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_planned_puzzle ADD CONSTRAINT FK_A6C1F90EA6005CA0 FOREIGN KEY (round_id) REFERENCES competition_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_planned_puzzle ADD CONSTRAINT FK_A6C1F90ED9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_puzzle_set_item ADD CONSTRAINT FK_6FF8489658AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_puzzle_set_item ADD CONSTRAINT FK_6FF848964C89C107 FOREIGN KEY (league_division_id) REFERENCES league_division (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_puzzle_set_item ADD CONSTRAINT FK_6FF84896D9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE league_planned_puzzle DROP CONSTRAINT FK_A6C1F90E58AFC4DE');
        $this->addSql('ALTER TABLE league_planned_puzzle DROP CONSTRAINT FK_A6C1F90E8BFF9D26');
        $this->addSql('ALTER TABLE league_planned_puzzle DROP CONSTRAINT FK_A6C1F90EA6005CA0');
        $this->addSql('ALTER TABLE league_planned_puzzle DROP CONSTRAINT FK_A6C1F90ED9816812');
        $this->addSql('ALTER TABLE league_puzzle_set_item DROP CONSTRAINT FK_6FF8489658AFC4DE');
        $this->addSql('ALTER TABLE league_puzzle_set_item DROP CONSTRAINT FK_6FF848964C89C107');
        $this->addSql('ALTER TABLE league_puzzle_set_item DROP CONSTRAINT FK_6FF84896D9816812');
        $this->addSql('DROP TABLE league_planned_puzzle');
        $this->addSql('DROP TABLE league_puzzle_set_item');
    }
}
