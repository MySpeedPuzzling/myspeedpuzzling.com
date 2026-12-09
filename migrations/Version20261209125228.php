<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Puzzled 2026 public page: a private owner's confirmation of the warning (docs/features/puzzled-2026.md "The public page")
 */
final class Version20261209125228 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Puzzled 2026: player_year_recap.public_page_confirmed_while_private';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE player_year_recap ADD public_page_confirmed_while_private BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE player_year_recap DROP public_page_confirmed_while_private');
    }
}
