<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217144011 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE live_video_ban (id UUID NOT NULL, banned_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, competition_id UUID NOT NULL, participant_id UUID DEFAULT NULL, player_id UUID DEFAULT NULL, banned_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_227075917B39D312 ON live_video_ban (competition_id)');
        $this->addSql('CREATE INDEX IDX_227075919D1C3019 ON live_video_ban (participant_id)');
        $this->addSql('CREATE INDEX IDX_2270759199E6F5DF ON live_video_ban (player_id)');
        $this->addSql('CREATE INDEX IDX_22707591386B8E7 ON live_video_ban (banned_by_id)');
        $this->addSql('CREATE TABLE live_video_host (id UUID NOT NULL, public_id VARCHAR(32) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, competition_id UUID NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_980F287D7B39D31299E6F5DF ON live_video_host (competition_id, player_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_980F287DB5B48B91 ON live_video_host (public_id)');
        $this->addSql('CREATE INDEX IDX_980F287D7B39D312 ON live_video_host (competition_id)');
        $this->addSql('CREATE INDEX IDX_980F287D99E6F5DF ON live_video_host (player_id)');
        $this->addSql('CREATE TABLE live_video_member (id UUID NOT NULL, custom_participant_id VARCHAR(80) NOT NULL, provider_participant_id VARCHAR(64) NOT NULL, role VARCHAR(16) NOT NULL, name_hash VARCHAR(32) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, room_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FA6CDC3F54177093B7F905C3 ON live_video_member (room_id, custom_participant_id)');
        $this->addSql('CREATE INDEX IDX_FA6CDC3F54177093 ON live_video_member (room_id)');
        $this->addSql('CREATE TABLE live_video_room (id UUID NOT NULL, scope VARCHAR(120) NOT NULL, kind VARCHAR(16) NOT NULL, provider_app_id VARCHAR(64) NOT NULL, provider_meeting_id VARCHAR(64) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, competition_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_25B76A1BAF55D3 ON live_video_room (scope)');
        $this->addSql('CREATE INDEX IDX_25B76A1B7B39D312 ON live_video_room (competition_id)');
        $this->addSql('CREATE TABLE live_video_voice (id UUID NOT NULL, scope VARCHAR(120) NOT NULL, custom_participant_id VARCHAR(80) NOT NULL, allowed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, competition_id UUID NOT NULL, allowed_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_A14F320AF55D3B7F905C3 ON live_video_voice (scope, custom_participant_id)');
        $this->addSql('CREATE INDEX IDX_A14F3207B39D312 ON live_video_voice (competition_id)');
        $this->addSql('CREATE INDEX IDX_A14F32069463ADC ON live_video_voice (allowed_by_id)');
        $this->addSql('ALTER TABLE live_video_ban ADD CONSTRAINT FK_227075917B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE live_video_ban ADD CONSTRAINT FK_227075919D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE live_video_ban ADD CONSTRAINT FK_2270759199E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE live_video_ban ADD CONSTRAINT FK_22707591386B8E7 FOREIGN KEY (banned_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE live_video_host ADD CONSTRAINT FK_980F287D7B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE live_video_host ADD CONSTRAINT FK_980F287D99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE live_video_member ADD CONSTRAINT FK_FA6CDC3F54177093 FOREIGN KEY (room_id) REFERENCES live_video_room (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE live_video_room ADD CONSTRAINT FK_25B76A1B7B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE live_video_voice ADD CONSTRAINT FK_A14F3207B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE live_video_voice ADD CONSTRAINT FK_A14F32069463ADC FOREIGN KEY (allowed_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE live_video_ban DROP CONSTRAINT FK_227075917B39D312');
        $this->addSql('ALTER TABLE live_video_ban DROP CONSTRAINT FK_227075919D1C3019');
        $this->addSql('ALTER TABLE live_video_ban DROP CONSTRAINT FK_2270759199E6F5DF');
        $this->addSql('ALTER TABLE live_video_ban DROP CONSTRAINT FK_22707591386B8E7');
        $this->addSql('ALTER TABLE live_video_host DROP CONSTRAINT FK_980F287D7B39D312');
        $this->addSql('ALTER TABLE live_video_host DROP CONSTRAINT FK_980F287D99E6F5DF');
        $this->addSql('ALTER TABLE live_video_member DROP CONSTRAINT FK_FA6CDC3F54177093');
        $this->addSql('ALTER TABLE live_video_room DROP CONSTRAINT FK_25B76A1B7B39D312');
        $this->addSql('ALTER TABLE live_video_voice DROP CONSTRAINT FK_A14F3207B39D312');
        $this->addSql('ALTER TABLE live_video_voice DROP CONSTRAINT FK_A14F32069463ADC');
        $this->addSql('DROP TABLE live_video_ban');
        $this->addSql('DROP TABLE live_video_host');
        $this->addSql('DROP TABLE live_video_member');
        $this->addSql('DROP TABLE live_video_room');
        $this->addSql('DROP TABLE live_video_voice');
    }
}
