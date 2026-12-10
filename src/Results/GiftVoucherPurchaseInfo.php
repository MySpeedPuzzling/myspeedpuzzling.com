<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * The purchase a bought voucher came from, as the admin voucher list shows it
 */
readonly final class GiftVoucherPurchaseInfo
{
    public function __construct(
        public string $id,
        public int $amountTotal,
        public int $quantity,
        public string $currency,
        public DateTimeImmutable $paidAt,
        public null|DateTimeImmutable $refundedAt,
        public null|string $buyerId,
        public null|string $buyerName,
        public null|string $buyerCode,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromDatabaseRow(array $row): null|self
    {
        $id = $row['purchase_id'] ?? null;

        if (!is_string($id)) {
            return null;
        }

        $amountTotal = $row['purchase_amount_total'];
        assert(is_int($amountTotal));
        $quantity = $row['purchase_quantity'];
        assert(is_int($quantity));
        $currency = $row['purchase_currency'];
        assert(is_string($currency));
        $paidAt = $row['purchase_paid_at'];
        assert(is_string($paidAt));
        $refundedAt = $row['purchase_refunded_at'];
        assert(is_string($refundedAt) || $refundedAt === null);

        return new self(
            id: $id,
            amountTotal: $amountTotal,
            quantity: $quantity,
            currency: strtoupper($currency),
            paidAt: new DateTimeImmutable($paidAt),
            refundedAt: $refundedAt !== null ? new DateTimeImmutable($refundedAt) : null,
            buyerId: is_string($row['buyer_id']) ? $row['buyer_id'] : null,
            buyerName: is_string($row['buyer_name']) ? $row['buyer_name'] : null,
            buyerCode: is_string($row['buyer_code']) ? $row['buyer_code'] : null,
        );
    }

    /**
     * The price of one voucher, e.g. "30.00 EUR" - every voucher of a purchase has the same value
     */
    public function pricePerVoucher(): string
    {
        $cents = intdiv($this->amountTotal, max(1, $this->quantity));

        return number_format($cents / 100, $cents % 100 === 0 ? 0 : 2, '.', ' ') . ' ' . $this->currency;
    }
}
