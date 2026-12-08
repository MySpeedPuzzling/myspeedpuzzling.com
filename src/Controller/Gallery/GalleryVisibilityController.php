<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Gallery;

use SpeedPuzzling\Web\Services\Gallery\GalleryOwnerRequest;
use SpeedPuzzling\Web\Exceptions\PrivateOwnerMustConfirmLink;
use SpeedPuzzling\Web\Message\ChangeGalleryVisibility;
use SpeedPuzzling\Web\Query\GetGalleryShareReadiness;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Who sees an album (docs/features/galleries.md §4.1, §6.7) - the buttons of the sharing card on `my_gallery`: Only me /
 * Chosen people / Anyone with the link / On my profile, Stop sharing, Use the old link again, Confirm a Paused link.
 * Back on the page the link waits with Share and Copy, so the system share sheet opens from a second, live tap. A
 * private player's link carries the warning's confirmation (`privateOwnerConfirmed=1`, the warning dialog of the page)
 * - without it nothing changes.
 *
 * Where it goes back to: "Chosen people" (and the switch on the people's page, `return=sharing`) to `gallery_sharing`,
 * where the owner chooses them; a shared album holding finishes only the owner sees to `my_gallery?prompt=1` - "Show
 * these photos to others?" opens there (§4.1 "The prompt"); anything else to `my_gallery`.
 */
final class GalleryVisibilityController extends AbstractController
{
    public function __construct(
        readonly private GalleryOwnerRequest $galleryOwnerRequest,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GetGalleryShareReadiness $getGalleryShareReadiness,
    ) {
    }

    #[Route(
        path: '/{_locale}/my-galleries/{galleryId}/visibility',
        name: 'gallery_visibility',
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
        $visibility = GalleryVisibility::tryFrom($request->request->getString('visibility'));

        if ($visibility === null || in_array($visibility, GalleryVisibility::offeredForAlbums(), true) === false) {
            throw new BadRequestHttpException();
        }

        try {
            $this->messageBus->dispatch(new ChangeGalleryVisibility(
                $galleryId,
                $owner->playerId,
                $visibility,
                privateOwnerConfirmed: $request->request->getBoolean('privateOwnerConfirmed'),
                reuseOldLink: $request->request->getBoolean('reuseOldLink'),
            ));

            $this->addFlash('success', $this->translator->trans(match ($visibility) {
                GalleryVisibility::Link => 'gallery.flash.shared',
                GalleryVisibility::Chosen => 'gallery.flash.chosen',
                GalleryVisibility::Profile => 'gallery.flash.on_profile',
                GalleryVisibility::OnlyMe => 'gallery.flash.stopped',
            }));
        } catch (HandlerFailedException $exception) {
            if (!$exception->getPrevious() instanceof PrivateOwnerMustConfirmLink) {
                throw $exception;
            }

            $this->addFlash('warning', $this->translator->trans('photo_wall.flash.must_confirm'));

            return $this->redirectToRoute('my_gallery', ['galleryId' => strtolower($galleryId)], Response::HTTP_SEE_OTHER);
        }

        if ($visibility === GalleryVisibility::Chosen || $request->request->getString('return') === 'sharing') {
            return $this->redirectToRoute('gallery_sharing', ['galleryId' => strtolower($galleryId)], Response::HTTP_SEE_OTHER);
        }

        $prompt = $visibility->isShared() && $this->getGalleryShareReadiness->of($galleryId, $owner->playerId)->hasSwitchable();

        return $this->redirectToRoute('my_gallery', $prompt ? ['galleryId' => strtolower($galleryId), 'prompt' => 1] : ['galleryId' => strtolower($galleryId)], Response::HTTP_SEE_OTHER);
    }
}
