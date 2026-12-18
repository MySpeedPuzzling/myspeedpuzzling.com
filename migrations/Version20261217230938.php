<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217230938 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Who played a pair\'s/team\'s official result (competition_team.result_line_up)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE competition_team ADD result_line_up VARCHAR(20) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE competition_team DROP result_line_up');
    }
}
