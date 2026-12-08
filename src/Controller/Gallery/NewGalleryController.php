<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\GalleryFull;
use SpeedPuzzling\Web\Exceptions\GalleryLimitReached;
use SpeedPuzzling\Web\Exceptions\PrivateOwnerMustConfirmLink;
use SpeedPuzzling\Web\FormData\GalleryFormData;
use SpeedPuzzling\Web\FormType\GalleryFormType;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Query\GetGalleryEligibleResults;
use SpeedPuzzling\Web\Query\GetGalleryShareReadiness;
use SpeedPuzzling\Web\Query\GetPlayerGalleries;
use SpeedPuzzling\Web\Services\Gallery\GalleryMembershipCap;
use SpeedPuzzling\Web\Value\GalleryResultIds;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "New gallery" (docs/features/galleries.md §6.1, §6.4, §6.7): the modal in `modal-frame` (a sheet on iOS, a full-screen
 * dialog on Android), a full page otherwise. `?results=` carries the finishes "Add to gallery" picked - they go in with
 * the new album. At the cap the form is the lock (never-member / lapsed words, the membership link only where
 * membership is sold). A private player choosing "Anyone with the link" reads the warning in the same dialog and
 * confirms it with an explicit tap (`privateOwnerConfirmed`); it names how many photos of the picked finishes a guest with
 * the link would see (D5). Saved: the modal closes and the new gallery opens.
 */
final class NewGalleryController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private GetPlayerGalleries $getPlayerGalleries,
        readonly private GetGalleryEligibleResults $getGalleryEligibleResults,
        readonly private GalleryMembershipCap $galleryMembershipCap,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private LoggerInterface $logger,
        readonly private GetGalleryShareReadiness $getGalleryShareReadiness,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-galleries/new',
        name: 'gallery_new',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $this->galleryOwnerRequest->ensureEnabled();
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');
        $owner = $this->galleryOwnerRequest->owner();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        $isModal = $request->headers->get('Turbo-Frame') === 'modal-frame';
        $resultIds = GalleryResultIds::from($request->query->all()['results'] ?? null);
        $albums = count($this->getPlayerGalleries->ownedBy($owner->playerId, $owner->isPrivateProfile));
        $lock = $this->galleryMembershipCap->lockOf($owner->playerId, $albums, $owner->activeMembership);
        $formAction = $this->generateUrl('gallery_new', $resultIds === [] ? [] : ['results' => implode(',', $resultIds)]);

        $data = new GalleryFormData();
        $form = $this->createForm(GalleryFormType::class, $data, ['action' => $formAction, 'with_visibility' => true]);
        $form->handleRequest($request);
        $mustConfirm = false;

        if ($lock->isLocked() === false && $form->isSubmitted() && $form->isValid()) {
            $this->galleryOwnerRequest->limitWrite($owner);
            $galleryId = Uuid::uuid7()->toString();

            try {
                $this->messageBus->dispatch(new CreateGallery(
                    galleryId: $galleryId,
                    ownerId: $owner->playerId,
                    title: (string) $data->title,
                    description: $data->description,
                    visibility: $data->visibility,
                    privateOwnerConfirmed: $request->request->getBoolean('privateOwnerConfirmed'),
                    resultIds: $resultIds,
                ));

                $this->addFlash('success', $this->translator->trans('gallery.flash.created', ['%title%' => trim((string) $data->title)]));
                // Chosen people: on to choosing them; finishes only the owner sees in a shared album: the prompt (§4.1)
                $target = match (true) {
                    $data->visibility === GalleryVisibility::Chosen => $this->generateUrl('gallery_sharing', ['galleryId' => $galleryId]),
                    $resultIds !== [] && $data->visibility->isShared() && $this->getGalleryShareReadiness->of($galleryId, $owner->playerId)->hasSwitchable()
                        => $this->generateUrl('my_gallery', ['galleryId' => $galleryId, 'prompt' => 1]),
                    default => $this->generateUrl('my_gallery', ['galleryId' => $galleryId]),
                };

                if ($isModal && $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
                    $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                    return $this->render('gallery/_saved_stream.html.twig', ['visit' => $target]);
                }

                return $this->redirect($target, Response::HTTP_SEE_OTHER);
            } catch (HandlerFailedException $exception) {
                $previous = $exception->getPrevious();

                if ($previous instanceof PrivateOwnerMustConfirmLink) {
                    $mustConfirm = true;
                } elseif ($previous instanceof GalleryLimitReached) {
                    // Two tabs at the cap at once: the second one meets the lock
                    $lock = $this->galleryMembershipCap->lockOf($owner->playerId, $previous->cap, false);
                } elseif ($previous instanceof GalleryFull) {
                    $this->logger->info('A new gallery was asked to hold more than a gallery may', ['exception' => $previous]);
                    $this->addFlash('warning', $this->translator->trans('gallery.flash.full'));
                } else {
                    throw $exception;
                }
            }
        }

        $status = $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;
        // The finishes that really go in, and the N of the private owner's warning (D5): what a guest with the link
        // would see of them - only asked when "Add to gallery" picked some
        [$resultsCount, $shownPhotos] = $resultIds === [] ? [0, 0] : $this->getGalleryEligibleResults->countsForNewGallery($owner->playerId, $resultIds);

        return GalleryOwnerRequest::ownersOnly($this->render($isModal ? 'gallery/_form_modal.html.twig' : 'gallery/form_page.html.twig', [
            'form' => $form,
            'form_action' => $formAction,
            'editing' => false,
            'gallery_title' => null,
            'lock' => $lock,
            'albums' => $albums,
            'results_count' => $resultsCount,
            'shown_photos' => $shownPhotos,
            'must_confirm' => $mustConfirm,
            'owner_is_private' => $owner->isPrivateProfile,
            'link' => GalleryVisibility::Link,
        ], new Response(status: $status)));
    }
}
