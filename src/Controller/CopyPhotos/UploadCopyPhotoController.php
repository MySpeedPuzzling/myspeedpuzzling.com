<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CopyPhotos;

use SpeedPuzzling\Web\Controller\MyData\MyDataController;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Services\BrowserImageSummary;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotoAttacher;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotosAnswer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A photo of the copy sent as a file (`photo`, multipart): the section's form without JavaScript, and its script when
 * the background upload can not work (the kill switch DIRECT_PHOTO_UPLOADS, a store the browser can not reach, a
 * refused start) - the same AddCopyPhoto as an attach by token (CopyPhotoAttacher). `photo_metadata` = what the
 * browser read from the photo before it shrank it, when it did.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class UploadCopyPhotoController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CopyPhotoAttacher $copyPhotoAttacher,
        readonly private CopyPhotosAnswer $copyPhotosAnswer,
        #[Autowire(param: 'copyPhotos')]
        readonly private bool $enabled,
    ) {
    }

    /**
     * @throws CollectionItemNotFound
     */
    #[Route(
        path: '/{_locale}/your-copy/{collectionItemId}/photos/upload',
        name: 'copy_photos_upload',
        requirements: ['_locale' => MyDataController::LOCALES, 'collectionItemId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $collectionItemId): Response
    {
        $player = $this->enabled ? $this->retrieveLoggedUserProfile->getProfile() : null;

        if ($player === null) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(AttachCopyPhotoController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return $this->copyPhotosAnswer->answer($request, $collectionItemId, 'copy_photos.error.expired', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $photo = $request->files->get('photo');

        if (!$photo instanceof UploadedFile) {
            return $this->copyPhotosAnswer->answer($request, $collectionItemId, 'copy_photos.error.no_photo', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $refusal = $this->copyPhotoAttacher->attach(
            $collectionItemId,
            $player->playerId,
            $photo,
            BrowserImageSummary::fromJson($request->request->getString('photo_metadata')),
        );

        if ($refusal !== null) {
            // Not stored (storage or database down): 503 - the script keeps the photo's tile and offers "Try again"
            $status = $refusal === CopyPhotoAttacher::NOT_SAVED ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->copyPhotosAnswer->answer($request, $collectionItemId, $refusal, $status);
        }

        return $this->copyPhotosAnswer->answer($request, $collectionItemId);
    }
}
