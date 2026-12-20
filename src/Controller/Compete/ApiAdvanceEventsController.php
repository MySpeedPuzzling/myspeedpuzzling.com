<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Message\RecordAdvanceRunEvents;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Value\OnlineEventInput;
use SpeedPuzzling\Web\Value\OnlineHeartbeat;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The event outbox of a solve recorded in advance (RecordAdvanceRunEvents): `{deviceId, runId, events}` →
 * `{acks, refused}`, the answers of `compete_api_events`
 */
final class ApiAdvanceEventsController extends AbstractController
{
    public function __construct(
        private readonly AdvanceRunApi $advanceRunApi,
        private readonly OnlineParticipantApi $api,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/api/compete/{token}/advance/{roundId}/events', name: 'compete_api_advance_events', methods: ['POST'])]
    public function __invoke(Request $request, string $token, string $roundId): JsonResponse
    {
        $access = $this->advanceRunApi->admit($request, $token, $roundId);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $refusal = $this->api->admitEvents($token);

        if ($refusal !== null) {
            return $refusal;
        }

        $runId = $access->runId();
        $deviceId = OnlineHeartbeat::deviceId($access->body['deviceId'] ?? null);
        $events = $access->body['events'] ?? null;

        if ($runId === null || $deviceId === null || !is_array($events) || !array_is_list($events)) {
            return $this->advanceRunApi->invalid();
        }

        if (count($events) > ApiEventsController::MAX_EVENTS) {
            return $this->api->error('too_many_events', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        /** @var list<array<string, mixed>> $events - anything else than an object is refused one by one (OnlineEventInput) */
        $events = array_map(static fn (mixed $event): array => is_array($event) ? $event : [], $events);

        try {
            $envelope = $this->messageBus->dispatch(new RecordAdvanceRunEvents(
                $access->competitionId,
                $access->roundId,
                $access->participant->id->toString(),
                $runId,
                $deviceId,
                $events,
            ));
        } catch (OnlineAdvanceRunNotFound $refused) {
            return $this->advanceRunApi->refused($access, $refused);
        } catch (UniqueConstraintViolationException $e) {
            $this->logger->info('Events of a solve in advance stored by another request at the same time - the phone sends them again', ['exception' => $e]);

            return $this->api->error('retry', JsonResponse::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '1']);
        }

        /** @var array{acks: list<string>, refused: list<array{id: null|string, reason: string}>} $recorded */
        $recorded = $envelope->last(HandledStamp::class)?->getResult();

        return $this->api->json($recorded);
    }
}
