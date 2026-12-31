<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\DeskBarWord;

/**
 * Which word of the computer's top bar is lit on which page (docs/design-system/top-bar.md).
 */
final class DeskBarWordTest extends TestCase
{
    private const string VIEWER = '018d0000-0000-7000-8000-000000000001';
    private const string OTHER = '018d0000-0000-7000-8000-000000000002';

    /** @return iterable<string, array{string, null|string, null|string, null|DeskBarWord}> */
    public static function pages(): iterable
    {
        yield 'Home' => ['hub', null, self::VIEWER, DeskBarWord::Home];
        yield 'the puzzle database' => ['puzzles', null, null, DeskBarWord::Puzzles];
        yield 'a puzzle' => ['puzzle_detail', null, null, DeskBarWord::Puzzles];
        yield 'the listings of one puzzle' => ['marketplace_puzzle', null, null, DeskBarWord::Marketplace];
        yield 'the ratings' => ['msp_rating_ladder', null, null, DeskBarWord::Leaderboards];
        yield 'an event' => ['event_detail', null, null, DeskBarWord::Events];
        yield 'an edition of a series' => ['edition_detail', null, null, DeskBarWord::Events];
        yield 'a guide' => ['guide_speed_puzzling_tips', null, null, DeskBarWord::More];
        yield 'my profile' => ['player_profile', self::VIEWER, self::VIEWER, DeskBarWord::Me];
        yield 'another player' => ['player_profile', self::OTHER, self::VIEWER, DeskBarWord::Community];
        yield 'a player, seen by a guest' => ['player_profile', self::OTHER, null, DeskBarWord::Community];
        yield 'my wish list' => ['wish_list_detail', self::VIEWER, self::VIEWER, DeskBarWord::Me];
        yield 'my photo wall' => ['photo_wall', null, self::VIEWER, DeskBarWord::Me];
        yield 'a page of the settings' => ['settings_privacy', null, self::VIEWER, DeskBarWord::Me];
        yield 'a topic of the notifications' => ['notification_settings_topic', null, self::VIEWER, DeskBarWord::Me];
        yield 'membership' => ['membership', null, self::VIEWER, DeskBarWord::Me];
        yield 'membership, a guest' => ['membership', null, null, DeskBarWord::More];
        yield 'what to solve next, a guest' => ['puzzle_picker', null, null, DeskBarWord::More];
        yield 'messages' => ['conversations_list', null, self::VIEWER, null];
        yield 'adding a puzzle' => ['puzzle_add', null, self::VIEWER, null];
        yield 'a moderator\'s page' => ['admin_revenue', null, self::VIEWER, null];
    }

    #[DataProvider('pages')]
    public function testTheWordOfAPage(string $route, null|string $playerId, null|string $viewerId, null|DeskBarWord $word): void
    {
        self::assertSame($word, DeskBarWord::ofPage($route, $playerId, $viewerId));
    }
}
