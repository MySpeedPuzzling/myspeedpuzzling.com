<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * Where a league lives (exactly one): a series or an organization - for the page's breadcrumb and links.
 */
readonly final class LeagueHome
{
    public const string SERIES = 'series';
    public const string ORGANIZATION = 'organization';

    public function __construct(
        public string $kind,
        public string $id,
        public string $name,
        public null|string $slug,
        public null|string $organizationName = null,
        // The home is publicly visible (approved, not rejected, not a draft) - a published league under a hidden home
        // is not public yet (README "Public")
        public bool $publiclyVisible = true,
    ) {
    }
}
