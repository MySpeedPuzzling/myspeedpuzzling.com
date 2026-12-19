<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\Table;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * A copy of one Stripe subscription for the revenue dashboard (docs/features/revenue.md): when it started, its trial,
 * price, discount and end - `membership` keeps only one current row per player, so a resubscribe or an ended
 * subscription would be lost there. Overwritten by every revenue sync from Stripe's list; never read by billing.
 */
#[Entity]
#[Table(name: 'stripe_subscription_record')]
class StripeSubscriptionRecord
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(length: 64, unique: true)]
        public string $stripeSubscriptionId,
        #[Column(length: 64)]
        public string $stripeCustomerId,
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $player,
        /** Stripe's status: active, trialing, past_due, unpaid, canceled, incomplete, incomplete_expired, paused */
        #[Column(length: 24)]
        public string $status,
        #[Column(length: 64, nullable: true)]
        public null|string $priceLookupKey,
        /** `month` / `year` */
        #[Column(length: 8)]
        public string $billingInterval,
        /** The price in the currency's minor unit, before the discount */
        #[Column]
        public int $unitAmount,
        #[Column(length: 3)]
        public string $currency,
        /** A percent-off coupon on the subscription (vouchers), 0 without one */
        #[Column(type: 'smallint')]
        public int $discountPercent,
        #[Column]
        public DateTimeImmutable $startedAt,
        #[Column(nullable: true)]
        public null|DateTimeImmutable $trialEndsAt,
        /** Set to end at its period's end (Stripe's "won't renew"), or a cancel date set */
        #[Column]
        public bool $cancelling,
        #[Column(nullable: true)]
        public null|DateTimeImmutable $canceledAt,
        #[Column(nullable: true)]
        public null|DateTimeImmutable $endedAt,
        #[Column]
        public DateTimeImmutable $syncedAt,
    ) {
    }
}
