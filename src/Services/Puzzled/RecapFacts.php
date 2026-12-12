<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

/**
 * The version of how "Puzzled" facts are computed (GetYearRecapFacts, GetYearRecapCommunityFacts,
 * YearRecapPersonResults). Bump it with every change of a calculation or of the payload's shape: every stored recap
 * and community snapshot of an older version is stale and recomputed on its next read - also after the freeze
 * (RecapFreshness).
 */
final class RecapFacts
{
    /** 6: the speed fact's previousBest falls back to the best earlier time of the year (2026-12-12) */
    public const int VERSION = 6;
}
