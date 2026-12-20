<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261220091650 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_check_in_request ADD came_with JSONB DEFAULT \'[]\' NOT NULL');
        $this->addSql('ALTER TABLE online_check_in_request ADD partners_to_confirm JSONB DEFAULT \'[]\' NOT NULL');
        $this->addSql('ALTER TABLE online_check_in_request ADD teams JSONB DEFAULT \'[]\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_check_in_request DROP came_with');
        $this->addSql('ALTER TABLE online_check_in_request DROP partners_to_confirm');
        $this->addSql('ALTER TABLE online_check_in_request DROP teams');
    }
}
