<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270101070036 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Online rounds: online_round.calls_while_puzzling - whose pages show the other cameras while people puzzle (nobody for every older round) and since when (docs/features/online-competitions/call-while-puzzling.md)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_round ADD calls_while_puzzling VARCHAR(16) DEFAULT \'nobody\' NOT NULL');
        $this->addSql('ALTER TABLE online_round ADD calls_while_puzzling_since TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_round DROP calls_while_puzzling');
        $this->addSql('ALTER TABLE online_round DROP calls_while_puzzling_since');
    }
}
