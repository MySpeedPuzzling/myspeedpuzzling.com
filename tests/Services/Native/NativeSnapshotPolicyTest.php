<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Native;

use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Services\Native\NativeSnapshotPolicy;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Classes A and B of the apps' page cache (NativeSnapshotPolicy, docs/features/mobile-apps/native-chrome.md "Page cache")
 * are short lists of reading pages: nothing that must always be fresh can ever get into them - a form (the add-result
 * form above all), a clock, a live competition page, a sheet, a page that marks something read, a redirect of the apps.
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

        foreach (array_keys(NativeSnapshotPolicy::REFRESH_ROUTES) as $route) {
            self::assertContains($route, $routes, "{$route} is in NativeSnapshotPolicy::REFRESH_ROUTES but no route");
        }
    }

    public function testNothingThatMustBeFreshIsInClassB(): void
    {
        foreach ($this->alwaysFresh() + ['never kept' => array_keys(NativeSnapshotPolicy::NEVER_KEPT_ROUTES)] as $list => $routes) {
            foreach ($routes as $route) {
                if ($list === 'never' && !array_key_exists($route, NativeSnapshotPolicy::NEVER_KEPT_ROUTES)) {
                    // Never A, but B on purpose (Home, Recent activity)
                    continue;
                }
                self::assertArrayNotHasKey($route, NativeSnapshotPolicy::REFRESH_ROUTES, "{$route} ({$list}) must always be fresh");
                self::assertFalse(NativeSnapshotPolicy::refreshes($route), $route);
            }
        }

        // The pages Jan named (2026-12-05): notifications, messages, the chat, the add form, the stopwatch, live pages. The
        // Messages list is B since 2026-12-06 (docs/TODO.md, proposal section 6): the tapped conversation reads at once and
        // the list is refreshed in place - the chat itself stays C
        self::assertTrue(NativeSnapshotPolicy::refreshes('conversations_list'));
        foreach (['notifications', 'notifications_followed_times', 'notifications_dropdown', 'conversation_detail', 'conversations_list_tab', 'puzzle_add', 'edit_time', 'stopwatch', 'round_stopwatch', 'compete_page', 'competitor_page', 'live_results', 'online_studio', 'online_live', 'public_standing_table', 'membership', 'native_tab'] as $route) {
            self::assertFalse(NativeSnapshotPolicy::refreshes($route), $route);
        }
    }

    public function testNoRouteIsInTwoClasses(): void
    {
        foreach (array_keys(NativeSnapshotPolicy::REFRESH_ROUTES) as $route) {
            self::assertArrayNotHasKey($route, NativeSnapshotPolicy::INSTANT_ROUTES, "{$route} is in A and B");
            self::assertArrayNotHasKey($route, NativeSnapshotPolicy::NEVER_KEPT_ROUTES, "{$route} is in B and never kept");
            self::assertTrue(NativeSnapshotPolicy::refreshes($route), $route);
            self::assertFalse(NativeSnapshotPolicy::isInstant($route), $route);
        }
    }

    /**
     * The C pages refreshed in place when shown again (Jan's F17): never kept for Back, never a page that must not be
     * fetched again behind the player's back (a form, a clock, a page that marks something read)
     */
    public function testRevisitRoutesAreReadingPagesKeptForNoBack(): void
    {
        $routes = $this->routeNames();

        foreach (NativeSnapshotPolicy::REVISIT_ROUTES as $route => $reason) {
            self::assertContains($route, $routes, "{$route} is in NativeSnapshotPolicy::REVISIT_ROUTES but no route");
            self::assertNotSame('', trim($reason), $route);
            self::assertTrue(NativeSnapshotPolicy::refreshesWhenShownAgain($route), $route);
            self::assertFalse(NativeSnapshotPolicy::isInstant($route), "{$route}: a revisit page is never kept for Back");
            self::assertFalse(NativeSnapshotPolicy::refreshes($route), "{$route}: a revisit page is never kept for Back");

            foreach ($this->alwaysFresh() as $list => $fresh) {
                self::assertNotContains($route, $fresh, "{$route} ({$list}) must never be fetched again in the background");
            }
        }

        self::assertTrue(NativeSnapshotPolicy::refreshesWhenShownAgain('native_you'), 'the Me tab\'s root (F17)');
        self::assertFalse(NativeSnapshotPolicy::refreshesWhenShownAgain('puzzle_add'));
    }

    /**
     * The Times boards are B - the overview and every full board (its revealed rows are held over the refresh:
     * NativePageRefreshScriptTest::testAFullBoardHoldsItsRevealedRowsOverTheRefresh); the rows its reveals fetch
     * (`ladder_rows`, a Turbo Stream) are no page
     */
    public function testTheTimesBoardsAreClassB(): void
    {
        $boards = 0;

        foreach ($this->routeNames() as $route) {
            if ($route === 'records' || preg_match('/^ladder_(solo|pairs|groups)_\d+_pieces(_country)?$/', $route) === 1) {
                self::assertTrue(NativeSnapshotPolicy::refreshes($route), "{$route}: a Records board is refreshed in place");
                $boards++;
            } elseif (str_starts_with($route, 'ladder_')) {
                self::assertFalse(NativeSnapshotPolicy::refreshes($route), $route);
                self::assertFalse(NativeSnapshotPolicy::isInstant($route), $route);
            }
        }

        self::assertSame(17, $boards, 'Records and its 16 preset boards');
        self::assertFalse(NativeSnapshotPolicy::refreshes('ladder_rows'), 'the rows of a reveal - a Turbo Stream, no page');
        self::assertFalse(NativeSnapshotPolicy::refreshes('puzzle_times_rows'), 'the same on the puzzle page');
    }

    public function testEveryRefreshRouteHasAReason(): void
    {
        foreach (NativeSnapshotPolicy::REFRESH_ROUTES as $route => $reason) {
            self::assertNotSame('', trim($reason), $route);
        }
    }

    public function testNothingThatMustBeFreshIsInClassA(): void
    {
        foreach ($this->alwaysFresh() as $list => $routes) {
            foreach ($routes as $route) {
                self::assertArrayNotHasKey($route, NativeSnapshotPolicy::INSTANT_ROUTES, "{$route} ({$list}) must always be fresh");
                self::assertFalse(NativeSnapshotPolicy::isInstant($route), $route);
            }
        }

        // The pages Jan named (2026-12-05): notifications, the chat, the add form, the stopwatch, live pages
        foreach (['notifications', 'notifications_followed_times', 'notifications_dropdown', 'conversation_detail', 'puzzle_add', 'edit_time', 'stopwatch', 'round_stopwatch', 'compete_page', 'competitor_page', 'live_results', 'online_studio', 'online_live', 'public_standing_table', 'hub', 'recent_activity'] as $route) {
            self::assertFalse(NativeSnapshotPolicy::isInstant($route), $route);
        }
    }

    /**
     * Every route that must always be fetched fresh, per list
     *
     * @return array<string, list<string>>
     */
    private function alwaysFresh(): array
    {
        return [
            'never' => array_keys(NativeSnapshotPolicy::NEVER_INSTANT_ROUTES),
            'time forms' => NativePathConfiguration::TIME_FORM_ROUTES,
            'add form' => NativePathConfiguration::ADD_FORM_ROUTES,
            'form results' => NativePathConfiguration::FORM_RESULT_ROUTES,
            'no pull to refresh' => NativePathConfiguration::NO_PULL_TO_REFRESH_ROUTES,
            'no pull to refresh (forms, clocks, chat, live)' => NativePathConfiguration::NO_PULL_TO_REFRESH_EXACT_ROUTES,
            'modal sheets' => NativePathConfiguration::ALL_MODAL_ROUTES,
            'the whole screen on Android' => NativePathConfiguration::ANDROID_FULL_SCREEN_ROUTES,
            'replace root' => NativePathConfiguration::REPLACE_ROOT_ROUTES,
            'external' => NativePathConfiguration::EXTERNAL_ROUTES,
            'downloads' => NativePathConfiguration::DOWNLOAD_ROUTES,
            'browser hand-off' => NativePathConfiguration::BROWSER_HANDOFF_ROUTES,
        ];
    }

    public function testEveryInstantRouteHasAReason(): void
    {
        foreach (NativeSnapshotPolicy::INSTANT_ROUTES as $route => $reason) {
            self::assertNotSame('', trim($reason), $route);
        }
    }

    /**
     * Re-audited with galleries G1 (docs/features/galleries.md §6.7): the own `player_photos` gained "Share my photos",
     * a plain link to `photo_wall` - still no form, no Live Component, so it stays class B. The sharing pages themselves
     * are never kept.
     */
    public function testPlayerPhotosStaysClassBWithOnlyALinkToSharing(): void
    {
        self::assertTrue(NativeSnapshotPolicy::refreshes('player_photos'));

        $grid = (string) file_get_contents(__DIR__ . '/../../../templates/result_photos/grid.html.twig');
        self::assertStringNotContainsString('<form', $grid);
        self::assertStringNotContainsString('live_component', $grid);
        self::assertStringContainsString("path('photo_wall')", $grid);
        // Re-audited with galleries G2: "Select" (photos_select) is one more plain link
        self::assertStringContainsString("path('photos_select')", $grid);

        foreach (['my_galleries', 'photo_wall', 'my_gallery', 'gallery_pick', 'photos_select'] as $route) {
            self::assertArrayHasKey($route, NativeSnapshotPolicy::NEVER_KEPT_ROUTES);
            self::assertFalse(NativeSnapshotPolicy::refreshes($route), $route);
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
