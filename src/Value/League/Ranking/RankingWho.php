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

    /**
     * @param null|string $maybeToo another person of the ranking the same human may be - asked, never assumed
     */
    public static function person(string $personId, RankingMatch $match, null|string $maybeToo = null): self
    {
        return new self($personId, $match, null, $maybeToo);
    }

    /**
     * @param null|string $maybe a known person it may be after all
     */
    public static function somebodyNew(null|string $maybe = null): self
    {
        return new self(null, RankingMatch::First, null, $maybe);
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
