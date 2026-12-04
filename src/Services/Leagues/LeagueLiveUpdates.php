<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

/**
 * The after-commit hook of every league write (docs/features/leagues/README.md "Contract"): each league write controller
 * (organiser pages, links, internal API, roster import, wizard) calls changed() once its message was dispatched. A no-op
 * until the public page lands (package PUB fills it in: the league's cache generation, the member events' live signal).
 */
readonly class LeagueLiveUpdates
{
    public function changed(string $leagueId): void
    {
    }
}
