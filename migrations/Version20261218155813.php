<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218155813 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Time-lapse video: the claim token of the attempt holding the claim (venue.md §5)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE online_timelapse_video ADD claim_token VARCHAR(32) NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE online_timelapse_video DROP claim_token');
    }
}
