<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261207032617 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Result photos 2/4: result_media (Show to others), player default, the reported photo of a content report';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE result_media (photos_public BOOLEAN NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, puzzle_solving_time_id UUID NOT NULL, PRIMARY KEY (puzzle_solving_time_id))');
        $this->addSql('ALTER TABLE result_media ADD CONSTRAINT FK_FBD8F68040440C00 FOREIGN KEY (puzzle_solving_time_id) REFERENCES puzzle_solving_time (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE content_report ADD photo_path VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE player ADD show_new_result_photos BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE result_media DROP CONSTRAINT FK_FBD8F68040440C00');
        $this->addSql('DROP TABLE result_media');
        $this->addSql('ALTER TABLE content_report DROP photo_path');
        $this->addSql('ALTER TABLE player DROP show_new_result_photos');
    }
}
