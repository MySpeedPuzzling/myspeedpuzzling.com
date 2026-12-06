<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CopyPhotos;

use SpeedPuzzling\Web\Controller\MyData\MyDataController;
use SpeedPuzzling\Web\Exceptions\CopyPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidCopyPhotoCaption;
use SpeedPuzzling\Web\Message\CaptionCopyPhoto;
use SpeedPuzzling\Web\Services\CopyPhotos\CopyPhotosAnswer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The caption of a photo (`caption`, empty = none). A caption that can not be kept (too long, control characters)
 * changes nothing and comes back in its field with the reason (422). Somebody else's photo is "not found".
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class CaptionCopyPhotoController extends AbstractController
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
        path: '/{_locale}/your-copy/{collectionItemId}/photos/{copyPhotoId}/caption',
        name: 'copy_photos_caption',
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

        $caption = $request->request->getString('caption');

        try {
            $this->messageBus->dispatch(new CaptionCopyPhoto($collectionItemId, $copyPhotoId, $player->playerId, $caption));
        } catch (InvalidCopyPhotoCaption) {
            return $this->copyPhotosAnswer->answer($request, $collectionItemId, 'copy_photos.error.caption', Response::HTTP_UNPROCESSABLE_ENTITY, [
                'caption_error' => ['photo_id' => strtolower($copyPhotoId), 'value' => mb_substr(mb_scrub($caption, 'UTF-8'), 0, 500)],
            ]);
        }

        return $this->copyPhotosAnswer->answer($request, $collectionItemId);
    }
}
