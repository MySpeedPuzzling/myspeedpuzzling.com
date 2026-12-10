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
use SpeedPuzzling\Web\Events\GiftVouchersPurchased;

/**
 * One paid Stripe Checkout of gift vouchers (docs/features/gift-vouchers.md) - its vouchers point here
 * (`voucher.purchase_id`). The buyer may delete their account later: the gift lives on (player SET NULL).
 */
#[Entity]
#[Table(name: 'voucher_purchase')]
#[Index(columns: ['stripe_payment_intent_id'])]
class VoucherPurchase implements EntityWithEvents
{
    use HasEvents;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|DateTimeImmutable $refundedAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $player,
        #[Immutable]
        #[Column(unique: true)]
        public string $stripeCheckoutSessionId,
        #[Immutable]
        #[Column(nullable: true)]
        public null|string $stripePaymentIntentId,
        #[Immutable]
        #[Column]
        public int $months,
        #[Immutable]
        #[Column]
        public int $quantity,
        #[Immutable]
        #[Column]
        public int $amountTotal,
        #[Immutable]
        #[Column(length: 3)]
        public string $currency,
        #[Immutable]
        #[Column(length: 8)]
        public string $locale,
        #[Immutable]
        #[Column]
        public DateTimeImmutable $paidAt,
        #[Column(length: 64, nullable: true)]
        public null|string $stripeInvoiceId = null,
    ) {
        $this->recordThat(new GiftVouchersPurchased($this->id));
    }

    public function markRefunded(DateTimeImmutable $at): void
    {
        $this->refundedAt ??= $at;
    }
}
