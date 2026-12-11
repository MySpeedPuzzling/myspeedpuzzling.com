<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * What narrows a Times board beyond its type, piece count and country (docs/features/leaderboards.md "Records"): a
 * period and "first tries only" / "unboxed only". The boards' queries (GetFastestPlayers/Pairs/Groups::window()) put
 * sql() into both the best-time aggregate and the pick of the shown time, so a row's time always meets the filter.
 * A filtered board is never read from the shared snapshot (it keeps the unfiltered bests only).
 *
 * The period is the solve day (else the day it was logged), [from, to). A result known only to its month or year
 * (DatePrecision) counts when that whole month / year lies inside the period - never half in, half out.
 */
final readonly class TimesBoardFilter
{
    public function __construct(
        public null|DateTimeImmutable $from = null,
        public null|DateTimeImmutable $to = null,
        public bool $firstTryOnly = false,
        public bool $unboxedOnly = false,
    ) {
    }

    public static function none(): self
    {
        return new self();
    }

    public function isEmpty(): bool
    {
        return $this->from === null && $this->to === null && $this->firstTryOnly === false && $this->unboxedOnly === false;
    }

    /**
     * "AND …" conditions on a solving time - named parameters from parameters()
     */
    public function sql(string $alias): string
    {
        $conditions = [];

        if ($this->from !== null) {
            $conditions[] = "COALESCE({$alias}.finished_at, {$alias}.tracked_at) >= CAST(:filterFrom AS timestamp)";
        }

        if ($this->to !== null) {
            $conditions[] = <<<SQL
(CASE {$alias}.finished_at_precision
    WHEN 'year' THEN {$alias}.finished_at + INTERVAL '1 year' <= CAST(:filterTo AS timestamp)
    WHEN 'month' THEN {$alias}.finished_at + INTERVAL '1 month' <= CAST(:filterTo AS timestamp)
    ELSE COALESCE({$alias}.finished_at, {$alias}.tracked_at) < CAST(:filterTo AS timestamp)
END)
SQL;
        }

        if ($this->firstTryOnly) {
            $conditions[] = "{$alias}.first_attempt = true";
        }

        if ($this->unboxedOnly) {
            $conditions[] = "{$alias}.unboxed = true";
        }

        return $conditions === [] ? '' : 'AND ' . implode(' AND ', $conditions);
    }

    /**
     * @return array<string, null|string>
     */
    public function parameters(): array
    {
        return [
            'filterFrom' => $this->from?->format('Y-m-d H:i:s'),
            'filterTo' => $this->to?->format('Y-m-d H:i:s'),
        ];
    }

    // Part of the guest cache key: equal filters share the cached rows
    public function cacheKey(): string
    {
        return implode(',', [
            $this->from?->format('Y-m-d') ?? '',
            $this->to?->format('Y-m-d') ?? '',
            $this->firstTryOnly ? 'f' : '',
            $this->unboxedOnly ? 'u' : '',
        ]);
    }
}
