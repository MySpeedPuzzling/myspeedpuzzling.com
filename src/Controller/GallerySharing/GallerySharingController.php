<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\GallerySharing;

use SpeedPuzzling\Web\Entity\GalleryViewer;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Exceptions\GalleryViewersLimitReached;
use SpeedPuzzling\Web\FormData\ShareCollectionFormData;
use SpeedPuzzling\Web\FormType\ShareCollectionFormType;
use SpeedPuzzling\Web\Message\ShareGalleryWith;
use SpeedPuzzling\Web\Query\GetFavoritePlayers;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Query\GetGalleryViewers;
use SpeedPuzzling\Web\Results\GalleryViewerOverview;
use SpeedPuzzling\Web\Results\PlayerIdentification;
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
 * "Who can see <album>" (docs/features/galleries.md §6.2 `gallery_sharing`, §3.2): the people an album "Only people I choose"
 * is shared with - the collection_sharing page (the same player picker and favourites one tap away), keyed by the
 * gallery id, never the token. Choosing people is free (no membership, unlike custom collections). A private owner
 * reads for each chosen person who is not on their allow list "X won't see it", with "Add to my list".
 *
 * Statements: the gallery, the people chosen, the favourites (only while there is room).
 */
final class GallerySharingController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private GetGallery $getGallery,
        readonly private GalleryAccess $galleryAccess,
        readonly private GetGalleryViewers $getGalleryViewers,
        readonly private GetFavoritePlayers $getFavoritePlayers,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-galleries/{galleryId}/people',
        name: 'gallery_sharing',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'galleryId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}'],
        methods: ['GET', 'POST'],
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

        $data = new ShareCollectionFormData();
        $form = $this->createForm(ShareCollectionFormType::class, $data, [
            'action' => $this->generateUrl('gallery_sharing', ['galleryId' => $gallery->galleryId]),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->galleryOwnerRequest->limitWrite($owner);

            try {
                foreach ($data->players as $playerId) {
                    $this->messageBus->dispatch(new ShareGalleryWith($gallery->galleryId, $owner->playerId, $playerId));
                }

                $this->addFlash('success', $this->translator->trans('gallery_sharing.added'));
            } catch (HandlerFailedException $exception) {
                if (!$exception->getPrevious() instanceof GalleryViewersLimitReached) {
                    throw $exception;
                }

                $this->addFlash('warning', $this->translator->trans('gallery_sharing.limit_reached', ['%limit%' => GalleryViewer::MAX_PER_GALLERY]));
            }

            return $this->redirectToRoute('gallery_sharing', ['galleryId' => $gallery->galleryId], Response::HTTP_SEE_OTHER);
        }

        $viewers = $this->getGalleryViewers->of($gallery->galleryId, $owner->playerId);
        $chosenIds = array_map(static fn (GalleryViewerOverview $viewer): string => $viewer->playerId, $viewers);
        $limitReached = count($viewers) >= GalleryViewer::MAX_PER_GALLERY;

        return GalleryOwnerRequest::ownersOnly($this->render('gallery_sharing/page.html.twig', [
            'page_notice_first' => $owner->isPrivateProfile,
            'gallery' => $gallery,
            'owner' => $owner,
            'viewers' => $viewers,
            'limit' => GalleryViewer::MAX_PER_GALLERY,
            'limit_reached' => $limitReached,
            // Favourites one tap away - only while there is room
            'suggestions' => $limitReached ? [] : array_values(array_filter(
                $this->getFavoritePlayers->forPlayerId($owner->playerId),
                static fn (PlayerIdentification $favorite): bool => in_array($favorite->playerId, $chosenIds, true) === false,
            )),
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK)));
    }
}
