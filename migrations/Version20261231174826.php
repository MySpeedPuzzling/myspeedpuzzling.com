<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261231174826 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE competition_team_registration (team_name VARCHAR(255) DEFAULT NULL, teammates JSONB NOT NULL, paid_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, places SMALLINT NOT NULL, registered_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, team_id UUID DEFAULT NULL, round_id UUID NOT NULL, captain_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_6AF8A7AB296CD8AE ON competition_team_registration (team_id)');
        $this->addSql('CREATE UNIQUE INDEX competition_team_registration_captain_unique ON competition_team_registration (round_id, captain_id)');
        $this->addSql('CREATE INDEX IDX_6AF8A7ABA6005CA0 ON competition_team_registration (round_id)');
        $this->addSql('CREATE INDEX IDX_6AF8A7AB3346729B ON competition_team_registration (captain_id)');
        $this->addSql('ALTER TABLE competition_team_registration ADD CONSTRAINT FK_6AF8A7AB296CD8AE FOREIGN KEY (team_id) REFERENCES competition_team (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_team_registration ADD CONSTRAINT FK_6AF8A7ABA6005CA0 FOREIGN KEY (round_id) REFERENCES competition_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_team_registration ADD CONSTRAINT FK_6AF8A7AB3346729B FOREIGN KEY (captain_id) REFERENCES competition_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_round ADD registers_whole_teams BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_team_registration DROP CONSTRAINT FK_6AF8A7AB296CD8AE');
        $this->addSql('ALTER TABLE competition_team_registration DROP CONSTRAINT FK_6AF8A7ABA6005CA0');
        $this->addSql('ALTER TABLE competition_team_registration DROP CONSTRAINT FK_6AF8A7AB3346729B');
        $this->addSql('DROP TABLE competition_team_registration');
        $this->addSql('ALTER TABLE competition_round DROP registers_whole_teams');
    }
}
