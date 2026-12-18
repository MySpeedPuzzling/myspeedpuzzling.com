<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Time-lapse videos (docs/features/online-competitions/venue.md §5 "As built: G, pull request 2"): one row per online
 * entry and run, its MP4 an online_entry_media row of the kind `timelapse_video`.
 */
final class Version20261218145834 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Online time-lapse videos (one per entry and run)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE online_timelapse_video (status VARCHAR(16) NOT NULL, attempts INT NOT NULL, finished_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, failure VARCHAR(32) DEFAULT NULL, frames INT DEFAULT NULL, duration_ms INT DEFAULT NULL, shared_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, run_started_at_ms BIGINT NOT NULL, claimed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, media_id UUID DEFAULT NULL, online_entry_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_8FC6DCF7EA9FDD75 ON online_timelapse_video (media_id)');
        $this->addSql('CREATE UNIQUE INDEX online_timelapse_video_run ON online_timelapse_video (online_entry_id, run_started_at_ms)');
        $this->addSql('CREATE INDEX IDX_8FC6DCF7E002008A ON online_timelapse_video (online_entry_id)');
        $this->addSql('ALTER TABLE online_timelapse_video ADD CONSTRAINT FK_8FC6DCF7EA9FDD75 FOREIGN KEY (media_id) REFERENCES online_entry_media (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_timelapse_video ADD CONSTRAINT FK_8FC6DCF7E002008A FOREIGN KEY (online_entry_id) REFERENCES online_entry (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE online_timelapse_video DROP CONSTRAINT FK_8FC6DCF7EA9FDD75');
        $this->addSql('ALTER TABLE online_timelapse_video DROP CONSTRAINT FK_8FC6DCF7E002008A');
        $this->addSql('DROP TABLE online_timelapse_video');
    }
}
