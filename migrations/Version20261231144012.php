<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261231144012 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE stopwatch_person (id UUID NOT NULL, guest_name VARCHAR(255) DEFAULT NULL, added_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, position INT NOT NULL, stopwatch_id UUID NOT NULL, player_id UUID DEFAULT NULL, added_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FEC15FAF1452766E99E6F5DF ON stopwatch_person (stopwatch_id, player_id)');
        $this->addSql('CREATE INDEX IDX_FEC15FAF1452766E ON stopwatch_person (stopwatch_id)');
        $this->addSql('CREATE INDEX IDX_FEC15FAF99E6F5DF ON stopwatch_person (player_id)');
        $this->addSql('CREATE INDEX IDX_FEC15FAF55B127A4 ON stopwatch_person (added_by_id)');
        $this->addSql('ALTER TABLE stopwatch_person ADD CONSTRAINT FK_FEC15FAF1452766E FOREIGN KEY (stopwatch_id) REFERENCES stopwatch (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE stopwatch_person ADD CONSTRAINT FK_FEC15FAF99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE stopwatch_person ADD CONSTRAINT FK_FEC15FAF55B127A4 FOREIGN KEY (added_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE stopwatch_person DROP CONSTRAINT FK_FEC15FAF1452766E');
        $this->addSql('ALTER TABLE stopwatch_person DROP CONSTRAINT FK_FEC15FAF99E6F5DF');
        $this->addSql('ALTER TABLE stopwatch_person DROP CONSTRAINT FK_FEC15FAF55B127A4');
        $this->addSql('DROP TABLE stopwatch_person');
    }
}
