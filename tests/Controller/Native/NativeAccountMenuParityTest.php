<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * The apps' menu sheet (☰ of the top bar, native/more.html.twig) starts with "Your account": the same items as the web
 * header's avatar dropdown, rendered from the same partial (_account_menu_items.html.twig) - Jan 2026-12-02. This
 * fails when the two drift apart.
 */
final class NativeAccountMenuParityTest extends WebTestCase
{
    /** Route => why the web dropdown has it and the app's account section does not */
    private const array WEB_ONLY = [
        'my_profile' => 'the Profile tab (is_web())',
        'affiliate_dashboard' => 'the referral program - a purchase path (D5, is_web())',
        'logout' => 'the menu sheet ends with its own Sign out button',
    ];

    /** Route => why the app's account section has it and the web dropdown does not */
    private const array APP_ONLY = [
        'membership' => 'the membership status page for a member (the web links it from its own menus)',
        'edit_profile' => 'Delete account - one tap away in the apps (Apple 5.1.1), the Edit profile item stays shared',
    ];

    public function testTheAppsAccountSectionHasTheWebDropdownsItems(): void
    {
        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN] as $player) {
            self::ensureKernelShutdown();
            $browser = self::createClient();
            TestingLogin::asPlayer($browser, $player);

            $web = $browser->request('GET', '/en/faq');
            self::assertResponseIsSuccessful();
            $webItems = $this->routes($web->filter('.navbar-avatar-toggle + .dropdown-menu a.dropdown-item'), self::WEB_ONLY);

            $app = $browser->request('GET', '/native/en/menu', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
            self::assertResponseIsSuccessful();
            $appItems = $this->routes($app->filter('[data-testid="native-more-account"] a'), self::APP_ONLY, dropFirst: 'edit_profile');

            self::assertNotEmpty($webItems);
            self::assertSame($webItems, $appItems, 'The app\'s account section and the web\'s avatar dropdown differ - both render _account_menu_items.html.twig');
        }
    }

    /**
     * @param array<string, string> $skip
     * @return list<string>
     */
    private function routes(Crawler $links, array $skip, null|string $dropFirst = null): array
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $routes = [];

        foreach ($links as $link) {
            assert($link instanceof \DOMElement);
            $href = $link->getAttribute('href');
            $match = $router->match((string) parse_url($href, PHP_URL_PATH));
            $route = $match['_canonical_route'] ?? $match['_route'] ?? '';
            assert(is_string($route));

            // Delete account (edit_profile#danger-zone) is app-only; the plain Edit profile item is shared
            if ($dropFirst !== null && $route === $dropFirst && str_contains($href, '#')) {
                continue;
            }

            if (array_key_exists($route, $skip) && !($route === 'edit_profile' && !str_contains($href, '#'))) {
                continue;
            }

            $routes[] = $route;
        }

        return $routes;
    }
}
