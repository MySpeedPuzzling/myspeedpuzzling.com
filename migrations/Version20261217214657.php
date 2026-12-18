<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217214657 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adding together: what a chosen person may do, and who added a puzzle (docs/features/collections/types-and-look.md)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE collection_item ADD added_by_someone_else BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE collection_item ADD earlier_done_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE collection_item ADD earlier_done_by_result_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE collection_item ADD added_by_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE collection_item ADD CONSTRAINT FK_556C09F055B127A4 FOREIGN KEY (added_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_556C09F0CCB1EC89 ON collection_item (earlier_done_by_result_id)');
        $this->addSql('CREATE INDEX IDX_556C09F055B127A4 ON collection_item (added_by_id)');
        $this->addSql('ALTER TABLE collection_viewer ADD level VARCHAR(16) DEFAULT \'see\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE collection_item DROP CONSTRAINT FK_556C09F055B127A4');
        $this->addSql('DROP INDEX IDX_556C09F0CCB1EC89');
        $this->addSql('DROP INDEX IDX_556C09F055B127A4');
        $this->addSql('ALTER TABLE collection_item DROP added_by_someone_else');
        $this->addSql('ALTER TABLE collection_item DROP earlier_done_at');
        $this->addSql('ALTER TABLE collection_item DROP earlier_done_by_result_id');
        $this->addSql('ALTER TABLE collection_item DROP added_by_id');
        $this->addSql('ALTER TABLE collection_viewer DROP level');
    }
}
