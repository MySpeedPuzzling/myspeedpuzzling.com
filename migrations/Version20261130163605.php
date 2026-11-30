<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130163605 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A round records the player who typed its time limit while it had none (unfinished results, typed time limit)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_round ADD minutes_limit_filled_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE competition_round ADD minutes_limit_filled_by_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE competition_round ADD CONSTRAINT FK_3659D8E22631BDD4 FOREIGN KEY (minutes_limit_filled_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_3659D8E22631BDD4 ON competition_round (minutes_limit_filled_by_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_round DROP CONSTRAINT FK_3659D8E22631BDD4');
        $this->addSql('DROP INDEX IDX_3659D8E22631BDD4');
        $this->addSql('ALTER TABLE competition_round DROP minutes_limit_filled_at');
        $this->addSql('ALTER TABLE competition_round DROP minutes_limit_filled_by_id');
    }
}
