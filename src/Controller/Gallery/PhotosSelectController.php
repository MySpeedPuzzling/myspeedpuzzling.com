<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use SpeedPuzzling\Web\Query\GetGalleryPickerResults;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Select" on the own photo grid and in My galleries (docs/features/galleries.md §6.4 `photos_select`): the player's
 * finishes with a photo - their private ones too, marked "Only you" - in selection mode; the sticky bar "N selected ·
 * Add to gallery" opens the "Add to gallery" modal with the picked ones. Its own screen: Back leaves the selection.
 *
 * Statements (GalleryPagesQueryBudgetTest): a page of finishes with the total.
 */
final class PhotosSelectController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private GetGalleryPickerResults $getGalleryPickerResults,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/moje-fotky/vybrat',
            'en' => '/en/my-photos/select',
            'es' => '/es/mis-fotos/seleccionar',
            'ja' => '/ja/マイフォト/選択',
            'fr' => '/fr/mes-photos/selectionner',
            'de' => '/de/meine-fotos/auswaehlen',
        ],
        name: 'photos_select',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $this->galleryOwnerRequest->ensureEnabled();
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $owner = $this->galleryOwnerRequest->owner();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $page = max(1, $request->query->getInt('page', 1));
        [$results, $total] = $this->getGalleryPickerResults->ofOwner($owner->playerId, null, GetGalleryPickerResults::PAGE_SIZE, ($page - 1) * GetGalleryPickerResults::PAGE_SIZE);

        return GalleryOwnerRequest::ownersOnly($this->render('gallery/select.html.twig', [
            'gallery' => null,
            'results' => $results,
            'total' => $total,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / GetGalleryPickerResults::PAGE_SIZE)),
        ]));
    }
}
