<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Services\Leagues\LeaguePublicRenderer;
use SpeedPuzzling\Web\Services\Leagues\LeagueSnapshots;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A public league as JSON for anybody (leagues PUB, J8; the pattern of PublicStandingStateController): the guest
 * whitelist of LeaguePublicJson (no id but the league's, no puzzle, ticket, link or participant id) + the page URL and
 * `generatedAtMs`. On the stateless firewall: no viewer - a documented blocklist exemption (BlocklistCanaryTest).
 *
 * - 404 `{"error": "not_found"}` for an unknown or unpublished league and one whose home is not public - read on every
 *   request (1 statement), before the cached data.
 * - The data is cached per LeagueSnapshots key (`generatedAtMs` included, so an unchanged league answers the same body);
 *   `public, max-age=0, must-revalidate` + an ETag of the body (warm: 304, 1 statement). CORS `*`. URLs in `?locale=`.
 */
final class PublicLeagueStateController extends AbstractController
{
    private const array LOCALES = ['en', 'cs', 'es', 'ja', 'fr', 'de'];

    public function __construct(
        private readonly LeaguePublicRenderer $leaguePublicRenderer,
        private readonly LeagueSnapshots $leagueSnapshots,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: '/api/leagues/{leagueId}',
        name: 'public_league_state',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
        format: 'json',
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        try {
            $head = $this->leaguePublicRenderer->publicHeadById($leagueId);
            $shown = $this->leaguePublicRenderer->shown($head, $request);
            $data = $this->leagueSnapshots->guestJson($head, fn (): array => [
                ...$this->leaguePublicRenderer->json($head, $shown),
                'generatedAtMs' => (int) $this->clock->now()->format('Uv'),
            ], $shown->cacheKey());
        } catch (LeagueNotFound) {
            return self::notFound();
        }

        $locale = $request->query->get('locale');
        $locale = is_string($locale) && in_array($locale, self::LOCALES, true) ? $locale : 'en';
        $league = is_array($data['league'] ?? null) ? $data['league'] : [];
        $data['league'] = [...$league, 'url' => $this->generateUrl('league_detail', ['slug' => $head->slug, '_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL)];

        $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response = new JsonResponse($body, json: true);
        self::headers($response);
        $response->setPublic();
        $response->setMaxAge(0);
        $response->headers->addCacheControlDirective('must-revalidate');
        $response->setEtag(sha1($body));
        $response->isNotModified($request);

        return $response;
    }

    private static function notFound(): JsonResponse
    {
        $response = new JsonResponse(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
        self::headers($response);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    private static function headers(Response $response): void
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Access-Control-Allow-Origin', '*');
    }
}
