<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\Table;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\Revenue\RevenuePaymentKind;
use SpeedPuzzling\Web\Value\Revenue\RevenueSource;

/**
 * One money movement of the revenue ledger (docs/features/revenue.md): a Stripe balance transaction (payment, refund,
 * dispute - Stripe's own CZK amount and fee), or an App Store / Google Play payment (the price the player paid, in CZK at
 * the Czech National Bank's rate of its day, the store's cut estimated). Written only by the revenue sync, idempotent by
 * `external_id`; money back is a row of its own with a negative amount, so a day's net is a plain sum.
 */
#[Entity]
#[Table(name: 'revenue_payment')]
#[Index(columns: ['paid_at'])]
#[Index(columns: ['subscription_ref'])]
class RevenuePayment
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        /** Stripe balance transaction id (`txn_…`), `apple:<transactionId>`, `google:<orderId>` */
        #[Immutable]
        #[Column(length: 128, unique: true)]
        public string $externalId,
        #[Immutable]
        #[Column(length: 16, enumType: RevenueSource::class)]
        public RevenueSource $source,
        #[Immutable]
        #[Column(length: 10, enumType: Platform::class)]
        public Platform $platform,
        #[Column(length: 16, enumType: RevenuePaymentKind::class)]
        public RevenuePaymentKind $kind,
        #[Immutable]
        #[Column]
        public DateTimeImmutable $paidAt,
        /** In the currency's minor unit as the payer paid it, negative for money back */
        #[Column]
        public int $amount,
        #[Column(length: 3)]
        public string $currency,
        /** Haléře (CZK × 100), negative for money back */
        #[Column]
        public int $amountCzk,
        /** Stripe's fee, or the store's estimated share - haléře */
        #[Column]
        public int $feeCzk,
        /** `month` / `year` for a subscription payment, null otherwise */
        #[Column(length: 8, nullable: true)]
        public null|string $billingInterval,
        /** Stripe subscription id or store_subscription id - a refund carries its payment's */
        #[Column(length: 128, nullable: true)]
        public null|string $subscriptionRef,
        /** The payment a refund or dispute belongs to (Stripe charge id, the store payment's external id) */
        #[Column(length: 128, nullable: true)]
        public null|string $chargeRef,
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $player,
        #[Column]
        public DateTimeImmutable $recordedAt,
        /** The tax inside the amount that never reaches us, haléře: net = amount - tax - fee (StoreVat, for now an estimate) */
        #[Column(options: ['default' => 0])]
        public int $taxCzk = 0,
        /** Where it was paid, two letters - the stores tell it, Stripe's rows have none */
        #[Column(length: 2, nullable: true)]
        public null|string $country = null,
    ) {
    }
}
