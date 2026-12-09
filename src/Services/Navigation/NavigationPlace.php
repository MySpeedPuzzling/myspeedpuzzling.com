<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Navigation;

/**
 * The apps' five places on the web (docs/features/home-feed/phase-1b-navigation.md "Files to add"): the single source
 * of which place a page belongs to - the desktop bar's active link and the phone tab bar's active tab. Decided
 * 2026-12-09: the marketplace belongs to Puzzles; events, leaderboards and another player's pages to Community; the
 * viewer's own pages to Me; Messages and Notifications to none. A route that is not listed has no active place.
 */
enum NavigationPlace: string
{
    case Home = 'home';
    case Puzzles = 'puzzles';
    case Add = 'add';
    case Community = 'community';
    case Me = 'me';

    private const array HOME = ['hub', 'homepage'];

    private const array PUZZLES = ['puzzles', 'puzzle_detail', 'puzzle_result_detail', 'puzzle_photos', 'puzzle_brands',
        'artists', 'puzzles_needing_improvement', 'marketplace', 'marketplace_puzzle', 'marketplace_how_it_works'];

    private const array PUZZLES_PREFIXES = ['brand_', 'pieces_', 'artist_'];

    private const array ADD = ['puzzle_add', 'stopwatch', 'stopwatch_puzzle', 'finish_stopwatch', 'multiscan', 'edit_time'];

    private const array COMMUNITY = ['players', 'players_per_country', 'players_directory', 'events', 'events_archive',
        'recent_activity', 'comparison', 'partner_finder', 'badges_overview', 'wjpc_hub', 'wjpc_2024'];

    private const array COMMUNITY_PREFIXES = ['ladder', 'event_'];

    /** Pages about one player: Me when it is the viewer, Community when it is somebody else */
    private const array PLAYER_PAGES = ['player_profile', 'player_statistics', 'activity_calendar', 'player_achievements',
        'player_favorite_puzzlers', 'puzzle_library', 'export_puzzler_data', 'player_galleries', 'player_photos',
        'player_ratings'];

    /** The viewer's own pages (the shared account list and what hangs off it) */
    private const array ME = ['you', 'my_profile', 'insights', 'xp_history', 'pairs_and_teams', 'my_galleries',
        'my_gallery', 'photo_wall', 'unlisted_puzzles', 'my_data', 'data_imports', 'edit_profile', 'membership',
        'affiliate_dashboard', 'push_notification_settings', 'my_co_puzzlers', 'my_activity'];

    private const array ME_PREFIXES = ['insights_', 'pairs_and_teams_', 'my_data_', 'my_fields', 'data_import_',
        'membership_', 'unlisted_puzzle'];

    /**
     * @param string|null $route the canonical route name (without the locale suffix)
     * @param string|null $routePlayerId the page's `playerId` parameter, if it has one
     * @param string|null $viewerPlayerId the signed-in player, if any
     */
    public static function forRoute(null|string $route, null|string $routePlayerId, null|string $viewerPlayerId): null|self
    {
        if ($route === null) {
            return null;
        }

        if (in_array($route, self::PLAYER_PAGES, true)) {
            return $viewerPlayerId !== null && $routePlayerId === $viewerPlayerId ? self::Me : self::Community;
        }

        // What next? is in the player's own list; a guest finds it among the puzzles
        if ($route === 'puzzle_picker') {
            return $viewerPlayerId !== null ? self::Me : self::Puzzles;
        }

        return match (true) {
            in_array($route, self::HOME, true) => self::Home,
            in_array($route, self::ADD, true) => self::Add,
            in_array($route, self::PUZZLES, true), self::startsWithAny($route, self::PUZZLES_PREFIXES) => self::Puzzles,
            in_array($route, self::COMMUNITY, true), self::startsWithAny($route, self::COMMUNITY_PREFIXES) => self::Community,
            in_array($route, self::ME, true), self::startsWithAny($route, self::ME_PREFIXES) => self::Me,
            default => null,
        };
    }

    /**
     * @param list<string> $prefixes
     */
    private static function startsWithAny(string $route, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($route, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
