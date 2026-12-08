<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use SpeedPuzzling\Web\Message\PickGalleryCover;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Make it the cover" on `my_gallery` (docs/features/galleries.md §4.1 `PickGalleryCover`): the finish's current cover
 * photo leads the album and its card
 */
final class PickGalleryCoverController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-galleries/{galleryId}/cover/{resultId}',
        name: 'gallery_cover',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'galleryId' => '[0-9a-fA-F-]{36}', 'resultId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $galleryId, string $resultId): Response
    {
        $this->galleryOwnerRequest->ensureEnabled();
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $owner = $this->galleryOwnerRequest->owner();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $this->galleryOwnerRequest->checkWrite($request, $owner);
        $this->messageBus->dispatch(new PickGalleryCover($galleryId, $owner->playerId, $resultId));
        $this->addFlash('success', $this->translator->trans('gallery.flash.cover'));

        return $this->redirectToRoute('my_gallery', ['galleryId' => strtolower($galleryId)], Response::HTTP_SEE_OTHER);
    }
}
