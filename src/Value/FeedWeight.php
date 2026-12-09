<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What makes a finish worth a card (docs/features/home-feed/phase-2-feed.md "weight"), written with the row. A public
 * photo adds weight 1 at read time (photos can be made public or hidden later), so it is not part of the stored value.
 * Re-tuned 2026-12-09 after the production measurement (docs/features/home-feed/ranking.md): "beat own time by
 * ≥ 10 %" is weight 1, not 2 - repeat solves are a fifth of all finishes, and it alone put weight ≥ 2 at 20.5 % (the plan
 * allows 15 %). Changing a rule here needs `myspeedpuzzling:feed:reweigh` once for the stored rows.
 */
final class FeedWeight
{
    public const int PLAIN = 0;
    public const int CARD = 1;
    public const int BIG = 2;
    public const int RARE = 3;

    public const int MIN_SOLVERS_RECORD = 10;
    public const int MIN_SOLVERS_TOP3 = 10;
    public const int MIN_SOLVERS_TOP10_PERCENT = 20;
    public const int FIRST_OF_PIECES_FROM = 1000;

    public static function of(FeedFacts $facts, null|int $seconds, bool $atEvent): int
    {
        if (
            ($facts->puzzleRecord && ($facts->of ?? 0) >= self::MIN_SOLVERS_RECORD)
            || $facts->isMilestone()
            || $facts->firstOfPieces !== null
        ) {
            return self::RARE;
        }

        if (
            $facts->pbPrevious !== null
            || ($facts->rank !== null && $facts->rank <= 3 && ($facts->of ?? 0) >= self::MIN_SOLVERS_TOP3)
            || ($facts->nthOfBrand !== null && $facts->nthOfBrand >= 50)
        ) {
            return self::BIG;
        }

        if (
            ($facts->ownBestPrevious !== null && $seconds !== null && $seconds <= $facts->ownBestPrevious * 0.9)
            || ($facts->rank !== null && ($facts->of ?? 0) >= self::MIN_SOLVERS_TOP10_PERCENT && $facts->rank <= (int) ceil($facts->of * 0.1))
            || $facts->nthOfBrand !== null
            || $atEvent
        ) {
            return self::CARD;
        }

        return self::PLAIN;
    }
}
