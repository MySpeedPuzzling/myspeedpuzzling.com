<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Symfony\Component\Routing\RouterInterface;

/**
 * The pages of online events, the displays, the projector stopwatch and results entry: they stay as they are until the
 * events of February 2027 are over (docs/TODO.md). The one place that knows them, by the names of their routes, so the web
 * page (`online_event_page()` in base.html.twig) and whoever must know it before a page is loaded (the apps' path
 * configuration, by routes()) can never disagree.
 */
final readonly class OnlineEventPages
{
    private const string ROUTE_NAMES = '/^(online_|compete_|live_|competition_display|round_stopwatch|series_online_timing|competition_join_invite)/';

    public function __construct(
        private RouterInterface $router,
    ) {
    }

    /**
     * @param string $route the canonical name, without the locale of a localized route
     */
    public function includes(string $route): bool
    {
        return preg_match(self::ROUTE_NAMES, $route) === 1;
    }

    /**
     * @return list<string> canonical names, a localized route once - what NativePathConfiguration makes its patterns from
     */
    public function routes(): array
    {
        $routes = [];

        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $canonicalName = $route->getDefault('_canonical_route');
            $routes[] = is_string($canonicalName) ? $canonicalName : $name;
        }

        return array_values(array_filter(array_unique($routes), $this->includes(...)));
    }
}
