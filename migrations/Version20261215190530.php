<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215190530 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'In-app discounts: the percentage of a discounted store subscription and the voucher claim that allows it';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE store_subscription ADD discount_percent SMALLINT DEFAULT NULL');
        $this->addSql('ALTER TABLE store_subscription ADD discount_claim_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE store_subscription ADD CONSTRAINT FK_B4AF4FE71A908C00 FOREIGN KEY (discount_claim_id) REFERENCES voucher_claim (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_B4AF4FE71A908C00 ON store_subscription (discount_claim_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE store_subscription DROP CONSTRAINT FK_B4AF4FE71A908C00');
        $this->addSql('DROP INDEX IDX_B4AF4FE71A908C00');
        $this->addSql('ALTER TABLE store_subscription DROP discount_percent');
        $this->addSql('ALTER TABLE store_subscription DROP discount_claim_id');
    }
}
