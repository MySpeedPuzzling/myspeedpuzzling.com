<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261212132803 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Pushes sent to the apps and when they were opened (sent_push, AI-93)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE sent_push (opened_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, category VARCHAR(255) NOT NULL, notification_type VARCHAR(255) DEFAULT NULL, notification_id UUID DEFAULT NULL, devices SMALLINT NOT NULL, sent_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_382BAC6C99E6F5DF ON sent_push (player_id)');
        $this->addSql('ALTER TABLE sent_push ADD CONSTRAINT FK_382BAC6C99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE sent_push DROP CONSTRAINT FK_382BAC6C99E6F5DF');
        $this->addSql('DROP TABLE sent_push');
    }
}
