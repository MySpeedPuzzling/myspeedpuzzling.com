<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261228194331 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Boxes: names in other languages, and the language of the main name';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE puzzle_box ADD alternative_names JSONB DEFAULT NULL');
        $this->addSql('ALTER TABLE puzzle_box ADD name_language VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE puzzle_box DROP alternative_names');
        $this->addSql('ALTER TABLE puzzle_box DROP name_language');
    }
}
