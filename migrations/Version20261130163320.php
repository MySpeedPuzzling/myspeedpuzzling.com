<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130163320 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Puzzle difficulty counts unfinished results as censored first tries (how many, and whether the score is only a lower bound)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE puzzle_difficulty ADD censored_count INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE puzzle_difficulty ADD is_lower_bound BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE puzzle_difficulty DROP censored_count');
        $this->addSql('ALTER TABLE puzzle_difficulty DROP is_lower_bound');
    }
}
