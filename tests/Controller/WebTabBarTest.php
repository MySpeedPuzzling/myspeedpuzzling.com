<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The apps' tab bar on phone web (phase 1b, docs/features/home-feed/phase-1b-navigation.md "Web, phone and tablet"):
 * Home · Puzzles · Add · Community · Me in the apps' words, the active place from NavigationPlace, never in an app
 * (the shells have their own native bar), never on the full-screen and sign-in pages - and the add-result form keeps
 * working with it (the bar hides while a text field has the keyboard).
 */
final class WebTabBarTest extends WebTestCase
{
    /**
     * The full-screen tools: no tab bar (phase-1b-navigation.md "Excluded routes"; the sign-in pages keep it since
     * Jan's phone test, 2026-12-09). Displays,
     * overlays, the judge's pages and the analytics studio have layouts of their own (no base header at all).
     */
    private const array EXCLUDED = [
        'stopwatch.html.twig' => 'the running stopwatch',
        'round_stopwatch.html.twig' => 'a round\'s stopwatch',
        'compete/page.html.twig' => 'an online competition',
        'compete/not_found.html.twig' => 'an online competition',
        'online_rounds/watch.html.twig' => 'watching an online round',
        'online_rounds/watch_unavailable.html.twig' => 'watching an online round',
        'participants_sheet/page.html.twig' => 'the participants sheet',
    ];

    private const array TABS = ['home', 'puzzles', 'add', 'community', 'me'];


    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('locales')]
    public function testFivePlacesInTheAppsWords(string $locale): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', $this->path('faq', $locale));
        self::assertResponseIsSuccessful();

        $bar = $crawler->filter('[data-testid="web-tab-bar"]');
        self::assertCount(1, $bar);
        self::assertSame('nav', $bar->nodeName());
        self::assertNotSame('', (string) $bar->attr('aria-label'));
        self::assertSame(array_map(static fn (string $tab): string => 'web-tab-' . $tab, self::TABS), $bar->filter('a.web-tab')->each(static fn (Crawler $tab): string => (string) $tab->attr('data-testid')));

        $translator = self::getContainer()->get(TranslatorInterface::class);
        $words = ['home' => 'home', 'puzzles' => 'puzzles', 'add' => 'add', 'community' => 'community', 'me' => 'profile'];

        foreach ($words as $tab => $key) {
            self::assertSame($translator->trans('native_app.titles.' . $key, locale: $locale), trim($bar->filter('[data-testid="web-tab-' . $tab . '"] .web-tab-label')->text()), "{$tab} says the apps' word");
        }

        self::assertCount(0, $bar->filter('[aria-current]'), 'the FAQ belongs to no place');
        self::assertStringContainsString('has-web-tab-bar', (string) $crawler->filter('html')->attr('class'));
    }

    public function testTheActiveTabFollowsThePlace(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
        $pages = [
            'home' => $this->path('hub'),
            'puzzles' => $this->path('puzzles'),
            'add' => $this->path('puzzle_add'),
            'community' => $this->path('players'),
            'me' => $this->path('you'),
        ];

        foreach ($pages as $tab => $path) {
            $crawler = $browser->request('GET', $path);
            self::assertResponseIsSuccessful($path);
            self::assertSame(['web-tab-' . $tab], $crawler->filter('[data-testid="web-tab-bar"] [aria-current="page"]')->each(static fn (Crawler $link): string => (string) $link->attr('data-testid')), $path);
        }

        // Another player's profile is Community, the own one Me
        $crawler = $browser->request('GET', $this->path('player_profile', 'en', ['playerId' => PlayerFixture::PLAYER_ADMIN]));
        self::assertCount(1, $crawler->filter('[data-testid="web-tab-community"][aria-current="page"]'));
        $crawler = $browser->request('GET', $this->path('player_profile', 'en', ['playerId' => PlayerFixture::PLAYER_REGULAR]));
        self::assertCount(1, $crawler->filter('[data-testid="web-tab-me"][aria-current="page"]'));
    }

    /** Jan 2026-12-09: a sign-in page without the bar is a dead end on a phone - it keeps the bar, Me lit */
    public function testTheSignInPagesKeepTheBarWithMeLit(): void
    {
        $browser = self::createClient();

        foreach ([$this->path('login', null, ['return' => $this->path('you')]), $this->path('register')] as $path) {
            $crawler = $browser->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('has-web-tab-bar', (string) $crawler->filter('html')->attr('class'), $path);
            self::assertCount(1, $crawler->filter('[data-testid="web-tab-me"][aria-current="page"]'), $path);
        }
    }

    public function testAGuestsAddAndMeSignInFirstAndAreNotFollowed(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', $this->path('faq'));

        $add = $crawler->filter('[data-testid="web-tab-add"]');
        $me = $crawler->filter('[data-testid="web-tab-me"]');
        self::assertSame($this->path('login', null, ['return' => $this->path('puzzle_add')]), $add->attr('href'));
        self::assertSame($this->path('login', null, ['return' => $this->path('you')]), $me->attr('href'));
        self::assertSame('nofollow', $add->attr('rel'));
        self::assertSame('nofollow', $me->attr('rel'));
        self::assertSame($this->path('homepage'), $crawler->filter('[data-testid="web-tab-home"]')->attr('href'), 'a guest\'s Home is the homepage');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function apps(): iterable
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $app => $userAgent) {
            yield "{$app} (older shell)" => [$userAgent];
        }

        yield 'iOS top-bar shell' => [NativeChromeTest::ios('button', 'auth-state', 'top-bar')];
        yield 'Android top-bar shell' => [NativeChromeTest::android('button', 'auth-state', 'top-bar')];
        yield 'iOS button shell' => [NativeChromeTest::ios('button')];
    }

    /** The apps never get a second tab bar - nor the web's header or ☰ */
    #[DataProvider('apps')]
    public function testNoAppGetsTheWebTabBar(string $userAgent): void
    {
        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $player) {
            $browser = $player === null ? self::createClient() : $this->signedIn($player);

            foreach (['faq', 'puzzles', 'hub'] as $route) {
                $crawler = $browser->request('GET', $this->path($route), server: ['HTTP_USER_AGENT' => $userAgent]);
                self::assertResponseIsSuccessful();
                self::assertCount(0, $crawler->filter('[data-testid="web-tab-bar"], [data-testid="site-header"], [data-testid="site-menu"]'), $route);
                self::assertStringNotContainsString('has-web-tab-bar', (string) $crawler->filter('html')->attr('class'), $route);
            }
        }
    }

    public function testTheFullScreenPagesHaveNoBar(): void
    {
        // Every page that empties the header block opts out of the bar too (the class on <html> and the bar go together)
        $emptied = 0;

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../templates', \FilesystemIterator::SKIP_DOTS)) as $file) {
            assert($file instanceof \SplFileInfo);
            $source = (string) file_get_contents($file->getPathname());

            // The API docs page extends API Platform's layout, not base.html.twig
            if (!str_contains($source, "{% extends 'base.html.twig' %}") || preg_match('/\{% block header %\}\s*\{% endblock %\}/', $source) !== 1) {
                continue;
            }

            $emptied++;
            self::assertStringContainsString('{% set hide_tab_bar = true %}', $source, $file->getFilename() . ' empties the header: it must set hide_tab_bar');
        }

        self::assertGreaterThan(3, $emptied);

        foreach (self::EXCLUDED as $template => $why) {
            self::assertStringContainsString('{% set hide_tab_bar = true %}', (string) file_get_contents(__DIR__ . '/../../templates/' . $template), "{$template} ({$why}) has no tab bar");
        }
    }

    /** The add-result form must never break: the bar is there with Add active, and the form's buttons are no part of it */
    public function testTheAddResultFormKeepsWorkingWithTheBar(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);

        foreach ([$this->path('puzzle_add'), $this->path('puzzle_add', 'en', ['puzzleId' => PuzzleFixture::PUZZLE_500_01])] as $path) {
            $crawler = $browser->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('has-web-tab-bar', (string) $crawler->filter('html')->attr('class'));
            self::assertCount(1, $crawler->filter('[data-testid="web-tab-add"][aria-current="page"]'));

            $submit = $crawler->filter('main form button[type="submit"], main form input[type="submit"]');
            self::assertGreaterThan(0, $submit->count(), 'the add form has its submit button');

            foreach ($submit as $button) {
                for ($node = $button; $node instanceof \DOMElement; $node = $node->parentNode) {
                    $class = ' ' . $node->getAttribute('class') . ' ';
                    self::assertStringNotContainsString(' web-tab-bar ', $class);
                    self::assertStringNotContainsString(' fixed-bottom ', $class, 'the submit button sits in the page, not in a fixed bar the tab bar could cover');
                }
            }
        }

        // The bar hides while a text field has the keyboard (touch screens), so it never covers the form or sits on the keyboard
        $scss = (string) file_get_contents(__DIR__ . '/../../assets/styles/_web-tab-bar.scss');
        self::assertMatchesRegularExpression('/@media \(pointer: coarse\) \{\s*html\.has-web-tab-bar:has\(:is\(input:not\([^)]*\]\), textarea, \[contenteditable="true"\]\):focus\):not\(\.keyboard-closed\)/', $scss);
        // …never on a <select> (it opens no keyboard, the bar would stay away after a pick)
        self::assertDoesNotMatchRegularExpression('/:has\(:is\([^{]*\bselect\b[^{]*\):focus\)/', $scss);
        self::assertStringContainsString('--tab-bar-height: 0px;', $scss);
    }

    private function assertNoBar(Crawler $crawler, string $what): void
    {
        self::assertResponseIsSuccessful($what);
        self::assertCount(0, $crawler->filter('[data-testid="web-tab-bar"]'), $what);
        self::assertStringNotContainsString('has-web-tab-bar', (string) $crawler->filter('html')->attr('class'), $what);
    }

    private function signedIn(string $player): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $player);

        return $browser;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function path(string $route, null|string $locale = 'en', array $parameters = []): string
    {
        return self::getContainer()->get(RouterInterface::class)->generate($route, $locale === null ? $parameters : [...$parameters, '_locale' => $locale]);
    }
}
