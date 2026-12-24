<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Broadcast;

use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Value\BroadcastLinkToken;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * What every answer of the program page shares (OnlineProgram*Controller, venue-parts.md §3 "As built: B"):
 * - refusal(): the link's limit before anything is read (`online_rate_limiter.online_program`, keyed by the link's
 *   hash - never the link): `rate_limited` 429 + Retry-After. A cache Redis that does not answer lets the request through;
 * - notFound(): one `not_found` 404 for every way a link does not open (ProgramAccess) - nothing tells them apart;
 * - private(): `private, no-store`, never indexed, the Referer of a page's own requests stays on our site (the link is in
 *   the page's address).
 */
final readonly class ProgramApi
{
    public function __construct(
        #[Autowire(service: 'online_rate_limiter.online_program')]
        private RateLimiterFactoryInterface $limiter,
    ) {
    }

    public function refusal(string $token): null|JsonResponse
    {
        $key = BroadcastLinkToken::hashOfRequested($token) ?? 'malformed';
        $limit = $this->limiter->create($key)->consume();

        if ($limit->isAccepted()) {
            return null;
        }

        $response = OfficialResultsApi::error('rate_limited', JsonResponse::HTTP_TOO_MANY_REQUESTS);
        // @phpstan-ignore clock.systemTime (rate-limiter retry-after: the limiter counts on the system clock)
        $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

        return self::private($response);
    }

    public static function notFound(): JsonResponse
    {
        return self::private(OfficialResultsApi::error('not_found', JsonResponse::HTTP_NOT_FOUND));
    }

    /**
     * @template T of Response
     * @param T $response
     * @return T
     */
    public static function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }
}
