<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261204073508 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE league_week_round ADD place VARCHAR(80) DEFAULT NULL');
        $this->addSql('ALTER TABLE league_week_round ADD league_group_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE league_week_round ADD CONSTRAINT FK_6F7C933DD9EF31F4 FOREIGN KEY (league_group_id) REFERENCES league_group (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_6F7C933DD9EF31F4 ON league_week_round (league_group_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE league_week_round DROP CONSTRAINT FK_6F7C933DD9EF31F4');
        $this->addSql('DROP INDEX IDX_6F7C933DD9EF31F4');
        $this->addSql('ALTER TABLE league_week_round DROP place');
        $this->addSql('ALTER TABLE league_week_round DROP league_group_id');
    }
}
