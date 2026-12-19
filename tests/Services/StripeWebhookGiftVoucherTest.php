<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Message\FulfilGiftVoucherPurchase;
use SpeedPuzzling\Web\Message\RevokeGiftVouchersOfPayment;
use SpeedPuzzling\Web\Message\SyncRevenue;
use SpeedPuzzling\Web\Services\StripeWebhookHandler;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Tests\TestDouble\MessageBusSpy;

/**
 * The webhook branches of gift vouchers (docs/features/gift-vouchers.md): subscription checkouts fire the same events
 * and must stay silent - the default branch logs an error for every event type it does not know.
 */
final class StripeWebhookGiftVoucherTest extends TestCase
{
    private const string SECRET = 'whsec_test_gift_voucher';

    private MessageBusSpy $messageBus;
    private InMemoryLogger $logger;

    protected function setUp(): void
    {
        $this->messageBus = new MessageBusSpy();
        $this->logger = new InMemoryLogger();
    }

    public function testAPaidGiftCheckoutIsFulfilled(): void
    {
        $this->deliver('checkout.session.completed', [
            'id' => 'cs_gift',
            'object' => 'checkout.session',
            'mode' => 'payment',
            'metadata' => ['msp_purpose' => 'gift_voucher'],
        ]);
        $this->deliver('checkout.session.async_payment_succeeded', [
            'id' => 'cs_gift_sepa',
            'object' => 'checkout.session',
            'mode' => 'payment',
            'metadata' => ['msp_purpose' => 'gift_voucher'],
        ]);

        self::assertEquals([new FulfilGiftVoucherPurchase('cs_gift'), new FulfilGiftVoucherPurchase('cs_gift_sepa')], $this->dispatchedBesidesRevenueSync());
    }

    public function testASubscriptionCheckoutIsLeftAloneQuietly(): void
    {
        $this->deliver('checkout.session.completed', [
            'id' => 'cs_subscription',
            'object' => 'checkout.session',
            'mode' => 'subscription',
            'metadata' => [],
        ]);

        self::assertSame([], $this->dispatchedBesidesRevenueSync());
        self::assertFalse($this->logger->hasRecord('error', 'Unsupported'));
    }

    public function testTheInvoiceOfAGiftPurchaseRenewsNothingAndPaysNoReferral(): void
    {
        // invoice_creation makes Stripe invoice a one-time payment too: no subscription, so no renewal and no payout
        $this->deliver('invoice.payment_succeeded', [
            'id' => 'in_gift',
            'object' => 'invoice',
            'parent' => null,
        ]);

        self::assertSame([], $this->dispatchedBesidesRevenueSync());
        self::assertSame([], $this->logger->records);
    }

    public function testARefundAsksToRevokeThePaymentsVouchers(): void
    {
        $this->deliver('charge.refunded', [
            'id' => 'ch_1',
            'object' => 'charge',
            'payment_intent' => 'pi_1',
            'refunded' => true,
        ]);
        $this->deliver('charge.refunded', [
            'id' => 'ch_2',
            'object' => 'charge',
            'payment_intent' => 'pi_2',
            'refunded' => false,
        ]);

        self::assertEquals([
            new RevokeGiftVouchersOfPayment('pi_1', wholePayment: true, reason: 'refund'),
            new RevokeGiftVouchersOfPayment('pi_2', wholePayment: false, reason: 'refund'),
        ], $this->dispatchedBesidesRevenueSync());
    }

    /**
     * @param array<string, mixed> $object
     */
    private function deliver(string $type, array $object): void
    {
        $payload = (string) json_encode([
            'id' => 'evt_' . bin2hex(random_bytes(4)),
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => $object],
        ]);
        // Stripe's Webhook::constructEvent() checks the signature's age against the real clock (5 minutes tolerance)
        $timestamp = time(); // @phpstan-ignore clock.systemTime (Stripe verifies against real time)
        $signature = hash_hmac('sha256', $timestamp . '.' . $payload, self::SECRET);

        (new StripeWebhookHandler(self::SECRET, $this->messageBus, $this->logger))
            ->handleWebhook($payload, sprintf('t=%d,v1=%s', $timestamp, $signature));
    }

    public function testEveryPaymentEventQueuesTheRevenueSync(): void
    {
        $this->deliver('charge.refunded', ['id' => 'ch_3', 'object' => 'charge', 'payment_intent' => 'pi_3', 'refunded' => true]);

        $syncs = array_values(array_filter($this->messageBus->dispatched, static fn (object $message): bool => $message instanceof SyncRevenue));
        self::assertEquals([SyncRevenue::afterStripeEvent(null)], $syncs, 'docs/features/revenue.md: new payments only, never every subscription nor the stores');
    }

    /**
     * Every payment event also queues the revenue sync (docs/features/revenue.md) - these tests are about the rest
     *
     * @return list<object>
     */
    private function dispatchedBesidesRevenueSync(): array
    {
        return array_values(array_filter($this->messageBus->dispatched, static fn (object $message): bool => !$message instanceof SyncRevenue));
    }
}
