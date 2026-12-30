<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261229222833 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Borrow requests of an organization: who on its team answered, and the collection a puzzle was asked from';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE borrow_request_item ADD answered_by_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE borrow_request_item ADD collection_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE borrow_request_item ADD CONSTRAINT FK_904D48602FC55A77 FOREIGN KEY (answered_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE borrow_request_item ADD CONSTRAINT FK_904D4860514956FD FOREIGN KEY (collection_id) REFERENCES collection (id) ON DELETE SET NULL NOT DEFERRABLE');
        // NULL on every ask of a player: partial in place of Doctrine's full indexes (.claude/rules/database.md)
        $this->addSql('CREATE INDEX custom_borrow_item_fk_answered_by ON borrow_request_item (answered_by_id) WHERE answered_by_id IS NOT NULL');
        $this->addSql('CREATE INDEX custom_borrow_item_fk_collection ON borrow_request_item (collection_id) WHERE collection_id IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE borrow_request_item DROP CONSTRAINT FK_904D48602FC55A77');
        $this->addSql('ALTER TABLE borrow_request_item DROP CONSTRAINT FK_904D4860514956FD');
        $this->addSql('DROP INDEX custom_borrow_item_fk_answered_by');
        $this->addSql('DROP INDEX custom_borrow_item_fk_collection');
        $this->addSql('ALTER TABLE borrow_request_item DROP answered_by_id');
        $this->addSql('ALTER TABLE borrow_request_item DROP collection_id');
    }
}
