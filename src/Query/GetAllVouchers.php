<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\VoucherOverview;
use SpeedPuzzling\Web\Value\VoucherOrigin;

/**
 * Admin voucher list. A revoked voucher (its gift payment returned) can no longer be redeemed, so it is listed with the
 * expired ones, never as available.
 */
readonly final class GetAllVouchers
{
    private const string UNUSED = <<<SQL
(
    (v.voucher_type IN ('free_months', 'lifetime') AND v.used_at IS NULL) OR
    (v.voucher_type = 'percentage_discount' AND (SELECT COUNT(*) FROM voucher_claim WHERE voucher_id = v.id) < v.max_uses)
)
SQL;

    private const string AVAILABLE = '(v.valid_until >= :now AND v.revoked_at IS NULL AND ' . self::UNUSED . ')';

    private const string USED = <<<SQL
(
    (v.voucher_type IN ('free_months', 'lifetime') AND v.used_at IS NOT NULL) OR
    (v.voucher_type = 'percentage_discount' AND (SELECT COUNT(*) FROM voucher_claim WHERE voucher_id = v.id) >= v.max_uses)
)
SQL;

    private const string EXPIRED = '((v.valid_until < :now OR v.revoked_at IS NOT NULL) AND ' . self::UNUSED . ')';

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array{available: int, used: int, expired: int}
     */
    public function countByStatus(DateTimeImmutable $now, VoucherOrigin $origin = VoucherOrigin::All): array
    {
        $available = self::AVAILABLE;
        $used = self::USED;
        $expired = self::EXPIRED;
        $originCondition = $origin->sqlCondition();

        $query = <<<SQL
SELECT
    COUNT(*) FILTER (WHERE {$available}) AS available,
    COUNT(*) FILTER (WHERE {$used}) AS used,
    COUNT(*) FILTER (WHERE {$expired}) AS expired
FROM voucher v
WHERE {$originCondition}
SQL;

        $row = $this->database->fetchAssociative($query, [
            'now' => $now->format('Y-m-d H:i:s'),
        ]);

        if ($row === false) {
            return ['available' => 0, 'used' => 0, 'expired' => 0];
        }

        return [
            'available' => (int) $row['available'], // @phpstan-ignore cast.int
            'used' => (int) $row['used'], // @phpstan-ignore cast.int
            'expired' => (int) $row['expired'], // @phpstan-ignore cast.int
        ];
    }

    /**
     * @return array<VoucherOverview>
     */
    public function allAvailable(DateTimeImmutable $now, VoucherOrigin $origin = VoucherOrigin::All): array
    {
        return $this->fetch(self::AVAILABLE, $origin, 'v.created_at DESC', $now);
    }

    /**
     * @return array<VoucherOverview>
     */
    public function allUsed(VoucherOrigin $origin = VoucherOrigin::All): array
    {
        return $this->fetch(self::USED, $origin, 'COALESCE(v.used_at, v.created_at) DESC', null);
    }

    /**
     * @return array<VoucherOverview>
     */
    public function allExpired(DateTimeImmutable $now, VoucherOrigin $origin = VoucherOrigin::All): array
    {
        return $this->fetch(self::EXPIRED, $origin, 'COALESCE(v.revoked_at, v.valid_until) DESC', $now);
    }

    /**
     * @return array<VoucherOverview>
     */
    private function fetch(string $status, VoucherOrigin $origin, string $orderBy, null|DateTimeImmutable $now): array
    {
        $originCondition = $origin->sqlCondition();

        $query = <<<SQL
SELECT
    v.id,
    v.code,
    v.months_value,
    v.valid_until,
    v.created_at,
    v.used_at,
    v.revoked_at,
    v.internal_note,
    v.voucher_type,
    v.percentage_discount,
    v.max_uses,
    v.free_period_starts_at,
    v.free_period_ends_at,
    p.id AS used_by_id,
    p.name AS used_by_name,
    (SELECT COUNT(*) FROM voucher_claim WHERE voucher_id = v.id) AS usage_count,
    vp.id AS purchase_id,
    vp.amount_total AS purchase_amount_total,
    vp.quantity AS purchase_quantity,
    vp.currency AS purchase_currency,
    vp.paid_at AS purchase_paid_at,
    vp.refunded_at AS purchase_refunded_at,
    buyer.id AS buyer_id,
    buyer.name AS buyer_name,
    buyer.code AS buyer_code
FROM voucher v
LEFT JOIN player p ON p.id = v.used_by_id
LEFT JOIN voucher_purchase vp ON vp.id = v.purchase_id
LEFT JOIN player buyer ON buyer.id = vp.player_id
WHERE {$status} AND {$originCondition}
ORDER BY {$orderBy}
SQL;

        $rows = $this->database->fetchAllAssociative(
            $query,
            $now !== null ? ['now' => $now->format('Y-m-d H:i:s')] : [],
        );

        return array_map(
            static fn(array $row): VoucherOverview => VoucherOverview::fromDatabaseRow($row),
            $rows,
        );
    }
}
