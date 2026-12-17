<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217132256 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE collection ADD icon VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE collection ADD color VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE player ADD collection_icon VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE player ADD collection_color VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE collection DROP icon');
        $this->addSql('ALTER TABLE collection DROP color');
        $this->addSql('ALTER TABLE player DROP collection_icon');
        $this->addSql('ALTER TABLE player DROP collection_color');
    }
}
