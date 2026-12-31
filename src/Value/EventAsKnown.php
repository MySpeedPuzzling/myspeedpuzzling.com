<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a person going to an event knows of it (docs/features/event-changed.md): only what the notice "Something changed" may
 * be about. Never a puzzle, never a name.
 */
readonly final class EventAsKnown
{
    /**
     * @param null|string $day Y-m-d - only of somebody who is in no round (yet): else their rounds say it
     * @param array<string, RoundAsKnown> $rounds theirs, by id
     */
    public function __construct(
        public bool $isOnline,
        public null|string $day,
        public null|string $place,
        public array $rounds,
    ) {
    }

    /**
     * @return array{online: bool, day: null|string, place: null|string, rounds: array<string, array{day: null|string, time: null|string, table: null|string}>}
     */
    public function toArray(): array
    {
        $rounds = array_map(static fn (RoundAsKnown $round): array => $round->toArray(), $this->rounds);
        ksort($rounds);

        return ['online' => $this->isOnline, 'day' => $this->day, 'place' => $this->place, 'rounds' => $rounds];
    }

    /**
     * @param array{online: bool, day: null|string, place: null|string, rounds: array<string, array{day: null|string, time: null|string, table: null|string}>} $stored
     */
    public static function fromArray(array $stored): self
    {
        return new self($stored['online'], $stored['day'], $stored['place'], array_map(RoundAsKnown::fromArray(...), $stored['rounds']));
    }

    public function isTheSameAs(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }
}
