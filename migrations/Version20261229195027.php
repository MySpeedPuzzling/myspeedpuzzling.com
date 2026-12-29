<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261229195027 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE competition_registration_answer (text TEXT DEFAULT NULL, option_ids JSONB DEFAULT \'[]\' NOT NULL, answered_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, id UUID NOT NULL, question_id UUID NOT NULL, participant_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX competition_registration_answer_unique ON competition_registration_answer (question_id, participant_id)');
        $this->addSql('CREATE INDEX IDX_5F4B0C641E27F6BF ON competition_registration_answer (question_id)');
        $this->addSql('CREATE INDEX IDX_5F4B0C649D1C3019 ON competition_registration_answer (participant_id)');
        $this->addSql('CREATE TABLE competition_registration_named_puzzler (id UUID NOT NULL, position SMALLINT NOT NULL, name VARCHAR(255) NOT NULL, player_id UUID DEFAULT NULL, answer_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_3106DFBE99E6F5DF ON competition_registration_named_puzzler (player_id)');
        $this->addSql('CREATE INDEX IDX_3106DFBEAA334807 ON competition_registration_named_puzzler (answer_id)');
        $this->addSql('CREATE TABLE competition_registration_question (label VARCHAR(120) DEFAULT NULL, help VARCHAR(300) DEFAULT NULL, is_required BOOLEAN DEFAULT false NOT NULL, options JSONB DEFAULT \'[]\' NOT NULL, max_people SMALLINT DEFAULT NULL, asks_team_name BOOLEAN DEFAULT false NOT NULL, asks_people BOOLEAN DEFAULT false NOT NULL, only_chosen_rounds BOOLEAN DEFAULT false NOT NULL, put_aside_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, kind VARCHAR(20) NOT NULL, preset VARCHAR(20) DEFAULT NULL, position SMALLINT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, competition_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_C02A56397B39D312 ON competition_registration_question (competition_id)');
        $this->addSql('CREATE TABLE competition_registration_question_round (id UUID NOT NULL, question_id UUID NOT NULL, round_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX competition_registration_question_round_unique ON competition_registration_question_round (question_id, round_id)');
        $this->addSql('CREATE INDEX IDX_85D0B3BC1E27F6BF ON competition_registration_question_round (question_id)');
        $this->addSql('CREATE INDEX IDX_85D0B3BCA6005CA0 ON competition_registration_question_round (round_id)');
        $this->addSql('ALTER TABLE competition_registration_answer ADD CONSTRAINT FK_5F4B0C641E27F6BF FOREIGN KEY (question_id) REFERENCES competition_registration_question (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_registration_answer ADD CONSTRAINT FK_5F4B0C649D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_registration_named_puzzler ADD CONSTRAINT FK_3106DFBE99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_registration_named_puzzler ADD CONSTRAINT FK_3106DFBEAA334807 FOREIGN KEY (answer_id) REFERENCES competition_registration_answer (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_registration_question ADD CONSTRAINT FK_C02A56397B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_registration_question_round ADD CONSTRAINT FK_85D0B3BC1E27F6BF FOREIGN KEY (question_id) REFERENCES competition_registration_question (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_registration_question_round ADD CONSTRAINT FK_85D0B3BCA6005CA0 FOREIGN KEY (round_id) REFERENCES competition_round (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition ADD registration_has_own_questions BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE competition ADD registration_answers_until DATE DEFAULT NULL');
        $this->addSql('ALTER TABLE guest_registration ADD own_answers JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_registration_answer DROP CONSTRAINT FK_5F4B0C641E27F6BF');
        $this->addSql('ALTER TABLE competition_registration_answer DROP CONSTRAINT FK_5F4B0C649D1C3019');
        $this->addSql('ALTER TABLE competition_registration_named_puzzler DROP CONSTRAINT FK_3106DFBE99E6F5DF');
        $this->addSql('ALTER TABLE competition_registration_named_puzzler DROP CONSTRAINT FK_3106DFBEAA334807');
        $this->addSql('ALTER TABLE competition_registration_question DROP CONSTRAINT FK_C02A56397B39D312');
        $this->addSql('ALTER TABLE competition_registration_question_round DROP CONSTRAINT FK_85D0B3BC1E27F6BF');
        $this->addSql('ALTER TABLE competition_registration_question_round DROP CONSTRAINT FK_85D0B3BCA6005CA0');
        $this->addSql('DROP TABLE competition_registration_answer');
        $this->addSql('DROP TABLE competition_registration_named_puzzler');
        $this->addSql('DROP TABLE competition_registration_question');
        $this->addSql('DROP TABLE competition_registration_question_round');
        $this->addSql('ALTER TABLE competition DROP registration_has_own_questions');
        $this->addSql('ALTER TABLE competition DROP registration_answers_until');
        $this->addSql('ALTER TABLE guest_registration DROP own_answers');
    }
}
