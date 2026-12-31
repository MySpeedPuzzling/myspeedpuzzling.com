<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261231091241 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_participant ADD answers_reminded_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE competition_participant ADD answer_reminders SMALLINT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE competition_participant ADD answer_reminders_refused_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE email_suppression ADD answer_reminders_complained_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_participant DROP answers_reminded_at');
        $this->addSql('ALTER TABLE competition_participant DROP answer_reminders');
        $this->addSql('ALTER TABLE competition_participant DROP answer_reminders_refused_at');
        $this->addSql('ALTER TABLE email_suppression DROP answer_reminders_complained_at');
    }
}
