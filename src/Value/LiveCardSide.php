<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One side of a card on the lock screen: a label and either a text or a clock counting up from a moment or down to one
 */
final readonly class LiveCardSide implements \JsonSerializable
{
    private function __construct(
        public string $label,
        public null|string $text,
        public null|int $countsFromMs,
        public null|int $countsDownToMs = null,
    ) {
    }

    public static function text(string $label, string $text): self
    {
        return new self($label, $text, null);
    }

    public static function countingUp(string $label, int $fromMs): self
    {
        return new self($label, null, $fromMs);
    }

    public static function countingDown(string $label, int $toMs): self
    {
        return new self($label, null, null, $toMs);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return match (true) {
            $this->countsFromMs !== null => ['label' => $this->label, 'clock' => ['mode' => 'up', 'atMs' => $this->countsFromMs]],
            $this->countsDownToMs !== null => ['label' => $this->label, 'clock' => ['mode' => 'down', 'atMs' => $this->countsDownToMs]],
            default => ['label' => $this->label, 'text' => $this->text],
        };
    }
}
