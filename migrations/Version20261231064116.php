<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261231064116 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE competition_registration_change (id UUID NOT NULL, changed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, participant_id UUID NOT NULL, question_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX competition_registration_change_by_question ON competition_registration_change (question_id, changed_at)');
        $this->addSql('CREATE UNIQUE INDEX competition_registration_change_unique ON competition_registration_change (participant_id, question_id)');
        $this->addSql('CREATE INDEX IDX_C5C1B8619D1C3019 ON competition_registration_change (participant_id)');
        $this->addSql('CREATE INDEX IDX_C5C1B8611E27F6BF ON competition_registration_change (question_id)');
        $this->addSql('CREATE TABLE competition_registration_look (shown_since TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, id UUID NOT NULL, looked_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, competition_id UUID NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX competition_registration_look_unique ON competition_registration_look (competition_id, player_id)');
        $this->addSql('CREATE INDEX IDX_E4D2CE107B39D312 ON competition_registration_look (competition_id)');
        $this->addSql('CREATE INDEX IDX_E4D2CE1099E6F5DF ON competition_registration_look (player_id)');
        $this->addSql('ALTER TABLE competition_registration_change ADD CONSTRAINT FK_C5C1B8619D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_registration_change ADD CONSTRAINT FK_C5C1B8611E27F6BF FOREIGN KEY (question_id) REFERENCES competition_registration_question (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_registration_look ADD CONSTRAINT FK_E4D2CE107B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_registration_look ADD CONSTRAINT FK_E4D2CE1099E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_registration_change DROP CONSTRAINT FK_C5C1B8619D1C3019');
        $this->addSql('ALTER TABLE competition_registration_change DROP CONSTRAINT FK_C5C1B8611E27F6BF');
        $this->addSql('ALTER TABLE competition_registration_look DROP CONSTRAINT FK_E4D2CE107B39D312');
        $this->addSql('ALTER TABLE competition_registration_look DROP CONSTRAINT FK_E4D2CE1099E6F5DF');
        $this->addSql('DROP TABLE competition_registration_change');
        $this->addSql('DROP TABLE competition_registration_look');
    }
}
