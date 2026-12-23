<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261223104534 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE competition_round_registration (registered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, waiting_since TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, paid_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, checked_in_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, division_id UUID DEFAULT NULL, participant_id UUID NOT NULL, round_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX competition_round_registration_unique ON competition_round_registration (participant_id, round_id)');
        $this->addSql('CREATE INDEX IDX_CA98DDC041859289 ON competition_round_registration (division_id)');
        $this->addSql('CREATE INDEX IDX_CA98DDC09D1C3019 ON competition_round_registration (participant_id)');
        $this->addSql('CREATE INDEX IDX_CA98DDC0A6005CA0 ON competition_round_registration (round_id)');
        $this->addSql('ALTER TABLE competition_round_registration ADD CONSTRAINT FK_CA98DDC041859289 FOREIGN KEY (division_id) REFERENCES competition_division (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_round_registration ADD CONSTRAINT FK_CA98DDC09D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_round_registration ADD CONSTRAINT FK_CA98DDC0A6005CA0 FOREIGN KEY (round_id) REFERENCES competition_round (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition ADD registration_by_round BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE competition ADD registration_division_question VARCHAR(10) DEFAULT \'off\' NOT NULL');
        $this->addSql('ALTER TABLE competition_round ADD registration_capacity INT DEFAULT NULL');
        $this->addSql('ALTER TABLE competition_round ADD registration_left_out BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_round_registration DROP CONSTRAINT FK_CA98DDC041859289');
        $this->addSql('ALTER TABLE competition_round_registration DROP CONSTRAINT FK_CA98DDC09D1C3019');
        $this->addSql('ALTER TABLE competition_round_registration DROP CONSTRAINT FK_CA98DDC0A6005CA0');
        $this->addSql('DROP TABLE competition_round_registration');
        $this->addSql('ALTER TABLE competition DROP registration_by_round');
        $this->addSql('ALTER TABLE competition DROP registration_division_question');
        $this->addSql('ALTER TABLE competition_round DROP registration_capacity');
        $this->addSql('ALTER TABLE competition_round DROP registration_left_out');
    }
}
