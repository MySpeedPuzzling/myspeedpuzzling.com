<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\NewsletterTokenSigner;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OneThingPageAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\NewsletterAudience;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class NewsletterUnsubscribeControllerTest extends WebTestCase
{
    use OneThingPageAssertions;

    public function testLandingPageShowsTheAddressWithoutUnsubscribing(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/newsletter/unsubscribe/' . $this->unsubscribeToken());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_EMAIL, (string) $browser->getResponse()->getContent());

        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($player->newsletterEnabled);
    }

    /**
     * The confirmation used to render the "unsubscribed" page straight from the POST - a 200 that Turbo Drive
     * discards, so visitors were unsubscribed but saw nothing happen and clicked the button again.
     */
    public function testConfirmingUnsubscribesAndRedirectsToTheConfirmationPage(): void
    {
        $browser = self::createClient();
        $token = $this->unsubscribeToken();

        $crawler = $browser->request('GET', '/en/newsletter/unsubscribe/' . $token);
        self::assertSaysOneThing($crawler, 'newsletter-unsubscribe', 'Unsubscribe from the newsletter?', '/en/newsletter/unsubscribe/' . $token . '/confirm', '/en/email-preferences/');
        $form = $crawler->selectButton('Yes, unsubscribe me')->form();
        $browser->submit($form, [], [
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml',
        ]);

        self::assertResponseRedirects('/en/newsletter/unsubscribe/' . $token . '/done');

        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->newsletterEnabled);

        $browser->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSaysOneThing($browser->getCrawler(), 'newsletter-unsubscribed', 'No more newsletters', '/', '/en/email-preferences/');
        // Links to the e-mail preferences capability URL, so no shared cache may keep it
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    public function testConfirmingWithoutValidCsrfChangesNothing(): void
    {
        $browser = self::createClient();
        $token = $this->unsubscribeToken();

        // No Origin/Referer header and no double-submit cookie: stateless CSRF fails
        $browser->request('POST', '/en/newsletter/unsubscribe/' . $token . '/confirm', [
            '_token' => 'forged',
        ]);

        self::assertResponseRedirects('/en/newsletter/unsubscribe/' . $token);

        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($player->newsletterEnabled);
    }

    public function testConfirmingWithGarbageTokenShowsInvalidTokenPage(): void
    {
        $browser = self::createClient();

        $browser->request('POST', '/en/newsletter/unsubscribe/not-a-token/confirm', [
            '_token' => 'csrf-token',
        ], [], [
            'HTTP_ORIGIN' => 'http://localhost',
        ]);

        self::assertResponseStatusCodeSame(404);
    }

    public function testConfirmationPageWithGarbageTokenShowsInvalidTokenPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/newsletter/unsubscribe/not-a-token/done');

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * The form of the footer is there for guests on the web only: the pages speak of it only there, and lead a signed-in
     * reader to the switch in the settings instead.
     */
    public function testOnlyAReaderWithTheFormInTheFooterIsToldAboutIt(): void
    {
        $app = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.3.1; Hotwire Native iOS; Turbo Native iOS; bridge-components: []';
        $settings = '/en/notification-settings#email-notifications';
        $browser = self::createClient();
        $guestToken = self::getContainer()->get(NewsletterTokenSigner::class)
            ->generateUnsubscribeToken(NewsletterAudience::Guest, '018d0000-0000-0000-0000-00000000aaaa', 'guest@example.com');
        $pages = [
            '/en/newsletter/confirm/not-a-token' => ['newsletter-link-dead', "This link doesn't work anymore"],
            '/en/newsletter/unsubscribe/not-a-token' => ['newsletter-link-dead', "This link doesn't work anymore"],
            '/en/newsletter/unsubscribe/' . $guestToken . '/done' => ['newsletter-unsubscribed', 'No more newsletters'],
        ];

        foreach ([false, true] as $signedIn) {
            if ($signedIn) {
                TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            }

            foreach (['web' => 'Mozilla/5.0', 'app' => $app] as $client => $userAgent) {
                foreach ($pages as $url => [$testId, $title]) {
                    $page = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => $userAgent]);
                    $case = sprintf('%s, %s, signed in: %d', $title, $client, (int) $signedIn);

                    $block = self::assertSaysOneThing($page, $testId, $title, '/', $signedIn ? $settings : null);
                    $form = $page->filter('.footer-newsletter')->count();
                    self::assertSame(!$signedIn && $client === 'web' ? 1 : 0, $form, $case);
                    self::assertCount($form, $block->filter('.one-thing-note'), $case);
                }
            }
        }

        self::assertCount(1, $browser->request('GET', '/en/notification-settings')->filter('#email-notifications [name*="newsletterEnabled"]'));
    }

    private function unsubscribeToken(): string
    {
        $tokenSigner = self::getContainer()->get(NewsletterTokenSigner::class);

        return $tokenSigner->generateUnsubscribeToken(
            NewsletterAudience::Player,
            PlayerFixture::PLAYER_REGULAR,
            PlayerFixture::PLAYER_REGULAR_EMAIL,
        );
    }
}
