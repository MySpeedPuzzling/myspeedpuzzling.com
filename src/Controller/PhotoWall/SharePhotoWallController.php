<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PhotoWall;

use SpeedPuzzling\Web\Exceptions\PrivateOwnerMustConfirmLink;
use SpeedPuzzling\Web\Message\SharePhotoWall;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Services\Gallery\GalleriesFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Share my photos" / "Use the old link again" / Confirm a Paused link (docs/features/galleries.md §4.1, §6.7). Back on
 * the page the link waits with Share and Copy, so the system share sheet opens from a second, live tap (a browser refuses
 * navigator.share after a round trip). A private player's form carries the warning's confirmation
 * (`privateOwnerConfirmed=1`, the warning dialog of the page) - without it nothing changes.
 */
final class SharePhotoWallController extends AbstractController
{
    public function __construct(
        readonly private GalleriesFeature $galleriesFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private GetGallery $getGallery,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sdilet-moje-fotky/sdilet',
            'en' => '/en/share-my-photos/share',
            'es' => '/es/compartir-mis-fotos/compartir',
            'ja' => '/ja/写真を共有/共有',
            'fr' => '/fr/partager-mes-photos/partager',
            'de' => '/de/meine-fotos-teilen/teilen',
        ],
        name: 'photo_wall_share',
        methods: ['POST'],
    )]
    public function __invoke(Request $request): Response
    {
        if ($this->galleriesFeature->isEnabled() === false) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_REMEMBERED');

        if ($this->isCsrfTokenValid(PhotoWallController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $owner = $this->retrieveLoggedUserProfile->getProfile();

        if ($owner === null) {
            return $this->redirectToRoute('my_profile');
        }

        try {
            $this->messageBus->dispatch(new SharePhotoWall(
                $owner->playerId,
                privateOwnerConfirmed: $request->request->getBoolean('privateOwnerConfirmed'),
                reuseOldLink: $request->request->getBoolean('reuseOldLink'),
            ));
        } catch (HandlerFailedException $exception) {
            if (!$exception->getPrevious() instanceof PrivateOwnerMustConfirmLink) {
                throw $exception;
            }

            $this->addFlash('warning', $this->translator->trans('photo_wall.flash.must_confirm'));

            return $this->redirectToRoute('photo_wall', status: Response::HTTP_SEE_OTHER);
        }

        // Hidden by moderators (G3): sharing changes nothing for others - the page says so instead of "shared"
        $hidden = $this->getGallery->photoWallOf($owner->playerId)?->hiddenByModerators === true;
        $this->addFlash($hidden ? 'warning' : 'success', $this->translator->trans($hidden ? 'photo_wall.hidden_by_moderators' : 'photo_wall.flash.shared'));

        return $this->redirectToRoute('photo_wall', status: Response::HTTP_SEE_OTHER);
    }
}
