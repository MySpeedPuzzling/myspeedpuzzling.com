<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * /app/home (AppHomeLinkController): the link that opens the apps' Home tab - the App Store's in-app event "Puzzled
 * 2026" leads here. One redirect to the page in the visitor's language: a player's Hub, an apps guest's welcome page,
 * a web guest the homepage. Never cached, never indexed.
 */
final class AppHomeLinkControllerTest extends WebTestCase
{
    public function testOneRedirectToTheHomeOfEachVisitor(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/app/home', server: ['HTTP_ACCEPT_LANGUAGE' => 'cs']);
        self::assertResponseRedirects('/cs');
        $response = $browser->getResponse();
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));

        $browser->request('GET', '/app/home', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
        self::assertResponseRedirects('/native/en/welcome');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/app/home', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
        self::assertResponseRedirects();
        self::assertMatchesRegularExpression('#^/[a-z]{2}/hub$#', (string) $browser->getResponse()->headers->get('Location'));
    }
}
