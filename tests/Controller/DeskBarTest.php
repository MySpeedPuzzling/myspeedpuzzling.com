<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RouterInterface;

/**
 * The computer's top bar (templates/desk_bar/, docs/design-system/top-bar.md): who sees which lines, and that its own
 * "Me" and the menu the phones and the apps share (_account_menu_items.html.twig) do not drift apart. That the apps have
 * none of it: testTheAppsKeepTheirHeader. The menus' behaviour: DeskMenuScriptTest.
 */
final class DeskBarTest extends WebTestCase
{
    private const array DISCOVER = ['comparison', 'partner_finder', 'recent_activity', 'puzzle_brands', 'artists', 'multiscan'];
    private const array HELP = ['getting_started', 'guides', 'faq', 'contact'];
    private const array TAKE_PART = ['feedback', 'feature_requests', 'puzzles_needing_improvement', 'for_organizers', 'for_artists', 'for_developers'];
    private const array LANGUAGES = ['English', 'Čeština', 'Deutsch', 'Français', 'Español', '日本語'];

    /** Route => why "Me" has it and the shared menu does not */
    private const array ONLY_IN_ME = [
        'player_results' => 'the profile\'s own tab - the phones open it from the profile',
        'puzzle_picker' => 'the phones have it in the menu of the site',
        'membership' => 'the phones have it in the menu of the site, the apps beside the list',
    ];

    /** Route => where a player on a computer still finds what the shared menu has and "Me" leaves out */
    private const array LEFT_OUT = [
        'xp_history' => ['player_achievements', '"XP history" beside the points of the own achievements'],
        'progression_hub' => ['faq', 'the footer, and Getting started'],
        'unlisted_puzzles' => ['my_data', 'a link under the head of My data'],
        'data_imports' => ['my_data', 'a link under the head of My data'],
        'export_puzzler_data' => ['my_data', 'a button of My data'],
        'getting_started' => ['faq', 'More, under Help'],
    ];

    public function testAGuest(): void
    {
        $page = self::createClient()->request('GET', '/en/faq');
        self::assertResponseIsSuccessful();

        self::assertSame(
            ['hub', 'puzzles', 'marketplace', 'players', 'msp_rating_ladder', 'events'],
            $this->routes($page->filter('.desk-words > a')),
        );
        self::assertSame(
            ['puzzle_picker', ...self::DISCOVER, ...self::HELP, 'membership', ...self::TAKE_PART],
            $this->lines($page, 'more'),
        );
        self::assertSame(self::LANGUAGES, $page->filter('#desk-languages a')->each(static fn (Crawler $link): string => $link->text()));
        self::assertSame(['English'], $page->filter('#desk-languages a:not([href])')->each(static fn (Crawler $link): string => $link->text()), 'A page has no link to itself');
        self::assertSame(['my_profile', 'register'], $this->routes($page->filter('a.desk-button')));
        self::assertCount(0, $page->filter('#desk-me, #desk-shield'));
        self::assertSame('More', $page->filter('.desk-word[aria-current]')->text());
    }

    public function testAPlayer(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
        $page = $browser->request('GET', '/en/faq');
        self::assertResponseIsSuccessful();

        self::assertSame([...self::DISCOVER, ...self::HELP, ...self::TAKE_PART], $this->lines($page, 'more'));
        self::assertSame(self::LANGUAGES, $page->filter('#desk-more .desk-language')->each(static fn (Crawler $link): string => $link->text()));
        self::assertSame([
            'my_profile',
            'player_results', 'player_statistics', 'insights', 'activity_calendar', 'player_achievements', 'pairs_and_teams', 'player_favorite_puzzlers', 'puzzled_story',
            'puzzle_library', 'my_galleries', 'puzzle_picker',
            'membership', 'my_data', 'affiliate_dashboard', 'settings',
            'logout',
        ], $this->routes($page->filter('#desk-me a')));
        self::assertSame(['puzzle_add'], $this->routes($page->filter('a.desk-button')));
        self::assertCount(0, $page->filter('#desk-languages, #desk-shield'));
        self::assertCount(0, $page->filter('#desk-me .label-pill--quiet'), 'No trial, no word of one');
    }

    public function testWhatAPlayerSwitchedOffIsNotThere(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
        $this->database()->executeStatement('UPDATE player SET achievements_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);

        self::assertNotContains('player_achievements', $this->lines($browser->request('GET', '/en/faq'), 'me'));
    }

    public function testTheYearsStoryLeavesWithItsSeason(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $browser->getContainer()->set(ClockInterface::class, new MockClock('2027-01-16 12:00:00 UTC'));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        self::assertNotContains('puzzled_story', $this->lines($browser->request('GET', '/en/faq'), 'me'));
    }

    public function testTheShieldOfAModeratorAndOfAnAdmin(): void
    {
        $this->database()->executeStatement('UPDATE player SET moderator_since = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);

        $moderator = $this->signedIn(PlayerFixture::PLAYER_REGULAR)->request('GET', '/en/faq');
        self::assertSame(['Moderation'], $moderator->filter('#desk-shield h2')->each(static fn (Crawler $head): string => $head->text()));
        $moderation = $this->shield($moderator);
        self::assertSame($this->sharedAdminList($moderator), $moderation);

        $admin = $this->signedIn(PlayerFixture::PLAYER_ADMIN)->request('GET', '/en/faq');
        self::assertSame(['Moderation', 'Admin'], $admin->filter('#desk-shield h2')->each(static fn (Crawler $head): string => $head->text()));
        self::assertSame($this->sorted($this->sharedAdminList($admin)), $this->sorted($this->shield($admin)));
        self::assertSame($moderation, array_slice($this->shield($admin), 0, count($moderation)));
        self::assertNotContains('0', $admin->filter('.desk-menu-number')->each(static fn (Crawler $number): string => $number->text()), 'An empty queue shows no number');
        self::assertCount(0, $admin->filter('[aria-controls="desk-shield"] .navbar-tool-label, [aria-controls="desk-shield"] .desk-menu-number'), 'No number on the shield itself');
    }

    /** Everything that is in the menu of the phones and the apps is here too, or is known to be reached elsewhere */
    public function testMeAndTheSharedMenuDoNotDriftApart(): void
    {
        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN] as $player) {
            $browser = $this->signedIn($player);
            $page = $browser->request('GET', '/en/faq');
            $shared = $this->routes($page->filter('.navbar-avatar-toggle + .dropdown-menu a.dropdown-item'));
            $me = $this->routes($page->filter('#desk-me a'));

            self::assertSame([], array_values(array_diff($shared, $me, array_keys(self::LEFT_OUT))), 'A line of _account_menu_items.html.twig that a computer does not have: add it to desk_bar/_me.html.twig, or say in LEFT_OUT where it is reached');
            self::assertSame([], array_values(array_diff($me, $shared, array_keys(self::ONLY_IN_ME))), 'A line of desk_bar/_me.html.twig that the phones and the apps do not have');
            self::assertSame($me, array_values(array_unique($me)), 'A line twice');
        }
    }

    public function testWhatMeLeavesOutIsReachedWhereWeSay(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
        $router = self::getContainer()->get(RouterInterface::class);

        foreach (['xp_history', 'progression_hub', 'unlisted_puzzles', 'data_imports', 'export_puzzler_data', 'getting_started'] as $route) {
            [$from, $place] = self::LEFT_OUT[$route];
            $page = $browser->request('GET', $router->generate($from, ['_locale' => 'en', ...($from === 'player_achievements' ? ['playerId' => PlayerFixture::PLAYER_REGULAR] : [])]));
            self::assertResponseIsSuccessful();
            $links = $page->filter(match ($route) {
                'getting_started' => '#desk-more a',
                'progression_hub' => 'footer a[href]',
                // The level ring leads there too, but without a word
                'xp_history' => 'main a[data-testid="xp-history"]',
                // In sight, not behind the ⋯ that no line of the menu speaks of
                default => 'main a[href]:not(.dropdown-item)',
            });

            self::assertContains($route, $this->routes($links), sprintf('"%s" is not at its place any more: %s', $route, $place));
        }
    }

    public function testNoIdTwiceAndOneBellAndOneMessageBadge(): void
    {
        $page = $this->signedIn(PlayerFixture::PLAYER_ADMIN)->request('GET', '/en/faq');
        $ids = $page->filter('[id]')->each(static fn (Crawler $node): string => (string) $node->attr('id'));

        self::assertSame([], array_keys(array_filter(array_count_values($ids), static fn (int $count): bool => $count > 1)));
        self::assertCount(1, $page->filter('header [data-controller~="notifications-dropdown"]'));
        self::assertCount(1, $page->filter('header #unread-badge-container'));

        // Every word opens the panel that stands right behind it, so Tab goes on into it
        $words = $page->filter('[data-desk-menu-target="word"]');
        self::assertCount(3, $words);
        $words->each(static function (Crawler $word): void {
            self::assertSame($word->attr('aria-controls'), $word->nextAll()->first()->attr('id'));
            self::assertSame('false', $word->attr('aria-expanded'));
        });
    }

    public function testTheOpenPageIsNamed(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);

        $mine = $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR);
        self::assertSame('desk-me', $mine->filter('.desk-word[aria-current]')->attr('aria-controls'));
        self::assertSame(['player_statistics'], $this->routes($mine->filter('.desk-panel .desk-menu-line[aria-current="page"]')));

        $others = $browser->request('GET', '/en/player-statistics/' . PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame('Community', $others->filter('.desk-word[aria-current]')->text());
        self::assertCount(0, $others->filter('.desk-panel .desk-menu-line[aria-current="page"]'));
    }

    /** What does not fit in the bar is hidden there and shown in More, by one class of the page (desk_bar/_fit.html.twig) */
    public function testAWordWithoutRoomStandsAtTheTopOfMore(): void
    {
        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $player) {
            self::ensureKernelShutdown();
            $page = ($player === null ? self::createClient() : $this->signedIn($player))->request('GET', '/en/events');
            self::assertResponseIsSuccessful();

            self::assertSame(
                ['marketplace', 'players', 'msp_rating_ladder', 'events', ...($player === null ? [] : ['stopwatch'])],
                $this->routes($page->filter('#desk-more .desk-panel-box > .desk-moved:first-child a')),
                'In the bar\'s order',
            );

            foreach (['marketplace', 'community', 'leaderboards', 'events'] as $word) {
                $inBar = $page->filter('.desk-words > a.desk-word--' . $word);
                $inMore = $page->filter('.desk-moved--' . $word . ' a');
                self::assertSame($inBar->attr('href'), $inMore->attr('href'));
                self::assertSame($inBar->text(), $inMore->text());
                self::assertSame($inBar->attr('aria-current'), $inMore->attr('aria-current'));
            }

            // Home and Puzzles never leave, a guest's two buttons neither
            self::assertSame(['hub', 'puzzles'], $this->routes($page->filter('.desk-words > a:not([class*="desk-word--"])')));
            self::assertCount(1, $page->filter('.desk-tool--moves'));
            self::assertCount(0, $page->filter('.desk-button.desk-tool--moves'));
            // The languages are at the foot of More for a player always, for a guest once their button has no room
            self::assertCount($player === null ? 1 : 0, $page->filter('#desk-more .desk-menu-foot--moved .desk-languages'));
        }
    }

    public function testEveryStepOfTheBarHasItsStylesAndCommunityGoesLast(): void
    {
        $root = dirname(__DIR__, 2);
        preg_match_all("/\\[('desk-[^\\]]+)\\]/", (string) file_get_contents($root . '/templates/desk_bar/_fit.html.twig'), $lists);
        $styles = (string) file_get_contents($root . '/assets/styles/_desk-bar.scss');
        self::assertCount(2, $lists[1]);
        self::assertStringContainsString("@each \$word in events, leaderboards, marketplace, community {\n    @include desk-bar('.desk-moves-#{\$word}')", $styles);

        foreach ($lists[1] as $list) {
            $steps = explode(', ', str_replace("'", '', $list));
            self::assertSame(['desk-moves-events', 'desk-moves-leaderboards', 'desk-moves-marketplace', 'desk-moves-tool', 'desk-moves-community'], array_values(array_filter($steps, static fn (string $step): bool => str_starts_with($step, 'desk-moves-'))));
            self::assertSame(['desk-moves-community', 'desk-off'], array_slice($steps, -2));

            foreach (array_diff($steps, ['desk-off', 'desk-moves-events', 'desk-moves-leaderboards', 'desk-moves-marketplace', 'desk-moves-community']) as $step) {
                self::assertStringContainsString(sprintf("@include desk-bar('.%s') {", $step), $styles);
            }
        }
    }

    public function testATabletHasTheBarButNotYetOnThePagesOfOnlineEvents(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        foreach (['/en/faq' => 1, '/_error/404' => 1, '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/moderation' => 0, '/en/manage-round-results/' . OfficialResultsFixture::ROUND_GROUP_A => 0] as $address => $expected) {
            $page = $browser->request('GET', $address);
            self::assertCount(1, $page->filter('header.has-desk-bar'), $address);
            self::assertCount($expected, $page->filter('header.has-tablet-bar'), $address);
        }
    }

    public function testNothingIsDrawnBeforeItIsKnownWhatFits(): void
    {
        $browser = self::createClient();

        // The second page has no header: nothing there may wait for one
        foreach (['/en/faq' => 1, '/en/round-stopwatch/' . CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION => 0] as $address => $headers) {
            $page = $browser->request('GET', $address);
            $html = (string) $browser->getResponse()->getContent();

            self::assertCount($headers, $page->filter('body > header'), $address);
            self::assertSame('#desk-fitted', $page->filter('head > link[rel="expect"][blocking="render"]')->attr('href'));
            self::assertCount(1, $page->filter('body > template#desk-fitted'), $address);
            // Behind the script that decides, and before the page's own content
            self::assertLessThan(strpos($html, '<main'), strpos($html, 'id="desk-fitted"'));

            if ($headers === 1) {
                self::assertLessThan(strpos($html, 'id="desk-fitted"'), strpos($html, 'window.fitDeskBar();'));
            }
        }
    }

    /** WebKit builds since November 2026 end the page when Turbo reads one with such a link (docs/design-system/top-bar.md) */
    public function testALinkThatHoldsThePictureBackHasNoMedia(): void
    {
        foreach (new Finder()->files()->in(__DIR__ . '/../../templates')->name('*.twig')->contains('rel="expect"') as $template) {
            self::assertDoesNotMatchRegularExpression('/<link\b(?=[^>]*\brel="expect")[^>]*\bmedia\s*=/', $template->getContents(), $template->getRelativePathname());
        }
    }

    public function testTheAppsKeepTheirHeader(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => NativeChromeTest::android('button', 'auth-state')]);
        self::assertResponseIsSuccessful();

        self::assertDoesNotMatchRegularExpression('/desk-|fitDeskBar|has-(desk|tablet)-bar/', (string) $browser->getResponse()->getContent());
    }

    private function signedIn(string $player): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $player);

        return $browser;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /** @return list<string> the lines of a menu, without its head and its foot */
    private function lines(Crawler $page, string $menu): array
    {
        return $this->routes($page->filter('#desk-' . $menu . ' .desk-menu-lines a'));
    }

    /** @return list<string> */
    private function shield(Crawler $page): array
    {
        return $page->filter('#desk-shield a')->each(static fn (Crawler $link): string => (string) $link->attr('href'));
    }

    /** @return list<string> the same list in the header of before */
    private function sharedAdminList(Crawler $page): array
    {
        return $page->filterXPath('//div[contains(@class, "topbar-text")][a/i[contains(@class, "topbar-moderation")]]//ul//a')->each(static fn (Crawler $link): string => (string) $link->attr('href'));
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    /** @return list<string> */
    private function routes(Crawler $links): array
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $routes = [];

        foreach ($links as $link) {
            assert($link instanceof \DOMElement);
            $href = $link->getAttribute('href');

            // Another website, a place on this page, a file
            if (!str_starts_with($href, '/') || str_starts_with($href, '//')) {
                continue;
            }

            try {
                $match = $router->match((string) parse_url($href, PHP_URL_PATH));
            } catch (ResourceNotFoundException) {
                continue;
            }

            $route = $match['_canonical_route'] ?? $match['_route'] ?? '';
            assert(is_string($route));
            $routes[] = $route;
        }

        return $routes;
    }
}
