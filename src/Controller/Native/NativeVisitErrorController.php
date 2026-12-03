<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;

/**
 * The apps' visit-error beacon (docs/features/mobile-apps/native-chrome.md, V1-PLAN WP12 - no crash-reporting SDK in
 * v1): when the shell shows its error screen for a page that did not load, it posts the URL, the kind of failure and
 * the HTTP status here, with the app's user agent (platform and version). One info line on the `native_app` channel
 * (its own prod handler: counted in Loki, never a Sentry issue - a server error behind it is already one, and a
 * phone's bad network is nobody's task). Offline failures are not sent. Apps only, size-capped, rate-limited per IP.
 */
final class NativeVisitErrorController extends AbstractController
{
    private const int MAX_PAYLOAD_BYTES = 2048;

    private const array KINDS = ['offline', 'timeout', 'not_found', 'forbidden', 'server', 'generic'];

    public function __construct(
        #[Autowire(service: 'monolog.logger.native_app')]
        readonly private LoggerInterface $logger,
        readonly private RateLimiterFactoryInterface $nativeVisitErrorIpLimiter,
        readonly private RouterInterface $router,
    ) {
    }

    #[Route(
        path: '/native/visit-error',
        name: 'native_visit_error',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $userAgent = (string) $request->headers->get('User-Agent', '');
        $platform = PlatformDetector::fromUserAgent($userAgent);

        if ($platform->isNativeApp() === false) {
            throw $this->createNotFoundException();
        }

        if ($this->nativeVisitErrorIpLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted() === false) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        $payload = json_decode(substr($request->getContent(), 0, self::MAX_PAYLOAD_BYTES), associative: true);

        if (is_array($payload) && is_string($payload['url'] ?? null) && in_array($payload['kind'] ?? null, self::KINDS, true)) {
            // The route's name only: paths carry tokens (displays, personal links, password resets), and a name is a
            // bounded label to count by
            $this->logger->info('A page did not load in the app', [
                'route' => $this->routeName($payload['url']),
                'kind' => $payload['kind'],
                'status' => is_int($payload['status'] ?? null) ? $payload['status'] : null,
                'platform' => $platform->value,
                'app_version' => PlatformDetector::appVersion($userAgent),
                'app_build' => PlatformDetector::appBuild($userAgent),
            ]);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    private function routeName(string $url): string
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
