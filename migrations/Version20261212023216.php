<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261212023216 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Pair/team predictions step 3: the frozen group_shown prediction keeps its rough flag, basis, results together and fingerprint';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE solving_time_prediction ADD rough BOOLEAN DEFAULT NULL');
        $this->addSql('ALTER TABLE solving_time_prediction ADD basis VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE solving_time_prediction ADD results_together INT DEFAULT NULL');
        $this->addSql('ALTER TABLE solving_time_prediction ADD fingerprint VARCHAR(32) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE solving_time_prediction DROP rough');
        $this->addSql('ALTER TABLE solving_time_prediction DROP basis');
        $this->addSql('ALTER TABLE solving_time_prediction DROP results_together');
        $this->addSql('ALTER TABLE solving_time_prediction DROP fingerprint');
    }
}
