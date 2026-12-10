<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261210212954 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE result_comment ADD reply_to_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE result_comment ADD CONSTRAINT FK_F64DD088FFDF7169 FOREIGN KEY (reply_to_id) REFERENCES result_comment (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_F64DD088FFDF7169 ON result_comment (reply_to_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE result_comment DROP CONSTRAINT FK_F64DD088FFDF7169');
        $this->addSql('DROP INDEX IDX_F64DD088FFDF7169');
        $this->addSql('ALTER TABLE result_comment DROP reply_to_id');
    }
}
