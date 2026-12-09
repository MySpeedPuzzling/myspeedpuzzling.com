<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Voucher;
use SpeedPuzzling\Web\Entity\VoucherPurchase;
use SpeedPuzzling\Web\Exceptions\VoucherPurchaseNotFound;

readonly final class VoucherPurchaseRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws VoucherPurchaseNotFound
     */
    public function get(string $purchaseId): VoucherPurchase
    {
        if (!Uuid::isValid($purchaseId)) {
            throw new VoucherPurchaseNotFound();
        }

        $purchase = $this->entityManager->find(VoucherPurchase::class, $purchaseId);

        if ($purchase === null) {
            throw new VoucherPurchaseNotFound();
        }

        return $purchase;
    }

    public function findByCheckoutSessionId(string $checkoutSessionId): null|VoucherPurchase
    {
        return $this->entityManager->getRepository(VoucherPurchase::class)->findOneBy([
            'stripeCheckoutSessionId' => $checkoutSessionId,
        ]);
    }

    public function findByPaymentIntentId(string $paymentIntentId): null|VoucherPurchase
    {
        return $this->entityManager->getRepository(VoucherPurchase::class)->findOneBy([
            'stripePaymentIntentId' => $paymentIntentId,
        ]);
    }

    /**
     * @return list<Voucher>
     */
    public function vouchersOf(VoucherPurchase $purchase): array
    {
        /** @var list<Voucher> $vouchers */
        $vouchers = $this->entityManager->getRepository(Voucher::class)->findBy(
            ['purchase' => $purchase],
            ['createdAt' => 'ASC', 'code' => 'ASC'],
        );

        return $vouchers;
    }

    public function save(VoucherPurchase $purchase): void
    {
        $this->entityManager->persist($purchase);
    }
}
