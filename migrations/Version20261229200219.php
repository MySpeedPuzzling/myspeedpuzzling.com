<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * docs/features/revenue.md "Net"
 */
final class Version20261229200219 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Revenue ledger: the tax inside a payment and the country it was paid in';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE revenue_payment ADD tax_czk INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE revenue_payment ADD country VARCHAR(2) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE revenue_payment DROP tax_czk');
        $this->addSql('ALTER TABLE revenue_payment DROP country');
    }
}
