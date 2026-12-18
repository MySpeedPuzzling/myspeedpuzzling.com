<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261218000622 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember that a store subscription began as a free trial and when that trial ended (admin free trial numbers)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE store_subscription ADD free_trial_started_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE store_subscription ADD free_trial_ends_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        // Backfill: the chains still in their trial (offer_phase is the current state only, a trial that already
        // turned paid left no trace - on 2026-12-17 none had, the first app trial ends 2026-12-21)
        $this->addSql("UPDATE store_subscription SET free_trial_started_at = COALESCE(started_at, created_at), free_trial_ends_at = offer_ends_at WHERE offer_phase = 'free_trial'");
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE store_subscription DROP free_trial_started_at');
        $this->addSql('ALTER TABLE store_subscription DROP free_trial_ends_at');
    }
}
