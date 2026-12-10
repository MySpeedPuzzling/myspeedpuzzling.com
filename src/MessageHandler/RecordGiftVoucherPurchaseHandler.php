<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateInterval;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Voucher;
use SpeedPuzzling\Web\Entity\VoucherPurchase;
use SpeedPuzzling\Web\Exceptions\CouldNotGenerateUniqueCode;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RecordGiftVoucherPurchase;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\VoucherPurchaseRepository;
use SpeedPuzzling\Web\Repository\VoucherRepository;
use SpeedPuzzling\Web\Services\VoucherCodeGenerator;
use SpeedPuzzling\Web\Value\GiftVoucherOffer;
use SpeedPuzzling\Web\Value\VoucherType;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Once per checkout session: the webhook and the success page race each other, the lock + the unique session id make
 * the loser a no-op. Each voucher is an ordinary single-use FreeMonths voucher, redeemable for 3 years - the redeem side
 * (ClaimVoucherHandler) does not know it was bought.
 */
#[AsMessageHandler]
readonly final class RecordGiftVoucherPurchaseHandler
{
    private const int CODE_LENGTH = 12;

    public function __construct(
        private VoucherPurchaseRepository $voucherPurchaseRepository,
        private VoucherRepository $voucherRepository,
        private PlayerRepository $playerRepository,
        private VoucherCodeGenerator $voucherCodeGenerator,
        private LockFactory $lockFactory,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws CouldNotGenerateUniqueCode
     */
    public function __invoke(RecordGiftVoucherPurchase $message): void
    {
        $lock = $this->lockFactory->createLock('gift-voucher-purchase-' . $message->checkoutSessionId);
        $lock->acquire(blocking: true);

        try {
            if ($this->voucherPurchaseRepository->findByCheckoutSessionId($message->checkoutSessionId) !== null) {
                return;
            }

            $player = null;

            if ($message->playerId !== null) {
                try {
                    $player = $this->playerRepository->get($message->playerId);
                } catch (PlayerNotFound) {
                    // Deleted the account between paying and now - the vouchers still exist, Jan can send them
                    $this->logger->warning('Gift vouchers paid by a player who no longer exists', [
                        'checkout_session_id' => $message->checkoutSessionId,
                        'player_id' => $message->playerId,
                    ]);
                }
            }

            $purchase = new VoucherPurchase(
                id: Uuid::uuid7(),
                player: $player,
                stripeCheckoutSessionId: $message->checkoutSessionId,
                stripePaymentIntentId: $message->paymentIntentId,
                months: $message->months,
                quantity: $message->quantity,
                amountTotal: $message->amountTotal,
                currency: $message->currency,
                locale: $message->locale,
                paidAt: $message->paidAt,
            );
            $this->voucherPurchaseRepository->save($purchase);

            $validUntil = $message->paidAt->add(new DateInterval('P' . GiftVoucherOffer::VALIDITY_MONTHS . 'M'));
            $codes = [];

            for ($i = 0; $i < $message->quantity; $i++) {
                $code = $this->voucherCodeGenerator->generate(self::CODE_LENGTH, $codes);
                $codes[] = $code;

                $this->voucherRepository->save(new Voucher(
                    id: Uuid::uuid7(),
                    code: $code,
                    monthsValue: $message->months,
                    validUntil: $validUntil,
                    createdAt: $message->paidAt,
                    internalNote: 'Gift purchase ' . $purchase->id->toString(),
                    voucherType: VoucherType::FreeMonths,
                    purchase: $purchase,
                ));
            }

            $this->logger->info('Gift vouchers purchased', [
                'voucher_purchase_id' => $purchase->id->toString(),
                'checkout_session_id' => $message->checkoutSessionId,
                'months' => $message->months,
                'quantity' => $message->quantity,
            ]);
        } finally {
            $lock->release();
        }
    }
}
