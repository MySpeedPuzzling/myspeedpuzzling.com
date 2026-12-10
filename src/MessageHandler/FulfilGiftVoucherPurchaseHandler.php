<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\FulfilGiftVoucherPurchase;
use SpeedPuzzling\Web\Message\RecordGiftVoucherPurchase;
use SpeedPuzzling\Web\Value\GiftVoucherCurrency;
use SpeedPuzzling\Web\Value\GiftVoucherOffer;
use Stripe\Checkout\Session;
use Stripe\Invoice;
use Stripe\PaymentIntent;
use Stripe\StripeClient;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Reads the checkout session from Stripe - never trusts a webhook payload or a URL for what was paid - and hands a
 * paid gift voucher session to RecordGiftVoucherPurchase. Anything else (a subscription checkout, an unpaid SEPA
 * session still processing) is left alone: the webhook comes again once it is paid.
 */
#[AsMessageHandler]
readonly final class FulfilGiftVoucherPurchaseHandler
{
    public function __construct(
        private StripeClient $stripeClient,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool whether the purchase is paid and recorded
     */
    public function __invoke(FulfilGiftVoucherPurchase $message): bool
    {
        $session = $this->stripeClient->checkout->sessions->retrieve($message->checkoutSessionId);
        $metadata = $session->metadata?->toArray() ?? [];

        if (($metadata[GiftVoucherOffer::STRIPE_METADATA_KEY] ?? null) !== GiftVoucherOffer::STRIPE_METADATA_VALUE) {
            return false;
        }

        if ($session->payment_status !== Session::PAYMENT_STATUS_PAID) {
            $this->logger->info('Gift voucher checkout not paid yet', [
                'checkout_session_id' => $session->id,
                'payment_status' => $session->payment_status,
            ]);

            return false;
        }

        $offer = GiftVoucherOffer::fromMonths(self::intOf($metadata['months'] ?? null));
        $quantity = self::intOf($metadata['quantity'] ?? null);

        if ($offer === null || $quantity < 1 || $quantity > GiftVoucherOffer::MAX_QUANTITY) {
            // Paid, but we can not tell what - a person must look (refund or create the vouchers by hand)
            $this->logger->error('Paid gift voucher checkout with unreadable metadata', [
                'checkout_session_id' => $session->id,
                'metadata' => $metadata,
            ]);

            return false;
        }

        $currency = (string) $session->currency;
        $amountTotal = (int) $session->amount_total;
        $knownCurrency = GiftVoucherCurrency::tryFrom($currency);

        if ($knownCurrency === null || $amountTotal !== $offer->amount($knownCurrency) * $quantity) {
            // Paid is paid - the vouchers are created, but a price drifted from GiftVoucherOffer
            $this->logger->warning('Gift voucher checkout paid an unexpected amount', [
                'checkout_session_id' => $session->id,
                'currency' => $currency,
                'amount_total' => $amountTotal,
                'months' => $offer->months(),
                'quantity' => $quantity,
            ]);
        }

        $paymentIntent = $session->payment_intent;
        $playerId = $metadata['player_id'] ?? null;
        $locale = $metadata['locale'] ?? 'en';

        $invoice = $session->invoice;

        $this->messageBus->dispatch(new RecordGiftVoucherPurchase(
            checkoutSessionId: $session->id,
            paymentIntentId: $paymentIntent instanceof PaymentIntent ? $paymentIntent->id : $paymentIntent,
            playerId: is_string($playerId) && $playerId !== '' ? $playerId : null,
            months: $offer->months(),
            quantity: $quantity,
            amountTotal: $amountTotal,
            currency: $currency,
            locale: is_string($locale) ? $locale : 'en',
            paidAt: $this->clock->now(),
            invoiceId: $invoice instanceof Invoice ? $invoice->id : (is_string($invoice) ? $invoice : null),
        ));

        return true;
    }

    private static function intOf(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
