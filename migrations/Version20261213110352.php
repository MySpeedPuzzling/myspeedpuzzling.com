<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213110352 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'App analytics: player_app, result_entry, sign-up device, web device of a day, who bills a membership day';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE player_app (id UUID NOT NULL, platform VARCHAR(16) NOT NULL, first_seen_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, last_seen_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, first_version VARCHAR(48) DEFAULT NULL, last_version VARCHAR(48) DEFAULT NULL, started_as VARCHAR(16) DEFAULT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_B44F31ECCD1C199E ON player_app (first_seen_at)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_B44F31EC99E6F5DF3952D0CB ON player_app (player_id, platform)');
        $this->addSql('CREATE INDEX IDX_B44F31EC99E6F5DF ON player_app (player_id)');
        $this->addSql('CREATE TABLE result_entry (result_id UUID NOT NULL, device VARCHAR(16) NOT NULL, added_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (result_id))');
        $this->addSql('CREATE INDEX IDX_BAD5CAFC3C0744D1 ON result_entry (added_at)');
        $this->addSql('CREATE INDEX IDX_BAD5CAFC99E6F5DF ON result_entry (player_id)');
        $this->addSql('ALTER TABLE player_app ADD CONSTRAINT FK_B44F31EC99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE result_entry ADD CONSTRAINT FK_BAD5CAFC99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE membership_day ADD billed_by VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE player ADD registered_from VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE player_activity_day ADD seen_web_ios BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE player_activity_day ADD seen_web_android BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE player_activity_day ADD seen_web_computer BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE player_app DROP CONSTRAINT FK_B44F31EC99E6F5DF');
        $this->addSql('ALTER TABLE result_entry DROP CONSTRAINT FK_BAD5CAFC99E6F5DF');
        $this->addSql('DROP TABLE player_app');
        $this->addSql('DROP TABLE result_entry');
        $this->addSql('ALTER TABLE membership_day DROP billed_by');
        $this->addSql('ALTER TABLE player DROP registered_from');
        $this->addSql('ALTER TABLE player_activity_day DROP seen_web_ios');
        $this->addSql('ALTER TABLE player_activity_day DROP seen_web_android');
        $this->addSql('ALTER TABLE player_activity_day DROP seen_web_computer');
    }
}
