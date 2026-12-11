<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210225242 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'membership_day: who was a member on each UTC day (docs/features/membership-days.md)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE membership_day (id UUID NOT NULL, day DATE NOT NULL, paid BOOLEAN NOT NULL, trial BOOLEAN NOT NULL, granted BOOLEAN NOT NULL, recorded_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_6BBE4C5AE5A02990 ON membership_day (day)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_6BBE4C5A99E6F5DFE5A02990 ON membership_day (player_id, day)');
        $this->addSql('CREATE INDEX IDX_6BBE4C5A99E6F5DF ON membership_day (player_id)');
        $this->addSql('ALTER TABLE membership_day ADD CONSTRAINT FK_6BBE4C5A99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE membership_day DROP CONSTRAINT FK_6BBE4C5A99E6F5DF');
        $this->addSql('DROP TABLE membership_day');
    }
}
