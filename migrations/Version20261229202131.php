<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261229202131 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE puzzle_change_request ADD wrong_box_picture VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE puzzle_change_request ADD proposed_image_place VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE puzzle_change_request DROP wrong_box_picture');
        $this->addSql('ALTER TABLE puzzle_change_request DROP proposed_image_place');
    }
}
