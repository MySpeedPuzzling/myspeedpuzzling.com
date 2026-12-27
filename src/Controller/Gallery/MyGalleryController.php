<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Query\GetGalleryManageItems;
use SpeedPuzzling\Web\Results\GalleryShareReadiness;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Value\GallerySource;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The owner's page of an album (docs/features/galleries.md §6.1 `my_gallery`, §6.2 `manage`): every item - those not
 * shown to others greyed with the reason (GalleryItemState) -, drag to arrange, the cover, Remove, Add photos, the
 * sharing card (Share by link / the link with Share and Copy / Stop / Reset / Use the old link again, the private
 * warning; G3: Only people I choose → `gallery_sharing`, On my profile, the readiness line with "Show them"), Edit and Delete.
 * Keyed by the gallery id, never the token (D15); only its owner opens it - an admin passes GalleryAccess::canView() by
 * id, never canEdit(). `?prompt=1` (after sharing it or adding finishes only the owner sees) opens "Show these photos
 * to others?" at once (§4.1).
 *
 * Statements (GalleryPagesQueryBudgetTest): the gallery (GetGallery::byId()) and its items - the readiness is counted
 * from the items (GalleryShareReadiness::fromItems(), the prompt's own rule).
 */
final class MyGalleryController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private GetGallery $getGallery,
        readonly private GalleryAccess $galleryAccess,
        readonly private GetGalleryManageItems $getGalleryManageItems,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/moje-galerie/{galleryId}',
            'en' => '/en/my-galleries/{galleryId}',
            'es' => '/es/mis-galerias/{galleryId}',
            'ja' => '/ja/マイギャラリー/{galleryId}',
            'fr' => '/fr/mes-galeries/{galleryId}',
            'de' => '/de/meine-galerien/{galleryId}',
        ],
        name: 'my_gallery',
        requirements: ['galleryId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $galleryId): Response
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $owner = $this->galleryOwnerRequest->owner();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $gallery = $this->getGallery->byId($galleryId);

        if ($gallery === null || $gallery->source !== GallerySource::Album || $this->galleryAccess->canEdit($gallery) === false) {
            throw new GalleryNotFound();
        }

        $items = $this->getGalleryManageItems->of($gallery->galleryId, $owner->playerId);
        $shownPhotos = 0;

        foreach ($items as $item) {
            $shownPhotos += $item->state->isShown() ? count($item->photos) : 0;
        }

        return GalleryOwnerRequest::ownersOnly($this->render('gallery/manage.html.twig', [
            'page_notice_first' => $gallery->hiddenByModerators,
            'gallery' => $gallery,
            'items' => $items,
            'shown_photos' => $shownPhotos,
            'share_url' => $gallery->linkWorks() ? $this->generateUrl('gallery_link', ['token' => $gallery->shareToken], 0) : null,
            'owner' => $owner,
            'readiness' => GalleryShareReadiness::fromItems($items),
            'prompt' => $request->query->getBoolean('prompt'),
        ]));
    }
}
