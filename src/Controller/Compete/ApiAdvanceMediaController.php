<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineMediaConsentWithdrawn;
use SpeedPuzzling\Web\Exceptions\OnlineMediaPendingLimitReached;
use SpeedPuzzling\Web\Exceptions\OnlineMediaQuotaExceeded;
use SpeedPuzzling\Web\Message\RegisterAdvanceMedia;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Value\CanonicalUuid;
use SpeedPuzzling\Web\Value\OnlineEntryQuota;
use SpeedPuzzling\Web\Value\OnlineEventInput;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A presigned upload for a picture of a solve recorded in advance (RegisterAdvanceMedia) - the answer of
 * `compete_api_media`, so the same outbox uploads it (assets/online/media_outbox.js)
 */
final class ApiAdvanceMediaController extends AbstractController
{
    public function __construct(
        private readonly AdvanceRunApi $advanceRunApi,
        private readonly OnlineParticipantApi $api,
        private readonly MessageBusInterface $messageBus,
        private readonly OnlineMediaStorage $onlineMediaStorage,
    ) {
    }

    #[Route(path: '/api/compete/{token}/advance/{roundId}/media', name: 'compete_api_advance_media', methods: ['POST'])]
    public function __invoke(Request $request, string $token, string $roundId): JsonResponse
    {
        $access = $this->advanceRunApi->admit($request, $token, $roundId);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $refusal = $this->api->admitMedia($token);

        if ($refusal !== null) {
            return $refusal;
        }

        $body = $access->body;
        $kind = is_string($body['kind'] ?? null) ? OnlineMediaKind::tryFrom($body['kind']) : null;

        if ($kind === null || in_array($kind, [OnlineMediaKind::Start, OnlineMediaKind::TimelapseChunk, OnlineMediaKind::Button, OnlineMediaKind::End], true) === false) {
            return $this->api->error('media_kind_unknown', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $timelapse = $kind === OnlineMediaKind::TimelapseChunk;
        $bytes = self::integer($body['bytes'] ?? null);

        if ($bytes !== null && $bytes > ($timelapse ? OnlineEntryQuota::MAX_TIMELAPSE_CHUNK_BYTES : OnlineEntryQuota::MAX_MEDIA_BYTES)) {
            return $this->api->error('media_too_large', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $runId = $access->runId();
        $takenMs = self::integer($body['takenMs'] ?? null);
        $relatedEventId = $body['relatedEventId'] ?? null;
        $contentType = $timelapse ? ApiMediaController::BURST_CONTENT_TYPE : ApiMediaController::PHOTO_CONTENT_TYPE;

        if (
            $runId === null
            || $bytes === null
            || $bytes < 1
            || ($body['contentType'] ?? $contentType) !== $contentType
            || $takenMs === null
            || $takenMs < OnlineEventInput::MIN_CLIENT_MS
            || $takenMs > OnlineEventInput::MAX_CLIENT_MS
            || ($relatedEventId !== null && CanonicalUuid::isValid($relatedEventId) === false)
        ) {
            return $this->advanceRunApi->invalid();
        }

        $superseded = is_array($body['previousFailure'] ?? null) ? ($body['previousFailure']['mediaId'] ?? null) : null;

        try {
            $envelope = $this->messageBus->dispatch(new RegisterAdvanceMedia(
                mediaId: Uuid::uuid7()->toString(),
                competitionId: $access->competitionId,
                roundId: $access->roundId,
                participantId: $access->participant->id->toString(),
                runId: $runId,
                kind: $kind,
                takenMs: $takenMs,
                bytes: $bytes,
                contentType: $contentType,
                relatedEventId: is_string($relatedEventId) ? strtolower($relatedEventId) : null,
                supersededMediaId: is_string($superseded) && CanonicalUuid::isValid($superseded) ? strtolower($superseded) : null,
            ));
        } catch (OnlineAdvanceRefused | OnlineAdvanceRunNotFound $refused) {
            return $this->advanceRunApi->refused($access, $refused);
        } catch (OnlineMediaConsentWithdrawn) {
            return $this->api->error('media_consent_withdrawn', JsonResponse::HTTP_CONFLICT);
        } catch (OnlineMediaQuotaExceeded) {
            return $this->api->error('media_quota_exceeded', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        } catch (OnlineMediaPendingLimitReached) {
            return $this->api->error('too_many_pending_media', JsonResponse::HTTP_TOO_MANY_REQUESTS, [
                'Retry-After' => (string) OnlineEntryQuota::PENDING_MEDIA_RETRY_AFTER_SECONDS,
            ]);
        }

        $media = $envelope->last(HandledStamp::class)?->getResult();
        assert($media instanceof OnlineEntryMedia);
        $upload = $this->onlineMediaStorage->presignPut($media);

        return $this->api->json([
            'mediaId' => $media->id->toString(),
            'store' => $upload->store->value,
            'method' => 'PUT',
            'url' => $upload->url,
            'headers' => $upload->headers,
            'expiresAtMs' => $upload->expiresAtMs,
        ]);
    }

    private static function integer(mixed $value): null|int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < 2 ** 53 ? (int) $value : null;
    }
}
