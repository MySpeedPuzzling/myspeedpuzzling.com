<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * The answer of RankingWhoIsWho for one line: somebody known (`personId`), somebody new (neither), or it waits - then
 * with the likely person, if there is one.
 */
final readonly class RankingWho
{
    private function __construct(
        public null|string $personId,
        public null|RankingMatch $match,
        public null|RankingWait $wait,
        public null|string $likelyPersonId,
    ) {
    }

    public static function person(string $personId, RankingMatch $match): self
    {
        return new self($personId, $match, null, null);
    }

    public static function somebodyNew(): self
    {
        return new self(null, RankingMatch::First, null, null);
    }

    public static function waits(RankingWait $reason, null|string $likelyPersonId): self
    {
        return new self(null, null, $reason, $likelyPersonId);
    }

    public function isNew(): bool
    {
        return $this->personId === null && $this->wait === null;
    }
}
