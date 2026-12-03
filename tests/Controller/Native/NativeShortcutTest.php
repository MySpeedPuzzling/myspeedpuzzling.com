<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The home-screen quick actions (docs/features/mobile-apps/links-and-quick-actions.md): `/native/shortcut/{name}` is
 * one redirect straight to the page in the player's language; signed out, the ones that need an account land on the
 * Add tab's sign-in gate.
 */
final class NativeShortcutTest extends WebTestCase
{
    public function testSignedInEachShortcutGoesStraightToItsPageInThePlayersLanguage(): void
    {
        $browser = self::createClient();
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "UPDATE player SET locale = 'de' WHERE id = :id",
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $router = $browser->getContainer()->get(RouterInterface::class);

        $expected = [
            'add' => $router->generate('puzzle_add', ['_locale' => 'de']),
            'stopwatch' => $router->generate('stopwatch', ['_locale' => 'de']),
            'scan' => $router->generate('multiscan', ['_locale' => 'de']),
            'search' => $router->generate('puzzles', ['_locale' => 'de']),
        ];

        foreach ($expected as $name => $destination) {
            $browser->request('GET', '/native/shortcut/' . $name, server: ['HTTP_ACCEPT_LANGUAGE' => 'en-US']);
            self::assertResponseRedirects($destination, 302, $name);
            self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'), $name);
        }
    }

    public function testSignedOutTheAccountShortcutsLandOnTheSignInGate(): void
    {
        $browser = self::createClient();
        $router = $browser->getContainer()->get(RouterInterface::class);
        $gates = [
            'add' => $router->generate('native_sign_in_gate', ['_locale' => 'fr', 'tab' => 'add']),
            'stopwatch' => $router->generate('native_sign_in_gate', ['_locale' => 'fr', 'tab' => 'add', 'for' => 'stopwatch']),
            'scan' => $router->generate('native_sign_in_gate', ['_locale' => 'fr', 'tab' => 'add', 'for' => 'scan']),
        ];

        foreach ($gates as $name => $gate) {
            $browser->request('GET', '/native/shortcut/' . $name, server: ['HTTP_ACCEPT_LANGUAGE' => 'fr-FR,fr;q=0.9']);
            self::assertResponseRedirects($gate, 302, $name);
        }

        $browser->request('GET', '/native/shortcut/search', server: ['HTTP_ACCEPT_LANGUAGE' => 'fr-FR,fr;q=0.9']);
        self::assertResponseRedirects($router->generate('puzzles', ['_locale' => 'fr']));
    }

    /** RC known issue #10: the gate says what the quick action was for, and goes there once signed in */
    public function testTheGateOfAQuickActionSpeaksOfItAndLeadsThereAfterSignIn(): void
    {
        $browser = self::createClient();
        $router = $browser->getContainer()->get(RouterInterface::class);

        $expected = [
            'stopwatch' => ['Time your puzzles', 'stopwatch'],
            'scan' => ['Scan your puzzle boxes', 'multiscan'],
        ];

        foreach ($expected as $for => [$title]) {
            $crawler = $browser->request('GET', $router->generate('native_sign_in_gate', ['_locale' => 'en', 'tab' => 'add', 'for' => $for]));
            self::assertResponseIsSuccessful();
            self::assertSame($title, trim($crawler->filter('h1')->text()), $for);
        }

        // Anything else keeps the Add tab's own words; `for` means nothing on the Profile tab
        $crawler = $browser->request('GET', $router->generate('native_sign_in_gate', ['_locale' => 'en', 'tab' => 'add', 'for' => 'membership']));
        self::assertSame('Add your puzzle times', trim($crawler->filter('h1')->text()));
        $crawler = $browser->request('GET', $router->generate('native_sign_in_gate', ['_locale' => 'en', 'tab' => 'profile', 'for' => 'stopwatch']));
        self::assertSame('Your puzzling profile', trim($crawler->filter('h1')->text()));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach ($expected as $for => [, $route]) {
            $browser->request('GET', $router->generate('native_sign_in_gate', ['_locale' => 'en', 'tab' => 'add', 'for' => $for]));
            self::assertResponseRedirects($router->generate($route), 302, $for);
        }
    }

    public function testOnlyTheFourNamesExist(): void
    {
        $browser = self::createClient();

        foreach (['membership', 'ADD', 'add/x'] as $name) {
            $browser->request('GET', '/native/shortcut/' . $name);
            self::assertResponseStatusCodeSame(404, $name);
        }
    }
}
