<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Unofficial results of a round (docs/features/online-competitions/venue-parts.md §5) - `unofficial_days` 0 for every
 * existing round, so nothing opens by the deploy
 */
final class Version20261218214002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Unofficial results (venue part H): round_unofficial_result + online_round.unofficial_days (0 = off)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE round_unofficial_result (decided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, names JSONB NOT NULL, seconds INT DEFAULT NULL, pieces_placed INT DEFAULT NULL, missing_pieces SMALLINT DEFAULT NULL, note VARCHAR(500) DEFAULT NULL, photo_path VARCHAR(255) DEFAULT NULL, source VARCHAR(8) NOT NULL, status VARCHAR(16) NOT NULL, on_the_list BOOLEAN NOT NULL, sender_key_hash VARCHAR(64) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, decided_by_id UUID DEFAULT NULL, competition_id UUID NOT NULL, round_id UUID NOT NULL, participant_id UUID DEFAULT NULL, player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX round_unofficial_result_round ON round_unofficial_result (round_id, status)');
        $this->addSql('CREATE INDEX round_unofficial_result_sender ON round_unofficial_result (sender_key_hash)');
        $this->addSql('CREATE INDEX IDX_DBB7DA0FE26B496B ON round_unofficial_result (decided_by_id)');
        $this->addSql('CREATE INDEX IDX_DBB7DA0F7B39D312 ON round_unofficial_result (competition_id)');
        $this->addSql('CREATE INDEX IDX_DBB7DA0FA6005CA0 ON round_unofficial_result (round_id)');
        $this->addSql('CREATE INDEX IDX_DBB7DA0F9D1C3019 ON round_unofficial_result (participant_id)');
        $this->addSql('CREATE INDEX IDX_DBB7DA0F99E6F5DF ON round_unofficial_result (player_id)');
        $this->addSql('ALTER TABLE round_unofficial_result ADD CONSTRAINT FK_DBB7DA0FE26B496B FOREIGN KEY (decided_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE round_unofficial_result ADD CONSTRAINT FK_DBB7DA0F7B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE round_unofficial_result ADD CONSTRAINT FK_DBB7DA0FA6005CA0 FOREIGN KEY (round_id) REFERENCES competition_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE round_unofficial_result ADD CONSTRAINT FK_DBB7DA0F9D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE round_unofficial_result ADD CONSTRAINT FK_DBB7DA0F99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_round ADD unofficial_days SMALLINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE round_unofficial_result DROP CONSTRAINT FK_DBB7DA0FE26B496B');
        $this->addSql('ALTER TABLE round_unofficial_result DROP CONSTRAINT FK_DBB7DA0F7B39D312');
        $this->addSql('ALTER TABLE round_unofficial_result DROP CONSTRAINT FK_DBB7DA0FA6005CA0');
        $this->addSql('ALTER TABLE round_unofficial_result DROP CONSTRAINT FK_DBB7DA0F9D1C3019');
        $this->addSql('ALTER TABLE round_unofficial_result DROP CONSTRAINT FK_DBB7DA0F99E6F5DF');
        $this->addSql('DROP TABLE round_unofficial_result');
        $this->addSql('ALTER TABLE online_round DROP unofficial_days');
    }
}
