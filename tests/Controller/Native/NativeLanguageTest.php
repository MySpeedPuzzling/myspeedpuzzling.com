<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Native\NativeSnapshotPolicy;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use SpeedPuzzling\Web\Twig\NativeLanguageTwigExtension;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The language of the apps is chosen in their menu and stays (native-chrome.md "Choosing the language"): the tabs keep
 * pages of the language before, and no request of theirs may bring it back.
 */
final class NativeLanguageTest extends WebTestCase
{
    private const string HTML = 'text/html, application/xhtml+xml';

    /**
     * @return iterable<string, array{string}>
     */
    public static function apps(): iterable
    {
        yield 'iOS' => [NativeChromeTest::ios('button', 'auth-state', 'top-bar')];
        yield 'Android' => [NativeChromeTest::android('button', 'auth-state', 'top-bar', 'nav-drawer')];
    }

    #[DataProvider('apps')]
    public function testThePlayersChoiceSurvivesThePagesOfTheLanguageBefore(string $app): void
    {
        $browser = $this->app($app);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->choose($browser, 'en');

        // The menu's own button, as tapped
        $crawler = $browser->request('GET', '/native/en/menu');
        $button = $crawler->filter('[data-testid="native-more-language"] button[lang="cs"]');
        self::assertSame('/native/cs/language', $button->attr('formaction'));
        $this->choose($browser, 'cs');
        self::assertResponseRedirects('/refresh_historical_location', 303);
        self::assertSame('cs', $this->savedLocale());

        // The page under the sheet loads again, in the new language and with its query
        $browser->request('GET', '/en/events?tab=past');
        self::assertResponseRedirects('/eventy?tab=past', 302);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // What a page of another tab still asks for in the background is answered, and changes nothing
        $browser->request('GET', '/en/events', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        $browser->request('GET', '/en/events', server: ['HTTP_ACCEPT' => '*/*']);
        self::assertResponseIsSuccessful();
        self::assertSame('cs', $this->savedLocale());

        // Started again
        $browser->request('GET', '/native/tab/puzzles');
        self::assertResponseRedirects('/puzzle');
        $crawler = $browser->request('GET', '/puzzle');
        self::assertResponseIsSuccessful();
        self::assertSame('cs', $crawler->filter('html')->attr('lang'));
        self::assertSame('cs', $crawler->filter('meta[name="msp-language"]')->attr('content'));
    }

    #[DataProvider('apps')]
    public function testAGuestsChoiceIsRemembered(string $app): void
    {
        $browser = $this->app($app);

        // Never chosen: the phone's language starts, a link's page is shown as it is
        $browser->request('GET', '/native/tab/puzzles', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);
        self::assertResponseRedirects('/de/puzzle');
        $crawler = $browser->request('GET', '/en/events', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);
        self::assertResponseIsSuccessful();
        self::assertSame('', $crawler->filter('meta[name="msp-language"]')->attr('content'));

        $this->choose($browser, 'cs');
        $browser->request('GET', '/native/tab/puzzles', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);
        self::assertResponseRedirects('/puzzle');
        $browser->request('GET', '/en/events', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);
        self::assertResponseRedirects('/eventy');
    }

    /**
     * An account without a language yet (made before they were saved) gets the one the guest had chosen - not the language
     * of whatever asked first: pushes and e-mails are written in it, and the app follows it.
     */
    #[DataProvider('apps')]
    public function testAGuestsChoiceIsSavedOnAnAccountWithoutALanguage(string $app): void
    {
        $browser = $this->app($app);
        $this->choose($browser, 'cs');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET locale = NULL WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);

        // A tab still on a page of the language before asks in the background
        $browser->request('GET', '/en/events', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);

        self::assertSame('cs', $this->savedLocale());
    }

    /**
     * The shells' HTTP libraries ask for a page again when its load was interrupted: with the player's cookies, without the
     * app's user agent. Seen on Android after a sign-in: the tabs start over, and the language of an old address was saved.
     */
    #[TestWith(['okhttp/5.3.2'])]
    #[TestWith(['MySpeedPuzzling/1386 CFNetwork/3860.200.71 Darwin/25.1.0'])]
    public function testTheShellsOwnHttpClientNeverChoosesALanguage(string $client): void
    {
        $browser = $this->app(NativeChromeTest::android('button', 'auth-state', 'top-bar', 'nav-drawer'));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->choose($browser, 'cs');

        $browser->request('GET', '/en/events', server: ['HTTP_USER_AGENT' => $client, 'HTTP_ACCEPT' => '*/*']);

        self::assertResponseIsSuccessful();
        self::assertSame('cs', $this->savedLocale());
    }

    public function testSigningOutKeepsTheLanguage(): void
    {
        $browser = $this->app(NativeChromeTest::ios('button', 'auth-state', 'top-bar'));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->choose($browser, 'cs');

        $browser->request('GET', '/logout', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);

        self::assertResponseRedirects();
        self::assertStringEndsWith('/native/cs/odhlaseno', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testAPageWithSomethingToLoseIsNotLoadedAgain(): void
    {
        $browser = $this->app(NativeChromeTest::ios('button', 'auth-state', 'top-bar'));

        $browser->request('POST', '/native/cs/language', ['sheet' => '1', 'keep' => '1']);
        self::assertResponseRedirects('/resume_historical_location', 303);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->choose($browser, 'en');
        // Leads to the player's running stopwatch
        $browser->request('GET', '/en/stopwatch');
        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('meta[name="msp-language"][data-keeps-page]'));
        $crawler = $browser->request('GET', '/en/events');
        self::assertCount(0, $crawler->filter('meta[name="msp-language"][data-keeps-page]'));
    }

    public function testClocksLiveVideoAndDraftsAreNeverReloadedForALanguage(): void
    {
        self::bootKernel();
        $requests = self::getContainer()->get(RequestStack::class);
        $extension = new NativeLanguageTwigExtension($requests, self::getContainer()->get(RetrieveLoggedUserProfile::class));
        $keeps = static function (string $route) use ($requests, $extension): bool {
            $requests->push(new Request(attributes: ['_route' => $route]));

            try {
                return $extension->keepsPage();
            } finally {
                $requests->pop();
            }
        };

        $running = array_keys(array_filter(
            NativeSnapshotPolicy::NEVER_KEPT_ROUTES,
            static fn (string $why): bool => in_array($why, ['a running clock', 'a live online round', 'live result entry', 'an online competition in progress'], true),
        ));
        self::assertContains('online_watch', $running);

        foreach ([...$running, 'online_studio', 'online_stage', 'conversation_detail', 'multiscan'] as $route) {
            self::assertTrue($keeps($route), $route);
        }

        foreach (['hub', 'puzzles', 'players', 'puzzle_add'] as $route) {
            self::assertFalse($keeps($route), $route);
        }
    }

    public function testThePushedMorePageAndTheOldMenuGoWhereTheySay(): void
    {
        $browser = $this->app(NativeChromeTest::ios('button'));

        $browser->request('POST', '/native/cs/language', ['return' => '/native/cs/more']);
        self::assertResponseRedirects('/native/cs/more', 303);

        foreach (['https://evil.example/', '//evil.example', ''] as $return) {
            $browser->request('POST', '/native/cs/language', ['return' => $return]);
            self::assertResponseRedirects('/native/tab/home', 303);
        }
    }

    public function testOnTheWebTheUrlStaysTheLanguage(): void
    {
        $browser = $this->app('Mozilla/5.0 (Macintosh) Safari/605.1.15');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['/eventy' => 'cs', '/en/events' => 'en'] as $url => $locale) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSame($locale, $this->savedLocale());
            self::assertCount(0, $crawler->filter('meta[name="msp-language"]'));
        }
    }

    private function app(string $userAgent): KernelBrowser
    {
        return self::createClient(server: ['HTTP_USER_AGENT' => $userAgent, 'HTTP_ACCEPT' => self::HTML]);
    }

    private function choose(KernelBrowser $browser, string $locale): void
    {
        $browser->request('POST', '/native/' . $locale . '/language', ['sheet' => '1', 'keep' => '0']);
    }

    private function savedLocale(): null|string
    {
        return self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR)->locale;
    }
}
