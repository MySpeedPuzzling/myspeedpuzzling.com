<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * "Eva wants to puzzle with you" (docs/features/stopwatch.md "The invitation"): the switch "Others can start a stopwatch with me",
 * and when somebody on the list of a stopwatch was told. Both are added with a constant default, so no table is rewritten
 */
final class Version20270101061025 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Invitations to a shared stopwatch: player.allow_stopwatch_invitations, stopwatch_person.invited_at - docs/features/stopwatch.md';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE player ADD allow_stopwatch_invitations BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('ALTER TABLE stopwatch_person ADD invited_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE player DROP allow_stopwatch_invitations');
        $this->addSql('ALTER TABLE stopwatch_person DROP invited_at');
    }
}
