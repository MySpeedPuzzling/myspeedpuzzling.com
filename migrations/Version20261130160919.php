<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130160919 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Unfinished results keep their time limit (their PPM) - filled for the existing ones from their round';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE puzzle_solving_time ADD time_limit_seconds INT DEFAULT NULL');

        // Data (Jan, 2026-11-30): the unfinished results recorded before the column get their round's limit - the time
        // limit is the same for everyone in the round (docs/features/competitions-management/unfinished-results-plan.md)
        // As UnfinishedResultsFollowRoundLimit does: without a later total their time spent is that limit; a row whose
        // later total is within the round's limit now (the limit changed since) keeps what it had
        $this->addSql('UPDATE puzzle_solving_time pst SET time_limit_seconds = r.minutes_limit * 60, seconds_spent = COALESCE(pst.finished_later_seconds, r.minutes_limit * 60) FROM competition_round r WHERE r.id = pst.competition_round_id AND pst.pieces_placed IS NOT NULL AND pst.seconds_to_solve IS NULL AND pst.time_limit_seconds IS NULL AND r.minutes_limit IS NOT NULL AND (pst.finished_later_seconds IS NULL OR pst.finished_later_seconds > r.minutes_limit * 60)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE puzzle_solving_time DROP time_limit_seconds');
    }
}
