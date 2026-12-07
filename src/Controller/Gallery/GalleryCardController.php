<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\Gallery\GalleriesFeature;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Services\Gallery\GetGalleryCard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A gallery's preview card (docs/features/galleries.md §5.3) - the og:image a chat app fetches for a shared link.
 * The guest's rule whoever asks (GalleryAccess::isOpenToGuests()): the card is the same for the owner, a friend and a
 * stranger, and a stopped or reset link has none. The version in the address is the facts' (GalleryCardFacts):
 * - the current one: kept by the browser for an hour at most (never longer than the server keeps it), ETag;
 * - any other (stale or made up): the current card, sent `no-cache`.
 * Limited per address before anything is read (`gallery_card`, 600 a minute).
 */
final class GalleryCardController extends AbstractController
{
    private const int BROWSER_KEEPS_SECONDS = 3600;

    public function __construct(
        readonly private GalleriesFeature $galleriesFeature,
        readonly private GetGallery $getGallery,
        readonly private GalleryAccess $galleryAccess,
        readonly private GetSharedResultPhotos $getSharedResultPhotos,
        readonly private GetGalleryCard $getGalleryCard,
        readonly private CardCache $cardCache,
        readonly private RateLimiterFactoryInterface $galleryCardLimiter,
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/g/{token}/card-{version}.jpg',
        name: 'gallery_card',
        requirements: ['token' => '[1-9A-HJ-NP-Za-km-z]{22}', 'version' => '[0-9a-f]{16}'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $token, string $version): Response
    {
        if ($this->galleriesFeature->isEnabled() === false) {
            throw $this->createNotFoundException();
        }

        $limit = $this->galleryCardLimiter->create($request->getClientIp() ?? 'unknown')->consume();

        if ($limit->isAccepted() === false) {
            // A crawler's or a script's loop - not something for a person to look at
            $this->logger->info('Gallery cards were asked for too often - answered 429.', ['ip' => $request->getClientIp()]);

            return GalleryLinkHeaders::apply(new Response('', Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => '60']));
        }

        $gallery = $this->getGallery->byTokenForGuests($token);

        if ($gallery === null || $this->galleryAccess->isOpenToGuests($gallery) === false) {
            return GalleryLinkHeaders::apply(new Response('', Response::HTTP_NOT_FOUND));
        }

        $facts = $this->getSharedResultPhotos->cardFactsOfGallery($gallery);
        $card = $this->getGalleryCard->forGallery($facts);
        $headers = ['Content-Type' => 'image/jpeg', 'Content-Disposition' => 'inline'];

        if ($facts->version() !== $version) {
            $response = new Response($card->content, Response::HTTP_OK, $headers + ['Cache-Control' => 'no-cache, private']);

            return GalleryLinkHeaders::apply($response, noStore: false);
        }

        $response = new Response($card->content, Response::HTTP_OK, $headers);
        $response->setPrivate();
        $response->setMaxAge(min(self::BROWSER_KEEPS_SECONDS, $this->cardCache->secondsKeptAfter($card->keptAt)));
        $response->setEtag(hash('xxh128', $card->content));
        $response->setLastModified($card->keptAt);
        $response->isNotModified($request);

        return GalleryLinkHeaders::apply($response, noStore: false);
    }
}
