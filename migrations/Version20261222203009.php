<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261222203009 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE puzzle_box_suggestion (status VARCHAR(255) NOT NULL, decided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, decided_by_id UUID DEFAULT NULL, id UUID NOT NULL, suggested_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, puzzle_ids JSONB NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_9F7996E77B00651C ON puzzle_box_suggestion (status)');
        $this->addSql('CREATE TABLE puzzle_box_suggestion_voice (id UUID NOT NULL, source VARCHAR(255) NOT NULL, said_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, suggestion_id UUID NOT NULL, player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_D8BC5DF6A41BB822 ON puzzle_box_suggestion_voice (suggestion_id)');
        $this->addSql('CREATE INDEX IDX_D8BC5DF699E6F5DF ON puzzle_box_suggestion_voice (player_id)');
        $this->addSql('ALTER TABLE puzzle_box_suggestion_voice ADD CONSTRAINT FK_D8BC5DF6A41BB822 FOREIGN KEY (suggestion_id) REFERENCES puzzle_box_suggestion (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_box_suggestion_voice ADD CONSTRAINT FK_D8BC5DF699E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE puzzle_box_suggestion_voice DROP CONSTRAINT FK_D8BC5DF6A41BB822');
        $this->addSql('ALTER TABLE puzzle_box_suggestion_voice DROP CONSTRAINT FK_D8BC5DF699E6F5DF');
        $this->addSql('DROP TABLE puzzle_box_suggestion');
        $this->addSql('DROP TABLE puzzle_box_suggestion_voice');
    }
}
