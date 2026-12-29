<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use SpeedPuzzling\Web\EventSubscriber\NativeAuthPageSubscriber;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Routing\RouterInterface;

/**
 * An address without a language ("/detect-timezone") runs in English, whoever asks: it must not make English the player's
 * language, and where it says something it says it in theirs (UserLocaleListener).
 */
final class LanguageLessAddressTest extends WebTestCase
{
    /**
     * Texts or redirects without the reader's language, on purpose
     */
    private const array ENGLISH_BY_DESIGN = [
        'asset_recovery' => 'a bare page without a layout, it speaks for itself when everything else is broken',
        'competition_display' => 'the board of a hall, its language is a setting of the display',
        'native_after_sign_in' => 'leads to an address without a language too',
        'native_browser_open' => 'opens the address the app gives it',
        'native_browser_ticket' => 'JSON, the ticket\'s address has no language',
        'native_recede_historical_location' => 'an empty page of the Turbo shell',
        'native_refresh_historical_location' => 'an empty page of the Turbo shell',
        'native_resume_historical_location' => 'an empty page of the Turbo shell',
        'online_broadcast_seat' => 'a commentator seat\'s page by link (no account): its language is the link\'s `?lang=`, the director\'s',
        'online_program' => 'the Broadcast\'s program page for OBS (no account): its language is the link\'s `?lang=`, the director\'s',
        'ravensburger_puzzle_month_qr_code_image' => 'the picture of an address without a language',
        'result_image' => 'leads to a picture',
        'sitemap_guides' => 'for search engines',
        'sitemap_index' => 'for search engines',
    ];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function silentAddresses(): iterable
    {
        yield 'data a page fetches' => ['GET', '/puzzle-search-filter-options'];
        yield 'the clock' => ['GET', '/-/time'];
        yield 'the time zone' => ['POST', '/detect-timezone'];
        yield 'a button' => ['POST', '/push-notifications/phones/018d0050-0000-0000-0000-000000000001/remove'];
    }

    #[DataProvider('silentAddresses')]
    public function testItKeepsThePlayersLanguage(string $method, string $address): void
    {
        $browser = $this->germanPlayer();
        $browser->request($method, $address);

        self::assertLessThan(400, $browser->getResponse()->getStatusCode());
        self::assertSame('de', $this->savedLanguage($browser));
    }

    public function testAPageInAnotherLanguageStillChangesIt(): void
    {
        $browser = $this->germanPlayer();
        $browser->request('GET', '/fr/faq');

        self::assertResponseIsSuccessful();
        self::assertSame('fr', $this->savedLanguage($browser));
    }

    public function testAButtonAnswersInThePlayersLanguage(): void
    {
        $browser = $this->germanPlayer(emailVerified: false);
        $crawler = $browser->request('GET', '/de/einstellungen/sicherheit');
        $browser->submit($crawler->filter('form[action="/resend-email-verification"]')->form());

        // Where the code from the e-mail is typed (docs/features/email-confirmation.md): no language in this address either
        self::assertResponseRedirects();
        self::assertStringStartsWith('/confirm-email', (string) $browser->getResponse()->headers->get('Location'));
        $browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Wir haben einen 6-stelligen Code geschickt');
        self::assertSelectorTextContains('[data-flash="success"]', 'Bestätigungs-E-Mail gesendet');
        self::assertSame('de', $browser->getCrawler()->filter('html')->attr('lang'));
        self::assertSame('de', $this->savedLanguage($browser));
    }

    public function testAPageIsInThePlayersLanguage(): void
    {
        $browser = $this->germanPlayer();
        $browser->request('GET', '/connect/wjpf');

        self::assertSame('de', $browser->getCrawler()->filter('html')->attr('lang'));
        self::assertSame('de', $this->savedLanguage($browser));
    }

    public function testAGuestIsLedToAPageInTheLanguageTheyChoseOrTheirBrowsers(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/get-app', server: ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/fr/', (string) $browser->getResponse()->headers->get('Location'));

        $browser->getCookieJar()->set(new Cookie(NativeAuthPageSubscriber::LOCALE_COOKIE, 'es'));
        $browser->request('GET', '/get-app', server: ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        self::assertStringStartsWith('/es/', (string) $browser->getResponse()->headers->get('Location'));
    }

    /**
     * A controller that says something, or leads somewhere, needs the reader's language: from its address (a path per
     * locale), from the auth pages' negotiation, from SPEAKS_PLAYER_LOCALE or from PreferredLocale in its own code
     */
    public function testEveryAddressThatSpeaksKnowsTheLanguage(): void
    {
        self::createClient();
        $speechless = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            if (
                preg_match('~^/(admin|api|internal-api|en|_\w+)(/|$)|\{_locale\}~', $route->getPath()) === 1
                || $route->hasDefault('_locale')
                || $route->getDefault(NativeAuthPageSubscriber::ROUTE_DEFAULT) === true
                || $route->getDefault(UserLocaleListener::SPEAKS_PLAYER_LOCALE) === true
            ) {
                continue;
            }

            $controller = $route->getDefault('_controller');
            $class = is_string($controller) ? explode('::', $controller)[0] : '';

            if (!str_starts_with($class, 'SpeedPuzzling\\Web\\') || !class_exists($class)) {
                continue;
            }

            $code = (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());

            if (
                preg_match('~addFlash\(|->trans\(|->render\(|redirectToRoute\(|generateUrl\(~', $code) === 1
                && preg_match('~PreferredLocale|localeFor\(|\'_locale\' =>~', $code) === 0
            ) {
                $speechless[] = $name;
            }
        }

        sort($speechless);

        self::assertSame(array_keys(self::ENGLISH_BY_DESIGN), $speechless, 'Set UserLocaleListener::SPEAKS_PLAYER_LOCALE on the route, or give the reason here');
    }

    private function germanPlayer(bool $emailVerified = true): KernelBrowser
    {
        $browser = self::createClient();
        $database = $browser->getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE player SET locale = 'de' WHERE id = :id", ['id' => PlayerFixture::PLAYER_REGULAR]);

        if (!$emailVerified) {
            $database->executeStatement('UPDATE user_account SET email_verified_at = NULL WHERE user_id = :userId', ['userId' => PlayerFixture::PLAYER_REGULAR_USER_ID]);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        return $browser;
    }

    private function savedLanguage(KernelBrowser $browser): mixed
    {
        return $browser->getContainer()->get(Connection::class)->fetchOne('SELECT locale FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
    }
}
