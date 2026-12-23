<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineEntryEvent;
use SpeedPuzzling\Web\Exceptions\OnlineEntryEventNotFound;
use SpeedPuzzling\Web\Query\OnlineFinishPictureFacts;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineFinishPictures;

readonly final class OnlineEntryEventRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws OnlineEntryEventNotFound
     */
    public function get(string $eventId): OnlineEntryEvent
    {
        if (!Uuid::isValid($eventId)) {
            throw new OnlineEntryEventNotFound();
        }

        $event = $this->entityManager->find(OnlineEntryEvent::class, $eventId);

        return $event ?? throw new OnlineEntryEventNotFound();
    }

    /**
     * Which of the given event ids are stored already (any entry) - an event sent again is acknowledged, never stored
     * twice. Ids that are no UUID are left out.
     *
     * @param list<string> $eventIds
     * @return list<string> lower-case
     */
    public function existingIds(array $eventIds): array
    {
        $eventIds = array_values(array_unique(array_map(
            strtolower(...),
            array_filter($eventIds, static fn (string $id): bool => Uuid::isValid($id)),
        )));

        if ($eventIds === []) {
            return [];
        }

        /** @var list<string> $existing */
        $existing = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id::text FROM online_entry_event WHERE id IN (:ids)',
            ['ids' => $eventIds],
            ['ids' => ArrayParameterType::STRING],
        );

        return $existing;
    }

    /**
     * The data of a device's last `device.ready` on an online entry - in the order the server got them (then the phone's,
     * as the review replays them: OnlineReviewAssessment::replayReadies()) - null when it sent none
     * (OnlineAutoReadyRule: was the device holding the entry ready by itself, without its camera?)
     *
     * @return null|array<string, mixed>
     */
    public function lastReadyOf(string $onlineEntryId, string $deviceId): null|array
    {
        if (!Uuid::isValid($onlineEntryId)) {
            return null;
        }

        $payload = $this->entityManager->getConnection()->fetchOne(
            'SELECT payload FROM online_entry_event WHERE online_entry_id = :onlineEntryId AND device_id = :deviceId AND type = :type ORDER BY received_at_ms DESC, client_ms DESC LIMIT 1',
            ['onlineEntryId' => $onlineEntryId, 'deviceId' => $deviceId, 'type' => OnlineEventType::DeviceReady->value],
        );

        if (!is_string($payload)) {
            return null;
        }

        $data = json_decode($payload, true);

        if (!is_array($data)) {
            return null;
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * How many events of each type an online entry has from a moment on (its round's current run: from the start of the
     * round clock - an earlier run's events stay stored and are not counted)
     *
     * @return array<string, int> OnlineEventType value => count, types without an event left out
     */
    public function typeCounts(string $onlineEntryId, int $fromMs): array
    {
        if (!Uuid::isValid($onlineEntryId)) {
            return [];
        }

        /** @var array<string, int|string> $counts */
        $counts = $this->entityManager->getConnection()->fetchAllKeyValue(
            'SELECT type, COUNT(*) FROM online_entry_event WHERE online_entry_id = :onlineEntryId AND client_ms >= :fromMs GROUP BY type',
            ['onlineEntryId' => $onlineEntryId, 'fromMs' => $fromMs],
            ['fromMs' => ParameterType::INTEGER],
        );

        return array_map(static fn (int|string $count): int => (int) $count, $counts);
    }

    /**
     * The finish events of an online entry's run - from a moment on (the start of the round clock): every Finished tap,
     * every undo and "Keep puzzling" naming one (from whichever device - venue.md §4: two devices of one entry), the
     * finish candidates and the pieces reported at time-up. One statement - what the state and a round's open end read (OnlineFinishRule::tapsFromEvents()).
     *
     * A Finished tap comes with the pictures around it (`pictures`, OnlineFinishPictures - null for the other events).
     *
     * @return list<array{id: string, type: string, device_id: string, client_ms: int, received_at_ms: int, payload: array<string, mixed>, pictures: null|OnlineFinishPictures}>
     */
    public function finishEventsOfRun(string $onlineEntryId, int $fromMs): array
    {
        if (!Uuid::isValid($onlineEntryId)) {
            return [];
        }

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT e.id::text AS id, e.type, e.device_id, e.client_ms, e.received_at_ms, e.payload, ' . OnlineFinishPictureFacts::columns('e')
            . ' FROM online_entry_event e WHERE e.online_entry_id = :onlineEntryId AND e.client_ms >= :fromMs AND e.type IN (:types) ORDER BY e.client_ms, e.id',
            [
                'onlineEntryId' => $onlineEntryId,
                'fromMs' => $fromMs,
                'types' => [
                    OnlineEventType::FinishButton->value,
                    OnlineEventType::FinishButtonUndone->value,
                    OnlineEventType::FinishButtonContinued->value,
                    OnlineEventType::FinishCandidate->value,
                    OnlineEventType::TimeUpPieces->value,
                    // A stop told late waits for a host (OnlineLateReport::ofPiecesOrStop(), extra-time.md)
                    OnlineEventType::TimeUpStopped->value,
                    OnlineEventType::TimeUpStoppedUndone->value,
                ],
            ],
            ['fromMs' => ParameterType::INTEGER, 'types' => ArrayParameterType::STRING],
        );

        return array_map(static function (array $row): array {
            $payload = is_string($row['payload']) ? json_decode($row['payload'], true) : null;

            /** @var array<string, mixed> $payload */
            $payload = is_array($payload) && ($payload === [] || !array_is_list($payload)) ? $payload : [];

            return [
                'id' => is_string($row['id']) ? $row['id'] : '',
                'type' => is_string($row['type']) ? $row['type'] : '',
                'device_id' => is_string($row['device_id']) ? $row['device_id'] : '',
                'client_ms' => is_numeric($row['client_ms']) ? (int) $row['client_ms'] : 0,
                'received_at_ms' => is_numeric($row['received_at_ms']) ? (int) $row['received_at_ms'] : 0,
                'payload' => $payload,
                'pictures' => OnlineFinishPictureFacts::of($row),
            ];
        }, $rows);
    }

    /**
     * The latest Finished tap a picture may show: the one it was made for, or one at most OnlineFinishPictures::MAX_AGE_MS
     * after a periodic picture
     *
     * @return null|array{momentMs: int, receivedAtMs: int}
     */
    public function finishTapOfPicture(string $onlineEntryId, int $takenMs, null|string $relatedEventId): null|array
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT client_ms, received_at_ms FROM online_entry_event WHERE online_entry_id = :onlineEntryId AND type = :type AND '
            . ($relatedEventId === null ? 'client_ms BETWEEN :takenMs AND :untilMs' : 'id = :relatedEventId')
            . ' ORDER BY client_ms DESC LIMIT 1',
            [
                'onlineEntryId' => $onlineEntryId,
                'type' => OnlineEventType::FinishButton->value,
                ...($relatedEventId === null
                    ? ['takenMs' => $takenMs, 'untilMs' => $takenMs + OnlineFinishPictures::MAX_AGE_MS]
                    : ['relatedEventId' => $relatedEventId]),
            ],
            $relatedEventId === null ? ['takenMs' => ParameterType::INTEGER, 'untilMs' => ParameterType::INTEGER] : [],
        );

        return $row === false || !is_numeric($row['client_ms']) || !is_numeric($row['received_at_ms'])
            ? null
            : ['momentMs' => (int) $row['client_ms'], 'receivedAtMs' => (int) $row['received_at_ms']];
    }

    public function save(OnlineEntryEvent $event): void
    {
        $this->entityManager->persist($event);
    }

    public function delete(OnlineEntryEvent $event): void
    {
        $this->entityManager->remove($event);
    }
}
