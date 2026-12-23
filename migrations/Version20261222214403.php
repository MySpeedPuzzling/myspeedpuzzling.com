<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261222214403 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'League managers: people who manage one league without being on the team of its home';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE league_manager (id UUID NOT NULL, added_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, league_id UUID NOT NULL, player_id UUID NOT NULL, added_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_438D3CC899E6F5DF ON league_manager (player_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_438D3CC858AFC4DE99E6F5DF ON league_manager (league_id, player_id)');
        $this->addSql('CREATE INDEX IDX_438D3CC858AFC4DE ON league_manager (league_id)');
        $this->addSql('CREATE INDEX IDX_438D3CC855B127A4 ON league_manager (added_by_id)');
        $this->addSql('ALTER TABLE league_manager ADD CONSTRAINT FK_438D3CC858AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_manager ADD CONSTRAINT FK_438D3CC899E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_manager ADD CONSTRAINT FK_438D3CC855B127A4 FOREIGN KEY (added_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE league_manager DROP CONSTRAINT FK_438D3CC858AFC4DE');
        $this->addSql('ALTER TABLE league_manager DROP CONSTRAINT FK_438D3CC899E6F5DF');
        $this->addSql('ALTER TABLE league_manager DROP CONSTRAINT FK_438D3CC855B127A4');
        $this->addSql('DROP TABLE league_manager');
    }
}
