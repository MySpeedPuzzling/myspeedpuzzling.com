<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * "Who sees the plan" of a league's puzzle plan (docs/features/leagues/puzzle-plan.md): who is shown the plan's puzzles.
 * A constant default - existing leagues keep their plan to their organisers, and no table is rewritten.
 */
final class Version20261217074649 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'League: who sees the puzzle plan (default: organisers only)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE league ADD plan_visibility VARCHAR(16) DEFAULT \'organisers\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE league DROP plan_visibility');
    }
}
