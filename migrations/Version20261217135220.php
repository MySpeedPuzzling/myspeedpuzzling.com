<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261217135220 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The online venue: the lasting address of an organisation with its passcode, and the check-ins to it';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE online_check_in_request (status VARCHAR(16) NOT NULL, decided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, created_participant BOOLEAN DEFAULT false NOT NULL, linked_account BOOLEAN DEFAULT false NOT NULL, id UUID NOT NULL, typed_name VARCHAR(255) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, wait_token VARCHAR(32) DEFAULT NULL, instead_of_name VARCHAR(255) DEFAULT NULL, decided_by_id UUID DEFAULT NULL, venue_id UUID NOT NULL, competition_id UUID NOT NULL, player_id UUID DEFAULT NULL, participant_id UUID DEFAULT NULL, replaces_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_7E72778AF49C0DC ON online_check_in_request (wait_token)');
        $this->addSql('CREATE INDEX online_check_in_request_competition_status ON online_check_in_request (competition_id, status)');
        $this->addSql('CREATE INDEX IDX_7E72778AE26B496B ON online_check_in_request (decided_by_id)');
        $this->addSql('CREATE INDEX IDX_7E72778A40A73EBA ON online_check_in_request (venue_id)');
        $this->addSql('CREATE INDEX IDX_7E72778A7B39D312 ON online_check_in_request (competition_id)');
        $this->addSql('CREATE INDEX IDX_7E72778A99E6F5DF ON online_check_in_request (player_id)');
        $this->addSql('CREATE INDEX IDX_7E72778A9D1C3019 ON online_check_in_request (participant_id)');
        $this->addSql('CREATE INDEX IDX_7E72778A9F193203 ON online_check_in_request (replaces_id)');
        $this->addSql('CREATE TABLE online_venue (is_open BOOLEAN DEFAULT false NOT NULL, id UUID NOT NULL, slug VARCHAR(20) NOT NULL, passcode VARCHAR(40) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, passcode_changed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, organization_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_AE2EDCD0989D9B62 ON online_venue (slug)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_AE2EDCD032C8A3DE ON online_venue (organization_id)');
        $this->addSql('ALTER TABLE online_check_in_request ADD CONSTRAINT FK_7E72778AE26B496B FOREIGN KEY (decided_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_check_in_request ADD CONSTRAINT FK_7E72778A40A73EBA FOREIGN KEY (venue_id) REFERENCES online_venue (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_check_in_request ADD CONSTRAINT FK_7E72778A7B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_check_in_request ADD CONSTRAINT FK_7E72778A99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_check_in_request ADD CONSTRAINT FK_7E72778A9D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_check_in_request ADD CONSTRAINT FK_7E72778A9F193203 FOREIGN KEY (replaces_id) REFERENCES competition_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_venue ADD CONSTRAINT FK_AE2EDCD032C8A3DE FOREIGN KEY (organization_id) REFERENCES organization (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_check_in_request DROP CONSTRAINT FK_7E72778AE26B496B');
        $this->addSql('ALTER TABLE online_check_in_request DROP CONSTRAINT FK_7E72778A40A73EBA');
        $this->addSql('ALTER TABLE online_check_in_request DROP CONSTRAINT FK_7E72778A7B39D312');
        $this->addSql('ALTER TABLE online_check_in_request DROP CONSTRAINT FK_7E72778A99E6F5DF');
        $this->addSql('ALTER TABLE online_check_in_request DROP CONSTRAINT FK_7E72778A9D1C3019');
        $this->addSql('ALTER TABLE online_check_in_request DROP CONSTRAINT FK_7E72778A9F193203');
        $this->addSql('ALTER TABLE online_venue DROP CONSTRAINT FK_AE2EDCD032C8A3DE');
        $this->addSql('DROP TABLE online_check_in_request');
        $this->addSql('DROP TABLE online_venue');
    }
}
