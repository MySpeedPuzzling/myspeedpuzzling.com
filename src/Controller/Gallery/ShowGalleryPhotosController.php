<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Message\ShowResultsPhotosToOthers;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Query\GetGalleryShareReadiness;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use SpeedPuzzling\Web\Value\GallerySource;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Show these photos to others?" of an album (docs/features/galleries.md §4.1 "The prompt", §6.1 `gallery_show_photos`):
 * GET the prompt (the page's modal, or a page of its own), POST its answer - "Show them" dispatches
 * ShowResultsPhotosToOthers (the handler picks the finishes itself), "Keep them only mine" writes nothing. Back to the
 * page it was opened on (the modal closes and the page refreshes) or to the album's page.
 */
final class ShowGalleryPhotosController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private GetGallery $getGallery,
        readonly private GalleryAccess $galleryAccess,
        readonly private GetGalleryShareReadiness $getGalleryShareReadiness,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-galleries/{galleryId}/show-photos',
        name: 'gallery_show_photos',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'galleryId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}'],
        methods: ['GET', 'POST'],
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

        $isModal = $request->headers->get('Turbo-Frame') === 'modal-frame';

        if ($request->isMethod('POST')) {
            $this->galleryOwnerRequest->checkWrite($request, $owner);

            if ($request->request->getString('decision') === 'show') {
                $envelope = $this->messageBus->dispatch(new ShowResultsPhotosToOthers($owner->playerId, $gallery->galleryId));
                $switched = $envelope->last(HandledStamp::class)?->getResult();
                assert(is_int($switched));

                $this->addFlash('success', $this->translator->trans('gallery.show_photos.done', ['%count%' => $switched]));
            }

            if ($isModal && $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                return $this->render('gallery/_saved_stream.html.twig', ['visit' => null]);
            }

            return $this->redirectToRoute('my_gallery', ['galleryId' => $gallery->galleryId], Response::HTTP_SEE_OTHER);
        }

        $readiness = $this->getGalleryShareReadiness->of($gallery->galleryId, $owner->playerId);

        // Nothing only the owner sees any more (answered in another tab, an old link): the album's page, never "0 photos"
        if ($readiness->hasSwitchable() === false) {
            return $this->redirectToRoute('my_gallery', ['galleryId' => $gallery->galleryId]);
        }

        return GalleryOwnerRequest::ownersOnly($this->render($isModal ? 'gallery/_show_photos_modal.html.twig' : 'gallery/show_photos_page.html.twig', [
            'gallery' => $gallery,
            'gallery_id' => $gallery->galleryId,
            'readiness' => $readiness,
        ]));
    }
}
