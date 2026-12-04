<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use SpeedPuzzling\Web\Value\NativeBrowserTarget;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;

/**
 * What the apps may open in the system browser through the hand-off (docs/features/mobile-apps/native-chrome.md WP13):
 * only a URL on this site whose route opens outside the app (NativePathConfiguration::EXTERNAL_ROUTES /
 * DOWNLOAD_ROUTES / DOWNLOAD_QUERIES), and whether that URL needs the player's session there (a one-time ticket) or
 * is a public page the browser opens as it is - then its address stays usable (reload, copy, share).
 */
final readonly class NativeBrowserTargets
{
    /**
     * Listed routes that need no session: the browser opens their own URL, never a ticket.
     */
    public const array SESSIONLESS_ROUTES = [
        'competition_display',
        'standing_embed',
        'league_embed',
        'asset_recovery',
        'result_image',
        'xp_share_card',
        'puzzle_qr_code_image',
        'ravensburger_puzzle_month_qr_code_image',
    ];

    public function __construct(
        private RouterInterface $router,
    ) {
    }

    /**
     * The path + query of `$url` when it is on this site and its route opens outside the app, else null.
     */
    public function target(string $url, string $host): null|NativeBrowserTarget
    {
        $parts = parse_url($url);

        if ($parts === false || (isset($parts['host']) && $parts['host'] !== $host)) {
            return null;
        }

        $path = $parts['path'] ?? '';

        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        // Matched as the browser will ask for it - a GET (the ticket request is a POST). The matcher decodes the path
        // itself, as the browser's request will be decoded once
        $context = $this->router->getContext();
        $method = $context->getMethod();
        $context->setMethod('GET');

        try {
            $match = $this->router->match($path);
        } catch (RoutingException) {
            return null;
        } finally {
            $context->setMethod($method);
        }

        $route = $match['_canonical_route'] ?? $match['_route'] ?? null;

        if (!is_string($route)) {
            return null;
        }

        $query = $parts['query'] ?? '';
        $downloadQuery = NativePathConfiguration::DOWNLOAD_QUERIES[$route] ?? null;

        $opensExternally = in_array($route, [...NativePathConfiguration::EXTERNAL_ROUTES, ...NativePathConfiguration::DOWNLOAD_ROUTES], true)
            || ($downloadQuery !== null && in_array($downloadQuery, explode('&', $query), true));

        if (!$opensExternally) {
            return null;
        }

        return new NativeBrowserTarget(
            pathAndQuery: $path . ($query !== '' ? '?' . $query : ''),
            needsSession: !in_array($route, self::SESSIONLESS_ROUTES, true),
        );
    }
}
