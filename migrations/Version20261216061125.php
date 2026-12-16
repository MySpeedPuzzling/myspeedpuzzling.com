<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261216061125 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE month_recap_card (hidden_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, shared_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, left_in_peace_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, month DATE NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_23C99E0999E6F5DF8EB61006 ON month_recap_card (player_id, month)');
        $this->addSql('CREATE INDEX IDX_23C99E0999E6F5DF ON month_recap_card (player_id)');
        $this->addSql('ALTER TABLE month_recap_card ADD CONSTRAINT FK_23C99E0999E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE month_recap_card DROP CONSTRAINT FK_23C99E0999E6F5DF');
        $this->addSql('DROP TABLE month_recap_card');
    }
}
