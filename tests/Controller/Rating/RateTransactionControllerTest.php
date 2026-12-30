<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Rating;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SoldSwappedItemFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RateTransactionControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_RECENT);

        $this->assertResponseRedirects();
    }

    public function testFormLoadsForEligibleTransaction(): void
    {
        $browser = self::createClient();

        // PLAYER_REGULAR is buyer of SOLD_RECENT
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_RECENT);

        $this->assertResponseIsSuccessful();
    }

    public function testFormRedirectsForAlreadyRatedTransaction(): void
    {
        $browser = self::createClient();

        // PLAYER_ADMIN already rated SOLD_01
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_01);

        $this->assertResponseRedirects();
    }

    /**
     * Regression guard: `?return=` used to be handed straight to redirect(). The
     * "already rated" branch fires on a plain GET, so a crafted link was a
     * one-click open redirect for any signed-in visitor.
     */
    public function testHostileReturnUrlIsIgnoredOnTheCannotRateBranch(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request(
            'GET',
            '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_01 . '?return=https://evil.example.com/phish',
        );

        $location = (string) $browser->getResponse()->headers->get('Location');

        self::assertResponseRedirects();
        self::assertStringNotContainsString('evil.example.com', $location);
        self::assertStringStartsWith('/', $location);
    }

    public function testSchemeRelativeReturnUrlIsIgnored(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // Backslash form: browsers normalise it to "//", so it leaves the site
        $browser->request(
            'GET',
            '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_01 . '?return=' . rawurlencode('/\\evil.example.com'),
        );

        $location = (string) $browser->getResponse()->headers->get('Location');

        self::assertStringNotContainsString('evil.example.com', $location);
    }

    public function testSameSiteReturnUrlIsHonored(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request(
            'GET',
            '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_01 . '?return=' . rawurlencode('/en/marketplace'),
        );

        self::assertResponseRedirects('/en/marketplace');
    }

    public function testFormSubmissionCreatesRating(): void
    {
        $browser = self::createClient();

        // PLAYER_WITH_STRIPE is seller of SOLD_RECENT, can rate
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_RECENT);

        $this->assertResponseIsSuccessful();

        $browser->submitForm('Submit Rating', [
            'stars' => '4',
            'review_text' => 'Nice transaction!',
        ]);

        $this->assertResponseRedirects();
    }

    /**
     * Regression guard: the standalone page (the notifications' "Rate" link) posted into modal-frame, so the modal
     * opened with a spinner that never ended - the stream answer only empties the frame.
     */
    public function testStandalonePageFormDoesNotTargetTheModalFrame(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_RECENT . '?return=' . rawurlencode('/en/notifications'));

        $this->assertResponseIsSuccessful();
        self::assertNull($crawler->filter('form[method="post"]')->attr('data-turbo-frame'));
        self::assertSame('/en/notifications', $crawler->filter('input[name="return"]')->attr('value'));
    }

    public function testModalFormTargetsTheModalFrame(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_RECENT, server: [
            'HTTP_TURBO_FRAME' => 'modal-frame',
        ]);

        $this->assertResponseIsSuccessful();
        self::assertSame('modal-frame', $crawler->filter('form[method="post"]')->attr('data-turbo-frame'));
    }

    public function testFormSubmissionFromTheStandalonePageRedirectsBack(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_RECENT . '?return=' . rawurlencode('/en/notifications'));

        $browser->submitForm('Submit Rating', ['stars' => '5']);

        self::assertResponseRedirects('/en/notifications');
    }

    /**
     * The window closed and the thanks waited for the next page, wherever that was
     */
    public function testTheThanksComeWithThePageUnderTheWindow(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('POST', '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_RECENT, ['stars' => '5'], server: [
            'HTTP_TURBO_FRAME' => 'modal-frame',
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml',
        ]);
        self::assertResponseIsSuccessful();
        $answer = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('<turbo-stream action="update" target="modal-frame">', $answer, 'the window closes');
        self::assertStringContainsString('<turbo-stream action="refresh" scroll="preserve">', $answer, 'the page comes again, with the thanks');

        $thanks = static fn (): int => $browser->request('GET', '/en/notifications')->filter('[data-flash="success"]')->count();
        self::assertSame([1, 0], [$thanks(), $thanks()]);
    }

    #[TestWith([null], 'its page')]
    #[TestWith(['modal-frame'], 'its window')]
    public function testARatingWithoutStarsSaysSoAndKeepsTheWords(null|string $frame): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('POST', '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_RECENT, [
            'review_text' => 'Quick and friendly',
            'return' => '/en/notifications',
        ], server: $frame === null ? [] : ['HTTP_TURBO_FRAME' => $frame]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Please select a rating between 1 and 5 stars.', $crawler->filter('#stars_error1')->text());
        self::assertSame('Quick and friendly', $crawler->filter('textarea[name="review_text"]')->text());
        self::assertSame('/en/notifications', $crawler->filter('input[name="return"]')->attr('value'));
    }

    /**
     * Rated in another tab meanwhile, or too late: the window swallows a flash, and with it went what was written
     */
    #[TestWith([null], 'its page')]
    #[TestWith(['modal-frame'], 'its window')]
    public function testADealThatCannotBeRatedSaysSoAndGivesTheWordsBack(null|string $frame): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $url = '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_01;
        $why = 'You cannot rate this transaction. It may have already been rated or the rating window has expired.';

        $crawler = $browser->request('POST', $url, ['stars' => '4', 'review_text' => 'Quick & <b>friendly</b>'], server: $frame === null ? [] : ['HTTP_TURBO_FRAME' => $frame]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($why, $crawler->filter('.notice')->text());
        self::assertSame('Quick & <b>friendly</b>', $crawler->filter('textarea#review_text[readonly]')->text());
        self::assertCount(0, $crawler->filter('form[action*="rate-transaction"]'), 'nothing to send again');

        if ($frame !== null) {
            $crawler = $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => $frame]);
            self::assertResponseIsSuccessful();
            self::assertSame($why, $crawler->filter('#modal-frame .notice')->text());
            self::assertCount(0, $crawler->filter('form, textarea'));
        }
    }
}
