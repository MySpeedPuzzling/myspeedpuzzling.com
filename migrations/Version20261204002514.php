<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261204002514 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Who has a review item open right now (moderation_presence, docs/features/moderation-presence.md)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE moderation_presence (id UUID NOT NULL, subject VARCHAR(32) NOT NULL, subject_id UUID NOT NULL, last_seen_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_9EC0ABBFBCE3E7A23EDC8799E6F5DF ON moderation_presence (subject, subject_id, player_id)');
        $this->addSql('CREATE INDEX IDX_9EC0ABB99E6F5DF ON moderation_presence (player_id)');
        $this->addSql('ALTER TABLE moderation_presence ADD CONSTRAINT FK_9EC0ABB99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE moderation_presence DROP CONSTRAINT FK_9EC0ABB99E6F5DF');
        $this->addSql('DROP TABLE moderation_presence');
    }
}
