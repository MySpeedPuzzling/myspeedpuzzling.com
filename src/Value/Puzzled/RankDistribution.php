<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Puzzled;

/**
 * A community distribution of one number (a habit ratio, a solve count), stored so that `percent_rank()` of any value
 * comes out exactly as Postgres computes it: the sorted distinct values and, for each, how many people have less.
 * percent_rank = (people with less) / (people - 1); 0 for a population of one.
 */
readonly final class RankDistribution
{
    /**
     * @param list<float> $values distinct, ascending
     * @param list<int> $less for each value, the number of people with a smaller one
     */
    public function __construct(
        public int $people,
        public array $values,
        public array $less,
    ) {
    }

    /**
     * @param list<float|int> $numbers one per person
     */
    public static function of(array $numbers): self
    {
        $numbers = array_map(static fn (float|int $number): float => (float) $number, $numbers);
        sort($numbers);

        $values = [];
        $less = [];

        foreach ($numbers as $index => $number) {
            if ($values !== [] && $values[array_key_last($values)] === $number) {
                continue;
            }

            $values[] = $number;
            $less[] = $index;
        }

        return new self(count($numbers), $values, $less);
    }

    /**
     * @param array<mixed> $stored
     */
    public static function fromArray(array $stored): self
    {
        $values = is_array($stored['v'] ?? null) ? array_values($stored['v']) : [];
        $less = is_array($stored['lt'] ?? null) ? array_values($stored['lt']) : [];
        $people = $stored['n'] ?? 0;

        return new self(
            is_int($people) ? $people : 0,
            array_map(static fn (mixed $value): float => is_int($value) || is_float($value) ? (float) $value : 0.0, $values),
            array_map(static fn (mixed $count): int => is_int($count) ? $count : 0, $less),
        );
    }

    /**
     * @return array{n: int, v: list<float>, lt: list<int>}
     */
    public function toArray(): array
    {
        return ['n' => $this->people, 'v' => $this->values, 'lt' => $this->less];
    }

    /**
     * How many people have a smaller number than $value.
     */
    public function countBelow(float $value): int
    {
        // The first stored value >= $value: everybody below it has less
        $low = 0;
        $high = count($this->values);

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ($this->values[$middle] < $value) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low < count($this->values) ? $this->less[$low] : $this->people;
    }

    /**
     * Postgres' percent_rank() of $value in this population (the value's owner is one of the people), never above 1.
     *
     * The value may come from a newer recap than the snapshot - a player past every stored value: they would be one
     * more person, everybody stored has less, and percent_rank says 1 (never people / (people - 1)).
     */
    public function percentRank(float $value): float
    {
        if ($this->people <= 1) {
            return 0.0;
        }

        return min($this->countBelow($value), $this->people - 1) / ($this->people - 1);
    }
}
