<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\Controller\Native\NativeShortcutController;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * The Hotwire Native path configuration the apps load from /native/path-configuration/{ios,android}_v1.json
 * (docs/features/mobile-apps/README.md, phase 1): per-URL behaviour, changed here without a store release - a running
 * app applies a new copy after its background download, tabs excepted.
 *
 * Patterns are regexes the apps match against the path plus query string (iOS by default; Android normalises the URL),
 * so each one is anchored and allows a query. They are built from the router, so a renamed or newly localized path
 * cannot drift away from its rule; the Japanese paths come both as text and percent-encoded. External hosts need no
 * rule: Hotwire Native opens every URL outside the app's domain in an in-app browser on its own.
 */
final readonly class NativePathConfiguration
{
    /**
     * Pages shown as a modal sheet: the sign-in and sign-up funnel (none has a locale in its path).
     */
    public const array MODAL_ROUTES = [
        'login',
        'register',
        'social_register_confirm',
        'social_register_sign_in',
        'sign_in_link_request',
        'sign_in_link_sent',
        'sign_in_code',
        'request_password_reset',
        'password_reset_sent',
        'password_reset',
        'set_password_after_sign_in_link',
    ];

    /**
     * Reading linked from the sign-up form (terms, privacy): a modal too, so from the sign-up modal it opens on the
     * modal's own stack and Back returns to the half-filled form - as a default-context page it closed the modal and
     * threw the form away.
     */
    public const array MODAL_READING_ROUTES = [
        'terms_of_service',
        'privacy_policy',
    ];

    /**
     * Every page shown as a modal (base.html.twig renders them without the web header in the apps).
     */
    public const array ALL_MODAL_ROUTES = [...self::MODAL_ROUTES, ...self::MODAL_READING_ROUTES];

    /**
     * Pages where pulling down would throw away what the player is typing or timing.
     */
    public const array NO_PULL_TO_REFRESH_ROUTES = [
        'puzzle_add',
        'stopwatch',
    ];

    /**
     * Pages that start their tab over (`replace_root`): where signing out lands.
     */
    public const array REPLACE_ROOT_ROUTES = [
        'native_signed_out',
    ];

    private const string ANDROID_DEFAULT_URI = 'hotwire://fragment/web';

    private const string ANDROID_MODAL_URI = 'hotwire://fragment/web/modal/sheet';

    public function __construct(
        private RouterInterface $router,
        private NativeAppLinks $appLinks,
    ) {
    }

    /**
     * @return array{settings: object, rules: list<array{patterns: list<string>, properties: array<string, bool|string>}>}
     */
    public function for(Platform $platform): array
    {
        $android = $platform === Platform::Android;

        $default = ['context' => 'default', 'pull_to_refresh_enabled' => true];
        $modal = ['context' => 'modal', 'pull_to_refresh_enabled' => false];

        if ($android) {
            $default['uri'] = self::ANDROID_DEFAULT_URI;
            $modal['uri'] = self::ANDROID_MODAL_URI;
        }

        return [
            'settings' => (object) [],
            'rules' => [
                ['patterns' => ['.*'], 'properties' => $default],
                ['patterns' => $this->patternsFor(self::NO_PULL_TO_REFRESH_ROUTES), 'properties' => ['pull_to_refresh_enabled' => false]],
                ['patterns' => $this->patternsFor(self::ALL_MODAL_ROUTES), 'properties' => $modal],
                ['patterns' => $this->patternsFor(self::REPLACE_ROOT_ROUTES), 'properties' => ['presentation' => 'replace_root']],
                ...$this->tabRules(),
            ],
        ];
    }

    /**
     * Property `tab`: which tab the shell opens an incoming link or a quick action in
     * (docs/features/mobile-apps/links-and-quick-actions.md). Read only by the shells' link routing - a visit inside a
     * tab ignores it. A URL without it opens in the tab in front.
     *
     * @return list<array{patterns: list<string>, properties: array<string, string>}>
     */
    private function tabRules(): array
    {
        $patternsByTab = [];

        foreach (NativeShortcutController::TABS as $shortcut => $tab) {
            $patternsByTab[$tab][] = '^/native/shortcut/' . $shortcut . '(?:\\?.*)?$';
        }

        foreach (array_unique(NativeAppLinks::ROUTES) as $tab) {
            $patternsByTab[$tab] = [...($patternsByTab[$tab] ?? []), ...$this->appLinks->patternsForTab($tab)];
        }

        $rules = [];

        foreach ($patternsByTab as $tab => $patterns) {
            $rules[] = ['patterns' => $patterns, 'properties' => ['tab' => $tab]];
        }

        return $rules;
    }

    /**
     * @param list<string> $routeNames canonical names - every locale of a localized route is included
     * @return list<string>
     */
    private function patternsFor(array $routeNames): array
    {
        $patterns = [];

        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $canonicalName = $route->getDefault('_canonical_route');

            if (!in_array(is_string($canonicalName) ? $canonicalName : $name, $routeNames, true)) {
                continue;
            }

            foreach ($this->pathVariants($route) as $path) {
                $patterns[] = $path;
            }
        }

        return array_values(array_unique($patterns));
    }

    /**
     * @return list<string>
     */
    private function pathVariants(Route $route): array
    {
        $compiled = $route->compile();
        $hasVariables = $compiled->getPathVariables() !== [];
        $prefix = rtrim($hasVariables ? $compiled->getStaticPrefix() : $route->getPath(), '/');

        if ($prefix === '') {
            $prefix = '/';
        }

        $variants = [$prefix];
        $encoded = implode('/', array_map(rawurlencode(...), explode('/', $prefix)));

        if ($encoded !== $prefix) {
            $variants[] = $encoded;
        }

        $tail = $hasVariables ? '(?:/[^?]*)?' : '/?';

        return array_map(
            static fn (string $path): string => '^' . self::escape($path) . $tail . '(?:\?.*)?$',
            $variants,
        );
    }

    private static function escape(string $path): string
    {
        return (string) preg_replace('/[.\\\\+*?\[\]^$(){}|]/', '\\\\$0', $path);
    }
}
