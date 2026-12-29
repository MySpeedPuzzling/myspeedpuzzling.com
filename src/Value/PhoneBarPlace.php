<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The five places of the website's bar on a phone (templates/phone_bar/, docs/design-system/phone-bar.md) and the pages that
 * belong to each. The address decides, so a reload, Back and a link from elsewhere light the same place. The map is that of
 * the computer's top bar (DeskBarWord); a page that has no word among the five belongs to the place whose shortcuts lead
 * to it (docs/design-system/shortcuts.md). Help, messages and the moderators' pages light nothing.
 */
enum PhoneBarPlace: string
{
    case Home = 'home';
    case Puzzles = 'puzzles';
    case Add = 'add';
    case Community = 'community';
    case Me = 'me';

    private const string PUZZLES = '/^(puzzle_picker|puzzle_brands|artists|artist_detail(_page)?|multiscan|puzzles_needing_improvement)$/';
    private const string COMMUNITY = '/^(comparison|partner_finder|recent_activity|badges_overview)$/';

    /**
     * @param null|string $playerId the player the page is about, from its address
     * @param null|string $viewerId null for a guest
     */
    public static function ofPage(string $route, null|string $playerId, null|string $viewerId): null|self
    {
        return match (true) {
            // A guest's too: the computer's bar has no Me for them
            $route === 'me' => self::Me,
            in_array($route, ['puzzle_add', 'finish_stopwatch'], true) => self::Add,
            preg_match(self::PUZZLES, $route) === 1 => self::Puzzles,
            preg_match(self::COMMUNITY, $route) === 1 => self::Community,
            default => match (DeskBarWord::ofPage($route, $playerId, $viewerId)) {
                DeskBarWord::Home => self::Home,
                DeskBarWord::Puzzles, DeskBarWord::Marketplace => self::Puzzles,
                DeskBarWord::Community, DeskBarWord::Leaderboards, DeskBarWord::Events => self::Community,
                DeskBarWord::Me => self::Me,
                DeskBarWord::More, null => null,
            },
        };
    }
}
