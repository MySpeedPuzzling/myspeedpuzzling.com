<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sandbox;

use Symfony\Component\HttpFoundation\Request;

/**
 * The sandbox's front door (docs/features/sandbox/README.md "Search engines"): a person sees once what the sandbox is
 * and presses "Enter", which remembers itself in a cookie. Until then every page answers the welcome page with 401 +
 * noindex - crawlers never press a button, so none of them ever gets a real page.
 *
 * What machines call stays open (the same list as the edge router on lily.srv): the API, the OAuth2 token endpoint,
 * the internal API, health and telemetry, robots.txt.
 */
final class SandboxGate
{
    public const string COOKIE = 'msp_sandbox_entered';

    public const int COOKIE_DAYS = 365;

    public const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    private const array OPEN_PATH_PREFIXES = [
        '/api/',
        '/internal-api/',
        '/-/',
        // The embeddable standing (real events L3): framed by another site, where the gate's cookie is a third-party one
        '/embed/',
    ];

    // The analytics studio's JSON answers (analytics-studio.md) - fetched without cookies (the stateless firewall's
    // shape, config/packages/security.php), so the gate's cookie never comes along: closed, the studio page stayed on
    // "Loading…". Data only - the pages (/{locale}/events/…/analytics-studio/…, the Czech /analytics-studio/{roundId}
    // redirect) stay behind the gate
    private const string OPEN_JSON_PATTERN = '#^/analytics-studio/[0-9a-fA-F-]{36}/(state|analytics|predictions|round-predictions|entrant/[0-9a-fA-F-]{36})$#';

    // The displays (timer screens, OBS overlays - displays.md): the page runs in OBS or on a hall screen's browser, where
    // nobody clicks "Enter", and its JSON (`/state`, `/design`) is fetched without cookies - closed, the screen froze on
    // its first picture (SPWS demo rehearsal, spws-demo-ux-leftovers.md). Never indexed (noindex, no-referrer), a secret
    // token in the path
    private const string OPEN_DISPLAY_PATTERN = '#^/display/[A-Za-z0-9_-]{16,64}(/state|/design)?$#';

    // The number a display asks for in an online round's extra time (online-competitions/extra-time.md "As built: the
    // displays"), fetched without cookies like its state - closed, the line never said "N still going". A number only,
    // public like the stopwatch screen
    private const string OPEN_STILL_GOING_PATTERN = '#^/round-stopwatch-still-going/[0-9a-fA-F-]{36}$#';

    private const array OPEN_PATHS = [
        '/oauth2/token',
        '/robots.txt',
        '/sandbox/enter',
        // The apps' association files (docs/features/mobile-apps/links-and-quick-actions.md): fetched by Apple's CDN and
        // Google's verifier without any cookie - closed, a sandbox build had no links and no https sign-in callback
        '/.well-known/apple-app-site-association',
        '/.well-known/assetlinks.json',
        // The stores' in-app billing notifications (docs/features/mobile-apps/billing-runbook.md): POSTs from Apple and
        // Google, never a person - closed, the sandbox host never heard of a sandbox purchase's renewal or refund. They
        // authenticate themselves (Apple's signed JWS, Google's OIDC token)
        '/webhooks/app-store',
        '/webhooks/google-play',
    ];

    public static function hasEntered(Request $request): bool
    {
        return $request->cookies->get(self::COOKIE) === '1';
    }

    public static function isOpenPath(string $path): bool
    {
        if (in_array($path, self::OPEN_PATHS, true)) {
            return true;
        }

        if (preg_match(self::OPEN_JSON_PATTERN, $path) === 1 || preg_match(self::OPEN_DISPLAY_PATTERN, $path) === 1 || preg_match(self::OPEN_STILL_GOING_PATTERN, $path) === 1) {
            return true;
        }

        foreach (self::OPEN_PATH_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The language of the page asked for (its URL prefix; Czech pages have none), else the browser's
     */
    public static function locale(Request $request): string
    {
        $segment = explode('/', ltrim($request->getPathInfo(), '/'))[0];

        if (in_array($segment, self::LOCALES, true)) {
            return $segment;
        }

        return $request->getPreferredLanguage(self::LOCALES) ?? 'en';
    }
}
