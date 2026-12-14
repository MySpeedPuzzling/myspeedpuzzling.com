<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213112648 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'App analytics: plain daily counts (app_metric_day), active players per web device in the daily summary';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE app_metric_day (id UUID NOT NULL, day DATE NOT NULL, metric VARCHAR(32) NOT NULL, device VARCHAR(16) NOT NULL, segment VARCHAR(64) NOT NULL, value INT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_AC776A30E5A0299087D62EE392FB68E1881F565 ON app_metric_day (day, metric, device, segment)');
        $this->addSql('ALTER TABLE activity_daily_summary ADD active_web_ios INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE activity_daily_summary ADD active_web_android INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE activity_daily_summary ADD active_web_computer INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE app_metric_day');
        $this->addSql('ALTER TABLE activity_daily_summary DROP active_web_ios');
        $this->addSql('ALTER TABLE activity_daily_summary DROP active_web_android');
        $this->addSql('ALTER TABLE activity_daily_summary DROP active_web_computer');
    }
}
