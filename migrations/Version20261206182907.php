<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Puzzle search: the punctuation key search_names_loose (every name holding punctuation once more without it, spaced
 * and dropped - "spiderman" finds "Spider-Man") and its trigram index custom_puzzle_search_names_loose_trgm, which the
 * search's condition needs (an OR branch without an index would make the planner read every puzzle). The column is
 * empty when the index is built; myspeedpuzzling:rebuild-puzzle-search-keys fills it.
 */
final class Version20261206182907 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Puzzle search: search_names_loose + custom_puzzle_search_names_loose_trgm - punctuation need not be typed as the name writes it';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE puzzle ADD search_names_loose TEXT DEFAULT NULL');
        $this->addSql('CREATE INDEX custom_puzzle_search_names_loose_trgm ON puzzle USING GIN (search_names_loose gin_trgm_ops)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS custom_puzzle_search_names_loose_trgm');
        $this->addSql('ALTER TABLE puzzle DROP search_names_loose');
    }
}
