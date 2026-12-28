<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Query\GetGalleryShareReadiness;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Services\Gallery\GalleryReportProof;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\GalleryResolvedBy;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\SharedResultPhotosPage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A shared gallery's page (docs/features/galleries.md §5.4, §6.2), reached by its token - the photo wall or an album. Who sees
 * it: GalleryAccess (§3.2); anybody else gets the one 404 page, the same for an unknown, a reset, a stopped and a blocked
 * link. The owner sees exactly what a guest with the link sees, plus the bar with Manage.
 *
 * Statements (GalleryPagesQueryBudgetTest): the gallery, a page of its photos with their count, the card's facts (the
 * og:image's version) - the card is drawn by GalleryCardController from the same facts; for the owner of an album also
 * its readiness (the bar's "N photos are only yours", §5.4). Everybody else gets "Report gallery" (with its
 * GalleryReportProof - never the token) and, signed in, "Block this player" (§4.3).
 */
final class GalleryController extends AbstractController
{
    public function __construct(
        readonly private GetGallery $getGallery,
        readonly private GalleryAccess $galleryAccess,
        readonly private GetSharedResultPhotos $getSharedResultPhotos,
        readonly private GetGalleryShareReadiness $getGalleryShareReadiness,
        readonly private GalleryReportProof $galleryReportProof,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/galerie/{token}',
            'en' => '/en/gallery/{token}',
            'es' => '/es/galeria/{token}',
            'ja' => '/ja/ギャラリー/{token}',
            'fr' => '/fr/galerie/{token}',
            'de' => '/de/galerie/{token}',
        ],
        name: 'gallery',
        requirements: ['token' => '[1-9A-HJ-NP-Za-km-z]{22}'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $token): Response
    {
        $gallery = $this->getGallery->byToken($token);

        if ($gallery === null || $this->galleryAccess->canView($gallery, GalleryResolvedBy::Token) === false) {
            return GalleryLinkHeaders::apply($this->render('gallery/link_gone.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }

        $requested = SharedResultPhotosPage::fromRequest($request->query->get('page'), PHP_INT_MAX);
        $photos = $this->getSharedResultPhotos->pageOfGallery($gallery, GalleryResolvedBy::Token, SharedResultPhotosPage::PAGE_SIZE, $requested->offset(), $this->retrieveLoggedUserProfile->getProfile()?->playerId);

        if ($photos->hasAny() === false && $requested->number > 1) {
            return GalleryLinkHeaders::apply($this->redirectToRoute('gallery', ['token' => $gallery->shareToken]));
        }

        $card = $this->getSharedResultPhotos->cardFactsOfGallery($gallery);
        $isOwner = $gallery->isOwnersView();

        return GalleryLinkHeaders::apply($this->render('gallery/page.html.twig', [
            'page_notice_first' => $isOwner && ($gallery->hiddenByModerators || $gallery->linkPaused()),
            'gallery' => $gallery,
            'photos' => $photos,
            'page' => SharedResultPhotosPage::fromRequest($requested->number, $photos->count),
            'card' => $card,
            'is_owner' => $isOwner,
            // Anybody shares only what anybody with the link may open: a link (G1), or a public owner's profile gallery (G3)
            'can_share' => $this->galleryAccess->isOpenToGuests($gallery),
            'readiness' => $isOwner && $gallery->source === GallerySource::Album
                ? $this->getGalleryShareReadiness->of($gallery->galleryId, $gallery->ownerId)
                : null,
            'report_proof' => $isOwner ? null : $this->galleryReportProof->of($gallery->galleryId, $gallery->shareToken),
        ]));
    }
}
