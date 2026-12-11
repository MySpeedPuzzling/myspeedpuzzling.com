<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\PlatformDetector;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;

/**
 * "More" in the apps (docs/features/mobile-apps/native-chrome.md, V1-PLAN WP11, E-native-feel §9): everything the web
 * header's menus, the moderators' top bar and the footer hold, as one settings-style page - reached from the Profile
 * tab's native bar button, and (since the top bar of Jan 2026-12-02) the menu sheet of its ☰ at /menu. Account deletion, the privacy policy and the terms are one tap away (Apple 5.1.1).
 * A web page, so it changes without a release. Not for search engines.
 */
final class NativeMoreController extends AbstractController
{
    public function __construct(
        private readonly RouterInterface $router,
    ) {
    }

    #[Route(
        path: '/native/{_locale}/more',
        name: 'native_more',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['GET'],
    )]
    // The same page as the menu sheet of the top bar's ☰ (shells advertising `top-bar`): its own URL, so only that
    // one is a modal in the path configuration (NativePathConfiguration::MENU_SHEET_ROUTES) - older builds open
    // /more pushed as before
    #[Route(
        path: '/native/{_locale}/menu',
        name: 'native_menu',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $response = $this->render('native/more.html.twig', [
            // "1.0.0 (1116)" - the build number lets testers tell builds of one version apart
            'app_version' => PlatformDetector::appVersionWithBuild((string) $request->headers->get('User-Agent', '')),
            'menu_current_path' => $this->pageUnderTheMenu($request),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /**
     * The page the menu was opened from, in the menu's language - Android's drawer marks its tile (native-chrome.md
     * "Navigation drawer"). Turbo's visit sends it as the Referer; a language switch inside the drawer (a replace visit
     * whose Referer is the menu itself) carries it on as `?under=`. Only a path of this site; null without one.
     */
    public function pageUnderTheMenu(Request $request): null|string
    {
        $path = self::sitePath($request->query->get('under'));

        if ($path === null) {
            $referer = $request->headers->get('Referer');
            $parts = $referer === null || $referer === '' ? false : parse_url($referer);

            if ($parts === false || ($parts['host'] ?? null) !== $request->getHost()) {
                return null;
            }

            $path = self::sitePath($parts['path'] ?? null);
        }

        return $path === null ? null : $this->inLocale($path, $request->getLocale());
    }

    private static function sitePath(mixed $path): null|string
    {
        return is_string($path) && !str_starts_with($path, '//') && preg_match('~^/[A-Za-z0-9/_\-.%]*$~', $path) === 1
            ? $path
            : null;
    }

    /**
     * The same page in the given language ("/en/events" → "/akce" for cs), so its tile matches the menu's links. A path
     * the router does not know, or a page of the menu itself, marks nothing.
     */
    private function inLocale(string $path, string $locale): null|string
    {
        try {
            $match = $this->router->match(rawurldecode($path));
        } catch (RoutingException) {
            return null;
        }

        $route = $match['_canonical_route'] ?? $match['_route'] ?? null;

        if (!is_string($route) || in_array($route, ['native_menu', 'native_more'], true)) {
            return null;
        }

        if (!isset($match['_locale']) || $match['_locale'] === $locale) {
            return $path;
        }

        $parameters = array_filter($match, static fn (mixed $value, int|string $key): bool => !str_starts_with((string) $key, '_'), ARRAY_FILTER_USE_BOTH);

        try {
            $url = $this->router->generate($route, [...$parameters, '_locale' => $locale]);
        } catch (RoutingException) {
            return null;
        }

        $localized = parse_url($url, PHP_URL_PATH);

        return is_string($localized) ? $localized : null;
    }
}
