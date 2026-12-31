<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261231122511 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE stopwatch DROP CONSTRAINT fk_e7c8f822d9816812');
        $this->addSql('ALTER TABLE stopwatch ADD CONSTRAINT FK_E7C8F822D9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE stopwatch DROP CONSTRAINT FK_E7C8F822D9816812');
        $this->addSql('ALTER TABLE stopwatch ADD CONSTRAINT fk_e7c8f822d9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }
}
