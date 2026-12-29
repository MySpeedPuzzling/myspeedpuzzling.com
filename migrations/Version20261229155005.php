<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261229155005 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition ADD registration_phone_question VARCHAR(10) DEFAULT \'off\' NOT NULL');
        $this->addSql('ALTER TABLE competition_participant ADD phone VARCHAR(32) DEFAULT NULL');
        $this->addSql('ALTER TABLE guest_registration ADD phone VARCHAR(32) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition DROP registration_phone_question');
        $this->addSql('ALTER TABLE competition_participant DROP phone');
        $this->addSql('ALTER TABLE guest_registration DROP phone');
    }
}
