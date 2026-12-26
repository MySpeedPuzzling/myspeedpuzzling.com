<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The page tabs of the player header (templates/components/PlayerHeader.html.twig), in their order.
 * See docs/features/player-header.md. The calendar, the achievements, the people one follows and Pairs & teams have no tab: the
 * profile leads to them, so their pages stand under Profile (PlayerHeader::$within).
 */
enum PlayerHeaderTab: string
{
    case Profile = 'profile';
    /** Every result with search and filters (docs/features/player-results-page.md) */
    case Results = 'results';
    case Statistics = 'statistics';
    /** The player's own Insights (docs/features/insights/page.md) - owner-only */
    case Insights = 'insights';
    case Library = 'library';

    public function routeName(): string
    {
        return match ($this) {
            self::Profile => 'player_profile',
            self::Results => 'player_results',
            self::Statistics => 'player_statistics',
            self::Insights => 'insights',
            self::Library => 'puzzle_library',
        };
    }

    /**
     * The route parameters of the tab's link for this player's pages - Insights is always the viewer's own page, so its
     * URL carries no player
     *
     * @return array<string, string>
     */
    public function routeParameters(string $playerId): array
    {
        return $this === self::Insights ? [] : ['playerId' => $playerId];
    }

    public function translationKey(): string
    {
        return 'player_header.tabs.' . $this->value;
    }

    /** Insights are personal: only the owner gets the page and the tab */
    public function isOwnerOnly(): bool
    {
        return $this === self::Insights;
    }

    /**
     * SEO plan 2026-10: every link to the statistics carries rel="nofollow" (robots.txt disallows them)
     */
    public function isNofollow(): bool
    {
        return $this === self::Statistics;
    }
}
