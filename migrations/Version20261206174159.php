<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Home collection - the foundation (docs/features/collections/home-collection/implementation-plan.md "F"): the number of
 * copies on a collection item, the photos of a copy, "Previously owned", the players a collection is shared with and
 * the public photos of a listing.
 *
 * Generated against a database built from the committed migrations, then by hand (.claude/rules/database.md):
 * - Doctrine's full index on an FK column that leads another index of the same table is not created (DBAL assumes the
 *   implicit one when it reads the database back): collection_viewer (collection_id), previously_owned_puzzle
 *   (player_id), sell_swap_list_item_photo (listing_id);
 * - copy_photo's two parent columns get partial `custom_*` indexes instead of Doctrine's full ones (each row has one
 *   parent, the other column is NULL), plus a check that exactly one parent is set;
 * - `custom_collection_viewer_main`: one row per owner and viewer for the main collection (collection_id IS NULL - a
 *   unique constraint never compares two NULLs as equal).
 * New tables only, so nothing here waits on a lock of a busy table; `ALTER TABLE collection_item ADD copies ... DEFAULT
 * 1 NOT NULL` is a metadata-only change on Postgres 11+.
 */
final class Version20261206174159 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Home collection foundation: copies, copy photos, previously owned, collection viewers, listing photos';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE collection_viewer (id UUID NOT NULL, added_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, owner_id UUID NOT NULL, collection_id UUID DEFAULT NULL, viewer_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_F17954A36C59C752 ON collection_viewer (viewer_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_F17954A3514956FD6C59C752 ON collection_viewer (collection_id, viewer_id)');
        $this->addSql('CREATE INDEX IDX_F17954A37E3C61F9 ON collection_viewer (owner_id)');
        $this->addSql('CREATE TABLE copy_photo (id UUID NOT NULL, path TEXT NOT NULL, thumbnail_path TEXT NOT NULL, position SMALLINT NOT NULL, caption VARCHAR(80) DEFAULT NULL, upload_metadata JSONB DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID NOT NULL, collection_item_id UUID DEFAULT NULL, previously_owned_puzzle_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_A06D543F99E6F5DF ON copy_photo (player_id)');
        $this->addSql('CREATE TABLE previously_owned_puzzle (custom_values JSONB DEFAULT NULL, id UUID NOT NULL, copies INT NOT NULL, comment TEXT DEFAULT NULL, collection_names JSONB NOT NULL, owned_since TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, left_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, how VARCHAR(20) NOT NULL, player_id UUID NOT NULL, puzzle_id UUID NOT NULL, sold_swapped_item_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_FDFAAD4D99E6F5DF3702546E ON previously_owned_puzzle (player_id, left_at)');
        $this->addSql('CREATE INDEX IDX_FDFAAD4DD9816812 ON previously_owned_puzzle (puzzle_id)');
        $this->addSql('CREATE INDEX IDX_FDFAAD4D5E0BE512 ON previously_owned_puzzle (sold_swapped_item_id)');
        $this->addSql('CREATE TABLE sell_swap_list_item_photo (id UUID NOT NULL, path TEXT NOT NULL, position SMALLINT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, listing_id UUID NOT NULL, copy_photo_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_A71D5DEAD4619D1A462CE4F5 ON sell_swap_list_item_photo (listing_id, position)');
        $this->addSql('CREATE INDEX IDX_A71D5DEAA4A2E288 ON sell_swap_list_item_photo (copy_photo_id)');
        $this->addSql('ALTER TABLE collection_viewer ADD CONSTRAINT FK_F17954A37E3C61F9 FOREIGN KEY (owner_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE collection_viewer ADD CONSTRAINT FK_F17954A3514956FD FOREIGN KEY (collection_id) REFERENCES collection (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE collection_viewer ADD CONSTRAINT FK_F17954A36C59C752 FOREIGN KEY (viewer_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE copy_photo ADD CONSTRAINT FK_A06D543F99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE copy_photo ADD CONSTRAINT FK_A06D543F4643208F FOREIGN KEY (collection_item_id) REFERENCES collection_item (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE copy_photo ADD CONSTRAINT FK_A06D543F58C202F8 FOREIGN KEY (previously_owned_puzzle_id) REFERENCES previously_owned_puzzle (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE previously_owned_puzzle ADD CONSTRAINT FK_FDFAAD4D99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE previously_owned_puzzle ADD CONSTRAINT FK_FDFAAD4DD9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE previously_owned_puzzle ADD CONSTRAINT FK_FDFAAD4D5E0BE512 FOREIGN KEY (sold_swapped_item_id) REFERENCES sold_swapped_item (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE sell_swap_list_item_photo ADD CONSTRAINT FK_A71D5DEAD4619D1A FOREIGN KEY (listing_id) REFERENCES sell_swap_list_item (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE sell_swap_list_item_photo ADD CONSTRAINT FK_A71D5DEAA4A2E288 FOREIGN KEY (copy_photo_id) REFERENCES copy_photo (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE collection_item ADD copies INT DEFAULT 1 NOT NULL');

        // The photos of one item in their order ("Your copy"), and the photos of a "Previously owned" entry
        $this->addSql('CREATE INDEX custom_copy_photo_item_position ON copy_photo (collection_item_id, position) WHERE collection_item_id IS NOT NULL');
        $this->addSql('CREATE INDEX custom_copy_photo_fk_previously_owned ON copy_photo (previously_owned_puzzle_id) WHERE previously_owned_puzzle_id IS NOT NULL');
        $this->addSql('ALTER TABLE copy_photo ADD CONSTRAINT custom_copy_photo_one_parent CHECK (num_nonnulls(collection_item_id, previously_owned_puzzle_id) = 1)');
        // "Is this stored object still referenced?" (GetStoredFileReferences - every photo removed, the daily prune of
        // private/copies/ in batches): a lookup by key, never a scan
        $this->addSql('CREATE INDEX custom_copy_photo_path ON copy_photo (path)');
        $this->addSql('CREATE INDEX custom_copy_photo_thumbnail_path ON copy_photo (thumbnail_path)');
        $this->addSql('CREATE INDEX custom_listing_photo_path ON sell_swap_list_item_photo (path)');
        // One row per owner and viewer for the main collection
        $this->addSql('CREATE UNIQUE INDEX custom_collection_viewer_main ON collection_viewer (owner_id, viewer_id) WHERE collection_id IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE collection_viewer DROP CONSTRAINT FK_F17954A37E3C61F9');
        $this->addSql('ALTER TABLE collection_viewer DROP CONSTRAINT FK_F17954A3514956FD');
        $this->addSql('ALTER TABLE collection_viewer DROP CONSTRAINT FK_F17954A36C59C752');
        $this->addSql('ALTER TABLE copy_photo DROP CONSTRAINT FK_A06D543F99E6F5DF');
        $this->addSql('ALTER TABLE copy_photo DROP CONSTRAINT FK_A06D543F4643208F');
        $this->addSql('ALTER TABLE copy_photo DROP CONSTRAINT FK_A06D543F58C202F8');
        $this->addSql('ALTER TABLE previously_owned_puzzle DROP CONSTRAINT FK_FDFAAD4D99E6F5DF');
        $this->addSql('ALTER TABLE previously_owned_puzzle DROP CONSTRAINT FK_FDFAAD4DD9816812');
        $this->addSql('ALTER TABLE previously_owned_puzzle DROP CONSTRAINT FK_FDFAAD4D5E0BE512');
        $this->addSql('ALTER TABLE sell_swap_list_item_photo DROP CONSTRAINT FK_A71D5DEAD4619D1A');
        $this->addSql('ALTER TABLE sell_swap_list_item_photo DROP CONSTRAINT FK_A71D5DEAA4A2E288');
        $this->addSql('DROP TABLE collection_viewer');
        $this->addSql('DROP TABLE copy_photo');
        $this->addSql('DROP TABLE previously_owned_puzzle');
        $this->addSql('DROP TABLE sell_swap_list_item_photo');
        $this->addSql('ALTER TABLE collection_item DROP copies');
    }
}
