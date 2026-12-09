<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Navigation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Navigation\NavigationPlace;

/**
 * The route → place table of phase 1b (docs/features/home-feed/phase-1b-navigation.md, Decisions 6): one source for
 * the desktop bar's active link and the phone tab bar's active tab.
 */
final class NavigationPlaceTest extends TestCase
{
    private const string VIEWER = '018d0000-0000-0000-0000-000000000001';
    private const string OTHER = '018d0000-0000-0000-0000-000000000003';

    /**
     * @return iterable<string, array{string|null, string|null, string|null, NavigationPlace|null}>
     */
    public static function routes(): iterable
    {
        yield 'hub' => ['hub', null, self::VIEWER, NavigationPlace::Home];
        yield 'homepage (guest)' => ['homepage', null, null, NavigationPlace::Home];
        yield 'puzzles' => ['puzzles', null, null, NavigationPlace::Puzzles];
        yield 'puzzle detail' => ['puzzle_detail', null, null, NavigationPlace::Puzzles];
        yield 'brand page' => ['brand_puzzles', null, null, NavigationPlace::Puzzles];
        yield 'pieces page' => ['pieces_hardest_puzzles', null, null, NavigationPlace::Puzzles];
        yield 'artist' => ['artist_detail', null, null, NavigationPlace::Puzzles];
        yield 'marketplace' => ['marketplace', null, self::VIEWER, NavigationPlace::Puzzles];
        yield 'What next? (guest)' => ['puzzle_picker', null, null, NavigationPlace::Puzzles];
        yield 'What next? (signed in)' => ['puzzle_picker', null, self::VIEWER, NavigationPlace::Me];
        yield 'add' => ['puzzle_add', null, self::VIEWER, NavigationPlace::Add];
        yield 'add from the stopwatch' => ['finish_stopwatch', null, self::VIEWER, NavigationPlace::Add];
        yield 'stopwatch' => ['stopwatch', null, self::VIEWER, NavigationPlace::Add];
        yield 'edit a time' => ['edit_time', null, self::VIEWER, NavigationPlace::Add];
        yield 'community' => ['players', null, null, NavigationPlace::Community];
        yield 'leaderboards' => ['ladder', null, null, NavigationPlace::Community];
        yield 'a leaderboard' => ['ladder_solo_500_pieces_country', null, null, NavigationPlace::Community];
        yield 'events' => ['events', null, null, NavigationPlace::Community];
        yield 'an event' => ['event_detail', null, null, NavigationPlace::Community];
        yield 'events archive' => ['events_archive', null, null, NavigationPlace::Community];
        yield 'a series' => ['competition_series_detail', null, null, NavigationPlace::Community];
        yield 'an organiser' => ['organization_detail', null, null, NavigationPlace::Community];
        yield 'a league' => ['league_detail', null, null, NavigationPlace::Community];
        yield 'another player' => ['player_profile', self::OTHER, self::VIEWER, NavigationPlace::Community];
        yield 'a player for a guest' => ['player_profile', self::OTHER, null, NavigationPlace::Community];
        yield 'own profile' => ['player_profile', self::VIEWER, self::VIEWER, NavigationPlace::Me];
        yield 'own statistics' => ['player_statistics', self::VIEWER, self::VIEWER, NavigationPlace::Me];
        yield 'another player\'s library' => ['puzzle_library', self::OTHER, self::VIEWER, NavigationPlace::Community];
        yield 'you' => ['you', null, self::VIEWER, NavigationPlace::Me];
        yield 'edit profile' => ['edit_profile', null, self::VIEWER, NavigationPlace::Me];
        yield 'membership' => ['membership', null, null, NavigationPlace::Me];
        yield 'import' => ['data_import_detail', null, self::VIEWER, NavigationPlace::Me];
        yield 'push settings' => ['push_notification_settings', null, self::VIEWER, NavigationPlace::Me];
        yield 'messages: none' => ['conversations', null, self::VIEWER, null];
        yield 'notifications: none' => ['notifications', null, self::VIEWER, null];
        yield 'faq: none' => ['faq', null, null, null];
        yield 'no route' => [null, null, null, null];
    }

    #[DataProvider('routes')]
    public function testThePlaceOfAPage(null|string $route, null|string $routePlayerId, null|string $viewer, null|NavigationPlace $place): void
    {
        self::assertSame($place, NavigationPlace::forRoute($route, $routePlayerId, $viewer));
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function subPlaces(): iterable
    {
        yield 'puzzles' => ['puzzles', null];
        yield 'marketplace' => ['marketplace', 'marketplace'];
        yield 'marketplace item' => ['marketplace_puzzle', 'marketplace'];
        yield 'community' => ['players', null];
        yield 'leaderboards' => ['ladder', 'ladder'];
        yield 'a leaderboard' => ['ladder_solo_500_pieces_country', 'ladder'];
        yield 'events' => ['events', 'events'];
        yield 'events archive' => ['events_archive', 'events'];
        yield 'an event' => ['event_detail', 'events'];
        yield 'a series' => ['competition_series_detail', 'events'];
        yield 'an organiser' => ['organization_detail', 'events'];
        yield 'a league' => ['league_detail', 'events'];
        yield 'another player' => ['player_profile', null];
        yield 'no route' => [null, null];
    }

    #[DataProvider('subPlaces')]
    public function testTheDesktopLinkInsideAPlace(null|string $route, null|string $subPlace): void
    {
        self::assertSame($subPlace, NavigationPlace::subPlaceForRoute($route));
    }
}
