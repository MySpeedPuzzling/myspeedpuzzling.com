<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261209184451 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition ADD location_subdivision_code VARCHAR(6) DEFAULT NULL');
        $this->addSql('ALTER TABLE competition_series ADD location_subdivision_code VARCHAR(6) DEFAULT NULL');
        $this->addSql('ALTER TABLE player ADD subdivision_code VARCHAR(6) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition DROP location_subdivision_code');
        $this->addSql('ALTER TABLE competition_series DROP location_subdivision_code');
        $this->addSql('ALTER TABLE player DROP subdivision_code');
    }
}
