<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use SpeedPuzzling\Web\Services\OnlineEventPages;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

final class OnlineEventPagesTest extends KernelTestCase
{
    /** What base.html.twig asked by itself before the class: written out again on purpose, never read from the class */
    private const string AS_IN_THE_TEMPLATE_BEFORE = '/^(online_|compete_|live_|competition_display|round_stopwatch|series_online_timing|competition_join_invite)/';

    /** Pages with a <body> of their own, which carries the class without asking */
    private const array PAGES_WITH_THEIR_OWN_BODY = ['live_results', 'live_results_shell', 'online_broadcast_seat', 'online_broadcast_host_seat'];

    public function testEveryRouteGetsTheAnswerItHadInTheTemplate(): void
    {
        $pages = self::getContainer()->get(OnlineEventPages::class);
        $different = [];
        $before = [];

        foreach ($this->routeNames() as $name => $canonicalName) {
            // The template asks for the canonical name; the full one of a localized route must not tell anything else
            foreach ([$canonicalName, $name] as $asked) {
                if ($pages->includes($asked) !== (preg_match(self::AS_IN_THE_TEMPLATE_BEFORE, $asked) === 1)) {
                    $different[] = $asked;
                }
            }

            if (preg_match(self::AS_IN_THE_TEMPLATE_BEFORE, $canonicalName) === 1) {
                $before[] = $canonicalName;
            }
        }

        self::assertSame([], $different);

        $before = array_values(array_unique($before));
        self::assertGreaterThan(100, count($before));
        self::assertSame($before, $pages->routes());
    }

    public function testThePagesWithTheirOwnBodyAreAmongThem(): void
    {
        $routes = self::getContainer()->get(OnlineEventPages::class)->routes();

        self::assertSame([], array_diff(self::PAGES_WITH_THEIR_OWN_BODY, $routes));
    }

    /**
     * The Results desk and the participants sheet stay light, but are no pages "as before": they keep the site's links
     */
    public function testTheDeskAndTheSheetOnlyStayLight(): void
    {
        $pages = self::getContainer()->get(OnlineEventPages::class);
        $lightOnly = array_values(array_diff($pages->routesStayingLight(), $pages->routes()));
        $theirs = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            $canonicalName = $this->routeNames()[$name];

            // What the sheet's script reads and writes is never a page
            if (preg_match('/^(results_desk|participants_sheet)/', $canonicalName) === 1 && !str_contains($route->getPath(), '/participants-sheet-api/')) {
                $theirs[] = $canonicalName;
            }
        }

        self::assertContains('results_desk', $theirs);
        self::assertContains('participants_sheet', $theirs);
        self::assertEqualsCanonicalizing(array_values(array_unique($theirs)), $lightOnly);
        self::assertSame([], array_diff($pages->routes(), $pages->routesStayingLight()));
    }

    /**
     * @return array<string, string> name => canonical name
     */
    private function routeNames(): array
    {
        $names = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            $canonicalName = $route->getDefault('_canonical_route');
            $names[$name] = is_string($canonicalName) ? $canonicalName : $name;
        }

        return $names;
    }
}
