<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * "Not sure" of the moderators - moderation_escalation (docs/features/moderation-escalation.md).
 */
final class Version20261130224848 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Moderators pass a review to the team: moderation_escalation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE moderation_escalation (returned_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, return_note TEXT DEFAULT NULL, id UUID NOT NULL, subject VARCHAR(32) NOT NULL, subject_id UUID NOT NULL, escalated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, note TEXT DEFAULT NULL, returned_by_id UUID DEFAULT NULL, escalated_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_6F0B349DFBCE3E7A23EDC87 ON moderation_escalation (subject, subject_id)');
        $this->addSql('CREATE INDEX IDX_6F0B349D71AD87D9 ON moderation_escalation (returned_by_id)');
        $this->addSql('CREATE INDEX IDX_6F0B349D8FE1AA9C ON moderation_escalation (escalated_by_id)');
        $this->addSql('ALTER TABLE moderation_escalation ADD CONSTRAINT FK_6F0B349D71AD87D9 FOREIGN KEY (returned_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE moderation_escalation ADD CONSTRAINT FK_6F0B349D8FE1AA9C FOREIGN KEY (escalated_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE moderation_escalation DROP CONSTRAINT FK_6F0B349D71AD87D9');
        $this->addSql('ALTER TABLE moderation_escalation DROP CONSTRAINT FK_6F0B349D8FE1AA9C');
        $this->addSql('DROP TABLE moderation_escalation');
    }
}
