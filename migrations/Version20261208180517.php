<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261208180517 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Puzzled 2026: player_year_recap (a player\'s stored year facts + public page opt-in) and year_recap_community (the community snapshot)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE player_year_recap (payload JSONB NOT NULL, facts_version INT NOT NULL, computed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, public_page_enabled BOOLEAN DEFAULT false NOT NULL, public_page_enabled_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, year SMALLINT NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_D371B7CA99E6F5DFBB827337 ON player_year_recap (player_id, year)');
        $this->addSql('CREATE INDEX IDX_D371B7CA99E6F5DF ON player_year_recap (player_id)');
        $this->addSql('CREATE TABLE year_recap_community (payload JSONB NOT NULL, facts_version INT NOT NULL, computed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, id UUID NOT NULL, year SMALLINT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_7E3172B9BB827337 ON year_recap_community (year)');
        $this->addSql('ALTER TABLE player_year_recap ADD CONSTRAINT FK_D371B7CA99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE player_year_recap DROP CONSTRAINT FK_D371B7CA99E6F5DF');
        $this->addSql('DROP TABLE player_year_recap');
        $this->addSql('DROP TABLE year_recap_community');
    }
}
