<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;
use Symfony\WebpackEncoreBundle\Asset\EntrypointLookup;

/**
 * What a page carries for the dark look (docs/features/dark-mode.md): nothing while it is closed, else the sheet, the
 * colours before it and the browser's bars together - and the choice, kept in the browser
 */
final class AppearanceTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string APP = 'MySpeedPuzzling iOS/1.4.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [appearance button search top-bar]';

    /** An app that can do both, as from 1.4.0, and one that is in the stores and can do neither */
    private const string NEW_APP = 'MySpeedPuzzling iOS/1.4.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [appearance button search side-menu top-bar]';

    private const string APP_BEFORE = 'MySpeedPuzzling iOS/1.3.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button search top-bar]';

    private const array SWITCHES = ['DARK_MODE'];

    private const string FOLLOWS_THE_DEVICE = '(prefers-color-scheme: dark)';

    /** @var array<string, null|string> */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        foreach (self::SWITCHES as $switch) {
            $this->previousEnv[$switch] = is_string($_ENV[$switch] ?? null) ? $_ENV[$switch] : null;
        }
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();

        foreach ($this->previousEnv as $switch => $setting) {
            if ($setting === null) {
                unset($_ENV[$switch], $_SERVER[$switch]);
            } else {
                $_ENV[$switch] = $_SERVER[$switch] = $setting;
            }
        }
    }

    public function testClosedAPageCarriesNothingWhateverWasChosen(): void
    {
        $browser = $this->browser('nobody');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->getCookieJar()->set(new Cookie('msp_look', 'dark'));

        foreach (['', self::APP] as $userAgent) {
            $this->assertCarries($browser, '/en/faq', $userAgent, null);
        }

        self::assertSelectorNotExists('[data-controller="native-appearance"]');

        $browser->request('POST', '/choose-appearance', ['look' => 'dark']);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Whoever has no part in it gets the very page they get while everything is closed: everybody but the admins as long as it
     * is theirs alone, and an app from before 1.4.0 always - it cannot paint its bars dark
     *
     * @param list<string> $userAgents
     */
    #[TestWith(['admins', null, ['', self::NEW_APP]])]
    #[TestWith(['admins', PlayerFixture::PLAYER_REGULAR, ['', self::NEW_APP]])]
    #[TestWith(['admins', PlayerFixture::PLAYER_ADMIN, [self::APP_BEFORE]])]
    #[TestWith(['everybody', null, [self::APP_BEFORE]])]
    #[TestWith(['everybody', PlayerFixture::PLAYER_REGULAR, [self::APP_BEFORE]])]
    public function testWhoeverHasNoPartInItGetsThePageOfBefore(string $setting, null|string $playerId, array $userAgents): void
    {
        $pages = ['/', '/en/faq', '/en/puzzle', '/en/puzzlers', '/en/settings', '/en/appearance', '/_error/404', '/native/en/menu', '/native/en/side-menu', '/native/en/you'];
        $answers = ['nobody' => [], $setting => []];

        foreach (['nobody', $setting] as $switch) {
            self::ensureKernelShutdown();
            $browser = $this->browser($switch, self::SWITCHES);

            if ($playerId !== null) {
                TestingLogin::asPlayer($browser, $playerId);
            }

            foreach ($userAgents as $userAgent) {
                foreach ($pages as $page) {
                    $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => $userAgent]);
                    $answer = $browser->getResponse();
                    // Only the second it was drawn in may differ. An address that is closed answers here with the page for developers
                    $html = $answer->getStatusCode() === 404 && $page !== '/_error/404' ? '' : preg_replace('~(name="msp-rendered-at" content=")\d+~', '$1', (string) $answer->getContent());
                    $answers[$switch][$page . ' ' . $userAgent] = [$answer->getStatusCode(), $answer->headers->get('Cache-Control'), $answer->headers->get('Vary'), $html];
                }
            }
        }

        self::assertSame($answers['nobody'], $answers[$setting]);
    }

    #[TestWith(['nobody', false])]
    #[TestWith(['admins', false])]
    #[TestWith([null, true])]
    public function testThePrivacyPolicyNamesTheCookieOnceEverybodyCanChoose(null|string $darkMode, bool $isNamed): void
    {
        $this->overrideFeatureFlagEnv('LEGAL_TEXTS_V2', true);
        $browser = $this->browser($darkMode);
        $browser->request('GET', '/en/privacy-policy');

        self::assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('msp_live_player', $html);
        self::assertSame($isNamed, str_contains($html, 'msp_look'));
        self::assertStringNotContainsString('[[', $html);
    }

    public function testOpenAPageFollowsTheChoice(): void
    {
        $browser = $this->browser('everybody');

        $this->assertCarries($browser, '/en/faq', '', self::FOLLOWS_THE_DEVICE);

        foreach (['dark' => 'all', 'light' => null, 'auto' => self::FOLLOWS_THE_DEVICE] as $look => $media) {
            $browser->request('POST', '/choose-appearance', ['look' => $look, 'return' => '/en/faq?a=b']);
            self::assertResponseRedirects('/en/faq?a=b', Response::HTTP_SEE_OTHER);
            $this->assertCarries($browser, '/en/faq', '', $media);
        }

        // An error page is a page of the site too
        $browser->request('GET', '/_error/404');
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorExists('link[href="/build/dark.test.css"]');
    }

    /**
     * Pages with a head of their own (DarkLookLayoutsTest): a guest gets the look too, and the colours before the sheet
     */
    #[TestWith(['/native/auth/callback', true])]
    #[TestWith(['/-/reset', false])]
    #[TestWith(['/native/browser/t/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', false])]
    public function testAPageWithItsOwnHeadTurnsToo(string $page, bool $hasSheet): void
    {
        $browser = $this->browser('everybody');

        foreach (['light' => null, 'dark' => 'all', 'auto' => self::FOLLOWS_THE_DEVICE] as $look => $media) {
            $browser->getCookieJar()->set(new Cookie('msp_look', $look));
            $crawler = $browser->request('GET', $page);
            $expected = $media === null ? [] : [$media];

            self::assertCount(1, $crawler->filter('h1'), $page);
            self::assertSame($expected, $crawler->filter('head style[media]')->extract(['media']), $look);
            self::assertSame($hasSheet ? $expected : [], $crawler->filter('link[href="/build/dark.test.css"]')->extract(['media']), $look);
            self::assertSame($hasSheet ? $expected : [], $crawler->filter('picture > source[srcset="/img/speedpuzzling-logo-dark.svg"]')->extract(['media']), $look);
        }
    }

    /**
     * Our drawings have a white ground: a page that turns gets the file without it (docs/design-system/dark-drawings)
     */
    public function testTheDrawingsTurnWithThePage(): void
    {
        $browser = $this->browser('everybody');
        $public = dirname(__DIR__, 2) . '/public';

        foreach (['light' => null, 'dark' => 'all', 'auto' => self::FOLLOWS_THE_DEVICE] as $look => $media) {
            $browser->getCookieJar()->set(new Cookie('msp_look', $look));

            foreach (['/' => 5, '/_error/403' => 1, '/_error/404' => 1, '/_error/500' => 1] as $page => $drawings) {
                $sources = $browser->request('GET', $page)->filter('main picture > source[srcset$="-dark.webp"]:first-child');

                self::assertSame($media === null ? [] : array_fill(0, $drawings, $media), $sources->extract(['media']), "$page, $look");

                foreach ($sources->each(static fn (Crawler $source): string => (string) $source->attr('srcset')) as $file) {
                    self::assertFileExists($public . $file);
                }
            }
        }

        // The apps' pages for a guest: Add and Me
        foreach (['/native/en/sign-in/add', '/native/en/sign-in/profile', '/native/en/sign-in-required'] as $page) {
            $sources = $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => self::APP])->filter('main picture > source[srcset$="-dark.webp"]:first-child');

            self::assertSame([self::FOLLOWS_THE_DEVICE], $sources->extract(['media']), $page);
        }
    }

    #[TestWith(['admins'])]
    #[TestWith([null])]
    public function testThePagesOfOnlineEventsAndTheAdminStayLight(null|string $darkMode): void
    {
        $browser = $this->browser($darkMode);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->getCookieJar()->set(new Cookie('msp_look', 'dark'));

        // The Results desk and the participants sheet are light too, but with the site's own links
        $areAsBefore = [
            '/en/round-stopwatch/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO => true,
            '/en/manage-round-results/' . OfficialResultsFixture::ROUND_GROUP_A => false,
            '/en/participants-sheet/' . CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024 => false,
            '/admin/imports' => false,
        ];

        foreach ($areAsBefore as $page => $isAsBefore) {
            $this->assertCarries($browser, $page, '', null);
            // The link would seem to do nothing here
            self::assertCount(0, $browser->getCrawler()->filter('.footer-appearance, [data-controller="dark-notice"]'), $page);
            self::assertCount($isAsBefore ? 1 : 0, $browser->getCrawler()->filter('body.links-as-before'), $page);
            // ... and the app keeps the choice for the next page
            $this->assertCarries($browser, $page, self::APP, null);
            self::assertSame('light', $browser->getCrawler()->filter('[data-controller="native-appearance"]')->attr('data-native-appearance-page-value'));
        }

        // The messages and the language have one sign, there the one of before
        foreach (['/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/settings' => [1, 0, 1], '/en/faq' => [0, 1, 0]] as $page => $signs) {
            $crawler = $browser->request('GET', $page);
            self::assertResponseIsSuccessful();
            $counts = array_map(static fn (string $sign): int => $crawler->filter($sign)->count(), ['#unread-badge-container .ci-mail', '#unread-badge-container .own-icon', 'footer .bi-globe']);
            self::assertSame($signs, $counts, $page);
        }

        $this->assertCarries($browser, '/en/faq', self::APP, self::FOLLOWS_THE_DEVICE);
        self::assertSame('', $browser->getCrawler()->filter('[data-controller="native-appearance"]')->attr('data-native-appearance-page-value'));
    }

    /**
     * Sign-in, the menu, the search and a sheet have the site's layout as well: a silent one would make the app forget
     */
    #[TestWith(['login'])]
    #[TestWith(['native_menu'])]
    #[TestWith(['native_search'])]
    #[TestWith(['players_scope'])]
    #[TestWith(['_preview_error'])]
    public function testEveryKindOfScreenTellsTheApp(string $route): void
    {
        $browser = $this->browser('everybody');
        $page = self::getContainer()->get(RouterInterface::class)->generate($route, ['_locale' => 'en'] + ($route === '_preview_error' ? ['code' => 404] : []));
        $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => self::APP]);

        self::assertResponseStatusCodeSame($route === '_preview_error' ? 404 : 200);
        self::assertSame('', $browser->getCrawler()->filter('[data-controller="native-appearance"]')->attr('data-native-appearance-page-value'));
    }

    /**
     * As the switch stands in config/services.php: everybody has it, a guest from the first page on
     */
    #[TestWith([null, null, self::FOLLOWS_THE_DEVICE])]
    #[TestWith([null, PlayerFixture::PLAYER_REGULAR, self::FOLLOWS_THE_DEVICE])]
    #[TestWith(['admins', PlayerFixture::PLAYER_REGULAR, null])]
    #[TestWith(['admins', PlayerFixture::PLAYER_ADMIN, self::FOLLOWS_THE_DEVICE])]
    public function testForWhomAPageTurns(null|string $setting, null|string $playerId, null|string $media): void
    {
        $browser = $this->browser($setting);

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }

        $this->assertCarries($browser, '/en/faq', '', $media);
    }

    /**
     * A league's page colours the viewer's row in a <style> of its own, so its dark colour is typed there once more
     */
    public function testTheViewersRowInALeagueTurnsWithThePage(): void
    {
        $browser = $this->browser('everybody');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $page = '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG;

        $crawler = $browser->request('GET', $page);
        $styles = $crawler->filter('[data-league-mine], [data-league-mine] + style');
        self::assertSame(['', self::FOLLOWS_THE_DEVICE], $styles->extract(['media']));

        self::assertStringContainsString('{background-color:' . $this->tintOf('dark.scss') . '!important}', $styles->last()->text());
        self::assertStringContainsString('{box-shadow:inset 3px 0 0 ', $styles->last()->text());

        // Under the coral bars of an app its coral
        $inTheApp = $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => self::APP])->filter('[data-league-mine] + style');
        self::assertStringContainsString('{background-color:' . $this->tintOf('dark-coral.scss') . '!important}', $inTheApp->text());
        self::assertStringNotContainsString('box-shadow', $inTheApp->text());

        $browser->getCookieJar()->set(new Cookie('msp_look', 'light'));
        self::assertCount(0, $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => ''])->filter('[data-league-mine] + style'));
    }

    private function tintOf(string $sheet): string
    {
        preg_match('~^\$primary-tint:\s+(#[0-9a-f]{6})( !default)?;~m', (string) file_get_contents(__DIR__ . '/../../assets/styles/' . $sheet), $tint);

        return $tint[1] ?? '?';
    }

    public function testTheChoiceIsOneWordForAYearAndGoesNowhereElse(): void
    {
        $browser = $this->browser('everybody');
        $browser->request('POST', '/choose-appearance', ['look' => 'dark', 'return' => 'https://elsewhere.test/']);
        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);

        $cookies = $browser->getResponse()->headers->getCookies();
        self::assertCount(1, $cookies);
        self::assertSame('msp_look', $cookies[0]->getName());
        self::assertSame('dark', $cookies[0]->getValue());
        self::assertFalse($cookies[0]->isHttpOnly(), 'the page tells the apps the word of this moment');
        self::assertEqualsWithDelta(365 * 24 * 3600, $cookies[0]->getMaxAge(), 60);

        // A word nobody knows changes nothing
        $browser->request('POST', '/choose-appearance', ['look' => 'pink']);
        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
        self::assertSame([], $browser->getResponse()->headers->getCookies());
    }

    /**
     * Whoever may not have it finds no trace of the page Appearance
     */
    #[TestWith(['nobody', PlayerFixture::PLAYER_ADMIN, false])]
    #[TestWith(['admins', null, false])]
    #[TestWith(['admins', PlayerFixture::PLAYER_REGULAR, false])]
    #[TestWith(['admins', PlayerFixture::PLAYER_ADMIN, true])]
    #[TestWith([null, PlayerFixture::PLAYER_REGULAR, true])]
    #[TestWith([null, null, true])]
    public function testThePageAppearanceAndTheWaysToItAreForWhoeverMayChoose(null|string $darkMode, null|string $playerId, bool $isOffered): void
    {
        $browser = $this->browser($darkMode);

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }

        $ways = [
            ['/en/faq', '', '.footer-appearance'],
            ['/en/faq', '', '[data-controller="dark-notice"]'],
            ['/en/faq', self::APP, '[data-controller="dark-notice"]'],
            ['/native/en/side-menu', self::APP, '[data-testid="side-menu-appearance"] a[href="/en/appearance"]'],
            ['/native/en/menu', self::APP, '[data-testid="native-more-appearance"] a[href="/en/appearance"]'],
        ];

        if ($playerId !== null) {
            $ways[] = ['/en/settings', '', '[data-testid="settings-open-appearance"]'];
            $ways[] = ['/en/settings/privacy', '', '[data-testid="settings-nav"] a[href="/en/appearance"]'];
        }

        foreach ($ways as [$page, $userAgent, $way]) {
            $crawler = $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => $userAgent]);
            self::assertResponseIsSuccessful($page);
            self::assertCount($isOffered ? 1 : 0, $crawler->filter($way), $page . ' ' . $way);
        }

        $browser->request('GET', '/en/appearance', server: ['HTTP_USER_AGENT' => '']);
        self::assertResponseStatusCodeSame($isOffered ? 200 : 404);
    }

    public function testAGuestChoosesOnThePageAppearance(): void
    {
        $browser = $this->browser('everybody');
        $crawler = $browser->request('GET', '/en/appearance');

        // No list of settings beside it and no way back to it: a guest has none. And nothing to tell on this page
        self::assertCount(0, $crawler->filter('.settings-nav, .settings-back, [data-controller="dark-notice"]'));
        self::assertSelectorTextContains('.ns-footer', 'Only in this browser.');
        self::assertSelectorExists('meta[name="robots"][content*="noindex"]');
        self::assertSame('replace', $crawler->filter('[data-testid="look-choice"]')->attr('data-turbo-action'));

        foreach (['auto', 'dark', 'light', 'auto'] as $look) {
            self::assertSame([$look], $crawler->filter('[aria-pressed="true"]')->extract(['value']));
            $next = ['auto' => 'dark', 'dark' => 'light', 'light' => 'auto'][$look];
            $browser->submit($crawler->filter('button[value="' . $next . '"]')->form());
            self::assertResponseRedirects('/en/appearance', Response::HTTP_SEE_OTHER);
            $crawler = $browser->followRedirect();
        }

        self::assertFalse($browser->getRequest()->hasSession() && $browser->getRequest()->getSession()->isStarted(), 'a guest gets no session for a colour');
    }

    public function testTheMessageOfTheFirstDarkPageIsForWhoeverHasNotChosen(): void
    {
        $browser = $this->browser('everybody');
        $crawler = $browser->request('GET', '/en/faq');
        $message = $crawler->filter('[data-controller="dark-notice"]')->html();

        foreach (['Dark now follows your phone.', 'Dark now follows your device.', 'href="/en/appearance"', 'Change'] as $part) {
            self::assertStringContainsString($part, $message);
        }

        // Sign-in is a sheet in the apps: the message belongs to the page in front
        self::assertCount(0, $browser->request('GET', '/en/login', server: ['HTTP_USER_AGENT' => self::APP])->filter('[data-controller="dark-notice"]'));

        foreach (['auto', 'light', 'dark'] as $look) {
            $browser->getCookieJar()->set(new Cookie('msp_look', $look));

            foreach (['', self::APP] as $userAgent) {
                self::assertCount(0, $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent])->filter('[data-controller="dark-notice"]'), $look);
            }
        }
    }

    public function testThePageAppearanceSpeaksEveryLanguage(): void
    {
        $browser = $this->browser('everybody');
        $router = self::getContainer()->get(RouterInterface::class);

        foreach (['cs', 'en', 'es', 'ja', 'fr', 'de'] as $locale) {
            foreach (['', self::APP] as $userAgent) {
                $crawler = $browser->request('GET', $router->generate('settings_appearance', ['_locale' => $locale]), server: ['HTTP_USER_AGENT' => $userAgent]);
                self::assertResponseIsSuccessful($locale);
                self::assertCount(3, $crawler->filter('.look-choice'));
                self::assertStringNotContainsString('appearance.', $crawler->filter('.ns')->text(), $locale);
            }
        }
    }

    /**
     * @param null|string $setting null = as config/services.php has it, so a test says what is live today
     * @param list<string> $switches
     */
    private function browser(null|string $setting, array $switches = ['DARK_MODE']): KernelBrowser
    {
        foreach ($switches as $switch) {
            if ($setting === null) {
                unset($_ENV[$switch], $_SERVER[$switch]);
            } else {
                $_ENV[$switch] = $_SERVER[$switch] = $setting;
            }
        }

        $browser = self::createClient();
        // The stand-in for the build's sheets lives as long as this kernel
        $browser->disableReboot();

        /** @var array{entrypoints: array<string, array{css?: list<string>, js?: list<string>}>} $built */
        $built = json_decode((string) file_get_contents(__DIR__ . '/../../public/build/entrypoints.json'), true, flags: JSON_THROW_ON_ERROR);
        $built['entrypoints']['dark'] = ['css' => ['/build/dark.test.css']];
        $built['entrypoints']['dark-coral'] = ['css' => ['/build/dark-coral.test.css']];
        $file = sys_get_temp_dir() . '/' . uniqid('entrypoints', true) . '.json';
        file_put_contents($file, json_encode($built, JSON_THROW_ON_ERROR));
        $sheets = new EntrypointLookup($file);
        $sheets->getCssFiles('dark');
        $sheets->getCssFiles('dark-coral');
        $sheets->reset();
        unlink($file);

        self::getContainer()->set('webpack_encore.entrypoint_lookup[_default]', $sheets);

        return $browser;
    }

    /**
     * @param null|string $media null = the page is light
     */
    private function assertCarries(KernelBrowser $browser, string $page, string $userAgent, null|string $media): void
    {
        $crawler = $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        $says = $page . ' ' . $userAgent;

        $sheets = $crawler->filter('link[rel="stylesheet"]')->extract(['href', 'media', 'data-turbo-track']);
        // An app whose bars are coral has the coral one, and nobody has both
        [$own, $other] = $userAgent === self::APP ? ['/build/dark-coral.test.css', '/build/dark.test.css'] : ['/build/dark.test.css', '/build/dark-coral.test.css'];
        $dark = array_search($own, array_column($sheets, 0), true);
        self::assertNotContains($other, array_column($sheets, 0), $says);
        self::assertSame($media === null ? 0 : 1, substr_count($crawler->html(), 'a{color:' . ($userAgent === self::APP ? '#ff8a8b' : '#bcaeff') . '}'), $says);

        // Every dark style turns at the same moment: the page's own and, for whom it is there, the phone bar's
        $darkStyles = $crawler->filter('head style[media]')->each(static fn (Crawler $style): string => (string) $style->attr('media'));
        self::assertSame($media === null ? [] : [$media], array_values(array_unique($darkStyles)), $says);
        self::assertSame($media === null ? ['#fe696a'] : ['#0f1526', '#fe696a'], $crawler->filter('meta[name="theme-color"]')->extract(['content']), $says);
        self::assertSame(match ($media) {
            null => [],
            'all' => ['dark'],
            default => ['light dark'],
        }, $crawler->filter('meta[name="color-scheme"]')->extract(['content']), $says);

        // The logo with its pale edge turns with the sheet: twice in the header, once in the footer - an app has neither
        $logos = $crawler->filter('picture > source[srcset="/img/speedpuzzling-logo-dark.svg"]')->extract(['media']);
        self::assertSame($media === null || $userAgent === self::APP ? [] : [$media, $media, $media], $logos, $says);

        if ($media === null) {
            self::assertFalse($dark, $says);

            return;
        }

        self::assertIsInt($dark, $says);
        self::assertGreaterThan(0, $dark, 'after the sheet whose colours it turns');
        self::assertSame([$own, $media, 'reload'], $sheets[$dark], $says);
    }
}
