<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261208223158 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE league_division_puzzle (id UUID NOT NULL, shown BOOLEAN NOT NULL, league_id UUID NOT NULL, league_division_id UUID NOT NULL, puzzle_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX league_division_puzzle_unique ON league_division_puzzle (league_division_id, puzzle_id)');
        $this->addSql('CREATE INDEX IDX_69F8C40858AFC4DE ON league_division_puzzle (league_id)');
        $this->addSql('CREATE INDEX IDX_69F8C4084C89C107 ON league_division_puzzle (league_division_id)');
        $this->addSql('CREATE INDEX IDX_69F8C408D9816812 ON league_division_puzzle (puzzle_id)');
        $this->addSql('ALTER TABLE league_division_puzzle ADD CONSTRAINT FK_69F8C40858AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_division_puzzle ADD CONSTRAINT FK_69F8C4084C89C107 FOREIGN KEY (league_division_id) REFERENCES league_division (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_division_puzzle ADD CONSTRAINT FK_69F8C408D9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league ADD puzzle_top_times BOOLEAN DEFAULT true NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE league_division_puzzle DROP CONSTRAINT FK_69F8C40858AFC4DE');
        $this->addSql('ALTER TABLE league_division_puzzle DROP CONSTRAINT FK_69F8C4084C89C107');
        $this->addSql('ALTER TABLE league_division_puzzle DROP CONSTRAINT FK_69F8C408D9816812');
        $this->addSql('DROP TABLE league_division_puzzle');
        $this->addSql('ALTER TABLE league DROP puzzle_top_times');
    }
}
