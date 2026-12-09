<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261209211239 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '"Want it" removal, release 2: result_reaction.puzzle_id (+ its FK and index) - applause never used it; production and the sandbox held no want rows (docs/features/home-feed/phase-3-reactions-share.md)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE result_reaction DROP CONSTRAINT fk_3d21814d9816812');
        $this->addSql('DROP INDEX idx_3d21814d9816812');
        $this->addSql('ALTER TABLE result_reaction DROP puzzle_id');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE result_reaction ADD puzzle_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE result_reaction ADD CONSTRAINT fk_3d21814d9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX idx_3d21814d9816812 ON result_reaction (puzzle_id)');
    }
}
