<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Voucher;
use SpeedPuzzling\Web\Message\ClaimVoucher;
use SpeedPuzzling\Web\Message\RecordGiftVoucherPurchase;
use SpeedPuzzling\Web\Repository\VoucherPurchaseRepository;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\IsHintDismissed;
use SpeedPuzzling\Web\Services\GiftVoucher\GiftVoucherLinks;
use SpeedPuzzling\Web\Services\GiftVoucher\GiftVoucherPromo;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\VoucherFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\EventSubscriber\ReferralCookieSubscriber;
use SpeedPuzzling\Web\Repository\AffiliatePayoutRepository;
use Stripe\Collection;
use Symfony\Component\BrowserKit\Cookie;
use Stripe\Service\PriceService;
use Stripe\StripeClient;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/gift-vouchers.md: the gift page, the signed voucher pictures, the buyer's list and the seasonal strip
 */
final class GiftVoucherPagesTest extends WebTestCase
{
    private const string SESSION_ID = 'cs_test_gift_pages';

    public function testAGuestSeesThePricesAndASignInButton(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/gift-membership');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="gift-offer-3"]', '€18');
        $this->assertSelectorTextContains('[data-testid="gift-offer-9"]', '€45');
        $this->assertSelectorTextContains('[data-testid="gift-offer-12"]', '€60');
        $this->assertSelectorExists('[data-testid="gift-sign-in"]');
        $this->assertSelectorNotExists('[data-testid="gift-voucher-form"] button[type="submit"]');
    }

    public function testCzechPricesAreInCrowns(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/darkovy-poukaz-clenstvi');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="gift-offer-9"]', '1 125 Kč');
    }

    public function testASignedInPlayerGetsTheBuyForm(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/gift-membership');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="gift-voucher-form"] button[type="submit"]');
        $this->assertSelectorExists('[data-testid="gift-voucher-form"] input[name="_token"]');
    }

    public function testBuyingWithoutAValidTokenGoesBackToThePage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('POST', '/en/buy-gift-voucher', ['months' => '6', 'quantity' => '1', '_token' => 'nope']);

        $this->assertResponseRedirects('/en/gift-membership', 303);
    }

    public function testBuyingBeforeTheStripePricesExistAsksToTryAgain(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $prices = $this->createStub(PriceService::class);
        $prices->method('all')->willReturn(Collection::constructFrom(['object' => 'list', 'data' => []]));
        $stripeClient = $this->createStub(StripeClient::class);
        $stripeClient->method('__get')->willReturnCallback(fn (string $name) => $name === 'prices' ? $prices : null);
        self::getContainer()->set(StripeClient::class, $stripeClient);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/gift-membership');
        $browser->submit($crawler->filter('[data-testid="gift-voucher-form"]')->form(['months' => '6']));

        $this->assertResponseRedirects('/en/gift-membership', 303);
    }

    public function testTheVoucherPictureNeedsASignedLink(): void
    {
        $browser = self::createClient();
        $voucherId = $this->buyVouchers()[0];

        $browser->request('GET', '/gift-voucher/' . $voucherId . '/voucher-1.png');
        $this->assertResponseStatusCodeSame(404);

        $browser->request('GET', self::getContainer()->get(GiftVoucherLinks::class)->imageUrl($voucherId, 3));
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'image/png');
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringStartsWith("\x89PNG", (string) $browser->getResponse()->getContent());
    }

    public function testAVoucherWeHandedOutHasNoGiftPicture(): void
    {
        $browser = self::createClient();
        $browser->request('GET', self::getContainer()->get(GiftVoucherLinks::class)->imageUrl(VoucherFixture::VOUCHER_AVAILABLE, 1));

        $this->assertResponseStatusCodeSame(404);
    }

    public function testARedeemedVoucherPictureSaysSo(): void
    {
        $browser = self::createClient();
        $voucherId = $this->buyVouchers()[0];
        $code = $this->codes()[0];
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ClaimVoucher(PlayerFixture::PLAYER_WITH_FAVORITES, $code));

        $browser->request('GET', self::getContainer()->get(GiftVoucherLinks::class)->imageUrl($voucherId, 1));

        $this->assertResponseStatusCodeSame(410);
        $this->assertSelectorExists('[data-testid="gift-voucher-gone"]');
    }

    public function testTheBuyerSeesTheirVouchersAndNeverWhoRedeemedThem(): void
    {
        $browser = self::createClient();
        $this->buyVouchers(quantity: 2);
        [$redeemedCode, $unusedCode] = $this->codes();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ClaimVoucher(PlayerFixture::PLAYER_WITH_FAVORITES, $redeemedCode));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/membership');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="gift-voucher-' . $redeemedCode . '"] [data-testid="gift-voucher-status"]', 'Redeemed on');
        $this->assertSelectorTextContains('[data-testid="gift-voucher-' . $unusedCode . '"] [data-testid="gift-voucher-status"]', 'Not redeemed yet');
        // Only the unused one offers its pictures
        self::assertCount(0, $crawler->filter('[data-testid="gift-voucher-' . $redeemedCode . '"] .gift-voucher-swatch'));
        self::assertCount(4, $crawler->filter('[data-testid="gift-voucher-' . $unusedCode . '"] .gift-voucher-swatch'));

        $card = $crawler->filter('[data-testid="purchased-gift-vouchers"]')->html();
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_FAVORITES, $card);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $card);
    }

    public function testTheSuccessPageShowsTheVouchersOfThatCheckoutToTheBuyerOnly(): void
    {
        $browser = self::createClient();
        $this->buyVouchers();
        $code = $this->codes()[0];

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/gift-voucher-purchased/' . self::SESSION_ID);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="gift-voucher-' . $code . '"]');
    }

    public function testAReferralLinkBeforeTheGiftPurchaseEarnsTheAffiliateTheShare(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordGiftVoucherPurchase(
            checkoutSessionId: 'cs_test_gift_referral',
            paymentIntentId: 'pi_test_gift_referral',
            playerId: PlayerFixture::PLAYER_WITH_FAVORITES,
            months: 12,
            quantity: 1,
            amountTotal: 6000,
            currency: 'eur',
            locale: 'en',
            paidAt: TestClock::now(),
            invoiceId: 'in_test_gift_referral',
        ));
        self::assertNull(self::getContainer()->get(AffiliatePayoutRepository::class)->findByStripeInvoiceId('in_test_gift_referral'), 'No referral yet when the webhook recorded it');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        // player1 = PLAYER_REGULAR, in the referral program (AffiliateFixture)
        $browser->getCookieJar()->set(new Cookie(ReferralCookieSubscriber::COOKIE_NAME, 'player1'));
        $browser->request('GET', '/en/gift-voucher-purchased/cs_test_gift_referral');
        $this->assertResponseIsSuccessful();

        $payout = self::getContainer()->get(AffiliatePayoutRepository::class)->findByStripeInvoiceId('in_test_gift_referral');
        self::assertNotNull($payout);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $payout->affiliatePlayer->id->toString());
        self::assertSame(600, $payout->payoutAmountCents);
        $cleared = array_filter(
            $browser->getResponse()->headers->getCookies(),
            static fn ($cookie): bool => $cookie->getName() === ReferralCookieSubscriber::COOKIE_NAME && $cookie->isCleared(),
        );
        self::assertCount(1, $cleared, 'The referral cookie is used up');
    }

    public function testOutOfSeasonOnlyTheSmallButtonShows(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // The test clock stands in October
        $browser->request('GET', '/en/membership');
        $this->assertSelectorNotExists('[data-testid="gift-voucher-strip"]');
        $this->assertSelectorExists('[data-testid="membership-buy-gift-voucher"]');
    }

    public function testTheStripShowsInTheChristmasSeasonUntilDismissed(): void
    {
        $browser = self::createClient();
        // One kernel for every request: a reboot would drop the season clock set below
        $browser->disableReboot();
        $this->setClock(new DateTimeImmutable('2026-12-15 12:00:00'));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/membership');
        $this->assertSelectorExists('[data-testid="gift-voucher-strip"]');

        $browser->request('POST', '/en/dismiss-hint', ['type' => 'gift_voucher_strip']);
        $this->assertResponseStatusCodeSame(204);

        $browser->request('GET', '/en/membership');
        $this->assertSelectorNotExists('[data-testid="gift-voucher-strip"]');
        $this->assertSelectorExists('[data-testid="membership-buy-gift-voucher"]');
    }

    public function testAdminsSeeTheLavaCardFirstOnAllThreePlacesEveryoneElseTheStrip(): void
    {
        $browser = self::createClient();
        // One kernel for every request: a reboot would drop the season clock set below
        $browser->disableReboot();
        $this->setClock(new DateTimeImmutable('2026-12-15 12:00:00'));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/membership');
        $this->assertSelectorExists('[data-testid="gift-promo-membership"] a[href="/en/gift-membership?from=membership"]');
        $this->assertSelectorNotExists('[data-testid="gift-voucher-strip"]');

        $browser->request('GET', '/en/hub');
        $this->assertSelectorExists('[data-testid="gift-promo-home"]');
        $this->assertSelectorNotExists('[data-testid="puzzled-entry-hub"]');

        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_ADMIN);
        $this->assertSelectorExists('[data-testid="gift-promo-profile"]');

        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        $this->assertSelectorNotExists('[data-testid="gift-promo-profile"]');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/membership');
        $this->assertSelectorNotExists('[data-testid="gift-promo-membership"]');
        $this->assertSelectorExists('[data-testid="gift-voucher-strip"] a[href="/en/gift-membership?from=membership"]');
        $browser->request('GET', '/en/hub');
        $this->assertSelectorNotExists('[data-testid="gift-promo-home"]');
    }

    public function testOneCrossHidesTheLavaCardEverywhereAndBringsNoStripBack(): void
    {
        $browser = self::createClient();
        // One kernel for every request: a reboot would drop the season clock set below
        $browser->disableReboot();
        $this->setClock(new DateTimeImmutable('2026-12-15 12:00:00'));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('POST', '/en/dismiss-hint', ['type' => 'gift_voucher_promo']);
        $this->assertResponseStatusCodeSame(204);

        $browser->request('GET', '/en/membership');
        $this->assertSelectorNotExists('[data-testid="gift-promo-membership"]');
        $this->assertSelectorNotExists('[data-testid="gift-voucher-strip"]');
        $browser->request('GET', '/en/hub');
        $this->assertSelectorNotExists('[data-testid="gift-promo-home"]');
        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_ADMIN);
        $this->assertSelectorNotExists('[data-testid="gift-promo-profile"]');
    }

    public function testAfterChristmasEveOnlyTheMembershipPageKeepsTheLavaCard(): void
    {
        $browser = self::createClient();
        // One kernel for every request: a reboot would drop the season clock set below
        $browser->disableReboot();
        $this->setClock(new DateTimeImmutable('2026-12-27 12:00:00'));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/membership');
        $this->assertSelectorExists('[data-testid="gift-promo-membership"]');
        $browser->request('GET', '/en/hub');
        $this->assertSelectorNotExists('[data-testid="gift-promo-home"]');
    }

    public function testTheSwitchReleasesTheLavaCardToEveryoneOrNobody(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $regular = $container->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_REGULAR);
        $admin = $container->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_ADMIN);
        $promo = fn (string $mode): GiftVoucherPromo => new GiftVoucherPromo(
            $container->get(IsHintDismissed::class),
            new MockClock(new DateTimeImmutable('2026-12-15 12:00:00')),
            $mode,
        );

        self::assertFalse($promo('admins')->isShownTo($regular, GiftVoucherPromo::HOME));
        self::assertTrue($promo('admins')->isShownTo($admin, GiftVoucherPromo::HOME));
        self::assertTrue($promo('everyone')->isShownTo($regular, GiftVoucherPromo::HOME));
        self::assertTrue($promo('everyone')->isReleasedTo($regular));
        self::assertFalse($promo('off')->isShownTo($admin, GiftVoucherPromo::MEMBERSHIP));
        self::assertFalse($promo('off')->isReleasedTo($admin));
        self::assertFalse($promo('everyone')->isShownTo(null, GiftVoucherPromo::HOME));
    }

    private function setClock(DateTimeImmutable $now): void
    {
        self::getContainer()->set(ClockInterface::class, new MockClock($now));
    }

    /**
     * @return list<string> voucher ids
     */
    private function buyVouchers(int $quantity = 1): array
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordGiftVoucherPurchase(
            checkoutSessionId: self::SESSION_ID,
            paymentIntentId: 'pi_test_gift_pages',
            playerId: PlayerFixture::PLAYER_REGULAR,
            months: 3,
            quantity: $quantity,
            amountTotal: 1800 * $quantity,
            currency: 'eur',
            locale: 'en',
            paidAt: TestClock::now(),
        ));

        return array_map(static fn ($voucher): string => $voucher->id->toString(), $this->vouchers());
    }

    /**
     * @return list<string>
     */
    private function codes(): array
    {
        return array_map(static fn ($voucher): string => $voucher->code, $this->vouchers());
    }

    /**
     * @return list<Voucher>
     */
    private function vouchers(): array
    {
        $repository = self::getContainer()->get(VoucherPurchaseRepository::class);
        $purchase = $repository->findByCheckoutSessionId(self::SESSION_ID);
        self::assertNotNull($purchase);

        return $repository->vouchersOf($purchase);
    }
}
