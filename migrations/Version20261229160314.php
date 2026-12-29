<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A puzzle's pictures beside its main one (docs/features/puzzle-pictures.md): one new, empty table. Its foreign keys take a
 * brief lock on puzzle and player.
 *
 * Hand-written: `custom_puzzle_picture_one_box`, at most one box picture per puzzle (docs/database-indexes.md) - every
 * message that changes one holds the puzzle's lock, the index stops anything that goes around it.
 */
final class Version20261229160314 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'puzzle_picture (box picture of a puzzle), custom_puzzle_picture_one_box';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE puzzle_picture (id UUID NOT NULL, kind VARCHAR(16) NOT NULL, path VARCHAR(255) NOT NULL, ratio DOUBLE PRECISION DEFAULT NULL, position SMALLINT NOT NULL, added_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, puzzle_id UUID NOT NULL, added_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_9461377FD9816812 ON puzzle_picture (puzzle_id)');
        $this->addSql('CREATE INDEX IDX_9461377F55B127A4 ON puzzle_picture (added_by_id)');
        $this->addSql("CREATE UNIQUE INDEX custom_puzzle_picture_one_box ON puzzle_picture (puzzle_id) WHERE kind = 'box'");
        $this->addSql('ALTER TABLE puzzle_picture ADD CONSTRAINT FK_9461377FD9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_picture ADD CONSTRAINT FK_9461377F55B127A4 FOREIGN KEY (added_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE puzzle_picture DROP CONSTRAINT FK_9461377FD9816812');
        $this->addSql('ALTER TABLE puzzle_picture DROP CONSTRAINT FK_9461377F55B127A4');
        $this->addSql('DROP TABLE puzzle_picture');
    }
}
