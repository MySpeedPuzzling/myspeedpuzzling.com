<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270101134433 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE puzzle_chess_game (record JSONB NOT NULL, winner SMALLINT DEFAULT NULL, used_ms_0 INT NOT NULL, used_ms_1 INT NOT NULL, id UUID NOT NULL, started_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, ended_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, saved_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, solved_time_id UUID DEFAULT NULL, saved_by_id UUID DEFAULT NULL, puzzle_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_33EBFFB92C38A5B8 ON puzzle_chess_game (solved_time_id)');
        $this->addSql('CREATE INDEX IDX_33EBFFB9C734FB1D ON puzzle_chess_game (saved_by_id)');
        $this->addSql('CREATE INDEX IDX_33EBFFB9D9816812 ON puzzle_chess_game (puzzle_id)');
        $this->addSql('CREATE TABLE puzzle_chess_player (id UUID NOT NULL, side SMALLINT NOT NULL, position SMALLINT NOT NULL, guest_name VARCHAR(255) DEFAULT NULL, game_id UUID NOT NULL, player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_46F447A4E48FD90599E6F5DF ON puzzle_chess_player (game_id, player_id)');
        $this->addSql('CREATE INDEX IDX_46F447A4E48FD905 ON puzzle_chess_player (game_id)');
        $this->addSql('CREATE INDEX IDX_46F447A499E6F5DF ON puzzle_chess_player (player_id)');
        $this->addSql('ALTER TABLE puzzle_chess_game ADD CONSTRAINT FK_33EBFFB92C38A5B8 FOREIGN KEY (solved_time_id) REFERENCES puzzle_solving_time (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_chess_game ADD CONSTRAINT FK_33EBFFB9C734FB1D FOREIGN KEY (saved_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_chess_game ADD CONSTRAINT FK_33EBFFB9D9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_chess_player ADD CONSTRAINT FK_46F447A4E48FD905 FOREIGN KEY (game_id) REFERENCES puzzle_chess_game (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_chess_player ADD CONSTRAINT FK_46F447A499E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE puzzle_chess_game DROP CONSTRAINT FK_33EBFFB92C38A5B8');
        $this->addSql('ALTER TABLE puzzle_chess_game DROP CONSTRAINT FK_33EBFFB9C734FB1D');
        $this->addSql('ALTER TABLE puzzle_chess_game DROP CONSTRAINT FK_33EBFFB9D9816812');
        $this->addSql('ALTER TABLE puzzle_chess_player DROP CONSTRAINT FK_46F447A4E48FD905');
        $this->addSql('ALTER TABLE puzzle_chess_player DROP CONSTRAINT FK_46F447A499E6F5DF');
        $this->addSql('DROP TABLE puzzle_chess_game');
        $this->addSql('DROP TABLE puzzle_chess_player');
    }
}
