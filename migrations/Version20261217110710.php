<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217110710 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE collection_item ADD done_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE collection_item ADD done_by_result_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE collection_item ADD open_since TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_556C09F01FD7D49E ON collection_item (done_by_result_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX IDX_556C09F01FD7D49E');
        $this->addSql('ALTER TABLE collection_item DROP done_at');
        $this->addSql('ALTER TABLE collection_item DROP done_by_result_id');
        $this->addSql('ALTER TABLE collection_item DROP open_since');
    }
}
