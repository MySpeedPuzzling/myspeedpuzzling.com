<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206175158 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Puzzle search: search_names_apostrophes - the names holding an apostrophe, for ranking a typed "Cat\'s" first';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE puzzle ADD search_names_apostrophes TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE puzzle DROP search_names_apostrophes');
    }
}
