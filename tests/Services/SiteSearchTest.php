<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchEvent;
use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchOrganizer;
use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchResults;
use SpeedPuzzling\Web\Services\SiteSearch;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\EventsTextQuery;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The site search's groups (docs/features/site-search.md): organizers and events by the events page's text rule, public
 * ones only, a series found by name keeping its editions out, the best-matching group first
 */
final class SiteSearchTest extends KernelTestCase
{
    private function search(string $query): SiteSearchResults
    {
        self::bootKernel();

        return self::getContainer()->get(SiteSearch::class)->search($query, 'en');
    }

    public function testOrganizersAndEventsAreFoundByEveryTypedWord(): void
    {
        $results = $this->search('riverbend');

        self::assertContains(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $this->organizerNames($results));
        self::assertContains(OrganizationFixture::COMPETITION_RIVERBEND_OPEN_NAME, $this->eventNames($results));
        self::assertContains(OrganizationFixture::SERIES_RIVERBEND_VIRTUAL_NAME, $this->eventNames($results));

        $twoWords = $this->search('riverbend spring');
        self::assertSame([OrganizationFixture::COMPETITION_RIVERBEND_OPEN_NAME], $this->eventNames($twoWords));
        self::assertSame([], $this->organizerNames($twoWords), 'Every word must be in the organizer\'s text');
    }

    public function testTheOrganizerLinksItsPageWithTheDirectorysCounts(): void
    {
        $organizer = $this->search(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME)->organizers[0] ?? null;

        self::assertInstanceOf(SiteSearchOrganizer::class, $organizer);
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG, $organizer->slug);
        self::assertGreaterThan(0, $organizer->seriesCount + $organizer->eventsCount);
    }

    public function testASeriesFoundByItsNameKeepsItsEditionsOut(): void
    {
        $events = $this->search('lantern brewing')->events;

        self::assertCount(1, $events);
        self::assertTrue($events[0]->isSeries);
        self::assertSame('/en/series/' . OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG, $events[0]->url);
    }

    public function testSeriesFirstThenUpcomingThenPast(): void
    {
        $events = $this->search('riverbend')->events;
        $kinds = array_map(static fn (SiteSearchEvent $event): string => $event->isSeries ? 'series' : ($event->isUpcoming ? 'upcoming' : 'past'), $events);

        $rank = ['series' => 0, 'upcoming' => 1, 'past' => 2];
        $ranks = array_map(static fn (string $kind): int => $rank[$kind], $kinds);
        $sorted = $ranks;
        sort($sorted);
        self::assertSame($sorted, $ranks, implode(', ', $kinds));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideItemsNeverFound(): iterable
    {
        yield 'draft one-time event' => [OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME];
        yield 'draft edition of a published series' => [OrganizationFixture::EDITION_LANTERN_DRAFT_NAME];
        yield 'draft series' => [OrganizationFixture::SERIES_QUIET_PINES_DRAFT_NAME];
        yield 'edition of a draft series' => [OrganizationFixture::EDITION_QUIET_PINES_1_NAME];
        yield 'draft organization' => [OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_NAME];
        yield 'organization waiting for approval' => [OrganizationFixture::ORGANIZATION_MAPLE_PENDING_NAME];
        yield 'series waiting for approval' => [OrganizationFixture::SERIES_MAPLE_PENDING_NAME];
        yield 'draft event waiting for approval' => [OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT_NAME];
        yield 'past draft event' => [OrganizationFixture::COMPETITION_DRAFT_PAST_NAME];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideItemsNeverFound')]
    public function testNeverADraftOrAnUnapprovedItem(string $name): void
    {
        $results = $this->search($name);

        self::assertNotContains($name, $this->eventNames($results));
        self::assertNotContains($name, $this->organizerNames($results));
    }

    public function testTheGroupWithTheBestNameMatchComesFirst(): void
    {
        self::assertSame(SiteSearchResults::ORGANIZERS, $this->search(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME)->order[0]);
        self::assertSame(SiteSearchResults::PLAYERS, $this->search(PlayerFixture::PLAYER_WITH_STRIPE_NAME)->order[0]);
    }

    public function testTheOrderOfEqualGroupsIsTheDefaultOne(): void
    {
        self::assertSame(SiteSearchResults::DEFAULT_ORDER, SiteSearch::order([]));
        self::assertSame(
            [SiteSearchResults::EVENTS, SiteSearchResults::PLAYERS, SiteSearchResults::PUZZLES, SiteSearchResults::ORGANIZERS, SiteSearchResults::BRANDS, SiteSearchResults::ARTISTS],
            SiteSearch::order([SiteSearchResults::EVENTS => 3, SiteSearchResults::PLAYERS => 2, SiteSearchResults::PUZZLES => 1]),
        );
    }

    public function testNameTiers(): void
    {
        $query = EventsTextQuery::fromUserInput('sarah');

        self::assertSame(3, SiteSearch::tier('Sarah', $query, 'sárah'));
        self::assertSame(2, SiteSearch::tier('sarah', $query, 'Sarah Does Puzzles'));
        self::assertSame(1, SiteSearch::tier('sarah', $query, 'Puzzles by Sarah'));
        self::assertSame(0, SiteSearch::tier('sarah', $query, 'Riverbend'));
        self::assertSame(0, SiteSearch::tier('sarah', $query, null));
    }

    public function testNothingToSearchForAnswersNothing(): void
    {
        self::assertTrue($this->search("  \u{200B}  ")->isEmpty());
    }

    public function testAPlayersCodeIsFoundWithTheHashItIsShownWith(): void
    {
        $players = $this->search('#player4')->players;

        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $players[0]->playerId ?? null);
    }

    /**
     * @return list<string>
     */
    private function eventNames(SiteSearchResults $results): array
    {
        return array_map(static fn (SiteSearchEvent $event): string => $event->name, $results->events);
    }

    /**
     * @return list<string>
     */
    private function organizerNames(SiteSearchResults $results): array
    {
        return array_map(static fn (SiteSearchOrganizer $organizer): string => $organizer->name, $results->organizers);
    }
}
