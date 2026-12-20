<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261220135623 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_entry ADD result_photo_decided_by_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE online_entry ADD CONSTRAINT FK_149E5AADE437D7A5 FOREIGN KEY (result_photo_decided_by_id) REFERENCES competition_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_149E5AADE437D7A5 ON online_entry (result_photo_decided_by_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_entry DROP CONSTRAINT FK_149E5AADE437D7A5');
        $this->addSql('DROP INDEX IDX_149E5AADE437D7A5');
        $this->addSql('ALTER TABLE online_entry DROP result_photo_decided_by_id');
    }
}
