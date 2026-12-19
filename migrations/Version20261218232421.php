<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261218232421 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Online venue part I: giveaways (online_giveaway, online_giveaway_prize, online_giveaway_winner)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE online_giveaway (removed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, title VARCHAR(120) NOT NULL, pool VARCHAR(16) NOT NULL, repeat_winners BOOLEAN DEFAULT false NOT NULL, excluded_participant_ids JSONB NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, removed_by_id UUID DEFAULT NULL, competition_id UUID NOT NULL, created_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX online_giveaway_competition ON online_giveaway (competition_id)');
        $this->addSql('CREATE INDEX IDX_F0A45D192BD701DA ON online_giveaway (removed_by_id)');
        $this->addSql('CREATE INDEX IDX_F0A45D19B03A8386 ON online_giveaway (created_by_id)');
        $this->addSql('CREATE TABLE online_giveaway_prize (picture_path VARCHAR(255) DEFAULT NULL, id UUID NOT NULL, label VARCHAR(100) NOT NULL, pieces INT NOT NULL, position INT NOT NULL, giveaway_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX online_giveaway_prize_giveaway ON online_giveaway_prize (giveaway_id)');
        $this->addSql('CREATE TABLE online_giveaway_winner (chosen_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, choice VARCHAR(16) DEFAULT NULL, skipped_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, replaced_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, draw_order INT NOT NULL, turn INT NOT NULL, pool JSONB NOT NULL, pool_size INT NOT NULL, pick INT NOT NULL, drawn_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, prize_id UUID DEFAULT NULL, chosen_by_id UUID DEFAULT NULL, replaced_by_id UUID DEFAULT NULL, giveaway_id UUID NOT NULL, participant_id UUID NOT NULL, drawn_by_id UUID DEFAULT NULL, replaces_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX online_giveaway_winner_participant ON online_giveaway_winner (participant_id)');
        $this->addSql('CREATE UNIQUE INDEX online_giveaway_winner_order ON online_giveaway_winner (giveaway_id, draw_order)');
        $this->addSql('CREATE INDEX IDX_B4526A48BBE43214 ON online_giveaway_winner (prize_id)');
        $this->addSql('CREATE INDEX IDX_B4526A48F5535B5B ON online_giveaway_winner (chosen_by_id)');
        $this->addSql('CREATE INDEX IDX_B4526A489AC69B54 ON online_giveaway_winner (replaced_by_id)');
        $this->addSql('CREATE INDEX IDX_B4526A4834ABDE8C ON online_giveaway_winner (giveaway_id)');
        $this->addSql('CREATE INDEX IDX_B4526A48DE2F561E ON online_giveaway_winner (drawn_by_id)');
        $this->addSql('CREATE INDEX IDX_B4526A489F193203 ON online_giveaway_winner (replaces_id)');
        $this->addSql('ALTER TABLE online_giveaway ADD CONSTRAINT FK_F0A45D192BD701DA FOREIGN KEY (removed_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_giveaway ADD CONSTRAINT FK_F0A45D197B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_giveaway ADD CONSTRAINT FK_F0A45D19B03A8386 FOREIGN KEY (created_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_giveaway_prize ADD CONSTRAINT FK_4867C2F634ABDE8C FOREIGN KEY (giveaway_id) REFERENCES online_giveaway (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_giveaway_winner ADD CONSTRAINT FK_B4526A48BBE43214 FOREIGN KEY (prize_id) REFERENCES online_giveaway_prize (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_giveaway_winner ADD CONSTRAINT FK_B4526A48F5535B5B FOREIGN KEY (chosen_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_giveaway_winner ADD CONSTRAINT FK_B4526A489AC69B54 FOREIGN KEY (replaced_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_giveaway_winner ADD CONSTRAINT FK_B4526A4834ABDE8C FOREIGN KEY (giveaway_id) REFERENCES online_giveaway (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_giveaway_winner ADD CONSTRAINT FK_B4526A489D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_giveaway_winner ADD CONSTRAINT FK_B4526A48DE2F561E FOREIGN KEY (drawn_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_giveaway_winner ADD CONSTRAINT FK_B4526A489F193203 FOREIGN KEY (replaces_id) REFERENCES online_giveaway_winner (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_giveaway DROP CONSTRAINT FK_F0A45D192BD701DA');
        $this->addSql('ALTER TABLE online_giveaway DROP CONSTRAINT FK_F0A45D197B39D312');
        $this->addSql('ALTER TABLE online_giveaway DROP CONSTRAINT FK_F0A45D19B03A8386');
        $this->addSql('ALTER TABLE online_giveaway_prize DROP CONSTRAINT FK_4867C2F634ABDE8C');
        $this->addSql('ALTER TABLE online_giveaway_winner DROP CONSTRAINT FK_B4526A48BBE43214');
        $this->addSql('ALTER TABLE online_giveaway_winner DROP CONSTRAINT FK_B4526A48F5535B5B');
        $this->addSql('ALTER TABLE online_giveaway_winner DROP CONSTRAINT FK_B4526A489AC69B54');
        $this->addSql('ALTER TABLE online_giveaway_winner DROP CONSTRAINT FK_B4526A4834ABDE8C');
        $this->addSql('ALTER TABLE online_giveaway_winner DROP CONSTRAINT FK_B4526A489D1C3019');
        $this->addSql('ALTER TABLE online_giveaway_winner DROP CONSTRAINT FK_B4526A48DE2F561E');
        $this->addSql('ALTER TABLE online_giveaway_winner DROP CONSTRAINT FK_B4526A489F193203');
        $this->addSql('DROP TABLE online_giveaway');
        $this->addSql('DROP TABLE online_giveaway_prize');
        $this->addSql('DROP TABLE online_giveaway_winner');
    }
}
