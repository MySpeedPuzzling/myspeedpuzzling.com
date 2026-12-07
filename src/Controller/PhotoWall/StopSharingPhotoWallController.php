<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PhotoWall;

use SpeedPuzzling\Web\Message\StopSharingPhotoWall;
use SpeedPuzzling\Web\Services\Gallery\GalleriesFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Stop sharing" the photo wall (docs/features/galleries.md §4.1): the link answers 404 at once
 */
final class StopSharingPhotoWallController extends AbstractController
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
            'cs' => '/sdilet-moje-fotky/zastavit',
            'en' => '/en/share-my-photos/stop',
            'es' => '/es/compartir-mis-fotos/detener',
            'ja' => '/ja/写真を共有/停止',
            'fr' => '/fr/partager-mes-photos/arreter',
            'de' => '/de/meine-fotos-teilen/beenden',
        ],
        name: 'photo_wall_stop',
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

        $this->messageBus->dispatch(new StopSharingPhotoWall($owner->playerId));
        $this->addFlash('success', $this->translator->trans('photo_wall.flash.stopped'));

        return $this->redirectToRoute('photo_wall', status: Response::HTTP_SEE_OTHER);
    }
}
