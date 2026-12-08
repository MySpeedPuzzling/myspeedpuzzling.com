<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261208185021 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Community page: facts per scope and period (community_period_stats), Most active per period and kind (community_player_stats solo and 30-day columns)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE community_period_stats (scope VARCHAR(10) NOT NULL, period VARCHAR(12) NOT NULL, period_start TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, period_end TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, puzzles INT NOT NULL, pieces BIGINT NOT NULL, seconds BIGINT NOT NULL, puzzlers INT NOT NULL, countries INT DEFAULT NULL, new_puzzlers INT NOT NULL, busiest_day DATE DEFAULT NULL, busiest_weekday SMALLINT DEFAULT NULL, busiest_puzzles NUMERIC(10, 2) DEFAULT NULL, favourite_pieces INT DEFAULT NULL, favourite_pieces_puzzles INT DEFAULT NULL, country_rank INT DEFAULT NULL, computed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (scope, period))');
        $this->addSql('ALTER TABLE community_player_stats ADD pieces30d INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE community_player_stats ADD solo_solves7d INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE community_player_stats ADD solo_pieces7d INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE community_player_stats ADD solo_solves30d INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE community_player_stats ADD solo_pieces30d INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE community_player_stats ADD solo_solves_last_month INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE community_player_stats ADD solo_pieces_last_month INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE community_player_stats ADD solo_solved_total INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE community_player_stats ADD solo_pieces_total INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE community_period_stats');
        $this->addSql('ALTER TABLE community_player_stats DROP pieces30d');
        $this->addSql('ALTER TABLE community_player_stats DROP solo_solves7d');
        $this->addSql('ALTER TABLE community_player_stats DROP solo_pieces7d');
        $this->addSql('ALTER TABLE community_player_stats DROP solo_solves30d');
        $this->addSql('ALTER TABLE community_player_stats DROP solo_pieces30d');
        $this->addSql('ALTER TABLE community_player_stats DROP solo_solves_last_month');
        $this->addSql('ALTER TABLE community_player_stats DROP solo_pieces_last_month');
        $this->addSql('ALTER TABLE community_player_stats DROP solo_solved_total');
        $this->addSql('ALTER TABLE community_player_stats DROP solo_pieces_total');
    }
}
