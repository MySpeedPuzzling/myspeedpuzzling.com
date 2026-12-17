<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217224130 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE profile_hidden_result_photos (id UUID NOT NULL, hidden_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID NOT NULL, puzzle_solving_time_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_189D873499E6F5DF40440C00 ON profile_hidden_result_photos (player_id, puzzle_solving_time_id)');
        $this->addSql('CREATE INDEX IDX_189D873499E6F5DF ON profile_hidden_result_photos (player_id)');
        $this->addSql('CREATE INDEX IDX_189D873440440C00 ON profile_hidden_result_photos (puzzle_solving_time_id)');
        $this->addSql('ALTER TABLE profile_hidden_result_photos ADD CONSTRAINT FK_189D873499E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE profile_hidden_result_photos ADD CONSTRAINT FK_189D873440440C00 FOREIGN KEY (puzzle_solving_time_id) REFERENCES puzzle_solving_time (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE profile_hidden_result_photos DROP CONSTRAINT FK_189D873499E6F5DF');
        $this->addSql('ALTER TABLE profile_hidden_result_photos DROP CONSTRAINT FK_189D873440440C00');
        $this->addSql('DROP TABLE profile_hidden_result_photos');
    }
}
