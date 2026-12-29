<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One thing to choose from. Answers hold its id, so they follow when it is renamed; the server makes the id.
 */
readonly final class RegistrationQuestionOption
{
    public function __construct(
        public string $id,
        public string $label,
        // Nobody can choose it anew, the answers that did stay
        public bool $isAside = false,
    ) {
    }

    /**
     * @param array{id: string, label: string, aside?: bool} $stored
     */
    public static function fromStored(array $stored): self
    {
        return new self($stored['id'], $stored['label'], $stored['aside'] ?? false);
    }

    /**
     * @return array{id: string, label: string, aside: bool}
     */
    public function toStored(): array
    {
        return ['id' => $this->id, 'label' => $this->label, 'aside' => $this->isAside];
    }
}
