<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261223121804 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE guest_registration (confirmed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, token_hash VARCHAR(64) DEFAULT NULL, id UUID NOT NULL, name VARCHAR(255) NOT NULL, country VARCHAR(255) DEFAULT NULL, email VARCHAR(254) NOT NULL, locale VARCHAR(5) NOT NULL, round_ids JSONB NOT NULL, division_id UUID DEFAULT NULL, requested_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, participant_id UUID DEFAULT NULL, competition_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_61997010B3BC57DA ON guest_registration (token_hash)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_619970109D1C3019 ON guest_registration (participant_id)');
        $this->addSql('CREATE INDEX IDX_619970107B39D312E7927C74 ON guest_registration (competition_id, email)');
        $this->addSql('CREATE INDEX IDX_619970107B39D312 ON guest_registration (competition_id)');
        $this->addSql('ALTER TABLE guest_registration ADD CONSTRAINT FK_619970109D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE guest_registration ADD CONSTRAINT FK_619970107B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition ADD registration_without_account BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE guest_registration DROP CONSTRAINT FK_619970109D1C3019');
        $this->addSql('ALTER TABLE guest_registration DROP CONSTRAINT FK_619970107B39D312');
        $this->addSql('DROP TABLE guest_registration');
        $this->addSql('ALTER TABLE competition DROP registration_without_account');
    }
}
