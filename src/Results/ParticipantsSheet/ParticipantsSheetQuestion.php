<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

/**
 * One of the organiser's own registration questions as a column of the participants spreadsheet and its export
 */
readonly final class ParticipantsSheetQuestion implements \JsonSerializable
{
    public function __construct(
        public string $id,
        public string $label,
        // Not asked any more, its answers stay
        public bool $isAside = false,
    ) {
    }

    /**
     * @return array{id: string, label: string, aside?: true}
     */
    public function jsonSerialize(): array
    {
        return ['id' => $this->id, 'label' => $this->label, ...($this->isAside ? ['aside' => true] : [])];
    }
}
