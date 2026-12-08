<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\GalleryFull;
use SpeedPuzzling\Web\Message\AddResultsToGallery;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Query\GetGalleryShareReadiness;
use SpeedPuzzling\Web\Results\GalleryShareReadiness;
use SpeedPuzzling\Web\Results\GalleryItemsAdded;
use SpeedPuzzling\Web\Value\GalleryResultIds;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * Adds finishes to an album (docs/features/galleries.md §4.1 `AddResultsToGallery`, §6.4): from the "Add to gallery"
 * modal (the modal closes, the page it was opened on refreshes with the flash) or from `gallery_pick` (back to the
 * gallery). The flash says how many went in and how many were skipped (already there, not the player's own, no photo).
 * Finishes only the owner sees that went into a shared album open "Show these photos to others?" (§4.1 "The prompt"):
 * in the modal itself, or on the album's page (`?prompt=1`).
 */
final class AddToGalleryController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private LoggerInterface $logger,
        readonly private GetGallery $getGallery,
        readonly private GetGalleryShareReadiness $getGalleryShareReadiness,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-galleries/{galleryId}/add',
        name: 'gallery_add_items',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'galleryId' => '[0-9a-fA-F-]{36}'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $galleryId): Response
    {
        $this->galleryOwnerRequest->ensureEnabled();
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $owner = $this->galleryOwnerRequest->owner();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $this->galleryOwnerRequest->checkWrite($request, $owner);
        $resultIds = GalleryResultIds::from($request->request->all()['results'] ?? null);
        $readiness = null;

        try {
            $envelope = $this->messageBus->dispatch(new AddResultsToGallery($galleryId, $owner->playerId, $resultIds));
            $added = $envelope->last(HandledStamp::class)?->getResult();
            assert($added instanceof GalleryItemsAdded);

            $this->addFlash($added->added > 0 ? 'success' : 'info', $this->translator->trans('gallery.flash.added', ['%count%' => $added->added]));

            if ($added->skipped > 0) {
                $this->addFlash('info', $this->translator->trans('gallery.flash.skipped', ['%count%' => $added->skipped]));
            }

            $readiness = $added->added > 0 ? $this->promptOf($galleryId, $owner->playerId) : null;
        } catch (HandlerFailedException $exception) {
            if (!$exception->getPrevious() instanceof GalleryFull) {
                throw $exception;
            }

            $this->logger->info('A gallery is full', ['exception' => $exception]);
            $this->addFlash('warning', $this->translator->trans('gallery.flash.full'));
        }

        if ($request->headers->get('Turbo-Frame') === 'modal-frame') {
            // The modal turns into the prompt (a frame's answer - its flash shows when the prompt is answered)
            if ($readiness !== null) {
                return GalleryOwnerRequest::ownersOnly($this->render('gallery/_show_photos_modal.html.twig', [
                    'gallery_id' => strtolower($galleryId),
                    'readiness' => $readiness,
                ]));
            }

            if ($request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                return $this->render('gallery/_saved_stream.html.twig', ['visit' => null]);
            }
        }

        return $this->redirectToRoute('my_gallery', $readiness !== null ? ['galleryId' => strtolower($galleryId), 'prompt' => 1] : ['galleryId' => strtolower($galleryId)], Response::HTTP_SEE_OTHER);
    }

    /**
     * The prompt's counts when the album is shared and holds finishes only the owner sees - else null
     */
    private function promptOf(string $galleryId, string $ownerId): null|GalleryShareReadiness
    {
        $gallery = $this->getGallery->byId($galleryId);

        if ($gallery === null || $gallery->visibility->isShared() === false || $gallery->hiddenByModerators) {
            return null;
        }

        $readiness = $this->getGalleryShareReadiness->of($gallery->galleryId, $ownerId);

        return $readiness->hasSwitchable() ? $readiness : null;
    }
}
