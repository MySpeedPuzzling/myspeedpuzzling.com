<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261207063353 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Missed barcode scans (ean_scan_miss) - docs/features/barcode-scanner/scan-misses.md';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE ean_scan_miss (id UUID NOT NULL, ean VARCHAR(14) NOT NULL, surface VARCHAR(32) NOT NULL, platform VARCHAR(16) NOT NULL, input VARCHAR(16) DEFAULT NULL, scanned_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_948093B899E6F5DF67B1C660C7D40C1C ON ean_scan_miss (player_id, ean, scanned_at)');
        $this->addSql('CREATE INDEX IDX_948093B867B1C660 ON ean_scan_miss (ean)');
        $this->addSql('CREATE INDEX IDX_948093B8C7D40C1C ON ean_scan_miss (scanned_at)');
        $this->addSql('CREATE INDEX IDX_948093B899E6F5DF ON ean_scan_miss (player_id)');
        $this->addSql('ALTER TABLE ean_scan_miss ADD CONSTRAINT FK_948093B899E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE ean_scan_miss DROP CONSTRAINT FK_948093B899E6F5DF');
        $this->addSql('DROP TABLE ean_scan_miss');
    }
}
