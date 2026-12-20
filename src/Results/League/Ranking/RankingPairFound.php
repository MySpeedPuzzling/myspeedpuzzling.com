<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League\Ranking;

/**
 * An event of a list that is in the ranking from another source too (RankingDoubles) - LeagueRankingEventPair is what is
 * kept of it.
 */
readonly final class RankingPairFound
{
    /**
     * @param array{name: string, day: string, list?: null|string} $brought
     * @param array{name: string, day: string, list?: null|string} $other (list = its list's id, none = published results)
     * @param int $people who have points of both
     */
    public function __construct(
        public string $broughtKey,
        public string $otherKey,
        public array $brought,
        public array $other,
        public bool $isResults,
        public bool $alike,
        public int $people,
    ) {
    }

    public function key(): string
    {
        return self::keyOf($this->broughtKey, $this->otherKey);
    }

    public static function keyOf(string $broughtKey, string $otherKey): string
    {
        return $broughtKey . '|' . $otherKey;
    }
}
