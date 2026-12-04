<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use SpeedPuzzling\Web\Services\Native\NativeRouteName;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use SpeedPuzzling\Web\Value\NativeJsError;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The apps' JavaScript error beacon (docs/features/mobile-apps/native-chrome.md "JS error beacon", architecture review
 * R3-3): the inline listener at the end of `base.html.twig` - rendered only in the apps - posts `error` and
 * `unhandledrejection` events here (at most 5 per page). There is no browser Sentry, so this is the only signal of
 * app-only web code failing (the paywall, push, the bridge controllers).
 *
 * Like the visit-error beacon: apps only (404 otherwise), size-capped, rate-limited per IP, always 204, no CSRF token
 * (it changes nothing; a forged report is a log line). What is kept is cleaned by NativeJsError (no query, no tokens, no
 * path - the route name only). One line on the `native_app` channel:
 *
 * - **warning** (a Sentry issue, grouped by message + file - NativeJsErrorSentryGrouping) for the first report of an
 *   error per hour, and at most `native_js_error_sentry_budget` warnings an hour in all - the Sentry DSN takes 1,000
 *   events an hour for everything, a broken page in every app must not eat them;
 * - **info** for the rest, for the phone's network failures and for lazy chunks that did not load (ChunkLoadError -
 *   Google Play's pre-launch robot leaving pages mid-load, WEB-HJ/HK/HM; counted in Loki - the volume is there, not in
 *   Sentry).
 */
final class NativeJsErrorController extends AbstractController
{
    private const int MAX_PAYLOAD_BYTES = 4096;

    public function __construct(
        #[Autowire(service: 'monolog.logger.native_app')]
        readonly private LoggerInterface $logger,
        readonly private RateLimiterFactoryInterface $nativeJsErrorIpLimiter,
        readonly private RateLimiterFactoryInterface $nativeJsErrorSentryLimiter,
        readonly private RateLimiterFactoryInterface $nativeJsErrorSentryBudgetLimiter,
        readonly private NativeRouteName $routeName,
    ) {
    }

    #[Route(
        path: '/native/js-error',
        name: 'native_js_error',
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

        if ($this->nativeJsErrorIpLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted() === false) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        $error = NativeJsError::fromPayload(json_decode(substr($request->getContent(), 0, self::MAX_PAYLOAD_BYTES), associative: true));

        if ($error === null) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        $fingerprint = $error->fingerprint();
        $level = !$error->isNetworkNoise()
            && !$error->isChunkLoadFailure()
            && $this->nativeJsErrorSentryLimiter->create(hash('xxh128', implode("\n", $fingerprint)))->consume()->isAccepted()
            && $this->nativeJsErrorSentryBudgetLimiter->create('all')->consume()->isAccepted()
                ? LogLevel::WARNING
                : LogLevel::INFO;

        $this->logger->log($level, sprintf('JavaScript error in the app: %s (%s)', $error->message, $error->file !== '' ? $error->file : 'no file'), [
            'kind' => $error->kind,
            'error_message' => $error->message,
            'file' => $error->file,
            'line' => $error->line,
            'column' => $error->column,
            'route' => $error->path !== '' ? $this->routeName->of($error->path) : 'unknown',
            'platform' => $platform->value,
            'app_version' => PlatformDetector::appVersion($userAgent),
            'app_build' => PlatformDetector::appBuild($userAgent),
            'fingerprint' => $fingerprint,
        ]);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
