<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * A gift voucher as its buyer sees it: the code, what it gives and whether it was redeemed - never who redeemed it
 * (private profiles, the blocklist), only when.
 */
readonly final class PurchasedGiftVoucher
{
    public function __construct(
        public string $voucherId,
        public string $code,
        public int $months,
        public DateTimeImmutable $validUntil,
        public DateTimeImmutable $purchasedAt,
        public null|DateTimeImmutable $redeemedAt,
        public null|DateTimeImmutable $revokedAt,
    ) {
    }

    /**
     * @param array{
     *     voucher_id: string,
     *     code: string,
     *     months_value: int,
     *     valid_until: string,
     *     paid_at: string,
     *     used_at: null|string,
     *     revoked_at: null|string,
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            voucherId: $row['voucher_id'],
            code: $row['code'],
            months: $row['months_value'],
            validUntil: new DateTimeImmutable($row['valid_until']),
            purchasedAt: new DateTimeImmutable($row['paid_at']),
            redeemedAt: $row['used_at'] !== null ? new DateTimeImmutable($row['used_at']) : null,
            revokedAt: $row['revoked_at'] !== null ? new DateTimeImmutable($row['revoked_at']) : null,
        );
    }

    /**
     * redeemed | revoked | expired | available
     */
    public function status(DateTimeImmutable $now): string
    {
        return match (true) {
            $this->redeemedAt !== null => 'redeemed',
            $this->revokedAt !== null => 'revoked',
            $now > $this->validUntil => 'expired',
            default => 'available',
        };
    }

    public function isAvailable(DateTimeImmutable $now): bool
    {
        return $this->status($now) === 'available';
    }
}
