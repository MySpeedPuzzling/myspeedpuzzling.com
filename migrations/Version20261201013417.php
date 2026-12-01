<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261201013417 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Artists in puzzle change requests: proposed_artists + original_artists (docs/features/artists/README.md)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE puzzle_change_request ADD proposed_artists JSONB DEFAULT NULL');
        $this->addSql('ALTER TABLE puzzle_change_request ADD original_artists JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE puzzle_change_request DROP proposed_artists');
        $this->addSql('ALTER TABLE puzzle_change_request DROP original_artists');
    }
}
