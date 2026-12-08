<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Query\GetGalleryPickerResults;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Value\GallerySource;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Add photos" of one album (docs/features/galleries.md §6.4 `gallery_pick`): the player's finishes with a photo in
 * selection mode, those already in it marked, the private ones marked "Only you" - the sticky bar posts the picked ones
 * to `gallery_add_items`. Its own screen: Back (system, swipe or the browser's) leaves the selection.
 *
 * Statements (GalleryPagesQueryBudgetTest): the gallery, a page of finishes with the total.
 */
final class GalleryPickController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private GetGallery $getGallery,
        readonly private GalleryAccess $galleryAccess,
        readonly private GetGalleryPickerResults $getGalleryPickerResults,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/moje-galerie/{galleryId}/pridat-fotky',
            'en' => '/en/my-galleries/{galleryId}/add-photos',
            'es' => '/es/mis-galerias/{galleryId}/anadir-fotos',
            'ja' => '/ja/マイギャラリー/{galleryId}/写真を追加',
            'fr' => '/fr/mes-galeries/{galleryId}/ajouter-des-photos',
            'de' => '/de/meine-galerien/{galleryId}/fotos-hinzufuegen',
        ],
        name: 'gallery_pick',
        requirements: ['galleryId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $galleryId): Response
    {
        $this->galleryOwnerRequest->ensureEnabled();
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $owner = $this->galleryOwnerRequest->owner();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $gallery = $this->getGallery->byId($galleryId);

        if ($gallery === null || $gallery->source !== GallerySource::Album || $this->galleryAccess->canEdit($gallery) === false) {
            throw new GalleryNotFound();
        }

        $page = max(1, $request->query->getInt('page', 1));
        [$results, $total] = $this->getGalleryPickerResults->ofOwner($owner->playerId, $gallery->galleryId, GetGalleryPickerResults::PAGE_SIZE, ($page - 1) * GetGalleryPickerResults::PAGE_SIZE);

        return GalleryOwnerRequest::ownersOnly($this->render('gallery/select.html.twig', [
            'gallery' => $gallery,
            'results' => $results,
            'total' => $total,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / GetGalleryPickerResults::PAGE_SIZE)),
        ]));
    }
}
