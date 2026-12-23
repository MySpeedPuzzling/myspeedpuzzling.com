<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Extra time after an online round's limit (docs/features/online-competitions/extra-time.md): the round's setting (null =
 * off, every existing round) and the "in extra time" mark of an official result (false for every existing one).
 */
final class Version20261223203255 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Online extra time: online_round.extra_minutes and the result_in_extra_time mark of round entries';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE competition_participant_round ADD result_in_extra_time BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE competition_team ADD result_in_extra_time BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE online_round ADD extra_minutes SMALLINT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE competition_participant_round DROP result_in_extra_time');
        $this->addSql('ALTER TABLE competition_team DROP result_in_extra_time');
        $this->addSql('ALTER TABLE online_round DROP extra_minutes');
    }
}
