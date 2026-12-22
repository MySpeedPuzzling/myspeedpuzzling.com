<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261221081309 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Online rounds: online_round.asks_ready - whether puzzlers are asked to tap "I\'m ready" (on for every round, docs/features/online-competitions/ready-step.md)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_round ADD asks_ready BOOLEAN DEFAULT true NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_round DROP asks_ready');
    }
}
