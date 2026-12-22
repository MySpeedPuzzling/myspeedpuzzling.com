<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261220204524 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Online venue F3: lounge tables (online_table, online_table_seat)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE online_table (id UUID NOT NULL, scope VARCHAR(120) NOT NULL, number SMALLINT NOT NULL, name VARCHAR(40) NOT NULL, knock_first BOOLEAN DEFAULT false NOT NULL, opened_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, empty_since TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, called_back_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, closed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, competition_id UUID NOT NULL, opened_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX online_table_scope ON online_table (scope)');
        $this->addSql('CREATE INDEX online_table_opened_at ON online_table (opened_at)');
        $this->addSql('CREATE INDEX IDX_C996489B7B39D312 ON online_table (competition_id)');
        $this->addSql('CREATE INDEX IDX_C996489BAB159F5 ON online_table (opened_by_id)');
        $this->addSql('CREATE TABLE online_table_seat (id UUID NOT NULL, status VARCHAR(16) NOT NULL, since TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, table_id UUID NOT NULL, participant_id UUID DEFAULT NULL, host_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX online_table_seat_participant ON online_table_seat (table_id, participant_id)');
        $this->addSql('CREATE UNIQUE INDEX online_table_seat_host ON online_table_seat (table_id, host_id)');
        $this->addSql('CREATE INDEX IDX_7BA988EBECFF285C ON online_table_seat (table_id)');
        $this->addSql('CREATE INDEX IDX_7BA988EB9D1C3019 ON online_table_seat (participant_id)');
        $this->addSql('CREATE INDEX IDX_7BA988EB1FB8D185 ON online_table_seat (host_id)');
        $this->addSql('ALTER TABLE online_table ADD CONSTRAINT FK_C996489B7B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_table ADD CONSTRAINT FK_C996489BAB159F5 FOREIGN KEY (opened_by_id) REFERENCES competition_participant (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_table_seat ADD CONSTRAINT FK_7BA988EBECFF285C FOREIGN KEY (table_id) REFERENCES online_table (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_table_seat ADD CONSTRAINT FK_7BA988EB9D1C3019 FOREIGN KEY (participant_id) REFERENCES competition_participant (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_table_seat ADD CONSTRAINT FK_7BA988EB1FB8D185 FOREIGN KEY (host_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_table DROP CONSTRAINT FK_C996489B7B39D312');
        $this->addSql('ALTER TABLE online_table DROP CONSTRAINT FK_C996489BAB159F5');
        $this->addSql('ALTER TABLE online_table_seat DROP CONSTRAINT FK_7BA988EBECFF285C');
        $this->addSql('ALTER TABLE online_table_seat DROP CONSTRAINT FK_7BA988EB9D1C3019');
        $this->addSql('ALTER TABLE online_table_seat DROP CONSTRAINT FK_7BA988EB1FB8D185');
        $this->addSql('DROP TABLE online_table');
        $this->addSql('DROP TABLE online_table_seat');
    }
}
