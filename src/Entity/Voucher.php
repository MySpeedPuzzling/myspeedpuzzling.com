<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\VoucherType;

#[Entity]
class Voucher
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|DateTimeImmutable $usedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $usedBy = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $stripeCouponId = null;

    /**
     * When the free months of a claimed free-months voucher begin - for a running subscription that is
     * the end of its current billing period, so the membership page can say when billing pauses.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|DateTimeImmutable $freePeriodStartsAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|DateTimeImmutable $freePeriodEndsAt = null;

    /**
     * A bought gift voucher whose payment was refunded or lost in a dispute - it can not be redeemed anymore
     * (docs/features/gift-vouchers.md "Refunds and disputes")
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|DateTimeImmutable $revokedAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(length: 32, unique: true)]
        public string $code,
        #[Immutable]
        #[Column(nullable: true)]
        public null|int $monthsValue,
        #[Immutable]
        #[Column]
        public DateTimeImmutable $validUntil,
        #[Immutable]
        #[Column]
        public DateTimeImmutable $createdAt,
        #[Immutable]
        #[Column(type: 'text', nullable: true)]
        public null|string $internalNote = null,
        #[Immutable]
        #[Column(type: Types::STRING, enumType: VoucherType::class, options: ['default' => 'free_months'])]
        public VoucherType $voucherType = VoucherType::FreeMonths,
        #[Immutable]
        #[Column(nullable: true)]
        public null|int $percentageDiscount = null,
        #[Immutable]
        #[Column(options: ['default' => 1])]
        public int $maxUses = 1,
        /** Set for a gift voucher somebody bought (docs/features/gift-vouchers.md), null for vouchers we hand out */
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|VoucherPurchase $purchase = null,
    ) {
    }

    public function markAsUsed(Player $player, DateTimeImmutable $usedAt): void
    {
        $this->usedBy = $player;
        $this->usedAt = $usedAt;
    }

    public function recordFreePeriod(DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): void
    {
        $this->freePeriodStartsAt = $startsAt;
        $this->freePeriodEndsAt = $endsAt;
    }

    public function isUsedBy(Player $player): bool
    {
        return $this->usedBy !== null && $this->usedBy->id->equals($player->id);
    }

    public function isUsed(): bool
    {
        return $this->usedAt !== null;
    }

    public function isExpired(DateTimeImmutable $now): bool
    {
        return $now > $this->validUntil;
    }

    public function isAvailable(DateTimeImmutable $now): bool
    {
        return !$this->isUsed() && !$this->isExpired($now) && !$this->isRevoked();
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function isBoughtGift(): bool
    {
        return $this->purchase !== null;
    }

    /**
     * Only an unused voucher can be revoked - months already added to a membership stay (Jan decides case by case)
     */
    public function revoke(DateTimeImmutable $at): bool
    {
        if ($this->isUsed() || $this->isRevoked()) {
            return false;
        }

        $this->revokedAt = $at;

        return true;
    }

    public function isFreeMonths(): bool
    {
        return $this->voucherType === VoucherType::FreeMonths;
    }

    public function isPercentageDiscount(): bool
    {
        return $this->voucherType === VoucherType::PercentageDiscount;
    }

    public function isLifetime(): bool
    {
        return $this->voucherType === VoucherType::Lifetime;
    }

    public function hasRemainingUses(int $currentUsageCount): bool
    {
        return $currentUsageCount < $this->maxUses;
    }

    public function setStripeCouponId(string $couponId): void
    {
        $this->stripeCouponId = $couponId;
    }
}
