<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventPhotos;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetEventPhotos;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosFeature;
use SpeedPuzzling\Web\Services\EventPhotos\GetEventPhotosCard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An event's Photos preview card (docs/features/galleries.md §5.3): what a chat app shows for a shared Photos link
 * (the page's og:image). Locale-free route; the card's language is in its address (the page's that linked it).
 *
 * - Event photos off, or an event that is not publicly visible (draft, unapproved): not found.
 * - The version in the address is the current one: the kept card (CardCache) - private, the browser keeps it up to an
 *   hour (never longer than the server keeps it), strong ETag, Last-Modified.
 * - Any other version (stale, or a signed-in viewer's own view): the same kept card of the current facts (never drawn
 *   again for an address made up), `no-cache`.
 * - Its own rate limit per client IP (event_photos_card), checked before anything is read; noindex,
 *   `Referrer-Policy: strict-origin`.
 */
final class EventPhotosCardController extends AbstractController
{
    private const int BROWSER_KEEPS_SECONDS = 3600;

    public function __construct(
        readonly private EventPhotosFeature $eventPhotosFeature,
        readonly private GetEventPhotos $getEventPhotos,
        readonly private GetEventPhotosCard $getEventPhotosCard,
        readonly private CardCache $cardCache,
        readonly private RateLimiterFactoryInterface $eventPhotosCardLimiter,
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/event-photos-card/{competitionId}-{cardLocale}-{version}.jpg',
        name: 'event_photos_card',
        requirements: [
            'competitionId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}',
            'cardLocale' => 'cs|en|es|ja|fr|de',
            'version' => '[0-9a-f]{16}',
        ],
        methods: ['GET'],
    )]
    public function __invoke(string $competitionId, string $cardLocale, string $version, Request $request): Response
    {
        if ($this->eventPhotosFeature->isEnabled() === false) {
            throw $this->createNotFoundException();
        }

        $limit = $this->eventPhotosCardLimiter->create($request->getClientIp() ?? 'unknown')->consume();

        if ($limit->isAccepted() === false) {
            $this->logger->info('An event photos card was asked too often - answered 429.', ['ip' => $request->getClientIp()]);

            return new Response('', Response::HTTP_TOO_MANY_REQUESTS, [
                'Retry-After' => '60',
                'Cache-Control' => 'private, no-store',
                'X-Robots-Tag' => 'noindex, nofollow',
            ]);
        }

        $facts = $this->getEventPhotos->cardFacts($competitionId) ?? throw $this->createNotFoundException();
        $locale = GetEventPhotosCard::locale($cardLocale);
        $current = $version === $this->getEventPhotosCard->version($facts, $locale) && $locale === $cardLocale;
        $card = $this->getEventPhotosCard->card($facts, $locale);

        $response = new Response($card->content, Response::HTTP_OK, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline',
            'X-Robots-Tag' => 'noindex',
            'Referrer-Policy' => 'strict-origin',
        ]);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        if ($current === false || $card->drawnAt === null) {
            $response->headers->set('Cache-Control', 'no-cache, private');

            return $response;
        }

        $response->setPrivate();
        $response->setMaxAge(min(self::BROWSER_KEEPS_SECONDS, $this->cardCache->secondsKeptAfter($card->drawnAt)));
        $response->setEtag(hash('xxh128', $card->content));
        $response->setLastModified($card->drawnAt);
        $response->isNotModified($request);

        return $response;
    }
}
