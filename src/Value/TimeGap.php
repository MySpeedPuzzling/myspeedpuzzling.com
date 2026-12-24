<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How far one time of a ranking is behind the fastest one and behind the one above it (docs/features/list-of-times.md) -
 * null for the fastest and everybody as fast. The one above is the closest faster time, so equal times share their gaps.
 *
 * Made of the rows its viewer sees and nothing else: a gap to somebody hidden from them would tell that somebody's time.
 */
final readonly class TimeGap
{
    public function __construct(
        public null|int $toFastest = null,
        public null|int $toAbove = null,
    ) {
    }

    public function isNone(): bool
    {
        return $this->toFastest === null;
    }

    /**
     * @template TKey of array-key
     * @param array<TKey, null|int> $seconds in ranking order, the fastest first; null = a result nobody is compared with
     * @return array<TKey, self>
     */
    public static function listOf(array $seconds): array
    {
        $gaps = [];
        $fastest = null;
        $above = null;
        $previous = null;

        foreach ($seconds as $key => $time) {
            if ($time === null) {
                $gaps[$key] = new self();
                continue;
            }

            $fastest ??= $time;

            if ($time !== $previous) {
                $above = $previous;
                $previous = $time;
            }

            $gaps[$key] = $above === null ? new self() : new self($time - $fastest, $time - $above);
        }

        return $gaps;
    }
}
