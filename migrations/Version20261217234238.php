<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217234238 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE league_ranking_decision (id UUID NOT NULL, scope VARCHAR(80) NOT NULL, league_id UUID NOT NULL, person_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX league_ranking_decision_unique ON league_ranking_decision (league_id, scope)');
        $this->addSql('CREATE INDEX IDX_4219CECE58AFC4DE ON league_ranking_decision (league_id)');
        $this->addSql('CREATE INDEX IDX_4219CECE217BBB47 ON league_ranking_decision (person_id)');
        $this->addSql('CREATE TABLE league_ranking_event_pair (answer VARCHAR(10) DEFAULT NULL, id UUID NOT NULL, brought_key VARCHAR(80) NOT NULL, other_key VARCHAR(80) NOT NULL, brought JSONB NOT NULL, other JSONB NOT NULL, is_results BOOLEAN NOT NULL, alike BOOLEAN NOT NULL, people INT NOT NULL, league_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX league_ranking_event_pair_unique ON league_ranking_event_pair (league_id, brought_key, other_key)');
        $this->addSql('CREATE INDEX IDX_2B4DDA8658AFC4DE ON league_ranking_event_pair (league_id)');
        $this->addSql('CREATE TABLE league_ranking_import (id UUID NOT NULL, file_name VARCHAR(200) NOT NULL, imported_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, names_public_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, league_id UUID NOT NULL, imported_by_player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_52AEFD6B58AFC4DE ON league_ranking_import (league_id)');
        $this->addSql('CREATE INDEX IDX_52AEFD6B6F310695 ON league_ranking_import (imported_by_player_id)');
        $this->addSql('CREATE TABLE league_ranking_left_out_round (id UUID NOT NULL, league_id UUID NOT NULL, round_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX league_ranking_left_out_round_unique ON league_ranking_left_out_round (league_id, round_id)');
        $this->addSql('CREATE INDEX IDX_AA28FA3058AFC4DE ON league_ranking_left_out_round (league_id)');
        $this->addSql('CREATE INDEX IDX_AA28FA30A6005CA0 ON league_ranking_left_out_round (round_id)');
        $this->addSql('CREATE TABLE league_ranking_person (id UUID NOT NULL, name VARCHAR(200) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, shown_name VARCHAR(200) DEFAULT NULL, account_by_organiser BOOLEAN DEFAULT false NOT NULL, league_id UUID NOT NULL, player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX league_ranking_person_player_unique ON league_ranking_person (league_id, player_id)');
        $this->addSql('CREATE INDEX IDX_FB3CE20058AFC4DE ON league_ranking_person (league_id)');
        $this->addSql('CREATE INDEX IDX_FB3CE20099E6F5DF ON league_ranking_person (player_id)');
        $this->addSql('CREATE TABLE league_ranking_point (matched_by VARCHAR(16) DEFAULT NULL, waits_because VARCHAR(16) DEFAULT NULL, double_key VARCHAR(80) DEFAULT NULL, double_rank SMALLINT DEFAULT 0 NOT NULL, id UUID NOT NULL, name VARCHAR(200) NOT NULL, name_key VARCHAR(255) NOT NULL, day DATE NOT NULL, points INT NOT NULL, events SMALLINT DEFAULT 1 NOT NULL, place INT DEFAULT NULL, field_size INT DEFAULT NULL, unfinished BOOLEAN DEFAULT false NOT NULL, event_name VARCHAR(200) DEFAULT NULL, note VARCHAR(300) DEFAULT NULL, country VARCHAR(2) DEFAULT NULL, import_scope VARCHAR(80) DEFAULT NULL, person_id UUID DEFAULT NULL, likely_person_id UUID DEFAULT NULL, league_id UUID NOT NULL, round_id UUID DEFAULT NULL, entry_id UUID DEFAULT NULL, import_id UUID DEFAULT NULL, imported_player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX league_ranking_point_entry_unique ON league_ranking_point (league_id, entry_id)');
        $this->addSql('CREATE INDEX IDX_ED031C12217BBB47 ON league_ranking_point (person_id)');
        $this->addSql('CREATE INDEX IDX_ED031C12B1F7A5CC ON league_ranking_point (likely_person_id)');
        $this->addSql('CREATE INDEX IDX_ED031C1258AFC4DE ON league_ranking_point (league_id)');
        $this->addSql('CREATE INDEX IDX_ED031C12A6005CA0 ON league_ranking_point (round_id)');
        $this->addSql('CREATE INDEX IDX_ED031C12BA364942 ON league_ranking_point (entry_id)');
        $this->addSql('CREATE INDEX IDX_ED031C12B6A263D9 ON league_ranking_point (import_id)');
        $this->addSql('CREATE INDEX IDX_ED031C12C6187D67 ON league_ranking_point (imported_player_id)');
        $this->addSql('CREATE TABLE league_ranking_shared_name (id UUID NOT NULL, name_key VARCHAR(255) NOT NULL, league_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX league_ranking_shared_name_unique ON league_ranking_shared_name (league_id, name_key)');
        $this->addSql('CREATE INDEX IDX_95594C9F58AFC4DE ON league_ranking_shared_name (league_id)');
        $this->addSql('CREATE TABLE league_ranking_taken_out (id UUID NOT NULL, name VARCHAR(200) NOT NULL, name_key VARCHAR(255) DEFAULT NULL, scopes JSONB NOT NULL, taken_out_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, country VARCHAR(2) DEFAULT NULL, league_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_7155519258AFC4DE ON league_ranking_taken_out (league_id)');
        $this->addSql('ALTER TABLE league_ranking_decision ADD CONSTRAINT FK_4219CECE58AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_decision ADD CONSTRAINT FK_4219CECE217BBB47 FOREIGN KEY (person_id) REFERENCES league_ranking_person (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_event_pair ADD CONSTRAINT FK_2B4DDA8658AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_import ADD CONSTRAINT FK_52AEFD6B58AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_import ADD CONSTRAINT FK_52AEFD6B6F310695 FOREIGN KEY (imported_by_player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_left_out_round ADD CONSTRAINT FK_AA28FA3058AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_left_out_round ADD CONSTRAINT FK_AA28FA30A6005CA0 FOREIGN KEY (round_id) REFERENCES competition_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_person ADD CONSTRAINT FK_FB3CE20058AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_person ADD CONSTRAINT FK_FB3CE20099E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_point ADD CONSTRAINT FK_ED031C12217BBB47 FOREIGN KEY (person_id) REFERENCES league_ranking_person (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_point ADD CONSTRAINT FK_ED031C12B1F7A5CC FOREIGN KEY (likely_person_id) REFERENCES league_ranking_person (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_point ADD CONSTRAINT FK_ED031C1258AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_point ADD CONSTRAINT FK_ED031C12A6005CA0 FOREIGN KEY (round_id) REFERENCES competition_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_point ADD CONSTRAINT FK_ED031C12BA364942 FOREIGN KEY (entry_id) REFERENCES competition_participant_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_point ADD CONSTRAINT FK_ED031C12B6A263D9 FOREIGN KEY (import_id) REFERENCES league_ranking_import (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_point ADD CONSTRAINT FK_ED031C12C6187D67 FOREIGN KEY (imported_player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_shared_name ADD CONSTRAINT FK_95594C9F58AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league_ranking_taken_out ADD CONSTRAINT FK_7155519258AFC4DE FOREIGN KEY (league_id) REFERENCES league (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE league ADD kind VARCHAR(16) DEFAULT \'season\' NOT NULL');
        $this->addSql('ALTER TABLE league ADD ranking_changed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE league_ranking_decision DROP CONSTRAINT FK_4219CECE58AFC4DE');
        $this->addSql('ALTER TABLE league_ranking_decision DROP CONSTRAINT FK_4219CECE217BBB47');
        $this->addSql('ALTER TABLE league_ranking_event_pair DROP CONSTRAINT FK_2B4DDA8658AFC4DE');
        $this->addSql('ALTER TABLE league_ranking_import DROP CONSTRAINT FK_52AEFD6B58AFC4DE');
        $this->addSql('ALTER TABLE league_ranking_import DROP CONSTRAINT FK_52AEFD6B6F310695');
        $this->addSql('ALTER TABLE league_ranking_left_out_round DROP CONSTRAINT FK_AA28FA3058AFC4DE');
        $this->addSql('ALTER TABLE league_ranking_left_out_round DROP CONSTRAINT FK_AA28FA30A6005CA0');
        $this->addSql('ALTER TABLE league_ranking_person DROP CONSTRAINT FK_FB3CE20058AFC4DE');
        $this->addSql('ALTER TABLE league_ranking_person DROP CONSTRAINT FK_FB3CE20099E6F5DF');
        $this->addSql('ALTER TABLE league_ranking_point DROP CONSTRAINT FK_ED031C12217BBB47');
        $this->addSql('ALTER TABLE league_ranking_point DROP CONSTRAINT FK_ED031C12B1F7A5CC');
        $this->addSql('ALTER TABLE league_ranking_point DROP CONSTRAINT FK_ED031C1258AFC4DE');
        $this->addSql('ALTER TABLE league_ranking_point DROP CONSTRAINT FK_ED031C12A6005CA0');
        $this->addSql('ALTER TABLE league_ranking_point DROP CONSTRAINT FK_ED031C12BA364942');
        $this->addSql('ALTER TABLE league_ranking_point DROP CONSTRAINT FK_ED031C12B6A263D9');
        $this->addSql('ALTER TABLE league_ranking_point DROP CONSTRAINT FK_ED031C12C6187D67');
        $this->addSql('ALTER TABLE league_ranking_shared_name DROP CONSTRAINT FK_95594C9F58AFC4DE');
        $this->addSql('ALTER TABLE league_ranking_taken_out DROP CONSTRAINT FK_7155519258AFC4DE');
        $this->addSql('DROP TABLE league_ranking_decision');
        $this->addSql('DROP TABLE league_ranking_event_pair');
        $this->addSql('DROP TABLE league_ranking_import');
        $this->addSql('DROP TABLE league_ranking_left_out_round');
        $this->addSql('DROP TABLE league_ranking_person');
        $this->addSql('DROP TABLE league_ranking_point');
        $this->addSql('DROP TABLE league_ranking_shared_name');
        $this->addSql('DROP TABLE league_ranking_taken_out');
        $this->addSql('ALTER TABLE league DROP kind');
        $this->addSql('ALTER TABLE league DROP ranking_changed_at');
    }
}
