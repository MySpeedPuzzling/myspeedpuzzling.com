<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261209210831 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Online competitions join link (join-link.md §2): join token, round join/camera/confirmation settings, team captain row, auto confirmation time, co-puzzler invites';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE competition_join_invite (answered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, answer VARCHAR(16) DEFAULT NULL, id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, participant_round_id UUID NOT NULL, invited_player_id UUID NOT NULL, invited_by_player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_47AD228FA841D95D ON competition_join_invite (participant_round_id)');
        $this->addSql('CREATE INDEX IDX_47AD228FD913F371 ON competition_join_invite (invited_player_id)');
        $this->addSql('CREATE INDEX IDX_47AD228F4548B505 ON competition_join_invite (invited_by_player_id)');
        $this->addSql('ALTER TABLE competition_join_invite ADD CONSTRAINT FK_47AD228FA841D95D FOREIGN KEY (participant_round_id) REFERENCES competition_participant_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_join_invite ADD CONSTRAINT FK_47AD228FD913F371 FOREIGN KEY (invited_player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_join_invite ADD CONSTRAINT FK_47AD228F4548B505 FOREIGN KEY (invited_by_player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition ADD online_join_token VARCHAR(32) DEFAULT NULL');
        $this->addSql('ALTER TABLE competition ADD online_join_token_created_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_B50A2CB1DA562CD0 ON competition (online_join_token)');
        $this->addSql('ALTER TABLE competition_team ADD online_captain_round_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE competition_team ADD CONSTRAINT FK_CAA3380D3BC406F2 FOREIGN KEY (online_captain_round_id) REFERENCES competition_participant_round (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_CAA3380D3BC406F2 ON competition_team (online_captain_round_id)');
        $this->addSql('ALTER TABLE online_entry ADD auto_confirmed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE online_round ADD join_open BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE online_round ADD join_closes VARCHAR(16) DEFAULT \'at_start\' NOT NULL');
        $this->addSql('ALTER TABLE online_round ADD camera_mode VARCHAR(16) DEFAULT \'required\' NOT NULL');
        $this->addSql('ALTER TABLE online_round ADD confirmation VARCHAR(16) DEFAULT \'review\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_join_invite DROP CONSTRAINT FK_47AD228FA841D95D');
        $this->addSql('ALTER TABLE competition_join_invite DROP CONSTRAINT FK_47AD228FD913F371');
        $this->addSql('ALTER TABLE competition_join_invite DROP CONSTRAINT FK_47AD228F4548B505');
        $this->addSql('DROP TABLE competition_join_invite');
        $this->addSql('DROP INDEX UNIQ_B50A2CB1DA562CD0');
        $this->addSql('ALTER TABLE competition DROP online_join_token');
        $this->addSql('ALTER TABLE competition DROP online_join_token_created_at');
        $this->addSql('ALTER TABLE competition_team DROP CONSTRAINT FK_CAA3380D3BC406F2');
        $this->addSql('DROP INDEX IDX_CAA3380D3BC406F2');
        $this->addSql('ALTER TABLE competition_team DROP online_captain_round_id');
        $this->addSql('ALTER TABLE online_entry DROP auto_confirmed_at');
        $this->addSql('ALTER TABLE online_round DROP join_open');
        $this->addSql('ALTER TABLE online_round DROP join_closes');
        $this->addSql('ALTER TABLE online_round DROP camera_mode');
        $this->addSql('ALTER TABLE online_round DROP confirmation');
    }
}
