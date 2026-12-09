<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261208212218 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Event participant names privacy: participant_names + participant_name_order on competition';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition ADD participant_names VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE competition ADD participant_name_order VARCHAR(20) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition DROP participant_names');
        $this->addSql('ALTER TABLE competition DROP participant_name_order');
    }
}
