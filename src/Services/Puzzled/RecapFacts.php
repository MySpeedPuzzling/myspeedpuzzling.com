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
    public const int VERSION = 5;
}
