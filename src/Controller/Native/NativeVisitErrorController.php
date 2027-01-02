<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\Native\NativeRouteName;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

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

    // no_answer, slow_server: the page itself gave up on a visit (assets/native_visit_limit.js) - nothing answered, or the
    // server answered a tiny question and not the page; the rest = the shells' error screens
    // ended: iOS ended the page's process twice in a row (iOS 1.2.0, EndedPageLoop)
    private const array KINDS = ['offline', 'timeout', 'not_found', 'forbidden', 'server', 'generic', 'ended', 'no_answer', 'slow_server'];

    public function __construct(
        #[Autowire(service: 'monolog.logger.native_app')]
        readonly private LoggerInterface $logger,
        readonly private RateLimiterFactoryInterface $nativeVisitErrorIpLimiter,
        readonly private NativeRouteName $routeName,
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
                'route' => $this->routeName->of($payload['url']),
                'kind' => $payload['kind'],
                'status' => is_int($payload['status'] ?? null) ? $payload['status'] : null,
                'platform' => $platform->value,
                'app_version' => PlatformDetector::appVersion($userAgent),
                'app_build' => PlatformDetector::appBuild($userAgent),
            ]);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
