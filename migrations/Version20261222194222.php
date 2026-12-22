<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261222194222 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE puzzle_box (id UUID NOT NULL, name VARCHAR(255) NOT NULL, ean VARCHAR(255) DEFAULT NULL, puzzles_count SMALLINT NOT NULL, confirmed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, confirmed_by_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE TABLE puzzle_box_item (id UUID NOT NULL, position SMALLINT NOT NULL, label VARCHAR(60) DEFAULT NULL, whole_as_one BOOLEAN DEFAULT false NOT NULL, puzzle_box_id UUID NOT NULL, puzzle_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX puzzle_box_item_unique ON puzzle_box_item (puzzle_box_id, puzzle_id)');
        $this->addSql('CREATE INDEX IDX_BD2384466A9B4C69 ON puzzle_box_item (puzzle_box_id)');
        $this->addSql('CREATE INDEX IDX_BD238446D9816812 ON puzzle_box_item (puzzle_id)');
        $this->addSql('CREATE TABLE puzzle_box_separation (id UUID NOT NULL, decided_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, decided_by_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE TABLE puzzle_box_separation_item (id UUID NOT NULL, separation_id UUID NOT NULL, puzzle_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX puzzle_box_separation_item_unique ON puzzle_box_separation_item (separation_id, puzzle_id)');
        $this->addSql('CREATE INDEX IDX_9758C2BD4EFED3F ON puzzle_box_separation_item (separation_id)');
        $this->addSql('CREATE INDEX IDX_9758C2BD9816812 ON puzzle_box_separation_item (puzzle_id)');
        $this->addSql('ALTER TABLE puzzle_box_item ADD CONSTRAINT FK_BD2384466A9B4C69 FOREIGN KEY (puzzle_box_id) REFERENCES puzzle_box (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_box_item ADD CONSTRAINT FK_BD238446D9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_box_separation_item ADD CONSTRAINT FK_9758C2BD4EFED3F FOREIGN KEY (separation_id) REFERENCES puzzle_box_separation (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_box_separation_item ADD CONSTRAINT FK_9758C2BD9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE puzzle_box_item DROP CONSTRAINT FK_BD2384466A9B4C69');
        $this->addSql('ALTER TABLE puzzle_box_item DROP CONSTRAINT FK_BD238446D9816812');
        $this->addSql('ALTER TABLE puzzle_box_separation_item DROP CONSTRAINT FK_9758C2BD4EFED3F');
        $this->addSql('ALTER TABLE puzzle_box_separation_item DROP CONSTRAINT FK_9758C2BD9816812');
        $this->addSql('DROP TABLE puzzle_box');
        $this->addSql('DROP TABLE puzzle_box_item');
        $this->addSql('DROP TABLE puzzle_box_separation');
        $this->addSql('DROP TABLE puzzle_box_separation_item');
    }
}
