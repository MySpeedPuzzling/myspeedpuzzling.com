<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CopyPhotos;

use SpeedPuzzling\Web\Controller\MyData\MyDataController;
use SpeedPuzzling\Web\Exceptions\CopyPhotoNotFound;
use SpeedPuzzling\Web\Message\MoveCopyPhoto;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotosAnswer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CopyPhotoMove;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Move left" / "Move right" of a photo's ⋯ menu (`direction`). Somebody else's photo is "not found".
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class MoveCopyPhotoController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private CopyPhotosAnswer $copyPhotosAnswer,
        #[Autowire(param: 'copyPhotos')]
        readonly private bool $enabled,
    ) {
    }

    /**
     * @throws CopyPhotoNotFound
     */
    #[Route(
        path: '/{_locale}/your-copy/{collectionItemId}/photos/{copyPhotoId}/move',
        name: 'copy_photos_move',
        requirements: ['_locale' => MyDataController::LOCALES, 'collectionItemId' => Requirement::UID_RFC4122, 'copyPhotoId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $collectionItemId, string $copyPhotoId): Response
    {
        $player = $this->enabled ? $this->retrieveLoggedUserProfile->getProfile() : null;

        if ($player === null) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(AttachCopyPhotoController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return $this->copyPhotosAnswer->answer($request, $collectionItemId, 'copy_photos.error.expired', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $direction = CopyPhotoMove::tryFrom($request->request->getString('direction'));

        if ($direction !== null) {
            $this->messageBus->dispatch(new MoveCopyPhoto($collectionItemId, $copyPhotoId, $player->playerId, $direction));
        }

        return $this->copyPhotosAnswer->answer($request, $collectionItemId);
    }
}
