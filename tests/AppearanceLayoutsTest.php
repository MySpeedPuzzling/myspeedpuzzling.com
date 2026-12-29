<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Services\OnlineEventPages;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeSnapshotCacheTest;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * A page that says nothing to the apps' shell is light and makes it forget the chosen look (docs/features/dark-mode.md
 * "What the apps are told"). So every layout an app can open tells it, or its address says `look: light`.
 */
final class AppearanceLayoutsTest extends KernelTestCase
{
    private const string ROOT = __DIR__ . '/..';

    private const string TOLD = "include('native/_appearance.html.twig')";

    /** Layout => its pages, whose addresses say it */
    private const array LIGHT_BY_ADDRESS = [
        'puzzled/story.html.twig' => ['puzzled_story', 'puzzled_public'],
        'collections/labels.html.twig' => ['collection_labels'],
        'league_manage/puzzle_plan_print.html.twig' => ['league_puzzle_plan_print'],
        'organizer_guide.html.twig' => ['organizer_guide'],
        'live_results/_layout.html.twig' => ['live_results', 'live_results_shell'],
    ];

    /** File in public/ => why it tells nothing */
    private const array FIXED_PAGES = [
        '404.html' => 'a fixed file the web server shows for a missing picture, script or style: no page of the apps links to one',
        'offline.html' => 'a fixed file of the service worker, which the apps do not run: they show an error screen of their own',
    ];

    public function testEveryLayoutTellsTheShellOrIsLightByItsAddress(): void
    {
        $light = [...NativePathConfiguration::LIGHT_LAYOUT_ROUTES, ...self::getContainer()->get(OnlineEventPages::class)->routesStayingLight()];
        $layouts = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/templates', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || !str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            if (preg_match('/<html[\s>]/', $source) !== 1) {
                continue;
            }

            $name = substr($file->getPathname(), strlen(self::ROOT . '/templates/'));
            $layouts[] = $name;

            if (isset(self::LIGHT_BY_ADDRESS[$name])) {
                self::assertSame([], array_diff(self::LIGHT_BY_ADDRESS[$name], $light), "{$name}: the address of each of its pages has to say look: light");

                continue;
            }

            self::assertTrue(
                str_contains($source, self::TOLD) || isset(NativeSnapshotCacheTest::NOT_VISITED_IN_THE_APPS[$name]),
                "{$name} is a layout the apps can open: it needs {{ " . self::TOLD . ' }}, an address with look: light (NativePathConfiguration::LIGHT_LAYOUT_ROUTES) or a reason in NativeSnapshotCacheTest::NOT_VISITED_IN_THE_APPS',
            );
        }

        self::assertContains('base.html.twig', $layouts);
        self::assertSame([], array_diff(array_keys(self::LIGHT_BY_ADDRESS), $layouts), 'listed, but no layout any more');
        self::assertSame(array_keys(self::FIXED_PAGES), array_map(basename(...), glob(self::ROOT . '/public/*.html') ?: []));
    }

    /**
     * Every page of the site, by its own address: light where it has to be and nowhere else. A rule by the beginning of an
     * address would keep every collection light because of its printed labels.
     */
    public function testOnlyThePagesThatNeverTurnAreLightByAddress(): void
    {
        $light = [...NativePathConfiguration::LIGHT_LAYOUT_ROUTES, ...self::getContainer()->get(OnlineEventPages::class)->routesStayingLight()];
        $patterns = [];

        foreach (self::getContainer()->get(NativePathConfiguration::class)->for(Platform::Ios)['rules'] as $rule) {
            if (($rule['properties']['look'] ?? null) === 'light') {
                $patterns = [...$patterns, ...$rule['patterns']];
            }
        }

        $pattern = '#' . str_replace('#', '\#', implode('|', $patterns)) . '#u';
        $wrong = [];
        $answers = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            if (str_starts_with($name, '_') || str_starts_with($route->getPath(), '/api/') || ($route->getMethods() !== [] && !in_array('GET', $route->getMethods(), true))) {
                continue;
            }

            $canonicalName = $route->getDefault('_canonical_route');
            $canonicalName = is_string($canonicalName) ? $canonicalName : $name;
            $isLight = preg_match($pattern, $this->address($route)) === 1;
            $answers[$canonicalName] = $isLight;

            if ($isLight !== in_array($canonicalName, $light, true)) {
                $wrong[] = $name . ' ' . $this->address($route);
            }
        }

        self::assertSame([], $wrong);
        self::assertTrue($answers['collection_labels']);
        self::assertFalse($answers['collection_detail']);
        self::assertTrue($answers['series_online_timing']);
        self::assertFalse($answers['competition_series_detail']);
        self::assertTrue($answers['results_desk']);
        self::assertTrue($answers['participants_sheet']);
        self::assertFalse($answers['competition_results_overview']);
    }

    private function address(Route $route): string
    {
        $locale = explode('|', $route->getRequirement('_locale') ?? 'en')[0];

        return (string) preg_replace('/\{[^}]+\}/', 'x', str_replace('{_locale}', $locale, $route->getPath())) . '?a=b';
    }
}
