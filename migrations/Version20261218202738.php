<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218202738 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Online results to the profile: the switch, the link to the added result, the photo and first try of the window after Done (venue-parts.md §1)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE online_profile_result (id UUID NOT NULL, entry_ref VARCHAR(64) NOT NULL, time_id UUID NOT NULL, status VARCHAR(16) NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, reason VARCHAR(64) DEFAULT NULL, seconds INT DEFAULT NULL, pieces_placed INT DEFAULT NULL, first_try BOOLEAN NOT NULL, photo_path VARCHAR(255) DEFAULT NULL, reveals_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, round_id UUID NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX online_profile_result_entry ON online_profile_result (round_id, entry_ref)');
        $this->addSql('CREATE INDEX IDX_CD7AC405A6005CA0 ON online_profile_result (round_id)');
        $this->addSql('CREATE INDEX IDX_CD7AC40599E6F5DF ON online_profile_result (player_id)');
        $this->addSql('ALTER TABLE online_profile_result ADD CONSTRAINT FK_CD7AC405A6005CA0 FOREIGN KEY (round_id) REFERENCES competition_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_profile_result ADD CONSTRAINT FK_CD7AC40599E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_participant ADD online_result_to_profile BOOLEAN DEFAULT NULL');
        $this->addSql('ALTER TABLE online_entry ADD result_photo_choice VARCHAR(8) DEFAULT NULL');
        $this->addSql('ALTER TABLE online_entry ADD result_photo_public BOOLEAN DEFAULT NULL');
        $this->addSql('ALTER TABLE online_entry ADD result_first_try BOOLEAN DEFAULT NULL');
        $this->addSql('ALTER TABLE online_entry ADD result_photo_media_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE online_entry ADD CONSTRAINT FK_149E5AADE02A1057 FOREIGN KEY (result_photo_media_id) REFERENCES online_entry_media (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_149E5AADE02A1057 ON online_entry (result_photo_media_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE online_profile_result DROP CONSTRAINT FK_CD7AC405A6005CA0');
        $this->addSql('ALTER TABLE online_profile_result DROP CONSTRAINT FK_CD7AC40599E6F5DF');
        $this->addSql('DROP TABLE online_profile_result');
        $this->addSql('ALTER TABLE competition_participant DROP online_result_to_profile');
        $this->addSql('ALTER TABLE online_entry DROP CONSTRAINT FK_149E5AADE02A1057');
        $this->addSql('DROP INDEX IDX_149E5AADE02A1057');
        $this->addSql('ALTER TABLE online_entry DROP result_photo_choice');
        $this->addSql('ALTER TABLE online_entry DROP result_photo_public');
        $this->addSql('ALTER TABLE online_entry DROP result_first_try');
        $this->addSql('ALTER TABLE online_entry DROP result_photo_media_id');
    }
}
