<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Artists (docs/features/artists/README.md, phase 1): `artist` with every profile column later phases need,
 * `puzzle_artist` (a puzzle's artists in order) and `artist_slug_redirect`.
 *
 * Doctrine also wanted a single-column index on each foreign key of `puzzle_artist`; both are left out - puzzle_id
 * leads the primary key, artist_id leads (artist_id, puzzle_id). Mirrored in tests/bootstrap.php.
 */
final class Version20261201002804 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Artists: artist, puzzle_artist, artist_slug_redirect';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE artist (links JSONB DEFAULT \'[]\' NOT NULL, photo VARCHAR(255) DEFAULT NULL, bio TEXT DEFAULT NULL, country_code VARCHAR(2) DEFAULT NULL, id UUID NOT NULL, name VARCHAR(120) NOT NULL, name_key VARCHAR(255) NOT NULL, slug VARCHAR(255) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, added_by_player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_15996878E85A347 ON artist (name_key)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_1599687989D9B62 ON artist (slug)');
        $this->addSql('CREATE INDEX IDX_15996873EDBBB76 ON artist (added_by_player_id)');
        $this->addSql('CREATE TABLE artist_slug_redirect (slug VARCHAR(255) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, artist_id UUID NOT NULL, PRIMARY KEY (slug))');
        $this->addSql('CREATE INDEX IDX_FA3BF5DB7970CF8 ON artist_slug_redirect (artist_id)');
        $this->addSql('CREATE TABLE puzzle_artist (position INT NOT NULL, puzzle_id UUID NOT NULL, artist_id UUID NOT NULL, PRIMARY KEY (puzzle_id, artist_id))');
        $this->addSql('CREATE INDEX IDX_B3D5A1D1B7970CF8D9816812 ON puzzle_artist (artist_id, puzzle_id)');
        $this->addSql('ALTER TABLE artist ADD CONSTRAINT FK_15996873EDBBB76 FOREIGN KEY (added_by_player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE artist_slug_redirect ADD CONSTRAINT FK_FA3BF5DB7970CF8 FOREIGN KEY (artist_id) REFERENCES artist (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_artist ADD CONSTRAINT FK_B3D5A1D1D9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_artist ADD CONSTRAINT FK_B3D5A1D1B7970CF8 FOREIGN KEY (artist_id) REFERENCES artist (id) NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE artist DROP CONSTRAINT FK_15996873EDBBB76');
        $this->addSql('ALTER TABLE artist_slug_redirect DROP CONSTRAINT FK_FA3BF5DB7970CF8');
        $this->addSql('ALTER TABLE puzzle_artist DROP CONSTRAINT FK_B3D5A1D1D9816812');
        $this->addSql('ALTER TABLE puzzle_artist DROP CONSTRAINT FK_B3D5A1D1B7970CF8');
        $this->addSql('DROP TABLE artist');
        $this->addSql('DROP TABLE artist_slug_redirect');
        $this->addSql('DROP TABLE puzzle_artist');
    }
}
