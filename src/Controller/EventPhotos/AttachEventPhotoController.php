<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventPhotos;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Rfc4122\FieldsInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\EventPhotoLimitReached;
use SpeedPuzzling\Web\Exceptions\EventPhotoRejected;
use SpeedPuzzling\Web\Exceptions\EventPhotoRightsNotConfirmed;
use SpeedPuzzling\Web\Exceptions\EventPhotoUploadNotFound;
use SpeedPuzzling\Web\Message\AddEventPhoto;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\BrowserImageSummary;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosFeature;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EventPhotoKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * One photo the Official tab's script uploaded in the background (assets/controllers/event_photos_upload_controller.js,
 * docs/features/galleries.md §4.4) is attached by its token as soon as its upload finished: AddEventPhoto, which restores
 * the upload for this player only, stores the event's own JPEG and **lets the upload go at once** - so an organiser's
 * 200 photos never hold more than the script's few running uploads in the stash (PhotoStash::MAX_PER_PLAYER).
 *
 * The event's team only (CompetitionEditVoter::COMPETITION_EDIT - also of a draft, its photos show once it is public):
 * anybody else gets "not found" and their upload is let go. The page's token comes as the `X-CSRF-Token` header (the
 * team's page, signed in - a session token like Hide / Show again). The photo's id is the browser's (`photo_id`, a
 * UUIDv7 made once per photo): an attach sent again after its answer got lost is answered 201 again, the photo added
 * once. Answers JSON: 201 `{photoId}`, or `{error}` - 422
 * `rights` / `limit` / `unreadable` / `gone`, 429 `too_many` (`event_photo_upload_official`, per player), 503
 * `not_saved` (object storage or the database failed - nothing stored, the upload kept: "Try again" sends it once more).
 */
final class AttachEventPhotoController extends AbstractController
{
    public function __construct(
        readonly private EventPhotosFeature $eventPhotosFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PhotoStash $photoStash,
        readonly private MessageBusInterface $messageBus,
        readonly private RateLimiterFactoryInterface $eventPhotoUploadOfficialLimiter,
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/fotky-eventu/{competitionId}/pripojit',
            'en' => '/en/event-photos/{competitionId}/attach',
            'es' => '/es/event-photos/{competitionId}/attach',
            'ja' => '/ja/event-photos/{competitionId}/attach',
            'fr' => '/fr/event-photos/{competitionId}/attach',
            'de' => '/de/event-photos/{competitionId}/attach',
        ],
        name: 'event_photo_attach',
        requirements: ['competitionId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $profile = $this->eventPhotosFeature->isEnabled() ? $this->retrieveLoggedUserProfile->getProfile() : null;

        if ($profile === null) {
            throw $this->createNotFoundException();
        }

        $token = $request->request->getString('photo_token');

        if ($this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId) === false) {
            // Nothing this upload can become here
            $this->photoStash->discard($token, $profile->playerId);

            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(AbstractEventResultPhotosVisibilityController::csrfTokenId($competitionId), (string) $request->headers->get('X-CSRF-Token', '')) === false) {
            return self::refuse('expired', Response::HTTP_FORBIDDEN);
        }

        if ($this->eventPhotoUploadOfficialLimiter->create($profile->playerId)->consume()->isAccepted() === false) {
            return self::refuse('too_many', Response::HTTP_TOO_MANY_REQUESTS);
        }

        $browserMetadata = BrowserImageSummary::fromJson($request->request->getString('photo_metadata'))
            ?? (PhotoStash::isToken($token) ? $this->photoStash->browserMetadata($token, $profile->playerId) : null);
        $photoId = self::photoIdFromBrowser($request->request->getString('photo_id')) ?? Uuid::uuid7()->toString();

        try {
            $this->messageBus->dispatch(new AddEventPhoto(
                photoId: $photoId,
                competitionId: $competitionId,
                playerId: $profile->playerId,
                kind: EventPhotoKind::Official,
                stashToken: $token,
                rightsConfirmed: $request->request->getString('rights') === '1',
                browserMetadata: $browserMetadata,
            ));
        } catch (EventPhotoRightsNotConfirmed) {
            return self::refuse('rights', Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (EventPhotoLimitReached) {
            return self::refuse('limit', Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (EventPhotoRejected) {
            return self::refuse('unreadable', Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (EventPhotoUploadNotFound) {
            return self::refuse('gone', Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (HandlerFailedException $exception) {
            // Object storage or the database failing - nothing was recorded, the upload is kept for "Try again"
            $this->logger->warning('An event photo could not be stored', [
                'exception' => $exception,
            ]);

            return self::refuse('not_saved', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return new JsonResponse(['photoId' => $photoId], Response::HTTP_CREATED);
    }

    /**
     * The id the browser made for this photo once (assets/uuid_v7.js) and sends with every attach of it - so an attach
     * whose answer got lost is answered "added" when tried again, never added twice (AddEventPhotoHandler). A UUIDv7
     * only, else the server makes one.
     */
    private static function photoIdFromBrowser(string $photoId): null|string
    {
        if (Uuid::isValid($photoId) === false) {
            return null;
        }

        $fields = Uuid::fromString(strtolower($photoId))->getFields();

        return $fields instanceof FieldsInterface && $fields->getVersion() === 7 ? strtolower($photoId) : null;
    }

    private static function refuse(string $error, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $error], $status);
    }
}
