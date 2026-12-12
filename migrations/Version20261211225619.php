<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261211225619 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE group_prediction_member_state (model_version SMALLINT NOT NULL, player_id UUID NOT NULL, results INT NOT NULL, residual_sum DOUBLE PRECISION NOT NULL, known_results INT NOT NULL, known_residual_sum DOUBLE PRECISION NOT NULL, PRIMARY KEY (model_version, player_id))');
        $this->addSql('CREATE TABLE group_prediction_puzzle_state (model_version SMALLINT NOT NULL, puzzle_id UUID NOT NULL, weight_sum DOUBLE PRECISION NOT NULL, residual_sum DOUBLE PRECISION NOT NULL, last_solved_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (model_version, puzzle_id))');
        $this->addSql('CREATE TABLE group_prediction_team_state (model_version SMALLINT NOT NULL, team_id UUID NOT NULL, results INT NOT NULL, weight_sum DOUBLE PRECISION NOT NULL, residual_sum DOUBLE PRECISION NOT NULL, last_solved_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (model_version, team_id))');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE group_prediction_member_state');
        $this->addSql('DROP TABLE group_prediction_puzzle_state');
        $this->addSql('DROP TABLE group_prediction_team_state');
    }
}
