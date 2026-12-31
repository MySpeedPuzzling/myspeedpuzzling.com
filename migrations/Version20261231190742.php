<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261231190742 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE stopwatch ADD kind VARCHAR(16) DEFAULT \'own\' NOT NULL');
        $this->addSql('ALTER TABLE stopwatch ADD countdown_seconds SMALLINT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE stopwatch ADD join_nonce VARCHAR(32) DEFAULT NULL');
        $this->addSql('ALTER TABLE stopwatch ADD join_token_hash VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE stopwatch ADD join_token_expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_E7C8F822DBDE7923 ON stopwatch (join_token_hash)');
        $this->addSql('ALTER TABLE stopwatch_person ADD joined_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE stopwatch_person ADD gone_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE stopwatch_person ADD removed_by_owner BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE stopwatch_person ADD done_after_milliseconds INT DEFAULT NULL');
        $this->addSql('ALTER TABLE stopwatch_person ADD own_stopwatch_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE stopwatch_person ADD CONSTRAINT FK_FEC15FAFC076FCB2 FOREIGN KEY (own_stopwatch_id) REFERENCES stopwatch (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FEC15FAFC076FCB2 ON stopwatch_person (own_stopwatch_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX UNIQ_E7C8F822DBDE7923');
        $this->addSql('ALTER TABLE stopwatch DROP kind');
        $this->addSql('ALTER TABLE stopwatch DROP countdown_seconds');
        $this->addSql('ALTER TABLE stopwatch DROP join_nonce');
        $this->addSql('ALTER TABLE stopwatch DROP join_token_hash');
        $this->addSql('ALTER TABLE stopwatch DROP join_token_expires_at');
        $this->addSql('ALTER TABLE stopwatch_person DROP CONSTRAINT FK_FEC15FAFC076FCB2');
        $this->addSql('DROP INDEX UNIQ_FEC15FAFC076FCB2');
        $this->addSql('ALTER TABLE stopwatch_person DROP joined_at');
        $this->addSql('ALTER TABLE stopwatch_person DROP gone_at');
        $this->addSql('ALTER TABLE stopwatch_person DROP removed_by_owner');
        $this->addSql('ALTER TABLE stopwatch_person DROP done_after_milliseconds');
        $this->addSql('ALTER TABLE stopwatch_person DROP own_stopwatch_id');
    }
}
