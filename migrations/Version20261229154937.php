<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261229154937 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition ADD registration_privacy_text TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE competition ADD registration_privacy_tick BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE competition_participant ADD privacy_ticked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE guest_registration ADD privacy_ticked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition DROP registration_privacy_text');
        $this->addSql('ALTER TABLE competition DROP registration_privacy_tick');
        $this->addSql('ALTER TABLE competition_participant DROP privacy_ticked_at');
        $this->addSql('ALTER TABLE guest_registration DROP privacy_ticked_at');
    }
}
