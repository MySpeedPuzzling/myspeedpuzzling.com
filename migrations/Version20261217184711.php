<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Whose number a live video participant is, and the event day it is for (LiveVideoMember::$participant, $day)
 */
final class Version20261217184711 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'live_video_member: the participant and the event day a number is for';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE live_video_member ADD day DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE live_video_member ADD participant_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE live_video_member ADD CONSTRAINT FK_FA6CDC3F9D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_FA6CDC3F9D1C3019 ON live_video_member (participant_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE live_video_member DROP CONSTRAINT FK_FA6CDC3F9D1C3019');
        $this->addSql('DROP INDEX IDX_FA6CDC3F9D1C3019');
        $this->addSql('ALTER TABLE live_video_member DROP day');
        $this->addSql('ALTER TABLE live_video_member DROP participant_id');
    }
}
