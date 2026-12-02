<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261202063007 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Activity analytics: web / iOS / Android split (docs/features/activity-analytics.md "Platform split")';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE activity_daily_summary ADD active_web INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE activity_daily_summary ADD active_ios INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE activity_daily_summary ADD active_android INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE player_activity_day ADD seen_web BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('ALTER TABLE player_activity_day ADD seen_ios BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE player_activity_day ADD seen_android BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE activity_daily_summary DROP active_web');
        $this->addSql('ALTER TABLE activity_daily_summary DROP active_ios');
        $this->addSql('ALTER TABLE activity_daily_summary DROP active_android');
        $this->addSql('ALTER TABLE player_activity_day DROP seen_web');
        $this->addSql('ALTER TABLE player_activity_day DROP seen_ios');
        $this->addSql('ALTER TABLE player_activity_day DROP seen_android');
    }
}
