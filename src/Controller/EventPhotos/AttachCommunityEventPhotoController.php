<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventPhotos;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\EventCommunityUploadsClosed;
use SpeedPuzzling\Web\Exceptions\EventPhotoLimitReached;
use SpeedPuzzling\Web\Exceptions\EventPhotoRejected;
use SpeedPuzzling\Web\Exceptions\EventPhotoRightsNotConfirmed;
use SpeedPuzzling\Web\Exceptions\EventPhotoUploadNotFound;
use SpeedPuzzling\Web\Message\AddEventPhoto;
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
 * One photo a player uploaded in the background on an event's Community tab (docs/features/galleries.md §4.4, E3) is
 * attached by its token as soon as its upload finished - the Official attach's flow (AttachEventPhotoController: the
 * same script, AddEventPhoto restores the upload for this player only and lets it go at once, the photo's id is the
 * browser's so an attach sent again is the same photo), for any signed-in player:
 * - Community uploads off (EVENT_COMMUNITY_UPLOADS, or event photos off), a guest, an event that is not publicly
 *   visible: not found, the upload let go. Always open otherwise - no closed state, no word about secret puzzles (Q 3);
 *   a photo uploaded while a round keeps a puzzle's picture back waits for the reveal (EventPhotosHold).
 * - The page's token is the player's own (`X-CSRF-Token`, AbstractEventResultPhotosVisibilityController::uploadTokenId()).
 * - At most EventPhotoLimits::COMMUNITY_PER_PLAYER_PER_EVENT photos per player and event (`limit`), 30 an hour
 *   (`event_photo_upload_community`, per player - `too_many`).
 *
 * Answers JSON like the Official attach: 201 `{photoId}`, or `{error}` - 422 `rights` / `limit` / `unreadable` / `gone`,
 * 429 `too_many`, 403 `expired`, 503 `not_saved`.
 */
final class AttachCommunityEventPhotoController extends AbstractController
{
    public function __construct(
        readonly private EventPhotosFeature $eventPhotosFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PhotoStash $photoStash,
        readonly private MessageBusInterface $messageBus,
        readonly private RateLimiterFactoryInterface $eventPhotoUploadCommunityLimiter,
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/fotky-eventu/{competitionId}/komunita/pripojit',
            'en' => '/en/event-photos/{competitionId}/community/attach',
            'es' => '/es/event-photos/{competitionId}/community/attach',
            'ja' => '/ja/event-photos/{competitionId}/community/attach',
            'fr' => '/fr/event-photos/{competitionId}/community/attach',
            'de' => '/de/event-photos/{competitionId}/community/attach',
        ],
        name: 'event_photo_attach_community',
        requirements: ['competitionId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            throw $this->createNotFoundException();
        }

        $token = $request->request->getString('photo_token');

        if ($this->eventPhotosFeature->areCommunityUploadsEnabled() === false) {
            // Let the player's own upload go (discard() takes only their tokens) - nothing will ever attach it
            $this->photoStash->discard($token, $profile->playerId);

            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(AbstractEventResultPhotosVisibilityController::uploadTokenId($competitionId), (string) $request->headers->get('X-CSRF-Token', '')) === false) {
            return self::refuse('expired', Response::HTTP_FORBIDDEN);
        }

        if ($this->eventPhotoUploadCommunityLimiter->create($profile->playerId)->consume()->isAccepted() === false) {
            return self::refuse('too_many', Response::HTTP_TOO_MANY_REQUESTS);
        }

        $browserMetadata = BrowserImageSummary::fromJson($request->request->getString('photo_metadata'))
            ?? (PhotoStash::isToken($token) ? $this->photoStash->browserMetadata($token, $profile->playerId) : null);
        $photoId = AttachEventPhotoController::photoIdFromBrowser($request->request->getString('photo_id')) ?? Uuid::uuid7()->toString();

        try {
            $this->messageBus->dispatch(new AddEventPhoto(
                photoId: $photoId,
                competitionId: $competitionId,
                playerId: $profile->playerId,
                kind: EventPhotoKind::Community,
                stashToken: $token,
                rightsConfirmed: $request->request->getString('rights') === '1',
                browserMetadata: $browserMetadata,
            ));
        } catch (EventCommunityUploadsClosed) {
            // The handler let the upload go
            throw $this->createNotFoundException();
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
            $this->logger->warning('A community event photo could not be stored', [
                'exception' => $exception,
            ]);

            return self::refuse('not_saved', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return new JsonResponse(['photoId' => $photoId], Response::HTTP_CREATED);
    }

    private static function refuse(string $error, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $error], $status);
    }
}
