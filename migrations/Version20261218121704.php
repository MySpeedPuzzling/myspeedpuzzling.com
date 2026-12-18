<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261218121704 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Online venue time-lapse (venue.md §5): a participant\'s time-lapse consent, the run of a time-lapse chunk';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_participant ADD online_timelapse_consent_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE online_entry_media ADD run_started_at_ms BIGINT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_participant DROP online_timelapse_consent_at');
        $this->addSql('ALTER TABLE online_entry_media DROP run_started_at_ms');
    }
}
