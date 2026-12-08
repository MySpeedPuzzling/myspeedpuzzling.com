<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\GallerySharing;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\StopSharingGalleryWith;
use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Remove on "Who can see <album>" (docs/features/galleries.md §6.2) - taking visibility away is never locked
 */
final class StopSharingGalleryWithController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-galleries/{galleryId}/people/{playerId}/remove',
        name: 'gallery_sharing_remove',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'galleryId' => '[0-9a-fA-F-]{36}', 'playerId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $galleryId, string $playerId): Response
    {
        $this->galleryOwnerRequest->ensureEnabled();
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $owner = $this->galleryOwnerRequest->owner();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $this->galleryOwnerRequest->checkWrite($request, $owner);

        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $this->messageBus->dispatch(new StopSharingGalleryWith($galleryId, $owner->playerId, $playerId));
        $this->addFlash('warning', $this->translator->trans('gallery_sharing.removed'));

        return $this->redirectToRoute('gallery_sharing', ['galleryId' => strtolower($galleryId)], Response::HTTP_SEE_OTHER);
    }
}
