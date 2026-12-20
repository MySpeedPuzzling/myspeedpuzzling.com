<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261220033219 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE online_advance_event (id UUID NOT NULL, device_id VARCHAR(64) NOT NULL, type VARCHAR(32) NOT NULL, client_ms BIGINT NOT NULL, received_at_ms BIGINT NOT NULL, payload JSONB DEFAULT \'{}\' NOT NULL, run_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX online_advance_event_run ON online_advance_event (run_id, client_ms)');
        $this->addSql('CREATE INDEX IDX_90A7705B84E3FEC4 ON online_advance_event (run_id)');
        $this->addSql('CREATE TABLE online_advance_permission (id UUID NOT NULL, given_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, through_link BOOLEAN DEFAULT false NOT NULL, round_id UUID NOT NULL, participant_id UUID NOT NULL, given_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX online_advance_permission_round_participant ON online_advance_permission (round_id, participant_id)');
        $this->addSql('CREATE INDEX IDX_2B2D31A3A6005CA0 ON online_advance_permission (round_id)');
        $this->addSql('CREATE INDEX IDX_2B2D31A39D1C3019 ON online_advance_permission (participant_id)');
        $this->addSql('CREATE INDEX IDX_2B2D31A36EBC53EE ON online_advance_permission (given_by_id)');
        $this->addSql('CREATE TABLE online_advance_request (status VARCHAR(16) NOT NULL, answered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, typed_name VARCHAR(255) NOT NULL, wait_token VARCHAR(32) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, participant_id UUID DEFAULT NULL, round_id UUID NOT NULL, player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_334E1205F49C0DC ON online_advance_request (wait_token)');
        $this->addSql('CREATE INDEX online_advance_request_round_status ON online_advance_request (round_id, status)');
        $this->addSql('CREATE INDEX IDX_334E12059D1C3019 ON online_advance_request (participant_id)');
        $this->addSql('CREATE INDEX IDX_334E1205A6005CA0 ON online_advance_request (round_id)');
        $this->addSql('CREATE INDEX IDX_334E120599E6F5DF ON online_advance_request (player_id)');
        $this->addSql('CREATE TABLE online_advance_run (status VARCHAR(16) NOT NULL, started_at_ms BIGINT DEFAULT NULL, ends_at_ms BIGINT DEFAULT NULL, device_id VARCHAR(64) DEFAULT NULL, sent_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, finished_at_ms BIGINT DEFAULT NULL, reported_pieces INT DEFAULT NULL, reported_measure VARCHAR(16) DEFAULT NULL, note VARCHAR(500) DEFAULT NULL, missing_pictures INT DEFAULT 0 NOT NULL, decided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, reason VARCHAR(500) DEFAULT NULL, accepted_seconds INT DEFAULT NULL, accepted_pieces_placed INT DEFAULT NULL, another_try_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, released_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, release_problem VARCHAR(16) DEFAULT NULL, id UUID NOT NULL, code VARCHAR(8) NOT NULL, code_made_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, decided_by_id UUID DEFAULT NULL, another_try_by_id UUID DEFAULT NULL, online_entry_id UUID NOT NULL, started_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX online_advance_run_entry ON online_advance_run (online_entry_id, created_at)');
        $this->addSql('CREATE INDEX IDX_1AF85168E26B496B ON online_advance_run (decided_by_id)');
        $this->addSql('CREATE INDEX IDX_1AF85168609D74D7 ON online_advance_run (another_try_by_id)');
        $this->addSql('CREATE INDEX IDX_1AF85168E002008A ON online_advance_run (online_entry_id)');
        $this->addSql('CREATE INDEX IDX_1AF851689740C9D5 ON online_advance_run (started_by_id)');
        $this->addSql('ALTER TABLE online_advance_event ADD CONSTRAINT FK_90A7705B84E3FEC4 FOREIGN KEY (run_id) REFERENCES online_advance_run (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_advance_permission ADD CONSTRAINT FK_2B2D31A3A6005CA0 FOREIGN KEY (round_id) REFERENCES competition_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_advance_permission ADD CONSTRAINT FK_2B2D31A39D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_advance_permission ADD CONSTRAINT FK_2B2D31A36EBC53EE FOREIGN KEY (given_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_advance_request ADD CONSTRAINT FK_334E12059D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_advance_request ADD CONSTRAINT FK_334E1205A6005CA0 FOREIGN KEY (round_id) REFERENCES competition_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_advance_request ADD CONSTRAINT FK_334E120599E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_advance_run ADD CONSTRAINT FK_1AF85168E26B496B FOREIGN KEY (decided_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_advance_run ADD CONSTRAINT FK_1AF85168609D74D7 FOREIGN KEY (another_try_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_advance_run ADD CONSTRAINT FK_1AF85168E002008A FOREIGN KEY (online_entry_id) REFERENCES online_entry (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_advance_run ADD CONSTRAINT FK_1AF851689740C9D5 FOREIGN KEY (started_by_id) REFERENCES competition_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_entry_media ADD advance_run_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE online_entry_media ADD CONSTRAINT FK_718505F186792BF8 FOREIGN KEY (advance_run_id) REFERENCES online_advance_run (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_718505F186792BF8 ON online_entry_media (advance_run_id)');
        $this->addSql('ALTER TABLE online_round ADD advance_access VARCHAR(16) DEFAULT \'off\' NOT NULL');
        $this->addSql('ALTER TABLE online_round ADD advance_from DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE online_round ADD advance_token VARCHAR(32) DEFAULT NULL');
        $this->addSql('ALTER TABLE online_round ADD advance_limit SMALLINT DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FA512DE9A87197F8 ON online_round (advance_token)');
        $this->addSql('ALTER TABLE online_timelapse_video ADD advance_run_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE online_timelapse_video ADD CONSTRAINT FK_8FC6DCF786792BF8 FOREIGN KEY (advance_run_id) REFERENCES online_advance_run (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_8FC6DCF786792BF8 ON online_timelapse_video (advance_run_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_advance_event DROP CONSTRAINT FK_90A7705B84E3FEC4');
        $this->addSql('ALTER TABLE online_advance_permission DROP CONSTRAINT FK_2B2D31A3A6005CA0');
        $this->addSql('ALTER TABLE online_advance_permission DROP CONSTRAINT FK_2B2D31A39D1C3019');
        $this->addSql('ALTER TABLE online_advance_permission DROP CONSTRAINT FK_2B2D31A36EBC53EE');
        $this->addSql('ALTER TABLE online_advance_request DROP CONSTRAINT FK_334E12059D1C3019');
        $this->addSql('ALTER TABLE online_advance_request DROP CONSTRAINT FK_334E1205A6005CA0');
        $this->addSql('ALTER TABLE online_advance_request DROP CONSTRAINT FK_334E120599E6F5DF');
        $this->addSql('ALTER TABLE online_advance_run DROP CONSTRAINT FK_1AF85168E26B496B');
        $this->addSql('ALTER TABLE online_advance_run DROP CONSTRAINT FK_1AF85168609D74D7');
        $this->addSql('ALTER TABLE online_advance_run DROP CONSTRAINT FK_1AF85168E002008A');
        $this->addSql('ALTER TABLE online_advance_run DROP CONSTRAINT FK_1AF851689740C9D5');
        $this->addSql('DROP TABLE online_advance_event');
        $this->addSql('DROP TABLE online_advance_permission');
        $this->addSql('DROP TABLE online_advance_request');
        $this->addSql('DROP TABLE online_advance_run');
        $this->addSql('ALTER TABLE online_entry_media DROP CONSTRAINT FK_718505F186792BF8');
        $this->addSql('DROP INDEX IDX_718505F186792BF8');
        $this->addSql('ALTER TABLE online_entry_media DROP advance_run_id');
        $this->addSql('DROP INDEX UNIQ_FA512DE9A87197F8');
        $this->addSql('ALTER TABLE online_round DROP advance_access');
        $this->addSql('ALTER TABLE online_round DROP advance_from');
        $this->addSql('ALTER TABLE online_round DROP advance_token');
        $this->addSql('ALTER TABLE online_round DROP advance_limit');
        $this->addSql('ALTER TABLE online_timelapse_video DROP CONSTRAINT FK_8FC6DCF786792BF8');
        $this->addSql('DROP INDEX IDX_8FC6DCF786792BF8');
        $this->addSql('ALTER TABLE online_timelapse_video DROP advance_run_id');
    }
}
