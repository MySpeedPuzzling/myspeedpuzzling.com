<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CopyPhotos;

use SpeedPuzzling\Web\Controller\MyData\MyDataController;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotosAnswer;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotoUrls;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The photos of one of the signed-in player's collection items on a page of their own
 * (docs/features/collections/home-collection/README.md "Photos of your copy"): where a form without JavaScript lands
 * after a change, and - asked for a stream - the section read again (the page's script does that when its 15-minute
 * URLs grow old). Somebody else's item is "not found". Owner-only, `private, no-store` (CopyPhotoUrlsCacheSubscriber).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CopyPhotosSectionController extends AbstractController
{
    public function __construct(
        readonly private CopyPhotoUrls $copyPhotoUrls,
        readonly private CopyPhotosAnswer $copyPhotosAnswer,
        #[Autowire(param: 'copyPhotos')]
        readonly private bool $enabled,
    ) {
    }

    #[Route(
        path: '/{_locale}/your-copy/{collectionItemId}/photos',
        name: 'copy_photos_section',
        requirements: ['_locale' => MyDataController::LOCALES, 'collectionItemId' => Requirement::UID_RFC4122],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $collectionItemId): Response
    {
        $section = $this->enabled ? $this->copyPhotoUrls->ofCollectionItem($collectionItemId) : null;

        if ($section === null) {
            throw $this->createNotFoundException();
        }

        if (CopyPhotosAnswer::streamAsked($request)) {
            return $this->copyPhotosAnswer->answer($request, $section->collectionItemId);
        }

        return $this->render('copy_photos/page.html.twig', [
            'item_id' => $section->collectionItemId,
            'section' => $section,
        ]);
    }
}
