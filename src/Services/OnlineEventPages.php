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

    /**
     * The Results desk and the participants sheet stay light as well, for the check-in and the results of those events -
     * only that: they have the site's links already, so they are no part of includes(). Canonical names of everything a
     * browser can show at their addresses, an error of their forms too; what only their scripts read is not here.
     * The editor of a display and the form for a new one are here because their names do not begin as those of the other
     * displays' pages do: the editor's sheet has light colours only. A new page of the kind: OnlineEventPagesTest asks.
     * The desk and the sheet stand in PAGES_AS_BEFORE of assets/native_window_dim.js. All of it goes after 28 February 2027
     * (docs/TODO.md).
     */
    private const array STAYS_LIGHT = [
        'add_competition_display',
        'edit_competition_display',
        'results_desk',
        'results_desk_export',
        'results_desk_unofficial_add',
        'results_desk_unofficial_answer',
        'results_desk_unofficial_remove',
        'participants_sheet',
    ];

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
     * Whether the page never turns dark: the question of the look alone (PageAppearance, the apps' path configuration, the
     * floating message without its ×)
     *
     * @param string $route the canonical name, without the locale of a localized route
     */
    public function staysLight(string $route): bool
    {
        return $this->includes($route) || in_array($route, self::STAYS_LIGHT, true);
    }

    /**
     * @return list<string> canonical names, a localized route once
     */
    public function routes(): array
    {
        return array_values(array_filter($this->canonicalNames(), $this->includes(...)));
    }

    /**
     * @return list<string> canonical names, a localized route once - what NativePathConfiguration makes its patterns from
     */
    public function routesStayingLight(): array
    {
        return array_values(array_filter($this->canonicalNames(), $this->staysLight(...)));
    }

    /**
     * @return array<string>
     */
    private function canonicalNames(): array
    {
        $routes = [];

        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $canonicalName = $route->getDefault('_canonical_route');
            $routes[] = is_string($canonicalName) ? $canonicalName : $name;
        }

        return array_unique($routes);
    }
}
