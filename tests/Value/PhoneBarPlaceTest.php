<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\PhoneBarPlace;

/**
 * Which of the five places is lit on which page of the website on a phone (docs/design-system/phone-bar.md).
 */
final class PhoneBarPlaceTest extends TestCase
{
    private const string VIEWER = '018d0000-0000-7000-8000-000000000001';
    private const string OTHER = '018d0000-0000-7000-8000-000000000002';

    /** @return iterable<string, array{string, null|string, null|string, null|PhoneBarPlace}> */
    public static function pages(): iterable
    {
        yield 'Home' => ['hub', null, null, PhoneBarPlace::Home];
        yield 'a puzzle' => ['puzzle_detail', null, null, PhoneBarPlace::Puzzles];
        yield 'the marketplace, a shortcut of Puzzles' => ['marketplace', null, null, PhoneBarPlace::Puzzles];
        yield 'scanning' => ['multiscan', null, self::VIEWER, PhoneBarPlace::Puzzles];
        yield 'an artist' => ['artist_detail', null, null, PhoneBarPlace::Puzzles];
        yield 'what to solve next' => ['puzzle_picker', null, self::VIEWER, PhoneBarPlace::Puzzles];
        yield 'adding a time' => ['puzzle_add', null, self::VIEWER, PhoneBarPlace::Add];
        yield 'saving the stopwatch' => ['finish_stopwatch', null, self::VIEWER, PhoneBarPlace::Add];
        yield 'the players' => ['players', null, null, PhoneBarPlace::Community];
        yield 'an event' => ['event_detail', null, null, PhoneBarPlace::Community];
        yield 'the ratings' => ['msp_rating_ladder', null, null, PhoneBarPlace::Community];
        yield 'comparing' => ['comparison', null, self::VIEWER, PhoneBarPlace::Community];
        yield 'another player' => ['player_profile', self::OTHER, self::VIEWER, PhoneBarPlace::Community];
        yield 'my profile' => ['player_profile', self::VIEWER, self::VIEWER, PhoneBarPlace::Me];
        yield 'the page Me' => ['me', null, self::VIEWER, PhoneBarPlace::Me];
        yield 'the page Me, a guest' => ['me', null, null, PhoneBarPlace::Me];
        yield 'the settings' => ['settings_privacy', null, self::VIEWER, PhoneBarPlace::Me];
        yield 'a topic of the notifications' => ['notification_settings_topic', null, self::VIEWER, PhoneBarPlace::Me];
        yield 'messages' => ['conversations_list', null, self::VIEWER, null];
        yield 'help' => ['faq', null, self::VIEWER, null];
        yield 'membership, a guest' => ['membership', null, null, null];
        yield 'a moderator\'s page' => ['admin_revenue', null, self::VIEWER, null];
    }

    #[DataProvider('pages')]
    public function testThePlaceOfAPage(string $route, null|string $playerId, null|string $viewerId, null|PhoneBarPlace $place): void
    {
        self::assertSame($place, PhoneBarPlace::ofPage($route, $playerId, $viewerId));
    }
}
