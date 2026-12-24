<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A typed reference to whatever is shown on the stage (docs/features/online-competitions/venue-parts.md §3 "Keep the
 * door open", rule 1): `{"kind": "participant" | "host" | "camera", "id": "…"}` - every on-air entry, every spotlight
 * entry and the screen of `online_stage` are stored like this in jsonb, never as a bare participant id, so a venue camera
 * with no person behind it can be put on air later without a new column or a migration of old rows.
 *
 * `id`: a participant's id (`participant`), a host's player id (`host` - never sent to a puzzler's page as such: the
 * stage answer turns it into the host's id in the video room, OnlineStageView), the camera's own id (`camera`).
 */
final readonly class StageSource
{
    public function __construct(
        public StageSourceKind $kind,
        public string $id,
    ) {
    }

    public static function host(string $playerId): self
    {
        return new self(StageSourceKind::Host, strtolower($playerId));
    }

    public static function participant(string $participantId): self
    {
        return new self(StageSourceKind::Participant, strtolower($participantId));
    }

    /**
     * A commentator seat of the Broadcast (OnlineBroadcastSeat's id)
     */
    public static function seat(string $seatId): self
    {
        return new self(StageSourceKind::Seat, strtolower($seatId));
    }

    /**
     * Null for anything that is not a reference of a known kind with an id - a row written by a later release with a
     * kind this one does not know is skipped, never an error
     */
    public static function fromArray(mixed $data): null|self
    {
        if (!is_array($data) || !is_string($data['kind'] ?? null) || !is_string($data['id'] ?? null) || $data['id'] === '') {
            return null;
        }

        $kind = StageSourceKind::tryFrom($data['kind']);

        return $kind === null ? null : new self($kind, strtolower($data['id']));
    }

    /**
     * @return list<self>
     */
    public static function listFrom(mixed $data): array
    {
        if (!is_array($data)) {
            return [];
        }

        $sources = [];

        foreach ($data as $item) {
            $source = self::fromArray($item);

            if ($source !== null) {
                $sources[] = $source;
            }
        }

        return $sources;
    }

    /**
     * @return array{kind: string, id: string}
     */
    public function toArray(): array
    {
        return ['kind' => $this->kind->value, 'id' => $this->id];
    }

    public function equals(self $other): bool
    {
        return $this->kind === $other->kind && $this->id === $other->id;
    }

    public function isHost(string $playerId): bool
    {
        return $this->kind === StageSourceKind::Host && $this->id === strtolower($playerId);
    }
}
