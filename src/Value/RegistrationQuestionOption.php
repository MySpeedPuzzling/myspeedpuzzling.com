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

    /** Other words, which may mean something else - other capitals or spaces do not */
    public function isRenamedBy(string $label): bool
    {
        return self::isSame($this->label, $label) === false;
    }

    public static function isSame(string $one, string $other): bool
    {
        return self::folded($one) === self::folded($other);
    }

    private static function folded(string $label): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', $label));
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
