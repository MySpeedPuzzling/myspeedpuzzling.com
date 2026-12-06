<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261207000910 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE result_photo (upload_metadata JSONB DEFAULT NULL, id UUID NOT NULL, path VARCHAR(255) NOT NULL, position SMALLINT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, puzzle_solving_time_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_8543D39440440C00 ON result_photo (puzzle_solving_time_id)');
        $this->addSql('ALTER TABLE result_photo ADD CONSTRAINT FK_8543D39440440C00 FOREIGN KEY (puzzle_solving_time_id) REFERENCES puzzle_solving_time (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE result_photo DROP CONSTRAINT FK_8543D39440440C00');
        $this->addSql('DROP TABLE result_photo');
    }
}
