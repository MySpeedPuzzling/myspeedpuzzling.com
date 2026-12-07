<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PhotoWall;

use SpeedPuzzling\Web\Message\ResetPhotoWallLink;
use SpeedPuzzling\Web\Services\Gallery\GalleriesFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Reset link" of the photo wall (docs/features/galleries.md §4.1): a new link, the old one (and its card) answers 404
 */
final class ResetPhotoWallLinkController extends AbstractController
{
    public function __construct(
        readonly private GalleriesFeature $galleriesFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sdilet-moje-fotky/novy-odkaz',
            'en' => '/en/share-my-photos/reset-link',
            'es' => '/es/compartir-mis-fotos/nuevo-enlace',
            'ja' => '/ja/写真を共有/新しいリンク',
            'fr' => '/fr/partager-mes-photos/nouveau-lien',
            'de' => '/de/meine-fotos-teilen/neuer-link',
        ],
        name: 'photo_wall_reset_link',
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

        // A wall never shared has no link to reset (GalleryNotFound, a 404)
        $this->messageBus->dispatch(new ResetPhotoWallLink($owner->playerId));
        $this->addFlash('success', $this->translator->trans('photo_wall.flash.reset'));

        return $this->redirectToRoute('photo_wall', status: Response::HTTP_SEE_OTHER);
    }
}
