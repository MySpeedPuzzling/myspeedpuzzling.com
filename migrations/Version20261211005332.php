<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261211005332 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Comments on results: the read mark of a thread per participant (result_comment_read)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE result_comment_read (id UUID NOT NULL, read_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID NOT NULL, solving_time_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX result_comment_read_unique ON result_comment_read (player_id, solving_time_id)');
        // No separate (player_id) index: the unique (player_id, solving_time_id) index serves the FK's cascade lookup (.claude/rules/database.md)
        $this->addSql('CREATE INDEX IDX_58142B1ED6B05C60 ON result_comment_read (solving_time_id)');
        $this->addSql('ALTER TABLE result_comment_read ADD CONSTRAINT FK_58142B1E99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE result_comment_read ADD CONSTRAINT FK_58142B1ED6B05C60 FOREIGN KEY (solving_time_id) REFERENCES puzzle_solving_time (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE result_comment_read DROP CONSTRAINT FK_58142B1E99E6F5DF');
        $this->addSql('ALTER TABLE result_comment_read DROP CONSTRAINT FK_58142B1ED6B05C60');
        $this->addSql('DROP TABLE result_comment_read');
    }
}
