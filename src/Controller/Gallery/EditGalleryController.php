<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use SpeedPuzzling\Web\FormData\GalleryFormData;
use SpeedPuzzling\Web\FormType\GalleryFormType;
use SpeedPuzzling\Web\Message\EditGallery;
use SpeedPuzzling\Web\Repository\GalleryRepository;
use SpeedPuzzling\Web\Value\GalleryLock;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Edit gallery" (docs/features/galleries.md §6.1): an album's title and description in the modal (who sees it is the
 * sharing card of `my_gallery`). Keyed by the gallery id, the owner's only - anybody else's id is the one 404.
 */
final class EditGalleryController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private GalleryRepository $galleryRepository,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-galleries/{galleryId}/edit',
        name: 'gallery_edit',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'galleryId' => '[0-9a-fA-F-]{36}'],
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

        $gallery = $this->galleryRepository->getAlbumOwnedBy($galleryId, $owner->playerId);
        $isModal = $request->headers->get('Turbo-Frame') === 'modal-frame';
        $formAction = $this->generateUrl('gallery_edit', ['galleryId' => $gallery->id->toString()]);

        $data = new GalleryFormData();
        $data->title = $gallery->title;
        $data->description = $gallery->description;
        $form = $this->createForm(GalleryFormType::class, $data, ['action' => $formAction]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->galleryOwnerRequest->limitWrite($owner);
            $this->messageBus->dispatch(new EditGallery($gallery->id->toString(), $owner->playerId, (string) $data->title, $data->description));
            $this->addFlash('success', $this->translator->trans('gallery.flash.saved'));

            if ($isModal && $request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
                $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                return $this->render('gallery/_saved_stream.html.twig', ['visit' => null]);
            }

            return $this->redirectToRoute('my_gallery', ['galleryId' => $gallery->id->toString()], Response::HTTP_SEE_OTHER);
        }

        return GalleryOwnerRequest::ownersOnly($this->render($isModal ? 'gallery/_form_modal.html.twig' : 'gallery/form_page.html.twig', [
            'form' => $form,
            'form_action' => $formAction,
            'editing' => true,
            'gallery_title' => $gallery->title,
            'lock' => GalleryLock::Open,
            'albums' => 0,
            'results_count' => 0,
            'must_confirm' => false,
            'owner_is_private' => $owner->isPrivateProfile,
            'link' => GalleryVisibility::Link,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK)));
    }
}
