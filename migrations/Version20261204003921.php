<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261204003921 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'competition_standing: count_best + drop_timing (leagues S1)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_standing ADD count_best SMALLINT DEFAULT NULL');
        $this->addSql('ALTER TABLE competition_standing ADD drop_timing VARCHAR(16) DEFAULT \'at_end\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_standing DROP count_best');
        $this->addSql('ALTER TABLE competition_standing DROP drop_timing');
    }
}
