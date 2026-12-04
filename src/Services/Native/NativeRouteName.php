<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;

/**
 * The route name of a page an app reported (the visit-error and JS error beacons): the name only - paths carry tokens
 * (displays, personal links, password resets), and a name is a bounded label to count by. `unknown` for anything that is
 * no page of ours. Matched as a GET, whatever request asks.
 */
final readonly class NativeRouteName
{
    public function __construct(
        private RouterInterface $router,
    ) {
    }

    public function of(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        if (!is_string($path) || $path === '') {
            return 'unknown';
        }

        $context = $this->router->getContext();
        $method = $context->getMethod();
        $context->setMethod('GET');

        try {
            $match = $this->router->match($path);
            $name = $match['_canonical_route'] ?? $match['_route'] ?? 'unknown';

            return is_string($name) ? $name : 'unknown';
        } catch (RoutingException) {
            return 'unknown';
        } finally {
            $context->setMethod($method);
        }
    }
}
