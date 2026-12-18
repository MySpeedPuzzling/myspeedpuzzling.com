<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What AskToSpeak decided (venue-parts.md §4 "Who may be heard"): `open` - the microphone is heard; `hand` - in line,
 * `position` 1 = first ("You are 3rd in line").
 */
final readonly class LoungeVoiceAnswer
{
    public const string OPEN = 'open';
    public const string HAND = 'hand';

    public function __construct(
        public string $status,
        public null|int $position = null,
    ) {
    }

    /**
     * @return array{status: string, position: null|int}
     */
    public function toArray(): array
    {
        return ['status' => $this->status, 'position' => $this->position];
    }
}
