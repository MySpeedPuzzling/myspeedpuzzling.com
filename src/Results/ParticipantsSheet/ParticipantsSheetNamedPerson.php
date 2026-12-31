<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

/**
 * Somebody a person wants to puzzle with, as they wrote it, for the event's organisers
 */
readonly final class ParticipantsSheetNamedPerson implements \JsonSerializable
{
    public function __construct(
        public string $name,
        // Their row at this event where the account picked is on it and may be seen; else the name is all there is
        public null|string $participantId = null,
    ) {
    }

    /**
     * @return array{name: string, id?: string}
     */
    public function jsonSerialize(): array
    {
        return ['name' => $this->name, ...($this->participantId !== null ? ['id' => $this->participantId] : [])];
    }
}
