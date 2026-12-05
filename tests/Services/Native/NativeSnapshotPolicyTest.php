<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Native;

use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Services\Native\NativeSnapshotPolicy;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Class A of the apps' page cache (NativeSnapshotPolicy, docs/features/mobile-apps/native-chrome.md "Page cache") is a
 * short list of reading pages: nothing that must always be fresh can ever get into it - a form (the add-result form
 * above all), a clock, a live competition page, a sheet, a page that marks something read, a redirect of the apps.
 */
final class NativeSnapshotPolicyTest extends KernelTestCase
{
    public function testEveryInstantRouteIsAPageTheRouterKnows(): void
    {
        $routes = $this->routeNames();

        foreach (array_keys(NativeSnapshotPolicy::INSTANT_ROUTES) as $route) {
            self::assertContains($route, $routes, "{$route} is in NativeSnapshotPolicy::INSTANT_ROUTES but no route");
        }

        foreach (array_keys(NativeSnapshotPolicy::NEVER_INSTANT_ROUTES) as $route) {
            self::assertContains($route, $routes, "{$route} is in NativeSnapshotPolicy::NEVER_INSTANT_ROUTES but no route");
        }
    }

    public function testNothingThatMustBeFreshIsInClassA(): void
    {
        $alwaysFresh = [
            'never' => array_keys(NativeSnapshotPolicy::NEVER_INSTANT_ROUTES),
            'time forms' => NativePathConfiguration::TIME_FORM_ROUTES,
            'add form' => NativePathConfiguration::ADD_FORM_ROUTES,
            'form results' => NativePathConfiguration::FORM_RESULT_ROUTES,
            'no pull to refresh' => NativePathConfiguration::NO_PULL_TO_REFRESH_ROUTES,
            'no pull to refresh (forms, clocks, chat, live)' => NativePathConfiguration::NO_PULL_TO_REFRESH_EXACT_ROUTES,
            'modal sheets' => NativePathConfiguration::ALL_MODAL_ROUTES,
            'replace root' => NativePathConfiguration::REPLACE_ROOT_ROUTES,
            'external' => NativePathConfiguration::EXTERNAL_ROUTES,
            'downloads' => NativePathConfiguration::DOWNLOAD_ROUTES,
            'browser hand-off' => NativePathConfiguration::BROWSER_HANDOFF_ROUTES,
        ];

        foreach ($alwaysFresh as $list => $routes) {
            foreach ($routes as $route) {
                self::assertArrayNotHasKey($route, NativeSnapshotPolicy::INSTANT_ROUTES, "{$route} ({$list}) must always be fresh");
                self::assertFalse(NativeSnapshotPolicy::isInstant($route), $route);
            }
        }

        // The pages Jan named (2026-12-05): notifications, the chat, the add form, the stopwatch, live pages
        foreach (['notifications', 'notifications_dropdown', 'conversation_detail', 'puzzle_add', 'edit_time', 'stopwatch', 'round_stopwatch', 'compete_page', 'competitor_page', 'live_results', 'online_studio', 'online_live', 'public_standing_table', 'hub', 'recent_activity'] as $route) {
            self::assertFalse(NativeSnapshotPolicy::isInstant($route), $route);
        }
    }

    public function testEveryInstantRouteHasAReason(): void
    {
        foreach (NativeSnapshotPolicy::INSTANT_ROUTES as $route => $reason) {
            self::assertNotSame('', trim($reason), $route);
        }
    }

    /**
     * @return list<string>
     */
    private function routeNames(): array
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $names = [];

        foreach (array_keys($router->getRouteCollection()->all()) as $name) {
            // Localized routes are registered once per locale (`faq.en`); the canonical name is before the dot
            $names[] = explode('.', $name)[0];
        }

        return array_values(array_unique($names));
    }
}
