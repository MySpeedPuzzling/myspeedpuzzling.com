<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261231222741 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE call_measurement_result (id UUID NOT NULL, run_id VARCHAR(12) NOT NULL, mode VARCHAR(16) NOT NULL, codec VARCHAR(8) NOT NULL, detection BOOLEAN NOT NULL, started_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, duration_seconds INT NOT NULL, text TEXT NOT NULL, saved_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, phone_name VARCHAR(100) DEFAULT NULL, battery_before SMALLINT DEFAULT NULL, battery_after SMALLINT DEFAULT NULL, warmth VARCHAR(8) DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_93E0035784E3FEC4 ON call_measurement_result (run_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE call_measurement_result');
    }
}
