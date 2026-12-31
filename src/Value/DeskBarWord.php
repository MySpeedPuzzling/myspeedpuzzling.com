<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The words of the computer's top bar (templates/desk_bar/, docs/design-system/top-bar.md) and the pages that belong to
 * each: the word of the open page is lit. Pages that belong to none (messages, notifications, the moderators' own
 * pages, an organiser's tools) light nothing.
 */
enum DeskBarWord: string
{
    case Home = 'home';
    case Puzzles = 'puzzles';
    case Marketplace = 'marketplace';
    case Community = 'community';
    case Leaderboards = 'leaderboards';
    case Events = 'events';
    case More = 'more';
    case Me = 'me';

    private const string LEADERBOARDS = '/^(ladder|records|msp_rating_ladder|level_leaderboard|achievement_points_leaderboard|karma_leaderboard)/';
    private const string PUZZLES = '/^(puzzle_(detail|box|photos|result_detail|qa_\w+)|brand_(pieces_|easiest_|hardest_)?puzzles(_page)?|pieces_(easiest_|hardest_)?puzzles(_page)?)$/';
    private const string EVENTS = '/^((event|edition)_(detail(_legacy)?|photos|partners|round_results|standing|bracket)|competition_series_detail|organizations|organization_(detail|collection)|league_detail|events_archive|wjpc_hub)$/';
    private const string MORE = '/^(comparison|partner_finder|recent_activity|puzzle_brands|artists|artist_detail(_page)?|multiscan|getting_started|guides|guide_\w+|faq|contact|get_app|feedback|feature_requests|feature_request_detail|puzzles_needing_improvement|for_(organizers|artists|developers))$/';
    /** Pages about one player: the viewer's own are Me, everybody else's Community */
    private const string PLAYER = '/^(player_(profile|results|statistics|achievements|galleries|photos|ratings|favorite_puzzlers)|activity_calendar|puzzle_library|photo_wall|(solved_puzzles|unsolved_puzzles|wish_list|lend_borrow_list|sell_swap_list|system_collection)_detail|lend_borrow_history|sold_swapped_history)$/';
    private const string ME = '/^(me|my_\w+|insights(_\w+)?|xp_history|pairs_and_teams(_archive)?|puzzle_picker|membership|organized_events|unlisted_puzzles|data_imports|export_puzzler_data|affiliate_dashboard|settings(_\w+)?|edit_profile|push_notification_settings|notification_settings_topic)$/';

    /**
     * @param null|string $playerId the player the page is about, from its address
     * @param null|string $viewerId null for a guest, who has no Me: the two of its lines a guest can open stand in More
     */
    public static function ofPage(string $route, null|string $playerId, null|string $viewerId): null|self
    {
        return match (true) {
            $route === 'hub' => self::Home,
            $route === 'puzzles', preg_match(self::PUZZLES, $route) === 1 => self::Puzzles,
            in_array($route, ['marketplace', 'marketplace_puzzle', 'marketplace_how_it_works'], true) => self::Marketplace,
            in_array($route, ['players', 'players_directory', 'players_per_country'], true) => self::Community,
            preg_match(self::LEADERBOARDS, $route) === 1 => self::Leaderboards,
            $route === 'events', preg_match(self::EVENTS, $route) === 1 => self::Events,
            preg_match(self::MORE, $route) === 1 => self::More,
            preg_match(self::PLAYER, $route) === 1 => $viewerId !== null && ($playerId === null || $playerId === $viewerId) ? self::Me : self::Community,
            $viewerId !== null && preg_match(self::ME, $route) === 1 => self::Me,
            $viewerId === null && in_array($route, ['puzzle_picker', 'membership'], true) => self::More,
            default => null,
        };
    }
}
