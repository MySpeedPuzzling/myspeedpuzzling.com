<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261226001502 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A sale remembers its currency; the sales from before get the one their seller uses today';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE sold_swapped_item ADD currency VARCHAR(50) DEFAULT NULL');

        // The filled values are the seller's currency at the time of this migration, not of the sale (Jan's pick, 2026-12-26).
        // The same order as SellSwapListSettings::shownCurrency(); no currency set, or the account deleted = NULL, as before
        $this->addSql(<<<'SQL'
UPDATE sold_swapped_item sale
SET currency = LEFT(COALESCE(
    NULLIF(TRIM(seller.sell_swap_list_settings->>'custom_currency'), ''),
    NULLIF(NULLIF(TRIM(seller.sell_swap_list_settings->>'currency'), ''), 'custom')
), 50)
FROM player seller
WHERE seller.id = sale.seller_id
    AND seller.sell_swap_list_settings IS NOT NULL
    AND sale.price IS NOT NULL
SQL);
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE sold_swapped_item DROP currency');
    }
}
