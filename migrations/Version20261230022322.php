<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261230022322 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE unlisted_ownership ADD collection_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE unlisted_ownership ALTER import_row_id DROP NOT NULL');
        $this->addSql('ALTER TABLE unlisted_ownership ADD CONSTRAINT FK_D85EC268514956FD FOREIGN KEY (collection_id) REFERENCES collection (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_D85EC268514956FD ON unlisted_ownership (collection_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE unlisted_ownership DROP CONSTRAINT FK_D85EC268514956FD');
        $this->addSql('DROP INDEX IDX_D85EC268514956FD');
        $this->addSql('ALTER TABLE unlisted_ownership DROP collection_id');
        $this->addSql('ALTER TABLE unlisted_ownership ALTER import_row_id SET NOT NULL');
    }
}
