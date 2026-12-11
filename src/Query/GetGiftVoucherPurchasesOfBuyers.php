<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

readonly final class GetGiftVoucherPurchasesOfBuyers
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Every gift voucher purchase whose buyer still has an account and that was not refunded, oldest first
     *
     * @return list<string>
     */
    public function ids(): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(<<<'SQL'
SELECT id
FROM voucher_purchase
WHERE player_id IS NOT NULL
  AND refunded_at IS NULL
ORDER BY paid_at, id
SQL);

        return $ids;
    }
}
