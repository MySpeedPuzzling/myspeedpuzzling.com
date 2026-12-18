<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Organization collections (docs/features/collections/organization-collections.md): a collection belongs to an
 * organization, the club's loans and the asks to borrow from a club. The organization columns are NULL on nearly every
 * row, so their foreign keys get partial `custom_*` indexes instead of Doctrine's full ones; two are covered by an index
 * they lead and get none (database.md "Foreign keys that are nearly always NULL").
 */
final class Version20261218082820 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Organization collections: collection, lent_puzzle, lent_puzzle_transfer, borrow_request(_item) get organization_id';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE borrow_request ADD organization_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE borrow_request ALTER owner_id DROP NOT NULL');
        $this->addSql('ALTER TABLE borrow_request ADD CONSTRAINT FK_6567891B32C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE UNIQUE INDEX borrow_request_send_organization_unique ON borrow_request (send_id, organization_id)');
        $this->addSql('CREATE INDEX custom_borrow_request_fk_organization ON borrow_request (organization_id) WHERE organization_id IS NOT NULL');
        $this->addSql('ALTER TABLE borrow_request_item ADD organization_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE borrow_request_item ALTER owner_id DROP NOT NULL');
        $this->addSql('ALTER TABLE borrow_request_item ADD CONSTRAINT FK_904D486032C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE INDEX borrow_request_item_organization_puzzle ON borrow_request_item (organization_id, puzzle_id)');
        // One waiting ask per asker, club and puzzle - the club twin of custom_borrow_item_one_waiting
        $this->addSql("CREATE UNIQUE INDEX custom_borrow_item_one_waiting_club ON borrow_request_item (asker_id, organization_id, puzzle_id) WHERE status = 'waiting' AND organization_id IS NOT NULL");
        $this->addSql('ALTER TABLE collection ADD organization_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE collection ADD CONSTRAINT FK_FC4D653232C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id) NOT DEFERRABLE');
        $this->addSql('CREATE INDEX custom_collection_fk_organization ON collection (organization_id) WHERE organization_id IS NOT NULL');
        $this->addSql('ALTER TABLE lent_puzzle ADD organization_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE lent_puzzle ADD CONSTRAINT FK_FCC5585932C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id) NOT DEFERRABLE');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FCC5585932C8A3DED9816812 ON lent_puzzle (organization_id, puzzle_id)');
        $this->addSql('ALTER TABLE lent_puzzle_transfer ADD organization_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE lent_puzzle_transfer ADD CONSTRAINT FK_CAB390B032C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX custom_lent_puzzle_transfer_fk_organization ON lent_puzzle_transfer (organization_id) WHERE organization_id IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE borrow_request DROP CONSTRAINT FK_6567891B32C8A3DE');
        $this->addSql('DROP INDEX borrow_request_send_organization_unique');
        $this->addSql('DROP INDEX custom_borrow_request_fk_organization');
        $this->addSql('ALTER TABLE borrow_request DROP organization_id');
        $this->addSql('ALTER TABLE borrow_request ALTER owner_id SET NOT NULL');
        $this->addSql('ALTER TABLE borrow_request_item DROP CONSTRAINT FK_904D486032C8A3DE');
        $this->addSql('DROP INDEX borrow_request_item_organization_puzzle');
        $this->addSql('DROP INDEX custom_borrow_item_one_waiting_club');
        $this->addSql('ALTER TABLE borrow_request_item DROP organization_id');
        $this->addSql('ALTER TABLE borrow_request_item ALTER owner_id SET NOT NULL');
        $this->addSql('ALTER TABLE collection DROP CONSTRAINT FK_FC4D653232C8A3DE');
        $this->addSql('DROP INDEX custom_collection_fk_organization');
        $this->addSql('ALTER TABLE collection DROP organization_id');
        $this->addSql('ALTER TABLE lent_puzzle DROP CONSTRAINT FK_FCC5585932C8A3DE');
        $this->addSql('DROP INDEX UNIQ_FCC5585932C8A3DED9816812');
        $this->addSql('ALTER TABLE lent_puzzle DROP organization_id');
        $this->addSql('ALTER TABLE lent_puzzle_transfer DROP CONSTRAINT FK_CAB390B032C8A3DE');
        $this->addSql('DROP INDEX custom_lent_puzzle_transfer_fk_organization');
        $this->addSql('ALTER TABLE lent_puzzle_transfer DROP organization_id');
    }
}
