<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The web's header of phase 1b (_site_header.html.twig, docs/features/home-feed/phase-1b-navigation.md "Web, desktop"):
 * one bar `Home | Puzzles · Marketplace | Community · Leaderboards · Events` as plain crawlable links, the tools, the
 * Send feedback icon with every behaviour of the old topbar link, the ☰ dialog (SEO: its links in the server HTML) -
 * and one header for every width: no duplicated id or test id on any page.
 */
final class WebSiteHeaderTest extends WebTestCase
{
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
    public function testTheBarsPlacesAreCrawlableLinksInTheAppsWords(string $locale): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', $this->path('faq', $locale));
        self::assertResponseIsSuccessful();

        $translator = self::getContainer()->get(TranslatorInterface::class);
        $places = $crawler->filter('[data-testid="site-places"] a');
        $expected = [
            [$this->path('homepage', $locale), $translator->trans('menu.hub', locale: $locale)],
            [$this->path('puzzles', $locale), $translator->trans('menu.puzzles_overview', locale: $locale)],
            [$this->path('marketplace', $locale), $translator->trans('marketplace.title', locale: $locale)],
            [$this->path('players', $locale), $translator->trans('menu.community', locale: $locale)],
            [$this->path('ladder', $locale), $translator->trans('menu.ladder', locale: $locale)],
            [$this->path('events', $locale), $translator->trans('menu.events_short', locale: $locale)],
        ];

        self::assertSame($expected, $places->each(static fn (Crawler $link): array => [(string) $link->attr('href'), trim($link->filter('span')->text())]));
        self::assertSame([], array_filter($places->each(static fn (Crawler $link): string => (string) $link->attr('rel'))), 'plain links, followed');

        // German says "Events" in the bar, its pages keep "Veranstaltungen"
        if ($locale === 'de') {
            self::assertSame('Events', trim($places->last()->text()));
            self::assertSame('Veranstaltungen', $translator->trans('menu.events', locale: 'de'));
        }

        if ($locale !== 'en') {
            self::assertNotSame('Marketplace', trim($places->eq(2)->text()), 'Marketplace is translated, not hard-coded English');
        }
    }

    public function testAGuestsTools(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', $this->path('faq'));
        $header = $crawler->filter('[data-testid="site-header"]');

        self::assertCount(1, $header->filter('[data-testid="header-sign-in"]'));
        self::assertCount(1, $header->filter('[data-testid="header-register"]'));
        self::assertSame('nofollow', $header->filter('[data-testid="header-add"]')->attr('rel'));
        self::assertCount(0, $header->filter('a[href="' . $this->path('notifications') . '"]'), 'no guest bell (it needs sign-in)');
        self::assertCount(0, $header->filter('[data-testid="header-stopwatch"]'), 'the stopwatch needs sign-in');
        self::assertCount(0, $header->filter('[data-testid="header-avatar"]'));
        self::assertCount(0, $crawler->filter('[data-testid="feedback-hint"]'), 'a guest never saw the old link: no "moved" hint');

        $feedback = $header->filter('[data-testid="header-feedback"]');
        self::assertCount(1, $feedback);
        self::assertSame('nofollow', $feedback->attr('rel'));
        self::assertNull($feedback->attr('data-turbo-frame'), 'a guest gets the feedback page, not the modal');
        self::assertStringContainsString('url=', (string) $feedback->attr('href'), 'the current page is the feedback\'s context');
        self::assertCount(0, $crawler->filter('.topbar [href^="' . $this->path('feedback') . '"]'), 'the utility row lost its feedback link');
    }

    public function testAPlayersTools(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', $this->path('faq'));
        $header = $crawler->filter('[data-testid="site-header"]');

        self::assertCount(1, $header->filter('[data-testid="header-stopwatch"]'));
        self::assertCount(1, $header->filter('[data-testid="header-avatar"]'));
        self::assertCount(1, $header->filter('[data-testid="account-panel"]'));
        self::assertCount(0, $header->filter('[data-testid="header-sign-in"]'));
        self::assertSame('modal-frame', $header->filter('[data-testid="header-feedback"]')->attr('data-turbo-frame'));
        self::assertCount(1, $crawler->filter('[data-testid="feedback-hint"]'), 'the one-time hint, until FeedbackMovedHint::UNTIL (the frozen test clock is before it)');
        // Messages and Notifications once in the DOM (one header for every width - the Mercure stream replaces by id)
        self::assertCount(1, $crawler->filter('#unread-badge-box'));
        self::assertCount(0, $crawler->filter('#unread-badge-container'), 'the older shells\' container is not on the web (the stream would put its words there)');
        self::assertCount(1, $crawler->filter('[data-controller="notifications-dropdown"]'));
        // The utility row: Membership, Feature requests, FAQ - and no feedback link
        self::assertCount(1, $crawler->filter('.topbar [data-testid="utility-membership"]'));
        self::assertCount(1, $crawler->filter('.topbar a[href="' . $this->path('faq') . '"]'));
    }

    public function testAPageWithoutAnalyticsSendsNoAddressToTheFeedback(): void
    {
        $twig = file_get_contents(__DIR__ . '/../../templates/_feedback_link.html.twig');
        self::assertStringContainsString("feedback_private_page ? {} : {'url': app.request.uri}", (string) $twig);
    }

    /** One header for every width and the ☰ dialog next to the key menu: no id or test id twice */
    public function testNoDuplicateIdsOrTestIds(): void
    {
        foreach ([null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN] as $player) {
            $browser = $player === null ? self::createClient() : $this->signedIn($player);

            foreach (['faq', 'puzzles', 'hub'] as $route) {
                $crawler = $browser->request('GET', $this->path($route));
                self::assertResponseIsSuccessful();
                $chrome = $crawler->filter('[data-testid="site-header"], [data-testid="site-menu"], [data-testid="web-tab-bar"]');

                foreach (['id', 'data-testid'] as $attribute) {
                    $values = [];

                    foreach ($chrome as $root) {
                        foreach ((new Crawler($root))->filter('[' . $attribute . ']') as $node) {
                            assert($node instanceof \DOMElement);
                            $values[] = $node->getAttribute($attribute);
                        }
                    }

                    $twice = array_keys(array_filter(array_count_values($values), static fn (int $count): bool => $count > 1));
                    self::assertSame([], $twice, "{$attribute} twice in the web chrome ({$route}, " . ($player ?? 'guest') . ')');
                }
            }
        }
    }

    public function testTheMenuDialogsLinksAreInTheServerHtml(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', $this->path('faq'));
        $dialog = $crawler->filter('dialog[data-testid="site-menu"]');

        self::assertCount(1, $dialog);
        foreach (['events', 'ladder', 'marketplace', 'getting_started', 'guides', 'faq', 'feature_requests', 'contact', 'privacy_policy'] as $route) {
            self::assertGreaterThan(0, $dialog->filter('a[href="' . $this->path($route) . '"]')->count(), $route);
        }

        self::assertCount(0, $dialog->filter('[data-testid="site-menu-moderation"]'), 'moderation only for moderators');
        self::assertCount(0, $crawler->filter('[data-testid="header-menu"] .badge, [data-testid="header-menu"] .dot'), 'no dot on ☰ (Decisions 17)');
        // The language row switches the current page
        self::assertSame($this->path('faq', 'de'), $dialog->filter('[data-testid="site-menu-language"] a[lang="de"]')->attr('href'));

        $admin = $this->signedIn(PlayerFixture::PLAYER_ADMIN)->request('GET', $this->path('faq'));
        self::assertGreaterThan(3, $admin->filter('[data-testid="site-menu-moderation"] a')->count());
        self::assertGreaterThan(3, $admin->filter('[data-testid="site-menu-admin"] a')->count());
        self::assertCount(1, $admin->filter('[data-testid="site-menu-queue-count-change-requests"]'), 'the counts on the tiles, prefixed (the key menu has the same items)');
        self::assertCount(1, $admin->filter('[data-testid="queue-count-change-requests"]'));
    }

    private function signedIn(string $player): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $player);

        return $browser;
    }

    private function path(string $route, string $locale = 'en'): string
    {
        $router = self::getContainer()->get(RouterInterface::class);

        return $router->getRouteCollection()->get($route) !== null
            ? $router->generate($route)
            : $router->generate($route, ['_locale' => $locale]);
    }
}
