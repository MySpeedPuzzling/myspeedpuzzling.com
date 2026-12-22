<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261222181624 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE admin_two_factor (last_used_step BIGINT NOT NULL, id UUID NOT NULL, encrypted_secret TEXT NOT NULL, backup_code_hashes JSONB NOT NULL, enabled_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, user_account_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_C07823E73C0C9956 ON admin_two_factor (user_account_id)');
        $this->addSql('ALTER TABLE admin_two_factor ADD CONSTRAINT FK_C07823E73C0C9956 FOREIGN KEY (user_account_id) REFERENCES user_account (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE admin_two_factor DROP CONSTRAINT FK_C07823E73C0C9956');
        $this->addSql('DROP TABLE admin_two_factor');
    }
}
