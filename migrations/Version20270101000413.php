<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101000413 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'One person registers the whole pair or team: the places the registration wrote down, a corrected name, and the names of a registration without an account until it is confirmed';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE competition_team_place (renamed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, name_corrected_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, is_picked BOOLEAN DEFAULT false NOT NULL, registration_id UUID NOT NULL, participant_id UUID NOT NULL, asked_player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX competition_team_place_person_unique ON competition_team_place (registration_id, participant_id)');
        $this->addSql('CREATE INDEX IDX_100CFAB5833D8F43 ON competition_team_place (registration_id)');
        $this->addSql('CREATE INDEX IDX_100CFAB59D1C3019 ON competition_team_place (participant_id)');
        $this->addSql('CREATE INDEX IDX_100CFAB5342EAC99 ON competition_team_place (asked_player_id)');
        $this->addSql('ALTER TABLE competition_team_place ADD CONSTRAINT FK_100CFAB5833D8F43 FOREIGN KEY (registration_id) REFERENCES competition_team_registration (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_team_place ADD CONSTRAINT FK_100CFAB59D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_team_place ADD CONSTRAINT FK_100CFAB5342EAC99 FOREIGN KEY (asked_player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_team_registration ADD renamed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE guest_registration ADD teams JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE competition_team_place DROP CONSTRAINT FK_100CFAB5833D8F43');
        $this->addSql('ALTER TABLE competition_team_place DROP CONSTRAINT FK_100CFAB59D1C3019');
        $this->addSql('ALTER TABLE competition_team_place DROP CONSTRAINT FK_100CFAB5342EAC99');
        $this->addSql('DROP TABLE competition_team_place');
        $this->addSql('ALTER TABLE competition_team_registration DROP renamed_at');
        $this->addSql('ALTER TABLE guest_registration DROP teams');
    }
}
