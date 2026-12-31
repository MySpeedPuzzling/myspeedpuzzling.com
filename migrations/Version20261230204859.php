<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261230204859 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE competition_team_wish (declined_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, name VARCHAR(255) NOT NULL, asked_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, added_as_id UUID DEFAULT NULL, team_id UUID NOT NULL, player_id UUID DEFAULT NULL, asked_by_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_ADD0CCD07DACBD10 ON competition_team_wish (added_as_id)');
        $this->addSql('CREATE INDEX IDX_ADD0CCD0296CD8AE ON competition_team_wish (team_id)');
        $this->addSql('CREATE INDEX IDX_ADD0CCD099E6F5DF ON competition_team_wish (player_id)');
        $this->addSql('CREATE INDEX IDX_ADD0CCD04F7A72E4 ON competition_team_wish (asked_by_id)');
        $this->addSql('ALTER TABLE competition_team_wish ADD CONSTRAINT FK_ADD0CCD07DACBD10 FOREIGN KEY (added_as_id) REFERENCES competition_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_team_wish ADD CONSTRAINT FK_ADD0CCD0296CD8AE FOREIGN KEY (team_id) REFERENCES competition_team (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_team_wish ADD CONSTRAINT FK_ADD0CCD099E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_team_wish ADD CONSTRAINT FK_ADD0CCD04F7A72E4 FOREIGN KEY (asked_by_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_team_wish DROP CONSTRAINT FK_ADD0CCD07DACBD10');
        $this->addSql('ALTER TABLE competition_team_wish DROP CONSTRAINT FK_ADD0CCD0296CD8AE');
        $this->addSql('ALTER TABLE competition_team_wish DROP CONSTRAINT FK_ADD0CCD099E6F5DF');
        $this->addSql('ALTER TABLE competition_team_wish DROP CONSTRAINT FK_ADD0CCD04F7A72E4');
        $this->addSql('DROP TABLE competition_team_wish');
    }
}
