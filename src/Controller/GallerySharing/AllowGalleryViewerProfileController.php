<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\GallerySharing;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PrivateProfileViewersLimitReached;
use SpeedPuzzling\Web\Message\AllowPrivateProfileViewer;
use SpeedPuzzling\Web\MessageHandler\AllowPrivateProfileViewerHandler;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use SpeedPuzzling\Web\Value\GallerySource;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Add to my list" next to "X won't see it" on "Who can see <album>" (docs/features/galleries.md §3.2): the existing
 * allow-list action (AllowPrivateProfileViewer) with its gate - the private profile's list is the members'
 * (AllowPrivateProfileViewerController) - and back to the album's people.
 */
final class AllowGalleryViewerProfileController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private GetGallery $getGallery,
        readonly private GalleryAccess $galleryAccess,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-galleries/{galleryId}/people/{playerId}/allow-profile',
        name: 'gallery_sharing_allow_profile',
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

        $gallery = $this->getGallery->byId($galleryId);

        if ($gallery === null || $gallery->source !== GallerySource::Album || $this->galleryAccess->canEdit($gallery) === false) {
            throw $this->createNotFoundException();
        }

        // The allow list's own gate (AllowPrivateProfileViewerController): its page explains what a lapsed member can do
        if ($owner->activeMembership === false) {
            return $this->redirectToRoute('private_profile_viewers');
        }

        try {
            $this->messageBus->dispatch(new AllowPrivateProfileViewer($owner->playerId, $playerId));
            $this->addFlash('success', $this->translator->trans('gallery_sharing.allowed'));
        } catch (HandlerFailedException $exception) {
            if (!$exception->getPrevious() instanceof PrivateProfileViewersLimitReached) {
                throw $exception;
            }

            $this->addFlash('warning', $this->translator->trans('private_profile_viewers.limit_reached', [
                '%limit%' => AllowPrivateProfileViewerHandler::MAX_VIEWERS,
            ]));
        }

        return $this->redirectToRoute('gallery_sharing', ['galleryId' => $gallery->galleryId], Response::HTTP_SEE_OTHER);
    }
}
