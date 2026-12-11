<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Data"): questions, answers and tips (puzzle_qa_entry), the
 * Helpful marks (puzzle_qa_helpful), the routing log (puzzle_question_ask), feed_settings.notify_question_answers and
 * notification.target_puzzle_qa_entry_id. Additive only.
 *
 * notification is the busiest table (~4.55M rows): the new column is metadata-only, its index is the partial
 * custom_notification_fk_target_puzzle_qa_entry_id instead of Doctrine's full one (empty when built - every row is NULL;
 * mirrored in tests/bootstrap.php), and lock_timeout caps every wait for the table's lock at 5 s, so the deploy fails
 * fast instead of queueing requests. The foreign key is added NOT VALID and validated in its own statement; the
 * migrations run all-or-nothing in one transaction (doctrine_migrations.all_or_nothing), so the ADD's lock is still held
 * while VALIDATE scans the column - the same cost as the plain foreign key of Version20261208102106 (a scan of NULLs).
 */
final class Version20261210131636 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Puzzle Q&A: puzzle_qa_entry, puzzle_qa_helpful, puzzle_question_ask, feed_settings.notify_question_answers, notification.target_puzzle_qa_entry_id - docs/features/home-feed/phase-5-puzzle-qa.md';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE puzzle_qa_entry (edited_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, deleted_by VARCHAR(10) DEFAULT NULL, routed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, kind VARCHAR(10) NOT NULL, language VARCHAR(2) NOT NULL, content TEXT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, puzzle_id UUID NOT NULL, player_id UUID DEFAULT NULL, question_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX puzzle_qa_entry_puzzle_kind_created ON puzzle_qa_entry (puzzle_id, kind, created_at)');
        $this->addSql('CREATE INDEX puzzle_qa_entry_question_created ON puzzle_qa_entry (question_id, created_at)');
        $this->addSql('CREATE INDEX puzzle_qa_entry_player_created ON puzzle_qa_entry (player_id, created_at)');
        $this->addSql('CREATE INDEX IDX_6C9E3428D9816812 ON puzzle_qa_entry (puzzle_id)');
        $this->addSql('CREATE INDEX IDX_6C9E342899E6F5DF ON puzzle_qa_entry (player_id)');
        $this->addSql('CREATE INDEX IDX_6C9E34281E27F6BF ON puzzle_qa_entry (question_id)');
        $this->addSql('CREATE TABLE puzzle_qa_helpful (created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, entry_id UUID NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (entry_id, player_id))');
        $this->addSql('CREATE INDEX IDX_CD8FE538BA364942 ON puzzle_qa_helpful (entry_id)');
        $this->addSql('CREATE INDEX IDX_CD8FE53899E6F5DF ON puzzle_qa_helpful (player_id)');
        $this->addSql('CREATE TABLE puzzle_question_ask (dismissed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, asked_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, wave SMALLINT NOT NULL, question_id UUID NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (question_id, player_id))');
        $this->addSql('CREATE INDEX puzzle_question_ask_player_asked ON puzzle_question_ask (player_id, asked_at)');
        $this->addSql('CREATE INDEX IDX_F0B1A7191E27F6BF ON puzzle_question_ask (question_id)');
        $this->addSql('CREATE INDEX IDX_F0B1A71999E6F5DF ON puzzle_question_ask (player_id)');
        $this->addSql('ALTER TABLE puzzle_qa_entry ADD CONSTRAINT FK_6C9E3428D9816812 FOREIGN KEY (puzzle_id) REFERENCES puzzle (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_qa_entry ADD CONSTRAINT FK_6C9E342899E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_qa_entry ADD CONSTRAINT FK_6C9E34281E27F6BF FOREIGN KEY (question_id) REFERENCES puzzle_qa_entry (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_qa_helpful ADD CONSTRAINT FK_CD8FE538BA364942 FOREIGN KEY (entry_id) REFERENCES puzzle_qa_entry (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_qa_helpful ADD CONSTRAINT FK_CD8FE53899E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_question_ask ADD CONSTRAINT FK_F0B1A7191E27F6BF FOREIGN KEY (question_id) REFERENCES puzzle_qa_entry (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE puzzle_question_ask ADD CONSTRAINT FK_F0B1A71999E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql('ALTER TABLE feed_settings ADD notify_question_answers BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('ALTER TABLE notification ADD target_puzzle_qa_entry_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE notification ADD CONSTRAINT FK_BF5476CA3DE356E2 FOREIGN KEY (target_puzzle_qa_entry_id) REFERENCES puzzle_qa_entry (id) ON DELETE CASCADE NOT DEFERRABLE NOT VALID');
        // Instead of Doctrine's full IDX_BF5476CA3DE356E2 (docs/database-indexes.md): NULL on every notification but the Q&A ones
        $this->addSql('CREATE INDEX custom_notification_fk_target_puzzle_qa_entry_id ON notification (target_puzzle_qa_entry_id) WHERE target_puzzle_qa_entry_id IS NOT NULL');
        $this->addSql('ALTER TABLE notification VALIDATE CONSTRAINT FK_BF5476CA3DE356E2');
        $this->addSql('SET LOCAL lock_timeout = DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE puzzle_qa_entry DROP CONSTRAINT FK_6C9E3428D9816812');
        $this->addSql('ALTER TABLE puzzle_qa_entry DROP CONSTRAINT FK_6C9E342899E6F5DF');
        $this->addSql('ALTER TABLE puzzle_qa_entry DROP CONSTRAINT FK_6C9E34281E27F6BF');
        $this->addSql('ALTER TABLE puzzle_qa_helpful DROP CONSTRAINT FK_CD8FE538BA364942');
        $this->addSql('ALTER TABLE puzzle_qa_helpful DROP CONSTRAINT FK_CD8FE53899E6F5DF');
        $this->addSql('ALTER TABLE puzzle_question_ask DROP CONSTRAINT FK_F0B1A7191E27F6BF');
        $this->addSql('ALTER TABLE puzzle_question_ask DROP CONSTRAINT FK_F0B1A71999E6F5DF');
        $this->addSql('DROP TABLE puzzle_qa_entry');
        $this->addSql('DROP TABLE puzzle_qa_helpful');
        $this->addSql('DROP TABLE puzzle_question_ask');
        $this->addSql('ALTER TABLE feed_settings DROP notify_question_answers');
        $this->addSql('ALTER TABLE notification DROP CONSTRAINT FK_BF5476CA3DE356E2');
        $this->addSql('DROP INDEX custom_notification_fk_target_puzzle_qa_entry_id');
        $this->addSql('ALTER TABLE notification DROP target_puzzle_qa_entry_id');
    }
}
