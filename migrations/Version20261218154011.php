<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Messages between puzzlers and the hosts of an online round (docs/features/online-competitions/venue-parts.md §2)
 */
final class Version20261218154011 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Online rounds: online_message (messages between puzzlers and hosts, seq of a round\'s messages to everybody)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE online_message (read_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, handled_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, channel VARCHAR(16) NOT NULL, kind VARCHAR(16) NOT NULL, text VARCHAR(300) DEFAULT NULL, claimed_ms BIGINT DEFAULT NULL, received_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, seq BIGINT DEFAULT NULL, read_by_id UUID DEFAULT NULL, handled_by_id UUID DEFAULT NULL, competition_id UUID NOT NULL, round_id UUID NOT NULL, participant_id UUID DEFAULT NULL, entry_id UUID DEFAULT NULL, author_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX online_message_round_channel ON online_message (round_id, channel, received_at)');
        $this->addSql('CREATE INDEX online_message_received_at ON online_message (received_at)');
        $this->addSql('CREATE UNIQUE INDEX online_message_round_seq ON online_message (round_id, seq)');
        $this->addSql('CREATE INDEX IDX_872BE381F5675CD0 ON online_message (read_by_id)');
        $this->addSql('CREATE INDEX IDX_872BE381FE65AF40 ON online_message (handled_by_id)');
        $this->addSql('CREATE INDEX IDX_872BE3817B39D312 ON online_message (competition_id)');
        $this->addSql('CREATE INDEX IDX_872BE381A6005CA0 ON online_message (round_id)');
        $this->addSql('CREATE INDEX IDX_872BE3819D1C3019 ON online_message (participant_id)');
        $this->addSql('CREATE INDEX IDX_872BE381BA364942 ON online_message (entry_id)');
        $this->addSql('CREATE INDEX IDX_872BE381F675F31B ON online_message (author_id)');
        $this->addSql('ALTER TABLE online_message ADD CONSTRAINT FK_872BE381F5675CD0 FOREIGN KEY (read_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_message ADD CONSTRAINT FK_872BE381FE65AF40 FOREIGN KEY (handled_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_message ADD CONSTRAINT FK_872BE3817B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_message ADD CONSTRAINT FK_872BE381A6005CA0 FOREIGN KEY (round_id) REFERENCES competition_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_message ADD CONSTRAINT FK_872BE3819D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_message ADD CONSTRAINT FK_872BE381BA364942 FOREIGN KEY (entry_id) REFERENCES competition_participant_round (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_message ADD CONSTRAINT FK_872BE381F675F31B FOREIGN KEY (author_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE online_message DROP CONSTRAINT FK_872BE381F5675CD0');
        $this->addSql('ALTER TABLE online_message DROP CONSTRAINT FK_872BE381FE65AF40');
        $this->addSql('ALTER TABLE online_message DROP CONSTRAINT FK_872BE3817B39D312');
        $this->addSql('ALTER TABLE online_message DROP CONSTRAINT FK_872BE381A6005CA0');
        $this->addSql('ALTER TABLE online_message DROP CONSTRAINT FK_872BE3819D1C3019');
        $this->addSql('ALTER TABLE online_message DROP CONSTRAINT FK_872BE381BA364942');
        $this->addSql('ALTER TABLE online_message DROP CONSTRAINT FK_872BE381F675F31B');
        $this->addSql('DROP TABLE online_message');
    }
}
