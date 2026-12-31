<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261231151948 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE round_card (revision INT NOT NULL, said_phase VARCHAR(255) DEFAULT NULL, said_clock VARCHAR(64) DEFAULT NULL, said_hash VARCHAR(40) DEFAULT NULL, said_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, next_look_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, round_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_B3A38973A6005CA0 ON round_card (round_id)');
        $this->addSql('CREATE INDEX IDX_B3A38973517D7812 ON round_card (next_look_at)');
        $this->addSql('ALTER TABLE round_card ADD CONSTRAINT FK_B3A38973A6005CA0 FOREIGN KEY (round_id) REFERENCES competition_round (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE round_card DROP CONSTRAINT FK_B3A38973A6005CA0');
        $this->addSql('DROP TABLE round_card');
    }
}
