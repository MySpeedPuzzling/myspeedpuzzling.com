<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PhotoWall;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Results\GalleryView;
use SpeedPuzzling\Web\Services\Gallery\GalleriesFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\GalleryResolvedBy;
use SpeedPuzzling\Web\Value\SharedResultPhotosPage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * "Share my photos" - the owner's page of their photo wall (docs/features/galleries.md §6.1, A): what the link shows
 * (exactly what a guest with the link sees - a private player too, whose own grid stays empty for them), how many photos
 * go out by it, and Share / Stop / Reset link / Use the old link again. Reached from the own photo row and grid, from
 * "My galleries" and from the You page, so a private player can reach it too.
 *
 * Keyed by nobody but the signed-in player - the token is only on the page (the link to share), never in its address.
 */
final class PhotoWallController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'photo-wall';

    public function __construct(
        readonly private GalleriesFeature $galleriesFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetGallery $getGallery,
        readonly private GetSharedResultPhotos $getSharedResultPhotos,
        readonly private ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sdilet-moje-fotky',
            'en' => '/en/share-my-photos',
            'es' => '/es/compartir-mis-fotos',
            'ja' => '/ja/写真を共有',
            'fr' => '/fr/partager-mes-photos',
            'de' => '/de/meine-fotos-teilen',
        ],
        name: 'photo_wall',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        if ($this->galleriesFeature->isEnabled() === false) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $owner = $this->retrieveLoggedUserProfile->getProfile();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $wall = $this->getGallery->photoWallOf($owner->playerId) ?? GalleryView::photoWallNotSharedYet(
            $owner->playerId,
            $owner->playerName,
            strtoupper($owner->code),
            $owner->avatar,
            $owner->isPrivate,
            $owner->locale,
            $this->clock->now(),
        );

        // The owner's view of their wall is a guest's with the link (GetSharedResultPhotos::ofGallery())
        $requested = SharedResultPhotosPage::fromRequest($request->query->get('page'), PHP_INT_MAX);
        $preview = $this->getSharedResultPhotos->pageOfGallery($wall, GalleryResolvedBy::Token, SharedResultPhotosPage::PAGE_SIZE, $requested->offset());

        if ($preview->hasAny() === false && $requested->number > 1) {
            return $this->redirectToRoute('photo_wall');
        }

        $response = $this->render('photo_wall/page.html.twig', [
            'owner' => $owner,
            'wall' => $wall,
            'preview' => $preview,
            'page' => SharedResultPhotosPage::fromRequest($requested->number, $preview->count),
            'share_url' => $wall->exists() ? $this->generateUrl('gallery_link', ['token' => $wall->shareToken], UrlGeneratorInterface::ABSOLUTE_URL) : null,
        ]);

        // The link (the token) is on the page: never kept by anybody but this browser, never indexed
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
