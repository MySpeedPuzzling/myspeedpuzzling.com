<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261209131251 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Reactions on results (result_reaction) and the "Reactions to my results" switch (feed_settings.notify_reactions) - docs/features/home-feed/phase-3-reactions-share.md';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE result_reaction (id UUID NOT NULL, kind VARCHAR(10) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, solving_time_id UUID NOT NULL, player_id UUID NOT NULL, puzzle_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX result_reaction_player_created ON result_reaction (player_id, created_at)');
        $this->addSql('CREATE UNIQUE INDEX result_reaction_unique ON result_reaction (solving_time_id, player_id, kind)');
        $this->addSql('CREATE INDEX IDX_3D21814D6B05C60 ON result_reaction (solving_time_id)');
        $this->addSql('CREATE INDEX IDX_3D2181499E6F5DF ON result_reaction (player_id)');
        $this->addSql('CREATE INDEX IDX_3D21814D9816812 ON result_reaction (puzzle_id)');
        $this->addSql('ALTER TABLE result_reaction ADD CONSTRAINT FK_3D21814D6B05C60 FOREIGN KEY (solving_time_id) REFERENCES puzzle_solving_time (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE result_reaction ADD CONSTRAINT FK_3D2181499E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE result_reaction ADD CONSTRAINT FK_3D21814D9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE feed_settings ADD notify_reactions BOOLEAN DEFAULT true NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE result_reaction DROP CONSTRAINT FK_3D21814D6B05C60');
        $this->addSql('ALTER TABLE result_reaction DROP CONSTRAINT FK_3D2181499E6F5DF');
        $this->addSql('ALTER TABLE result_reaction DROP CONSTRAINT FK_3D21814D9816812');
        $this->addSql('DROP TABLE result_reaction');
        $this->addSql('ALTER TABLE feed_settings DROP notify_reactions');
    }
}
