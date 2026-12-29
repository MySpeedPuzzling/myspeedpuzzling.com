<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261229182818 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE account_email_change (id UUID NOT NULL, previous_email VARCHAR(320) NOT NULL, selector VARCHAR(255) NOT NULL, hashed_verifier VARCHAR(255) NOT NULL, changed_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, undoable_until TIMESTAMP(0) WITH TIME ZONE NOT NULL, user_account_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_A4153B969692E25D ON account_email_change (selector)');
        $this->addSql('CREATE INDEX IDX_A4153B96C6A8523 ON account_email_change (previous_email)');
        $this->addSql('CREATE INDEX IDX_A4153B963C0C9956 ON account_email_change (user_account_id)');
        $this->addSql('ALTER TABLE account_email_change ADD CONSTRAINT FK_A4153B963C0C9956 FOREIGN KEY (user_account_id) REFERENCES user_account (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE user_account ADD session_generation INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE account_email_change DROP CONSTRAINT FK_A4153B963C0C9956');
        $this->addSql('DROP TABLE account_email_change');
        $this->addSql('ALTER TABLE user_account DROP session_generation');
    }
}
