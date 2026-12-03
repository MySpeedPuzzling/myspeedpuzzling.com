<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * The evidence stored of one round of a participant's online entry (GetParticipantOnlineMedia::summary()): rows, bytes
 * (verified, else declared), rows per OnlineMediaKind and when the oldest and newest were made
 */
readonly final class ParticipantOnlineMediaRound
{
    /**
     * @param array<string, int> $byKind
     */
    public function __construct(
        public string $roundId,
        public string $roundName,
        public int $media,
        public int $bytes,
        public array $byKind,
        public null|DateTimeImmutable $oldestAt,
        public null|DateTimeImmutable $newestAt,
    ) {
    }

    /**
     * @return array{roundId: string, roundName: string, media: int, bytes: int, byKind: array<string, int>, oldestAt: null|string, newestAt: null|string}
     */
    public function toArray(): array
    {
        return [
            'roundId' => $this->roundId,
            'roundName' => $this->roundName,
            'media' => $this->media,
            'bytes' => $this->bytes,
            'byKind' => $this->byKind,
            'oldestAt' => $this->oldestAt?->format(DATE_ATOM),
            'newestAt' => $this->newestAt?->format(DATE_ATOM),
        ];
    }
}
