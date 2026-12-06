<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CopyPhotos;

use SpeedPuzzling\Web\Controller\MyData\MyDataController;
use SpeedPuzzling\Web\Exceptions\CollectionItemNotFound;
use SpeedPuzzling\Web\Services\BrowserImageSummary;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotoAttacher;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotosAnswer;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A photo the section's script uploaded in the background (assets/photo_upload.js, docs/features/photo-uploads/README.md)
 * is attached by its token: restored from the PhotoStash for the signed-in player only (PhotoStash::restore() - the
 * multiscan recipe), added through AddCopyPhoto with what the browser read from it before shrinking it, and **its
 * stash entry let go at once** (PhotoStash::discard() - the stash holds PhotoStash::MAX_PER_PLAYER photos per player,
 * shared with the add-result form's kept photos). A refused photo is let go too; one that could not be stored stays,
 * so trying again works.
 *
 * A token that is not there (any more) is no error: the attach was sent again after its answer got lost - the photo
 * is in the section already - or it expired. The section is answered with a note.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AttachCopyPhotoController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'copy_photos';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PhotoStash $photoStash,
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
        path: '/{_locale}/your-copy/{collectionItemId}/photos/attach',
        name: 'copy_photos_attach',
        requirements: ['_locale' => MyDataController::LOCALES, 'collectionItemId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $collectionItemId): Response
    {
        $player = $this->enabled ? $this->retrieveLoggedUserProfile->getProfile() : null;

        if ($player === null) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return $this->copyPhotosAnswer->answer($request, $collectionItemId, 'copy_photos.error.expired', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $token = $request->request->getString('photo_token');
        $photo = PhotoStash::isToken($token) ? $this->photoStash->restore($token, $player->playerId) : null;

        if ($photo === null) {
            return $this->copyPhotosAnswer->answer($request, $collectionItemId, 'copy_photos.error.photo_gone');
        }

        $browserMetadata = BrowserImageSummary::fromJson($request->request->getString('photo_metadata'))
            ?? $this->photoStash->browserMetadata($token, $player->playerId);

        try {
            $refusal = $this->copyPhotoAttacher->attach($collectionItemId, $player->playerId, $photo, $browserMetadata);
        } catch (CollectionItemNotFound $notFound) {
            $this->photoStash->discard($token, $player->playerId);

            throw $notFound;
        }

        if ($refusal !== CopyPhotoAttacher::NOT_SAVED) {
            $this->photoStash->discard($token, $player->playerId);
        }

        if ($refusal !== null) {
            // Not stored (storage or database down): 503 - the script keeps the photo's tile and offers "Try again"
            $status = $refusal === CopyPhotoAttacher::NOT_SAVED ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_UNPROCESSABLE_ENTITY;

            return $this->copyPhotosAnswer->answer($request, $collectionItemId, $refusal, $status);
        }

        return $this->copyPhotosAnswer->answer($request, $collectionItemId);
    }
}
