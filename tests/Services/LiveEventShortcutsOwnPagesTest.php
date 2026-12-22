<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\CompetitionReference;
use SpeedPuzzling\Web\Results\LiveEventCandidate;
use SpeedPuzzling\Web\Services\LiveEventShortcuts;
use SpeedPuzzling\Web\Value\LiveEventDays;

/**
 * "Your event is live" keeps away from every page of its event (docs/features/live-event-shortcut.md "Where it is
 * hidden") - recognised by the request's route and its parameters, no statement
 */
final class LiveEventShortcutsOwnPagesTest extends TestCase
{
    private const string ID = '019b0000-0000-7000-8000-00000000aaaa';
    private const string ROUND = '019b0000-0000-7000-8000-00000000bbbb';
    private const string COLLECTION = '019b0000-0000-7000-8000-00000000eeee';

    /**
     * @return iterable<string, array{bool, string, null|string, array<string, string>}>
     */
    public static function providePages(): iterable
    {
        yield 'event page' => [true, 'one', 'event_detail.en', ['slug' => 'lakeside-day']];
        yield 'its round results' => [true, 'one', 'event_round_results.cs', ['slug' => 'lakeside-day', 'roundSlug' => 'final']];
        yield 'its photos, partners, standings' => [true, 'one', 'event_photos.en', ['slug' => 'lakeside-day']];
        yield 'another event page' => [false, 'one', 'event_detail.en', ['slug' => 'other-day']];
        yield 'a brand of the same slug' => [false, 'one', 'brand_puzzles.en', ['slug' => 'lakeside-day']];
        yield 'manage page by id' => [true, 'one', 'manage_competition.en', ['competitionId' => self::ID]];
        yield 'manage page, id in capitals' => [true, 'one', 'manage_competition.en', ['competitionId' => strtoupper(self::ID)]];
        yield 'a round\'s control room' => [true, 'one', 'online_round_control.en', ['roundId' => self::ROUND]];
        yield 'another event\'s organiser page' => [false, 'one', 'manage_competition.en', ['competitionId' => '019b0000-0000-7000-8000-00000000cccc']];
        yield 'the compete page' => [true, 'one', 'compete_page.en', ['token' => 'MyPersonalToken1']];
        yield 'the join link' => [true, 'one', 'online_join_page', ['token' => 'JoinToken22']];
        yield 'somebody else\'s compete page' => [false, 'one', 'compete_page.en', ['token' => 'OtherToken']];
        yield 'its organisation\'s venue' => [true, 'one', 'online_venue_page.en', ['slug' => 'lake-club']];
        yield 'the venue\'s short link' => [true, 'one', 'online_venue_link', ['slug' => 'lake-club']];
        yield 'an edition page' => [true, 'edition', 'edition_detail.en', ['seriesSlug' => 'lake-nights', 'editionSlug' => 'night-3']];
        yield 'its round results (edition)' => [true, 'edition', 'edition_round_results.en', ['seriesSlug' => 'lake-nights', 'editionSlug' => 'night-3', 'roundSlug' => 'r1']];
        yield 'another edition of the series' => [false, 'edition', 'edition_detail.en', ['seriesSlug' => 'lake-nights', 'editionSlug' => 'night-4']];
        yield 'the series page' => [false, 'edition', 'competition_series_detail.en', ['slug' => 'lake-nights']];
        yield 'an edition is not an event page of its slug' => [false, 'edition', 'event_detail.en', ['slug' => 'night-3']];
        yield 'its "Puzzles people bring"' => [true, 'one', 'event_collection.en', ['collectionId' => self::COLLECTION]];
        yield 'adding to it' => [true, 'one', 'event_collection_add.en', ['collectionId' => strtoupper(self::COLLECTION)]];
        yield 'another event\'s puzzles' => [false, 'one', 'event_collection.en', ['collectionId' => '019b0000-0000-7000-8000-00000000dddd']];
        yield 'any other page' => [false, 'one', 'faq.en', []];
        yield 'no route (an error page)' => [false, 'one', null, []];
    }

    /**
     * @param array<string, string> $parameters
     */
    #[DataProvider('providePages')]
    public function testItsOwnPages(bool $expected, string $kind, null|string $route, array $parameters): void
    {
        $reference = $kind === 'edition'
            ? new CompetitionReference(name: 'Night 3', slug: 'night-3', seriesName: 'Lake Nights', seriesSlug: 'lake-nights')
            : new CompetitionReference(name: 'Lakeside Day', slug: 'lakeside-day');

        $candidate = new LiveEventCandidate(
            competitionId: self::ID,
            reference: $reference,
            isOnline: true,
            isOrganiser: false,
            competeToken: 'MyPersonalToken1',
            joinToken: 'JoinToken22',
            venueSlug: 'lake-club',
            roundIds: [self::ROUND],
            days: LiveEventDays::ofRoundDays([]),
            eventCollectionIds: [self::COLLECTION],
        );

        self::assertSame($expected, LiveEventShortcuts::isOnItsPage($candidate, $route, $parameters));
    }
}
