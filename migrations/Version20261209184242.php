<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Comments on results (result_comment), the two notification switches (feed_settings) and the per-player opt-outs of
 * comments and of applause (player) - docs/features/home-feed/phase-4-comments.md "Data". Additive only. The player
 * columns have constant defaults (a catalogue change, no rewrite) but take an ACCESS EXCLUSIVE lock on `player`, read
 * on every request: lock_timeout caps the wait at 5 s (Version20261205083109), so the deploy fails fast instead of
 * queueing every request behind a long transaction.
 */
final class Version20261209184242 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Comments on results (result_comment), notify_comments / notify_comment_replies, player.comments_opted_out / reactions_opted_out - docs/features/home-feed/phase-4-comments.md';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE result_comment (edited_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, deleted_by VARCHAR(10) DEFAULT NULL, id UUID NOT NULL, content TEXT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, solving_time_id UUID NOT NULL, player_id UUID NOT NULL, parent_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX result_comment_time_created ON result_comment (solving_time_id, created_at)');
        $this->addSql('CREATE INDEX result_comment_player_created ON result_comment (player_id, created_at)');
        $this->addSql('CREATE INDEX IDX_F64DD088D6B05C60 ON result_comment (solving_time_id)');
        $this->addSql('CREATE INDEX IDX_F64DD08899E6F5DF ON result_comment (player_id)');
        $this->addSql('CREATE INDEX IDX_F64DD088727ACA70 ON result_comment (parent_id)');
        $this->addSql('ALTER TABLE result_comment ADD CONSTRAINT FK_F64DD088D6B05C60 FOREIGN KEY (solving_time_id) REFERENCES puzzle_solving_time (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE result_comment ADD CONSTRAINT FK_F64DD08899E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE result_comment ADD CONSTRAINT FK_F64DD088727ACA70 FOREIGN KEY (parent_id) REFERENCES result_comment (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE feed_settings ADD notify_comments BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('ALTER TABLE feed_settings ADD notify_comment_replies BOOLEAN DEFAULT true NOT NULL');
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql('ALTER TABLE player ADD comments_opted_out BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE player ADD reactions_opted_out BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('SET LOCAL lock_timeout = DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE result_comment DROP CONSTRAINT FK_F64DD088D6B05C60');
        $this->addSql('ALTER TABLE result_comment DROP CONSTRAINT FK_F64DD08899E6F5DF');
        $this->addSql('ALTER TABLE result_comment DROP CONSTRAINT FK_F64DD088727ACA70');
        $this->addSql('DROP TABLE result_comment');
        $this->addSql('ALTER TABLE feed_settings DROP notify_comments');
        $this->addSql('ALTER TABLE feed_settings DROP notify_comment_replies');
        $this->addSql('ALTER TABLE player DROP comments_opted_out');
        $this->addSql('ALTER TABLE player DROP reactions_opted_out');
    }
}
