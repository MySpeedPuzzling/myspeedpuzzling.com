<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Galleries G0 (docs/features/galleries.md §2.2): player galleries (albums and the photo wall), their items and chosen
 * people, photos uploaded to events and the finishes an organiser hid from an event's Community photos. New tables only;
 * their foreign keys take a brief lock on player / puzzle_solving_time / competition.
 *
 * Hand-written: `custom_gallery_one_photo_wall`, at most one photo wall per player (docs/database-indexes.md) - the
 * handlers that create the wall hold a per-owner lock, the index stops anything that goes around it.
 */
final class Version20261207180810 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Galleries foundation: gallery, gallery_item, gallery_viewer, event_photo, event_hidden_result, custom_gallery_one_photo_wall';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE event_hidden_result (id UUID NOT NULL, hidden_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, competition_id UUID NOT NULL, puzzle_solving_time_id UUID NOT NULL, hidden_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_568767B87B39D31240440C00 ON event_hidden_result (competition_id, puzzle_solving_time_id)');
        $this->addSql('CREATE INDEX IDX_568767B87B39D312 ON event_hidden_result (competition_id)');
        $this->addSql('CREATE INDEX IDX_568767B840440C00 ON event_hidden_result (puzzle_solving_time_id)');
        $this->addSql('CREATE INDEX IDX_568767B8750EF4DA ON event_hidden_result (hidden_by_id)');
        $this->addSql('CREATE TABLE event_photo (upload_metadata JSONB DEFAULT NULL, sort INT DEFAULT NULL, hidden_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, removed_by_uploader_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, kind VARCHAR(20) NOT NULL, path VARCHAR(255) NOT NULL, rights_confirmed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, held_for_reveal BOOLEAN DEFAULT false NOT NULL, community_uploader_id UUID DEFAULT NULL, official_uploader_id UUID DEFAULT NULL, hidden_by_id UUID DEFAULT NULL, competition_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_55AC3534B548B0F ON event_photo (path)');
        $this->addSql('CREATE INDEX IDX_55AC35347B39D3123BC4BCD98B8E8428 ON event_photo (competition_id, kind, created_at)');
        $this->addSql('CREATE INDEX IDX_55AC35342571B4E ON event_photo (community_uploader_id)');
        $this->addSql('CREATE INDEX IDX_55AC3534C3ABB37D ON event_photo (official_uploader_id)');
        $this->addSql('CREATE INDEX IDX_55AC3534750EF4DA ON event_photo (hidden_by_id)');
        $this->addSql('CREATE INDEX IDX_55AC35347B39D312 ON event_photo (competition_id)');
        $this->addSql('CREATE TABLE gallery (share_token VARCHAR(22) NOT NULL, link_stopped_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, link_shared_while_private BOOLEAN DEFAULT false NOT NULL, hidden_by_moderators_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, id UUID NOT NULL, source VARCHAR(20) NOT NULL, title VARCHAR(80) DEFAULT NULL, description VARCHAR(500) DEFAULT NULL, visibility VARCHAR(20) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, cover_solving_time_id UUID DEFAULT NULL, owner_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_472B783AD6594DD6 ON gallery (share_token)');
        $this->addSql('CREATE INDEX IDX_472B783A7E3C61F95F8A7F73 ON gallery (owner_id, source)');
        $this->addSql('CREATE INDEX IDX_472B783A1BD30282 ON gallery (cover_solving_time_id)');
        $this->addSql('CREATE INDEX IDX_472B783A7E3C61F9 ON gallery (owner_id)');
        $this->addSql('CREATE TABLE gallery_item (id UUID NOT NULL, sort INT NOT NULL, added_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, gallery_id UUID NOT NULL, puzzle_solving_time_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_8C040D924E7AF8F5124F222 ON gallery_item (gallery_id, sort)');
        $this->addSql('CREATE INDEX IDX_8C040D9240440C00 ON gallery_item (puzzle_solving_time_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_8C040D924E7AF8F40440C00 ON gallery_item (gallery_id, puzzle_solving_time_id)');
        $this->addSql('CREATE INDEX IDX_8C040D924E7AF8F ON gallery_item (gallery_id)');
        $this->addSql('CREATE TABLE gallery_viewer (id UUID NOT NULL, added_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, owner_id UUID NOT NULL, gallery_id UUID NOT NULL, viewer_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_A1DF40F76C59C752 ON gallery_viewer (viewer_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_A1DF40F74E7AF8F6C59C752 ON gallery_viewer (gallery_id, viewer_id)');
        $this->addSql('CREATE INDEX IDX_A1DF40F77E3C61F9 ON gallery_viewer (owner_id)');
        $this->addSql('CREATE INDEX IDX_A1DF40F74E7AF8F ON gallery_viewer (gallery_id)');
        $this->addSql('ALTER TABLE event_hidden_result ADD CONSTRAINT FK_568767B87B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_hidden_result ADD CONSTRAINT FK_568767B840440C00 FOREIGN KEY (puzzle_solving_time_id) REFERENCES puzzle_solving_time (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_hidden_result ADD CONSTRAINT FK_568767B8750EF4DA FOREIGN KEY (hidden_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_photo ADD CONSTRAINT FK_55AC35342571B4E FOREIGN KEY (community_uploader_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_photo ADD CONSTRAINT FK_55AC3534C3ABB37D FOREIGN KEY (official_uploader_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_photo ADD CONSTRAINT FK_55AC3534750EF4DA FOREIGN KEY (hidden_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE event_photo ADD CONSTRAINT FK_55AC35347B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE gallery ADD CONSTRAINT FK_472B783A1BD30282 FOREIGN KEY (cover_solving_time_id) REFERENCES puzzle_solving_time (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE gallery ADD CONSTRAINT FK_472B783A7E3C61F9 FOREIGN KEY (owner_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE gallery_item ADD CONSTRAINT FK_8C040D924E7AF8F FOREIGN KEY (gallery_id) REFERENCES gallery (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE gallery_item ADD CONSTRAINT FK_8C040D9240440C00 FOREIGN KEY (puzzle_solving_time_id) REFERENCES puzzle_solving_time (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE gallery_viewer ADD CONSTRAINT FK_A1DF40F77E3C61F9 FOREIGN KEY (owner_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE gallery_viewer ADD CONSTRAINT FK_A1DF40F74E7AF8F FOREIGN KEY (gallery_id) REFERENCES gallery (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE gallery_viewer ADD CONSTRAINT FK_A1DF40F76C59C752 FOREIGN KEY (viewer_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql("CREATE UNIQUE INDEX custom_gallery_one_photo_wall ON gallery (owner_id) WHERE source = 'photo_wall'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX custom_gallery_one_photo_wall');
        $this->addSql('ALTER TABLE event_hidden_result DROP CONSTRAINT FK_568767B87B39D312');
        $this->addSql('ALTER TABLE event_hidden_result DROP CONSTRAINT FK_568767B840440C00');
        $this->addSql('ALTER TABLE event_hidden_result DROP CONSTRAINT FK_568767B8750EF4DA');
        $this->addSql('ALTER TABLE event_photo DROP CONSTRAINT FK_55AC35342571B4E');
        $this->addSql('ALTER TABLE event_photo DROP CONSTRAINT FK_55AC3534C3ABB37D');
        $this->addSql('ALTER TABLE event_photo DROP CONSTRAINT FK_55AC3534750EF4DA');
        $this->addSql('ALTER TABLE event_photo DROP CONSTRAINT FK_55AC35347B39D312');
        $this->addSql('ALTER TABLE gallery DROP CONSTRAINT FK_472B783A1BD30282');
        $this->addSql('ALTER TABLE gallery DROP CONSTRAINT FK_472B783A7E3C61F9');
        $this->addSql('ALTER TABLE gallery_item DROP CONSTRAINT FK_8C040D924E7AF8F');
        $this->addSql('ALTER TABLE gallery_item DROP CONSTRAINT FK_8C040D9240440C00');
        $this->addSql('ALTER TABLE gallery_viewer DROP CONSTRAINT FK_A1DF40F77E3C61F9');
        $this->addSql('ALTER TABLE gallery_viewer DROP CONSTRAINT FK_A1DF40F74E7AF8F');
        $this->addSql('ALTER TABLE gallery_viewer DROP CONSTRAINT FK_A1DF40F76C59C752');
        $this->addSql('DROP TABLE event_hidden_result');
        $this->addSql('DROP TABLE event_photo');
        $this->addSql('DROP TABLE gallery');
        $this->addSql('DROP TABLE gallery_item');
        $this->addSql('DROP TABLE gallery_viewer');
    }
}
