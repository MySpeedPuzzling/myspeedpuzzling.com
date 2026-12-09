<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261209011124 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE community_period_stats ADD prev_puzzles INT DEFAULT NULL');
        $this->addSql('ALTER TABLE community_period_stats ADD prev_pieces BIGINT DEFAULT NULL');
        $this->addSql('ALTER TABLE community_period_stats ADD prev_seconds BIGINT DEFAULT NULL');
        $this->addSql('ALTER TABLE community_period_stats ADD prev_puzzlers INT DEFAULT NULL');
        $this->addSql('ALTER TABLE community_period_stats ADD prev_countries INT DEFAULT NULL');
        $this->addSql('ALTER TABLE community_period_stats ADD prev_new_puzzlers INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE community_period_stats DROP prev_puzzles');
        $this->addSql('ALTER TABLE community_period_stats DROP prev_pieces');
        $this->addSql('ALTER TABLE community_period_stats DROP prev_seconds');
        $this->addSql('ALTER TABLE community_period_stats DROP prev_puzzlers');
        $this->addSql('ALTER TABLE community_period_stats DROP prev_countries');
        $this->addSql('ALTER TABLE community_period_stats DROP prev_new_puzzlers');
    }
}
