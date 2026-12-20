<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261219001900 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Online venue F2: cameras in the lounge (online_lounge_camera)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE online_lounge_camera (id UUID NOT NULL, scope VARCHAR(120) NOT NULL, custom_participant_id VARCHAR(80) DEFAULT NULL, shown_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, presence_round_id VARCHAR(36) DEFAULT NULL, presence_key VARCHAR(80) DEFAULT NULL, stopped_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, competition_id UUID NOT NULL, participant_id UUID NOT NULL, stopped_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX online_lounge_camera_shown_at ON online_lounge_camera (shown_at)');
        $this->addSql('CREATE UNIQUE INDEX online_lounge_camera_scope_participant ON online_lounge_camera (scope, participant_id)');
        $this->addSql('CREATE INDEX IDX_22A5C4597B39D312 ON online_lounge_camera (competition_id)');
        $this->addSql('CREATE INDEX IDX_22A5C4599D1C3019 ON online_lounge_camera (participant_id)');
        $this->addSql('CREATE INDEX IDX_22A5C4599C2F63E2 ON online_lounge_camera (stopped_by_id)');
        $this->addSql('ALTER TABLE online_lounge_camera ADD CONSTRAINT FK_22A5C4597B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_lounge_camera ADD CONSTRAINT FK_22A5C4599D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_lounge_camera ADD CONSTRAINT FK_22A5C4599C2F63E2 FOREIGN KEY (stopped_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_lounge_camera DROP CONSTRAINT FK_22A5C4597B39D312');
        $this->addSql('ALTER TABLE online_lounge_camera DROP CONSTRAINT FK_22A5C4599D1C3019');
        $this->addSql('ALTER TABLE online_lounge_camera DROP CONSTRAINT FK_22A5C4599C2F63E2');
        $this->addSql('DROP TABLE online_lounge_camera');
    }
}
