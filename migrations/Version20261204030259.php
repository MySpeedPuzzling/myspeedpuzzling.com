<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261204030259 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Leagues: league, divisions, sides, weeks, week rounds, teams, tickets, participant links, entry links';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE league (rules JSONB NOT NULL, id UUID NOT NULL, name VARCHAR(80) NOT NULL, slug VARCHAR(100) NOT NULL, category VARCHAR(16) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, description TEXT DEFAULT NULL, published_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, series_id UUID DEFAULT NULL, organization_id UUID DEFAULT NULL, created_by_player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_3EB4C318989D9B62 ON league (slug)');
        $this->addSql('CREATE INDEX IDX_3EB4C3185278319C ON league (series_id)');
        $this->addSql('CREATE INDEX IDX_3EB4C31832C8A3DE ON league (organization_id)');
        $this->addSql('CREATE INDEX IDX_3EB4C318C3E3F0B2 ON league (created_by_player_id)');
        $this->addSql('CREATE TABLE league_division (id UUID NOT NULL, name VARCHAR(60) NOT NULL, position SMALLINT NOT NULL, league_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_37ACAFA758AFC4DE ON league_division (league_id)');
        $this->addSql('CREATE TABLE league_entrant (id UUID NOT NULL, name VARCHAR(255) NOT NULL, source VARCHAR(16) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, removed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, league_id UUID NOT NULL, division_id UUID DEFAULT NULL, group_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_E7D2B76458AFC4DE ON league_entrant (league_id)');
        $this->addSql('CREATE INDEX IDX_E7D2B76441859289 ON league_entrant (division_id)');
        $this->addSql('CREATE INDEX IDX_E7D2B764FE54D947 ON league_entrant (group_id)');
        $this->addSql('CREATE TABLE league_entrant_link (id UUID NOT NULL, kind VARCHAR(16) NOT NULL, via VARCHAR(16) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, substitute BOOLEAN DEFAULT false NOT NULL, league_id UUID NOT NULL, entrant_id UUID NOT NULL, participant_id UUID NOT NULL, created_by_player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX league_entrant_link_unique ON league_entrant_link (league_id, participant_id, entrant_id)');
        $this->addSql('CREATE INDEX IDX_18ACCA3158AFC4DE ON league_entrant_link (league_id)');
        $this->addSql('CREATE INDEX IDX_18ACCA318BFF9D26 ON league_entrant_link (entrant_id)');
        $this->addSql('CREATE INDEX IDX_18ACCA319D1C3019 ON league_entrant_link (participant_id)');
        $this->addSql('CREATE INDEX IDX_18ACCA31C3E3F0B2 ON league_entrant_link (created_by_player_id)');
        $this->addSql('CREATE TABLE league_entrant_ticket (id UUID NOT NULL, external_id VARCHAR(100) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, league_id UUID NOT NULL, entrant_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX league_entrant_ticket_unique ON league_entrant_ticket (league_id, external_id)');
        $this->addSql('CREATE INDEX IDX_AE3854A358AFC4DE ON league_entrant_ticket (league_id)');
        $this->addSql('CREATE INDEX IDX_AE3854A38BFF9D26 ON league_entrant_ticket (entrant_id)');
        $this->addSql('CREATE TABLE league_entry_link (id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, substitute BOOLEAN DEFAULT false NOT NULL, league_id UUID NOT NULL, participant_round_id UUID DEFAULT NULL, team_id UUID DEFAULT NULL, entrant_id UUID DEFAULT NULL, week_id UUID DEFAULT NULL, created_by_player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX league_entry_link_participant_round_unique ON league_entry_link (league_id, participant_round_id)');
        $this->addSql('CREATE UNIQUE INDEX league_entry_link_team_unique ON league_entry_link (league_id, team_id)');
        $this->addSql('CREATE INDEX IDX_F3B7516858AFC4DE ON league_entry_link (league_id)');
        $this->addSql('CREATE INDEX IDX_F3B75168A841D95D ON league_entry_link (participant_round_id)');
        $this->addSql('CREATE INDEX IDX_F3B75168296CD8AE ON league_entry_link (team_id)');
        $this->addSql('CREATE INDEX IDX_F3B751688BFF9D26 ON league_entry_link (entrant_id)');
        $this->addSql('CREATE INDEX IDX_F3B75168C86F3B2F ON league_entry_link (week_id)');
        $this->addSql('CREATE INDEX IDX_F3B75168C3E3F0B2 ON league_entry_link (created_by_player_id)');
        $this->addSql('CREATE TABLE league_group (id UUID NOT NULL, name VARCHAR(60) NOT NULL, position SMALLINT NOT NULL, league_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_1A2DABF358AFC4DE ON league_group (league_id)');
        $this->addSql('CREATE TABLE league_week (id UUID NOT NULL, position SMALLINT NOT NULL, name VARCHAR(60) DEFAULT NULL, starts_on DATE DEFAULT NULL, counts BOOLEAN DEFAULT true NOT NULL, league_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_B185C9C158AFC4DE ON league_week (league_id)');
        $this->addSql('CREATE TABLE league_week_round (id UUID NOT NULL, make_up BOOLEAN DEFAULT false NOT NULL, week_id UUID NOT NULL, round_id UUID NOT NULL, league_division_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_6F7C933DC86F3B2F ON league_week_round (week_id)');
        $this->addSql('CREATE INDEX IDX_6F7C933DA6005CA0 ON league_week_round (round_id)');
        $this->addSql('CREATE INDEX IDX_6F7C933D4C89C107 ON league_week_round (league_division_id)');
        $this->addSql('ALTER TABLE league ADD CONSTRAINT FK_3EB4C3185278319C FOREIGN KEY (series_id) REFERENCES competition_series (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league ADD CONSTRAINT FK_3EB4C31832C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league ADD CONSTRAINT FK_3EB4C318C3E3F0B2 FOREIGN KEY (created_by_player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_division ADD CONSTRAINT FK_37ACAFA758AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entrant ADD CONSTRAINT FK_E7D2B76458AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entrant ADD CONSTRAINT FK_E7D2B76441859289 FOREIGN KEY (division_id) REFERENCES league_division (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entrant ADD CONSTRAINT FK_E7D2B764FE54D947 FOREIGN KEY (group_id) REFERENCES league_group (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entrant_link ADD CONSTRAINT FK_18ACCA3158AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entrant_link ADD CONSTRAINT FK_18ACCA318BFF9D26 FOREIGN KEY (entrant_id) REFERENCES league_entrant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entrant_link ADD CONSTRAINT FK_18ACCA319D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entrant_link ADD CONSTRAINT FK_18ACCA31C3E3F0B2 FOREIGN KEY (created_by_player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entrant_ticket ADD CONSTRAINT FK_AE3854A358AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entrant_ticket ADD CONSTRAINT FK_AE3854A38BFF9D26 FOREIGN KEY (entrant_id) REFERENCES league_entrant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entry_link ADD CONSTRAINT FK_F3B7516858AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entry_link ADD CONSTRAINT FK_F3B75168A841D95D FOREIGN KEY (participant_round_id) REFERENCES competition_participant_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entry_link ADD CONSTRAINT FK_F3B75168296CD8AE FOREIGN KEY (team_id) REFERENCES competition_team (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entry_link ADD CONSTRAINT FK_F3B751688BFF9D26 FOREIGN KEY (entrant_id) REFERENCES league_entrant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entry_link ADD CONSTRAINT FK_F3B75168C86F3B2F FOREIGN KEY (week_id) REFERENCES league_week (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_entry_link ADD CONSTRAINT FK_F3B75168C3E3F0B2 FOREIGN KEY (created_by_player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_group ADD CONSTRAINT FK_1A2DABF358AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_week ADD CONSTRAINT FK_B185C9C158AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_week_round ADD CONSTRAINT FK_6F7C933DC86F3B2F FOREIGN KEY (week_id) REFERENCES league_week (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_week_round ADD CONSTRAINT FK_6F7C933DA6005CA0 FOREIGN KEY (round_id) REFERENCES competition_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_week_round ADD CONSTRAINT FK_6F7C933D4C89C107 FOREIGN KEY (league_division_id) REFERENCES league_division (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE league DROP CONSTRAINT FK_3EB4C3185278319C');
        $this->addSql('ALTER TABLE league DROP CONSTRAINT FK_3EB4C31832C8A3DE');
        $this->addSql('ALTER TABLE league DROP CONSTRAINT FK_3EB4C318C3E3F0B2');
        $this->addSql('ALTER TABLE league_division DROP CONSTRAINT FK_37ACAFA758AFC4DE');
        $this->addSql('ALTER TABLE league_entrant DROP CONSTRAINT FK_E7D2B76458AFC4DE');
        $this->addSql('ALTER TABLE league_entrant DROP CONSTRAINT FK_E7D2B76441859289');
        $this->addSql('ALTER TABLE league_entrant DROP CONSTRAINT FK_E7D2B764FE54D947');
        $this->addSql('ALTER TABLE league_entrant_link DROP CONSTRAINT FK_18ACCA3158AFC4DE');
        $this->addSql('ALTER TABLE league_entrant_link DROP CONSTRAINT FK_18ACCA318BFF9D26');
        $this->addSql('ALTER TABLE league_entrant_link DROP CONSTRAINT FK_18ACCA319D1C3019');
        $this->addSql('ALTER TABLE league_entrant_link DROP CONSTRAINT FK_18ACCA31C3E3F0B2');
        $this->addSql('ALTER TABLE league_entrant_ticket DROP CONSTRAINT FK_AE3854A358AFC4DE');
        $this->addSql('ALTER TABLE league_entrant_ticket DROP CONSTRAINT FK_AE3854A38BFF9D26');
        $this->addSql('ALTER TABLE league_entry_link DROP CONSTRAINT FK_F3B7516858AFC4DE');
        $this->addSql('ALTER TABLE league_entry_link DROP CONSTRAINT FK_F3B75168A841D95D');
        $this->addSql('ALTER TABLE league_entry_link DROP CONSTRAINT FK_F3B75168296CD8AE');
        $this->addSql('ALTER TABLE league_entry_link DROP CONSTRAINT FK_F3B751688BFF9D26');
        $this->addSql('ALTER TABLE league_entry_link DROP CONSTRAINT FK_F3B75168C86F3B2F');
        $this->addSql('ALTER TABLE league_entry_link DROP CONSTRAINT FK_F3B75168C3E3F0B2');
        $this->addSql('ALTER TABLE league_group DROP CONSTRAINT FK_1A2DABF358AFC4DE');
        $this->addSql('ALTER TABLE league_week DROP CONSTRAINT FK_B185C9C158AFC4DE');
        $this->addSql('ALTER TABLE league_week_round DROP CONSTRAINT FK_6F7C933DC86F3B2F');
        $this->addSql('ALTER TABLE league_week_round DROP CONSTRAINT FK_6F7C933DA6005CA0');
        $this->addSql('ALTER TABLE league_week_round DROP CONSTRAINT FK_6F7C933D4C89C107');
        $this->addSql('DROP TABLE league');
        $this->addSql('DROP TABLE league_division');
        $this->addSql('DROP TABLE league_entrant');
        $this->addSql('DROP TABLE league_entrant_link');
        $this->addSql('DROP TABLE league_entrant_ticket');
        $this->addSql('DROP TABLE league_entry_link');
        $this->addSql('DROP TABLE league_group');
        $this->addSql('DROP TABLE league_week');
        $this->addSql('DROP TABLE league_week_round');
    }
}
