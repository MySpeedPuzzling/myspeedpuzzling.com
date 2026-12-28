<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\GiftVoucher;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PayoutStatus;
use SpeedPuzzling\Web\Tests\DataFixtures\AffiliateFixture;
use SpeedPuzzling\Web\Repository\AffiliatePayoutRepository;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Events\GiftVouchersPurchased;
use SpeedPuzzling\Web\Exceptions\VoucherRevoked;
use SpeedPuzzling\Web\Message\ClaimVoucher;
use SpeedPuzzling\Web\Message\FulfilGiftVoucherPurchase;
use SpeedPuzzling\Web\Message\RecordGiftVoucherPurchase;
use SpeedPuzzling\Web\Message\RevokeGiftVouchersOfPayment;
use SpeedPuzzling\Web\MessageHandler\NotifyWhenGiftVouchersPurchased;
use SpeedPuzzling\Web\Query\GetPurchasedGiftVouchers;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Repository\VoucherPurchaseRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\VoucherType;
use Stripe\Checkout\Session;
use Stripe\Service\Checkout\CheckoutServiceFactory;
use Stripe\Service\Checkout\SessionService;
use Stripe\StripeClient;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * docs/features/gift-vouchers.md: a paid checkout becomes vouchers once, they redeem like any free-months voucher, and a
 * returned payment stops the unused ones.
 */
final class GiftVoucherPurchaseTest extends KernelTestCase
{
    private const string SESSION_ID = 'cs_test_gift_123';
    private const string PAYMENT_INTENT_ID = 'pi_test_gift_123';

    private MessageBusInterface $messageBus;
    private VoucherPurchaseRepository $voucherPurchaseRepository;
    private null|Session $stripeSession = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->voucherPurchaseRepository = self::getContainer()->get(VoucherPurchaseRepository::class);
    }

    public function testRecordsThePurchaseWithItsVouchersValidForThreeYears(): void
    {
        $paidAt = new DateTimeImmutable('2026-12-10 10:00:00');
        $this->record(quantity: 3, paidAt: $paidAt);

        $purchase = $this->voucherPurchaseRepository->findByCheckoutSessionId(self::SESSION_ID);
        self::assertNotNull($purchase);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $purchase->player?->id->toString());
        self::assertSame(6, $purchase->months);
        self::assertSame(3000 * 3, $purchase->amountTotal);

        $vouchers = $this->voucherPurchaseRepository->vouchersOf($purchase);
        self::assertCount(3, $vouchers);
        self::assertCount(3, array_unique(array_map(static fn ($voucher): string => $voucher->code, $vouchers)));

        foreach ($vouchers as $voucher) {
            self::assertSame(VoucherType::FreeMonths, $voucher->voucherType);
            self::assertSame(6, $voucher->monthsValue);
            self::assertEquals(new DateTimeImmutable('2029-12-10 10:00:00'), $voucher->validUntil);
            self::assertTrue($voucher->isBoughtGift());
            self::assertFalse($voucher->isUsed());
        }
    }

    public function testTheBuyerGetsEachCodeWithItsFourColourPicturesInTheirLanguage(): void
    {
        $this->messageBus->dispatch(new RecordGiftVoucherPurchase(
            checkoutSessionId: self::SESSION_ID,
            paymentIntentId: self::PAYMENT_INTENT_ID,
            playerId: PlayerFixture::PLAYER_REGULAR,
            months: 3,
            quantity: 2,
            amountTotal: 90000,
            currency: 'czk',
            locale: 'cs',
            paidAt: new DateTimeImmutable('2026-12-10 10:00:00'),
        ));
        $purchase = $this->voucherPurchaseRepository->findByCheckoutSessionId(self::SESSION_ID);
        self::assertNotNull($purchase);

        // Routed async - run its handler here
        (self::getContainer()->get(NotifyWhenGiftVouchersPurchased::class))(new GiftVouchersPurchased($purchase->id));

        // The mailer queues through Messenger in tests
        self::assertQueuedEmailCount(1);
        $email = self::getMailerMessage(0);
        self::assertNotNull($email);
        self::assertEmailHeaderSame($email, 'Subject', 'Tvoje 2 dárkové poukazy MySpeedPuzzling');

        foreach ($this->voucherPurchaseRepository->vouchersOf($purchase) as $voucher) {
            self::assertEmailHtmlBodyContains($email, $voucher->code);
            self::assertEmailHtmlBodyContains($email, '/gift-voucher/' . $voucher->id->toString() . '/voucher-4.png?_hash=');
        }

        self::assertEmailHtmlBodyContains($email, 'na 3 měsíce členství');
        self::assertEmailHtmlBodyContains($email, '10.12.2029');
    }

    public function testRecordingTheSameCheckoutTwiceCreatesNothingMore(): void
    {
        $this->record(quantity: 2);
        $this->record(quantity: 2);

        $purchase = $this->voucherPurchaseRepository->findByCheckoutSessionId(self::SESSION_ID);
        self::assertNotNull($purchase);
        self::assertCount(2, $this->voucherPurchaseRepository->vouchersOf($purchase));
    }

    public function testABoughtVoucherRedeemsLikeAnyFreeMonthsVoucher(): void
    {
        $code = $this->recordAndGetCodes(quantity: 1)[0];

        $this->messageBus->dispatch(new ClaimVoucher(playerId: PlayerFixture::PLAYER_WITH_FAVORITES, voucherCode: $code));

        $membership = self::getContainer()->get(MembershipRepository::class)->getByPlayerId(PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertNotNull($membership->grantedUntil);

        // The buyer sees when, never who
        $bought = self::getContainer()->get(GetPurchasedGiftVouchers::class)->ofBuyer(PlayerFixture::PLAYER_REGULAR);
        self::assertCount(1, $bought);
        self::assertSame('redeemed', $bought[0]->status(TestClock::now()));
    }

    public function testAFullRefundRevokesTheUnusedVouchersAndKeepsTheRedeemedOne(): void
    {
        [$redeemedCode, $unusedCode] = $this->recordAndGetCodes(quantity: 2);
        $this->messageBus->dispatch(new ClaimVoucher(playerId: PlayerFixture::PLAYER_WITH_FAVORITES, voucherCode: $redeemedCode));

        $this->messageBus->dispatch(new RevokeGiftVouchersOfPayment(self::PAYMENT_INTENT_ID, wholePayment: true, reason: 'refund'));

        $statuses = [];
        foreach (self::getContainer()->get(GetPurchasedGiftVouchers::class)->ofBuyer(PlayerFixture::PLAYER_REGULAR) as $voucher) {
            $statuses[$voucher->code] = $voucher->status(TestClock::now());
        }

        self::assertSame(['redeemed', 'revoked'], [$statuses[$redeemedCode], $statuses[$unusedCode]]);
        self::assertNotNull($this->voucherPurchaseRepository->findByCheckoutSessionId(self::SESSION_ID)?->refundedAt);

        try {
            $this->messageBus->dispatch(new ClaimVoucher(playerId: PlayerFixture::PLAYER_WITH_FAVORITES, voucherCode: $unusedCode));
            self::fail('A revoked voucher must not be redeemable');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(VoucherRevoked::class, $e->getPrevious());
        }
    }

    public function testAPartialRefundRevokesNothing(): void
    {
        $this->recordAndGetCodes(quantity: 2);

        $this->messageBus->dispatch(new RevokeGiftVouchersOfPayment(self::PAYMENT_INTENT_ID, wholePayment: false, reason: 'refund'));

        foreach (self::getContainer()->get(GetPurchasedGiftVouchers::class)->ofBuyer(PlayerFixture::PLAYER_REGULAR) as $voucher) {
            self::assertSame('available', $voucher->status(TestClock::now()));
        }
    }

    public function testARefundOfAnotherPaymentIsNotOurs(): void
    {
        $envelope = $this->messageBus->dispatch(new RevokeGiftVouchersOfPayment('pi_subscription_invoice', wholePayment: true, reason: 'refund'));

        self::assertFalse($envelope->last(HandledStamp::class)?->getResult());
    }

    public function testFulfilmentRecordsOnlyAPaidGiftCheckout(): void
    {
        $this->stripeReturns(Session::constructFrom([
            'id' => self::SESSION_ID,
            'payment_status' => Session::PAYMENT_STATUS_UNPAID,
            'metadata' => ['msp_purpose' => 'gift_voucher', 'player_id' => PlayerFixture::PLAYER_REGULAR, 'months' => '3', 'quantity' => '1', 'locale' => 'en'],
            'currency' => 'eur',
            'amount_total' => 1800,
            'payment_intent' => self::PAYMENT_INTENT_ID,
        ]));
        $this->messageBus->dispatch(new FulfilGiftVoucherPurchase(self::SESSION_ID));
        self::assertNull($this->voucherPurchaseRepository->findByCheckoutSessionId(self::SESSION_ID));

        $this->stripeReturns(Session::constructFrom([
            'id' => self::SESSION_ID,
            'payment_status' => Session::PAYMENT_STATUS_PAID,
            'metadata' => [],
            'currency' => 'eur',
            'amount_total' => 600,
            'subscription' => 'sub_123',
        ]));
        $this->messageBus->dispatch(new FulfilGiftVoucherPurchase(self::SESSION_ID));
        self::assertNull($this->voucherPurchaseRepository->findByCheckoutSessionId(self::SESSION_ID));

        $this->stripeReturns(Session::constructFrom([
            'id' => self::SESSION_ID,
            'payment_status' => Session::PAYMENT_STATUS_PAID,
            'metadata' => ['msp_purpose' => 'gift_voucher', 'player_id' => PlayerFixture::PLAYER_REGULAR, 'months' => '9', 'quantity' => '2', 'locale' => 'cs'],
            'currency' => 'czk',
            'amount_total' => 225000,
            'payment_intent' => self::PAYMENT_INTENT_ID,
            'invoice' => 'in_test_gift_123',
        ]));
        $this->messageBus->dispatch(new FulfilGiftVoucherPurchase(self::SESSION_ID));

        $purchase = $this->voucherPurchaseRepository->findByCheckoutSessionId(self::SESSION_ID);
        self::assertNotNull($purchase);
        self::assertSame(9, $purchase->months);
        self::assertSame('czk', $purchase->currency);
        self::assertSame('cs', $purchase->locale);
        self::assertSame(self::PAYMENT_INTENT_ID, $purchase->stripePaymentIntentId);
        self::assertSame('in_test_gift_123', $purchase->stripeInvoiceId);
        self::assertCount(2, $this->voucherPurchaseRepository->vouchersOf($purchase));
    }

    public function testAReferredBuyerEarnsTheirAffiliateTheShareAndARefundTakesItBack(): void
    {
        // PLAYER_PRIVATE came through PLAYER_REGULAR's referral (AffiliateFixture)
        $this->record(2, buyer: PlayerFixture::PLAYER_PRIVATE, invoiceId: 'in_test_gift_ref');

        $payout = $this->affiliatePayouts()->findByStripeInvoiceId('in_test_gift_ref');
        self::assertNotNull($payout);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $payout->affiliatePlayer->id->toString());
        self::assertSame(AffiliateFixture::REFERRAL_ID, $payout->referral->id->toString());
        self::assertSame(6000, $payout->paymentAmountCents);
        self::assertSame(600, $payout->payoutAmountCents);
        self::assertSame('EUR', $payout->currency);
        self::assertSame(PayoutStatus::Pending, $payout->status);

        $this->messageBus->dispatch(new RevokeGiftVouchersOfPayment(self::PAYMENT_INTENT_ID, wholePayment: true, reason: 'refund'));

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNull($this->affiliatePayouts()->findByStripeInvoiceId('in_test_gift_ref'));
    }

    public function testABuyerWithoutAReferralEarnsNobodyAShare(): void
    {
        $this->record(1, invoiceId: 'in_test_gift_noref');

        self::assertNull($this->affiliatePayouts()->findByStripeInvoiceId('in_test_gift_noref'));
    }

    public function testARefundAfterTheShareWasPaidOutLeavesItForAPerson(): void
    {
        $this->record(1, buyer: PlayerFixture::PLAYER_PRIVATE, invoiceId: 'in_test_gift_paid');
        $payout = $this->affiliatePayouts()->findByStripeInvoiceId('in_test_gift_paid');
        self::assertNotNull($payout);
        $payout->markAsPaid(TestClock::now());
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->messageBus->dispatch(new RevokeGiftVouchersOfPayment(self::PAYMENT_INTENT_ID, wholePayment: true, reason: 'refund'));

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNotNull($this->affiliatePayouts()->findByStripeInvoiceId('in_test_gift_paid'));
    }

    private function affiliatePayouts(): AffiliatePayoutRepository
    {
        return self::getContainer()->get(AffiliatePayoutRepository::class);
    }

    private function record(int $quantity, null|DateTimeImmutable $paidAt = null, string $buyer = PlayerFixture::PLAYER_REGULAR, null|string $invoiceId = null): void
    {
        $this->messageBus->dispatch(new RecordGiftVoucherPurchase(
            checkoutSessionId: self::SESSION_ID,
            paymentIntentId: self::PAYMENT_INTENT_ID,
            playerId: $buyer,
            months: 6,
            quantity: $quantity,
            amountTotal: 3000 * $quantity,
            currency: 'eur',
            locale: 'en',
            paidAt: $paidAt ?? TestClock::now(),
            invoiceId: $invoiceId,
        ));
    }

    /**
     * @return list<string>
     */
    private function recordAndGetCodes(int $quantity): array
    {
        $this->record(quantity: $quantity);
        $purchase = $this->voucherPurchaseRepository->findByCheckoutSessionId(self::SESSION_ID);
        self::assertNotNull($purchase);

        return array_map(static fn ($voucher): string => $voucher->code, $this->voucherPurchaseRepository->vouchersOf($purchase));
    }

    private function stripeReturns(Session $session): void
    {
        $alreadyReplaced = $this->stripeSession !== null;
        $this->stripeSession = $session;

        if ($alreadyReplaced) {
            return;
        }

        $sessions = $this->createStub(SessionService::class);
        $sessions->method('retrieve')->willReturnCallback(fn (): null|Session => $this->stripeSession);

        $checkout = $this->createStub(CheckoutServiceFactory::class);
        $checkout->method('__get')->willReturnCallback(fn (string $name) => $name === 'sessions' ? $sessions : null);

        $stripeClient = $this->createStub(StripeClient::class);
        $stripeClient->method('__get')->willReturnCallback(fn (string $name) => $name === 'checkout' ? $checkout : null);

        self::getContainer()->set(StripeClient::class, $stripeClient);
    }
}
