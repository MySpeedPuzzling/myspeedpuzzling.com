<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use Symfony\Component\Routing\RouterInterface;

/**
 * Which links on this site open the apps instead of the browser (universal links on iOS, App Links on Android -
 * docs/features/mobile-apps/links-and-quick-actions.md). A short allow-list on purpose: Android compiles its match list
 * into the binary (`android/app/src/main/AndroidManifest.xml`, pinned to this list by NativeAppLinksTest), and every
 * page that sells membership (`#[NotInNativeApp]`), a voucher link or the membership page must stay in the browser -
 * NativeAppLinksTest walks the whole router and fails when such a route, or any route not listed here, would match.
 *
 * Each link is the exact shape of one route - an id path segment is a 36-character UUID, nothing below it - so a new
 * route under the same prefix (a PNG, a Turbo-less page) never opens the app by accident.
 *
 * The value is the tab the shell opens the link in (path configuration property `tab`, NativePathConfiguration).
 */
final readonly class NativeAppLinks
{
    /**
     * Route => the app tab it opens in. Changing this list needs a new binary for Android (the manifest) - keep it short.
     */
    public const array ROUTES = [
        'puzzle_detail' => 'puzzles',
        'puzzle_result_detail' => 'puzzles',
        'player_profile' => 'community',
        // The e-mailed sign-in link: opened in the app it signs the app in (the GET only renders a self-submitting form)
        'sign_in_link_check' => 'profile',
    ];

    /** Every path parameter of a linked route is an id - a UUID in the URL. */
    private const string ID = '{id}';

    private const string ID_GLOB = '????????-????-????-????-????????????';

    private const string ID_ANDROID = '........-....-....-....-............';

    private const string ID_REGEX = '[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}';

    public function __construct(
        private RouterInterface $router,
    ) {
    }

    /**
     * Path templates of every linked route in every locale, an id written as `{id}` (e.g. `/en/puzzle/{id}`).
     *
     * @return array<string, string> path template => route (canonical name)
     */
    public function pathTemplates(): array
    {
        $templates = [];

        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $canonical = $route->getDefault('_canonical_route');
            $canonical = is_string($canonical) ? $canonical : $name;

            if (!array_key_exists($canonical, self::ROUTES)) {
                continue;
            }

            $templates[(string) preg_replace('/\{[^}]+\}/', self::ID, $route->getPath())] = $canonical;
        }

        ksort($templates);

        return $templates;
    }

    /**
     * `applinks` components of the apple-app-site-association file. Each path both as text and percent-encoded (the
     * Japanese ones differ): which form iOS compares is not documented clearly enough to bet a link on it.
     *
     * @return list<array{'/': string, comment: string}>
     */
    public function appleComponents(): array
    {
        $components = [];

        foreach ($this->pathTemplates() as $template => $route) {
            foreach (self::variants($template) as $path) {
                $components[] = ['/' => str_replace(self::ID, self::ID_GLOB, $path), 'comment' => $route];
            }
        }

        return $components;
    }

    /**
     * `android:pathPattern` values of the App Links intent filter (Android matches the decoded path, so text only).
     *
     * @return list<string>
     */
    public function androidPathPatterns(): array
    {
        return array_map(
            static fn (string $template): string => str_replace(self::ID, self::ID_ANDROID, $template),
            array_keys($this->pathTemplates()),
        );
    }

    /**
     * Path configuration regexes (anchored, query allowed) of the links that open in the given tab.
     *
     * @return list<string>
     */
    public function patternsForTab(string $tab): array
    {
        $patterns = [];

        foreach ($this->pathTemplates() as $template => $route) {
            if (self::ROUTES[$route] !== $tab) {
                continue;
            }

            foreach (self::variants($template) as $path) {
                $escaped = (string) preg_replace('/[.\\\\+*?\[\]^$(){}|]/', '\\\\$0', $path);
                $patterns[] = '^' . str_replace(preg_quote(self::ID, '/'), self::ID_REGEX, $escaped) . '(?:\?.*)?$';
            }
        }

        return array_values(array_unique($patterns));
    }

    /**
     * @return list<string>
     */
    private static function variants(string $template): array
    {
        $encoded = implode('/', array_map(
            static fn (string $segment): string => $segment === self::ID ? $segment : rawurlencode($segment),
            explode('/', $template),
        ));

        return $encoded === $template ? [$template] : [$template, $encoded];
    }
}
