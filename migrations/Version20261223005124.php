<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223005124 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Boxes with several puzzles: the picture of the box';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE puzzle_box ADD image VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE puzzle_box DROP image');
    }
}
