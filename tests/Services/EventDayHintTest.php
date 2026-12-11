<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\EventDaySuggestion;
use SpeedPuzzling\Web\Services\EventDayHint;
use SpeedPuzzling\Web\Tests\PopularPuzzlesSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\EventDaySource;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The add/edit form's "When was it?" suggestion (docs/features/event-day-hint.md): the event's day for the puzzle - a
 * round that used it (in the player's zone), the event's one day, or the day most other players' results carry - offered
 * only when it is earlier than the form's date
 */
final class EventDayHintTest extends KernelTestCase
{
    use PopularPuzzlesSeeding;

    private EventDayHint $hint;

    /** @var list<string> */
    private array $players;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->hint = self::getContainer()->get(EventDayHint::class);
        $this->players = self::seedPopularPlayers(8);
    }

    public function testARoundThatUsedThePuzzleNamesItsDay(): void
    {
        $eventId = self::seedPopularEvent('Hazel Grove Open', day: null);
        $puzzleId = self::seedPopularPuzzle('Hazel Grove');
        self::seedPopularRoundPuzzle($eventId, $puzzleId, '-30 days');

        $suggestion = $this->suggest($eventId, $puzzleId);

        self::assertNotNull($suggestion);
        self::assertSame(EventDaySource::Round, $suggestion->source);
        self::assertSame('Hazel Grove Open', $suggestion->eventName);
        self::assertSame(TestClock::now()->modify('-30 days')->setTimezone(new DateTimeZone('Europe/Prague'))->format('Y-m-d'), $suggestion->day->format('Y-m-d'));
    }

    public function testTheRoundsStartIsTheDayInThePlayersZone(): void
    {
        $eventId = self::seedPopularEvent('Midnight Lantern Race', day: null);
        $puzzleId = self::seedPopularPuzzle('Midnight Lantern');
        $roundPuzzleId = self::seedPopularRoundPuzzle($eventId, $puzzleId, '-30 days');

        // 23:30 UTC - the next day in Prague, still the same day in Toronto
        $start = TestClock::now()->setTimezone(new DateTimeZone('UTC'))->modify('-30 days')->setTime(23, 30);
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_round SET starts_at = :start, timezone = :zone WHERE id = (SELECT round_id FROM competition_round_puzzle WHERE id = :id)',
            ['start' => $start->format('Y-m-d H:i:s'), 'zone' => 'Europe/Prague', 'id' => $roundPuzzleId],
        );

        self::assertSame($start->format('Y-m-d'), $this->suggest($eventId, $puzzleId, playerZone: 'America/Toronto')?->day->format('Y-m-d'));
        self::assertSame($start->modify('+1 day')->format('Y-m-d'), $this->suggest($eventId, $puzzleId, browserZone: 'Europe/Prague')?->day->format('Y-m-d'));
        self::assertSame($start->format('Y-m-d'), $this->suggest($eventId, $puzzleId, playerZone: 'America/Toronto', browserZone: 'Europe/Prague')?->day->format('Y-m-d'), 'The saved zone wins over the browser\'s.');
    }

    public function testAnEventOfOneDayNamesItWithoutARound(): void
    {
        $eventId = self::seedPopularEvent('Willow Bank Classic', day: '-20 days');
        $puzzleId = self::seedPopularPuzzle('Willow Bank');

        $suggestion = $this->suggest($eventId, $puzzleId);

        self::assertSame(EventDaySource::Event, $suggestion?->source);
        self::assertSame(TestClock::now()->modify('-20 days')->format('Y-m-d'), $suggestion->day->format('Y-m-d'));
    }

    public function testAnEventsSpanIsItsDatesAndItsRoundsTogether(): void
    {
        // Dated one day, its round (with another puzzle) on another: no single day
        $eventId = self::seedPopularEvent('Elm Street Jam', day: '-20 days');
        self::seedPopularRoundPuzzle($eventId, self::seedPopularPuzzle('Elm Street Other'), '-10 days');
        self::assertNull($this->suggest($eventId, self::seedPopularPuzzle('Elm Street')));

        // Undated, one round on one day: that day
        $undated = self::seedPopularEvent('Birch Lane Jam', day: null);
        self::seedPopularRoundPuzzle($undated, self::seedPopularPuzzle('Birch Lane Other'), '-12 days');
        $suggestion = $this->suggest($undated, self::seedPopularPuzzle('Birch Lane'));
        self::assertSame(EventDaySource::Event, $suggestion?->source);
        self::assertSame(TestClock::now()->modify('-12 days')->format('Y-m-d'), $suggestion->day->format('Y-m-d'));

        // Only date_to set: one day, as on the events page
        $endOnly = self::seedPopularEvent('Ash Court Jam', day: null);
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition SET date_to = :to WHERE id = :id',
            ['to' => TestClock::now()->modify('-7 days')->format('Y-m-d'), 'id' => $endOnly],
        );
        self::assertSame(TestClock::now()->modify('-7 days')->format('Y-m-d'), $this->suggest($endOnly, self::seedPopularPuzzle('Ash Court'))?->day->format('Y-m-d'));
    }

    public function testAnUndatedEventNamesTheDayOtherPlayersResultsCarry(): void
    {
        $eventId = self::seedPopularEvent('Cedar Online Speed Events', day: null);
        $puzzleId = self::seedPopularPuzzle('Cedar Kitchen');
        self::seedPopularResults($puzzleId, array_slice($this->players, 0, 3), trackedAgo: '-40 days', finishedAgo: '-40 days', competitionId: $eventId);
        self::seedPopularResults($puzzleId, array_slice($this->players, 3, 1), trackedAgo: '-39 days', finishedAgo: '-39 days', competitionId: $eventId);

        $suggestion = $this->suggest($eventId, $puzzleId, playerId: $this->players[7]);

        self::assertSame(EventDaySource::Results, $suggestion?->source);
        self::assertSame(TestClock::now()->modify('-40 days')->format('Y-m-d'), $suggestion->day->format('Y-m-d'));
    }

    public function testTheResultsDayNeedsTwoOtherPlayersAndHalfTheResults(): void
    {
        $eventId = self::seedPopularEvent('Pebble Path Meetups', day: null);

        $one = self::seedPopularPuzzle('Pebble One');
        self::seedPopularResults($one, array_slice($this->players, 0, 1), trackedAgo: '-40 days', finishedAgo: '-40 days', competitionId: $eventId);
        self::assertNull($this->suggest($eventId, $one), 'One result is no event day.');

        $spread = self::seedPopularPuzzle('Pebble Spread');
        self::seedPopularResults($spread, array_slice($this->players, 0, 2), trackedAgo: '-40 days', finishedAgo: '-40 days', competitionId: $eventId);
        self::seedPopularResults($spread, array_slice($this->players, 2, 3), trackedAgo: '-10 days', finishedAgo: '-10 days', competitionId: $eventId);
        self::assertSame(TestClock::now()->modify('-10 days')->format('Y-m-d'), $this->suggest($eventId, $spread)?->day->format('Y-m-d'));

        $own = self::seedPopularPuzzle('Pebble Own');
        self::seedPopularResults($own, array_slice($this->players, 0, 1), trackedAgo: '-40 days', finishedAgo: '-40 days', competitionId: $eventId);
        self::seedPopularResults($own, array_slice($this->players, 1, 1), trackedAgo: '-40 days', finishedAgo: '-40 days', competitionId: $eventId);
        self::assertNull($this->suggest($eventId, $own, playerId: $this->players[1]), 'The player\'s own result is not "others".');
    }

    public function testAnEvenSplitOfDaysNamesNeither(): void
    {
        $eventId = self::seedPopularEvent('Fern Hollow Meetups', day: null);
        $puzzleId = self::seedPopularPuzzle('Fern Hollow');
        self::seedPopularResults($puzzleId, array_slice($this->players, 0, 2), trackedAgo: '-40 days', finishedAgo: '-40 days', competitionId: $eventId);
        self::seedPopularResults($puzzleId, array_slice($this->players, 2, 2), trackedAgo: '-33 days', finishedAgo: '-33 days', competitionId: $eventId);

        self::assertNull($this->suggest($eventId, $puzzleId));
    }

    public function testResultsOfAnEditionThatIsNotPublicTellNothing(): void
    {
        $seriesId = self::seedPopularSeries('Quartz Weekly');
        $draftEdition = self::seedPopularEvent('Quartz #4', draft: true, day: null, seriesId: $seriesId);
        $puzzleId = self::seedPopularPuzzle('Quartz Four');
        self::seedPopularResults($puzzleId, array_slice($this->players, 0, 4), trackedAgo: '-25 days', finishedAgo: '-25 days', competitionId: $draftEdition);

        self::assertNull($this->hint->forPick('series:' . $seriesId, $puzzleId, 1, null, null, null, null));
    }

    public function testRulesOneAndTwoReadARoundsDayInThePlayersZone(): void
    {
        // One round at 23:30 UTC (Prague: the next day) holding another puzzle - the event's one day is the round's day
        // in the player's zone, as rule 1 would give it
        $eventId = self::seedPopularEvent('Late Night Online', day: null);
        $roundPuzzleId = self::seedPopularRoundPuzzle($eventId, self::seedPopularPuzzle('Late Night Other'), '-30 days');
        $start = TestClock::now()->setTimezone(new DateTimeZone('UTC'))->modify('-30 days')->setTime(23, 30);
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_round SET starts_at = :start, timezone = :zone WHERE id = (SELECT round_id FROM competition_round_puzzle WHERE id = :id)',
            ['start' => $start->format('Y-m-d H:i:s'), 'zone' => 'Europe/Prague', 'id' => $roundPuzzleId],
        );
        $puzzleId = self::seedPopularPuzzle('Late Night');

        $toronto = $this->suggest($eventId, $puzzleId, playerZone: 'America/Toronto');
        self::assertSame(EventDaySource::Event, $toronto?->source);
        self::assertSame($start->format('Y-m-d'), $toronto->day->format('Y-m-d'));
        self::assertSame($start->modify('+1 day')->format('Y-m-d'), $this->suggest($eventId, $puzzleId, playerZone: 'Europe/Prague')?->day->format('Y-m-d'));
    }

    public function testASeriesPickNamesTheDayOfItsSeriesResults(): void
    {
        $seriesId = self::seedPopularSeries('Aurora Weekly Jam');
        $puzzleId = self::seedPopularPuzzle('Aurora Fields');
        self::seedPopularResults($puzzleId, array_slice($this->players, 0, 4), trackedAgo: '-25 days', finishedAgo: '-25 days', seriesId: $seriesId);

        $suggestion = $this->hint->forPick('series:' . $seriesId, $puzzleId, 1, null, null, null, null);

        self::assertSame(EventDaySource::Results, $suggestion?->source);
        self::assertSame('Aurora Weekly Jam', $suggestion->eventName);
    }

    public function testASeriesPickMatchedToAnEditionByItsPuzzleNamesTheRoundsDay(): void
    {
        $seriesId = self::seedPopularSeries('Harbor Lights Weekly');
        $editionId = self::seedPopularEvent('Harbor Lights #12', day: null, seriesId: $seriesId);
        $puzzleId = self::seedPopularPuzzle('Harbor Lights Twelve');
        self::seedPopularRoundPuzzle($editionId, $puzzleId, '-15 days');

        $suggestion = $this->hint->forPick('series:' . $seriesId, $puzzleId, 1, null, null, null, null);

        self::assertSame(EventDaySource::Round, $suggestion?->source);
        self::assertSame('Harbor Lights #12', $suggestion->eventName);
    }

    public function testNothingIsOfferedForTheFormsDayOrALaterOne(): void
    {
        $eventId = self::seedPopularEvent('Juniper Day', day: '-20 days');
        $puzzleId = self::seedPopularPuzzle('Juniper');

        self::assertNull($this->suggest($eventId, $puzzleId, formDay: TestClock::now()->modify('-20 days')), 'The form has the day already.');
        self::assertNull($this->suggest($eventId, $puzzleId, formDay: TestClock::now()->modify('-25 days')), 'The form has an earlier day - the player knows better.');
        self::assertNotNull($this->suggest($eventId, $puzzleId, formDay: TestClock::now()->modify('-19 days')));
    }

    public function testAComingEventOrAMultiDayEventWithoutAnythingElseOffersNothing(): void
    {
        $coming = self::seedPopularEvent('Tomorrow Sprint', day: '+1 day');
        self::assertNull($this->suggest($coming, self::seedPopularPuzzle('Tomorrow')));

        $long = self::seedPopularEvent('Long Weekend Festival', day: '-20 days');
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition SET date_to = :to WHERE id = :id',
            ['to' => TestClock::now()->modify('-18 days')->format('Y-m-d'), 'id' => $long],
        );
        self::assertNull($this->suggest($long, self::seedPopularPuzzle('Long Weekend')), 'A multi-day event names no single day.');
    }

    public function testADraftEventOrGarbageOffersNothing(): void
    {
        $draft = self::seedPopularEvent('Hidden Draft Day', draft: true, day: '-20 days');
        $puzzleId = self::seedPopularPuzzle('Hidden Draft');

        self::assertNull($this->suggest($draft, $puzzleId));
        self::assertNull($this->hint->forPick('not-a-pick', $puzzleId, 1, null, null, null, null));
        self::assertNull($this->hint->forPick($draft, 'not-a-puzzle', 1, null, null, null, null));
        self::assertNull($this->hint->forPick('series:' . $draft, $puzzleId, 1, null, null, null, null));
        self::assertNull($this->hint->forPick(null, null, 1, null, null, 'Not/AZone', 'Garbage'));
    }

    private function suggest(
        string $eventId,
        string $puzzleId,
        null|DateTimeImmutable $formDay = null,
        null|string $playerId = null,
        null|string $playerZone = null,
        null|string $browserZone = null,
    ): null|EventDaySuggestion {
        return $this->hint->forPick($eventId, $puzzleId, 1, $formDay, $playerId, $playerZone, $browserZone);
    }
}
