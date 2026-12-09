<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261209131305 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE feed_daily_stats (id UUID NOT NULL, day DATE NOT NULL, platform VARCHAR(10) NOT NULL, chip VARCHAR(16) NOT NULL, metric VARCHAR(40) NOT NULL, count INT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_C3E8773DE5A029903952D0CBAA29BCBB87D62EE3 ON feed_daily_stats (day, platform, chip, metric)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE feed_daily_stats');
    }
}
