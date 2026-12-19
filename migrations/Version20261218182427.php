<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261218182427 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE online_lounge (chat VARCHAR(16) NOT NULL, hands_forced BOOLEAN DEFAULT false NOT NULL, closed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, kept_open BOOLEAN DEFAULT false NOT NULL, id UUID NOT NULL, scope VARCHAR(120) NOT NULL, competition_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_24074183AF55D3 ON online_lounge (scope)');
        $this->addSql('CREATE INDEX IDX_240741837B39D312 ON online_lounge (competition_id)');
        $this->addSql('CREATE TABLE online_message_report (answer VARCHAR(16) DEFAULT NULL, answered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, escalated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, content_report_id UUID DEFAULT NULL, id UUID NOT NULL, text VARCHAR(500) NOT NULL, reported_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, answered_by_id UUID DEFAULT NULL, message_id UUID NOT NULL, reporter_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX online_message_report_once ON online_message_report (message_id, reporter_id)');
        $this->addSql('CREATE INDEX IDX_453288FA2FC55A77 ON online_message_report (answered_by_id)');
        $this->addSql('CREATE INDEX IDX_453288FA537A1329 ON online_message_report (message_id)');
        $this->addSql('CREATE INDEX IDX_453288FAE1CFE6F5 ON online_message_report (reporter_id)');
        $this->addSql('CREATE TABLE online_moderation_action (id UUID NOT NULL, scope VARCHAR(120) NOT NULL, action VARCHAR(32) NOT NULL, happened_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, competition_id UUID NOT NULL, host_id UUID DEFAULT NULL, participant_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX online_moderation_action_scope ON online_moderation_action (scope, happened_at)');
        $this->addSql('CREATE INDEX online_moderation_action_happened_at ON online_moderation_action (happened_at)');
        $this->addSql('CREATE INDEX IDX_74A9536E7B39D312 ON online_moderation_action (competition_id)');
        $this->addSql('CREATE INDEX IDX_74A9536E1FB8D185 ON online_moderation_action (host_id)');
        $this->addSql('CREATE INDEX IDX_74A9536E9D1C3019 ON online_moderation_action (participant_id)');
        $this->addSql('CREATE TABLE online_raised_hand (id UUID NOT NULL, scope VARCHAR(120) NOT NULL, raised_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, competition_id UUID NOT NULL, participant_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX online_raised_hand_scope_participant ON online_raised_hand (scope, participant_id)');
        $this->addSql('CREATE INDEX IDX_48CEB8C07B39D312 ON online_raised_hand (competition_id)');
        $this->addSql('CREATE INDEX IDX_48CEB8C09D1C3019 ON online_raised_hand (participant_id)');
        $this->addSql('ALTER TABLE online_lounge ADD CONSTRAINT FK_240741837B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_message_report ADD CONSTRAINT FK_453288FA2FC55A77 FOREIGN KEY (answered_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_message_report ADD CONSTRAINT FK_453288FA537A1329 FOREIGN KEY (message_id) REFERENCES online_message (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_message_report ADD CONSTRAINT FK_453288FAE1CFE6F5 FOREIGN KEY (reporter_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_moderation_action ADD CONSTRAINT FK_74A9536E7B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_moderation_action ADD CONSTRAINT FK_74A9536E1FB8D185 FOREIGN KEY (host_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_moderation_action ADD CONSTRAINT FK_74A9536E9D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_raised_hand ADD CONSTRAINT FK_48CEB8C07B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_raised_hand ADD CONSTRAINT FK_48CEB8C09D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE live_video_voice ADD presence_round_id VARCHAR(36) DEFAULT NULL');
        $this->addSql('ALTER TABLE live_video_voice ADD presence_key VARCHAR(80) DEFAULT NULL');
        $this->addSql('ALTER TABLE live_video_voice ADD participant_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE live_video_voice ADD CONSTRAINT FK_A14F3209D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_A14F3209D1C3019 ON live_video_voice (participant_id)');
        $this->addSql('ALTER TABLE online_message ADD deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE online_message ADD scope VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE online_message ADD scope_seq BIGINT DEFAULT NULL');
        $this->addSql('ALTER TABLE online_message ADD deleted_by_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE online_message ADD recipient_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE online_message ALTER text TYPE VARCHAR(500)');
        $this->addSql('ALTER TABLE online_message ADD CONSTRAINT FK_872BE381C76F1F52 FOREIGN KEY (deleted_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_message ADD CONSTRAINT FK_872BE381E92F8F78 FOREIGN KEY (recipient_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE UNIQUE INDEX online_message_scope_seq ON online_message (scope, scope_seq)');
        $this->addSql('CREATE INDEX IDX_872BE381C76F1F52 ON online_message (deleted_by_id)');
        $this->addSql('CREATE INDEX IDX_872BE381E92F8F78 ON online_message (recipient_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_lounge DROP CONSTRAINT FK_240741837B39D312');
        $this->addSql('ALTER TABLE online_message_report DROP CONSTRAINT FK_453288FA2FC55A77');
        $this->addSql('ALTER TABLE online_message_report DROP CONSTRAINT FK_453288FA537A1329');
        $this->addSql('ALTER TABLE online_message_report DROP CONSTRAINT FK_453288FAE1CFE6F5');
        $this->addSql('ALTER TABLE online_moderation_action DROP CONSTRAINT FK_74A9536E7B39D312');
        $this->addSql('ALTER TABLE online_moderation_action DROP CONSTRAINT FK_74A9536E1FB8D185');
        $this->addSql('ALTER TABLE online_moderation_action DROP CONSTRAINT FK_74A9536E9D1C3019');
        $this->addSql('ALTER TABLE online_raised_hand DROP CONSTRAINT FK_48CEB8C07B39D312');
        $this->addSql('ALTER TABLE online_raised_hand DROP CONSTRAINT FK_48CEB8C09D1C3019');
        $this->addSql('DROP TABLE online_lounge');
        $this->addSql('DROP TABLE online_message_report');
        $this->addSql('DROP TABLE online_moderation_action');
        $this->addSql('DROP TABLE online_raised_hand');
        $this->addSql('ALTER TABLE live_video_voice DROP CONSTRAINT FK_A14F3209D1C3019');
        $this->addSql('DROP INDEX IDX_A14F3209D1C3019');
        $this->addSql('ALTER TABLE live_video_voice DROP presence_round_id');
        $this->addSql('ALTER TABLE live_video_voice DROP presence_key');
        $this->addSql('ALTER TABLE live_video_voice DROP participant_id');
        $this->addSql('ALTER TABLE online_message DROP CONSTRAINT FK_872BE381C76F1F52');
        $this->addSql('ALTER TABLE online_message DROP CONSTRAINT FK_872BE381E92F8F78');
        $this->addSql('DROP INDEX online_message_scope_seq');
        $this->addSql('DROP INDEX IDX_872BE381C76F1F52');
        $this->addSql('DROP INDEX IDX_872BE381E92F8F78');
        $this->addSql('ALTER TABLE online_message DROP deleted_at');
        $this->addSql('ALTER TABLE online_message DROP scope');
        $this->addSql('ALTER TABLE online_message DROP scope_seq');
        $this->addSql('ALTER TABLE online_message DROP deleted_by_id');
        $this->addSql('ALTER TABLE online_message DROP recipient_id');
        $this->addSql('ALTER TABLE online_message ALTER text TYPE VARCHAR(300)');
    }
}
