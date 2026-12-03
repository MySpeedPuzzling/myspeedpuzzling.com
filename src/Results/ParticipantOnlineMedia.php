<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * What is stored of one competition entry's online-competition evidence, and whether its consent was withdrawn
 * (GetParticipantOnlineMedia::summary() - the internal API's read before a deletion)
 */
readonly final class ParticipantOnlineMedia
{
    /**
     * @param list<ParticipantOnlineMediaRound> $rounds the rounds with an online entry, by start
     */
    public function __construct(
        public string $participantId,
        public string $participantName,
        public null|string $playerId,
        public string $competitionId,
        public string $competitionName,
        public bool $removed,
        public null|DateTimeImmutable $consentWithdrawnAt,
        public array $rounds,
    ) {
    }

    public function mediaCount(): int
    {
        return array_sum(array_map(static fn (ParticipantOnlineMediaRound $round): int => $round->media, $this->rounds));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'participantId' => $this->participantId,
            'participantName' => $this->participantName,
            'playerId' => $this->playerId,
            'competitionId' => $this->competitionId,
            'competitionName' => $this->competitionName,
            'removed' => $this->removed,
            'consentWithdrawnAt' => $this->consentWithdrawnAt?->format(DATE_ATOM),
            'media' => $this->mediaCount(),
            'bytes' => array_sum(array_map(static fn (ParticipantOnlineMediaRound $round): int => $round->bytes, $this->rounds)),
            'rounds' => array_map(static fn (ParticipantOnlineMediaRound $round): array => $round->toArray(), $this->rounds),
        ];
    }
}
