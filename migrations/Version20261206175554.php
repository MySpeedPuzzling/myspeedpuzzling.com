<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261206175554 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'puzzle.picture_confirmed_fingerprint: a moderator found the picture fine ("Check the picture" on Puzzles needing improvement)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE puzzle ADD picture_confirmed_fingerprint VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE puzzle DROP picture_confirmed_fingerprint');
    }
}
