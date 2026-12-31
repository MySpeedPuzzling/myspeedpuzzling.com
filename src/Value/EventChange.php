<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * That something changed, never what it is now: the words read that when they are shown (EventChangeWords)
 */
readonly final class EventChange
{
    /**
     * @param null|string $roundId Start and Table: whose
     * @param bool $onAnotherDay Start: the day changed too, so the words name it
     */
    public function __construct(
        public EventChangeKind $kind,
        public null|string $roundId = null,
        public bool $onAnotherDay = false,
    ) {
    }

    public function isAboutTheSameAs(self $other): bool
    {
        return $this->kind === $other->kind && $this->roundId === $other->roundId;
    }

    /**
     * @return array{kind: string, round: null|string, day: bool}
     */
    public function toArray(): array
    {
        return ['kind' => $this->kind->value, 'round' => $this->roundId, 'day' => $this->onAnotherDay];
    }

    /**
     * @param array{kind: string, round: null|string, day: bool} $stored
     */
    public static function fromArray(array $stored): self
    {
        return new self(EventChangeKind::from($stored['kind']), $stored['round'], $stored['day']);
    }
}
