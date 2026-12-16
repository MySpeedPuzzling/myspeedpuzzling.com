<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;

/**
 * What a heartbeat needs to know about a personal link (OnlineAccessLight) - the ids only, kept in the shared cache
 * for a minute so a heartbeat costs no statement: the participant, their competition, the round their page is about
 * now (OnlineAccess' choice; null while the competition has no round with online timing), their entry in it (null when
 * they are not entered) and the device holding that entry (OnlineEntry::$activeDeviceId, null before any
 * `device.ready`). Ids in lower case. `generation`: the link's cache generation when it was read (null = the link was
 * never forgotten lately) - a lookup read before the latest forget() is never used (OnlineAccessLight).
 * `eventGeneration`: the same for the event - a round of it started, stopped or was reset since (roundClockChanged()).
 * `presenceKey`: whose row of the control room a heartbeat lights up - the participant, or in a pair/team round their
 * team's id (one row per team, join-link.md §3.3); a lookup cached without it (an older release) means the participant.
 */
final readonly class OnlineAccessLightContext
{
    public function __construct(
        public string $participantId,
        public string $competitionId,
        public null|string $roundId,
        public null|string $entryId,
        public null|string $activeDeviceId,
        public null|string $generation = null,
        public null|string $presenceKey = null,
        public null|string $eventGeneration = null,
    ) {
    }

    /**
     * The key the heartbeat records presence under (OnlinePresence) - the team's in a pair/team round
     */
    public function presenceKey(): string
    {
        return $this->presenceKey ?? $this->participantId;
    }

    /**
     * @return array{participantId: string, competitionId: string, roundId: null|string, entryId: null|string, activeDeviceId: null|string, generation: null|string, presenceKey: null|string, eventGeneration: null|string}
     */
    public function toArray(): array
    {
        return [
            'participantId' => $this->participantId,
            'competitionId' => $this->competitionId,
            'roundId' => $this->roundId,
            'entryId' => $this->entryId,
            'activeDeviceId' => $this->activeDeviceId,
            'generation' => $this->generation,
            'presenceKey' => $this->presenceKey,
            'eventGeneration' => $this->eventGeneration,
        ];
    }

    /**
     * Back from the cache - null for anything this version did not write
     */
    public static function fromArray(mixed $cached): null|self
    {
        if (!is_array($cached)) {
            return null;
        }

        $participantId = $cached['participantId'] ?? null;
        $competitionId = $cached['competitionId'] ?? null;
        $roundId = $cached['roundId'] ?? null;
        $entryId = $cached['entryId'] ?? null;
        $activeDeviceId = $cached['activeDeviceId'] ?? null;
        $generation = $cached['generation'] ?? null;
        $presenceKey = $cached['presenceKey'] ?? null;
        $eventGeneration = $cached['eventGeneration'] ?? null;

        if (
            !is_string($participantId) || !Uuid::isValid($participantId)
            || !is_string($competitionId) || !Uuid::isValid($competitionId)
            || ($roundId !== null && (!is_string($roundId) || !Uuid::isValid($roundId)))
            || ($entryId !== null && (!is_string($entryId) || !Uuid::isValid($entryId)))
            || ($activeDeviceId !== null && !is_string($activeDeviceId))
            || ($generation !== null && !is_string($generation))
            || ($eventGeneration !== null && !is_string($eventGeneration))
            || ($presenceKey !== null && (!is_string($presenceKey) || !Uuid::isValid($presenceKey)))
        ) {
            return null;
        }

        return new self($participantId, $competitionId, $roundId, $entryId, $activeDeviceId, $generation, $presenceKey, $eventGeneration);
    }
}
