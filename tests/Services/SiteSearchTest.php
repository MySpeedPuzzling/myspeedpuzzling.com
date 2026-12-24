<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Manufacturer;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchBrand;
use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchEvent;
use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchOrganizer;
use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchResults;
use SpeedPuzzling\Web\Services\SiteSearch;
use SpeedPuzzling\Web\Tests\ChangesPuzzleRecords;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\EventsTextQuery;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The site search's groups (docs/features/site-search.md): organizers and events by the events page's text rule, public
 * ones only, a series found by name keeping its editions out, the best-matching group first
 */
final class SiteSearchTest extends KernelTestCase
{
    use ChangesPuzzleRecords;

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

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideExactBrandNames(): iterable
    {
        yield 'as written' => ['Trefl'];
        yield 'other case, accent and spaces' => ['  TRÉFL '];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideExactBrandNames')]
    public function testABrandNamedExactlyAsTypedComesBeforeAPuzzleOfTheSameName(string $query): void
    {
        $this->addPuzzleNamed('Trefl');

        $results = $this->search($query);

        self::assertContains('Trefl', array_map(static fn ($puzzle): string => $puzzle->puzzleName, $results->puzzles), 'The puzzles group holds an exact name match too');
        self::assertSame('Trefl', ($results->brands[0] ?? null)?->name);
        self::assertSame(SiteSearchResults::BRANDS, $results->order[0]);
        self::assertLessThan(array_search(SiteSearchResults::PUZZLES, $results->order, true), array_search(SiteSearchResults::BRANDS, $results->order, true));
    }

    /**
     * "VILLAGER" in the brand code field of a puzzle of Villager Puzzles is no code: the brand leads, its puzzles follow
     */
    public function testTheBrandsNameInTheBrandCodeFieldIsNoCode(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE manufacturer SET name = 'Villager Puzzles' WHERE id = :id",
            ['id' => ManufacturerFixture::MANUFACTURER_TREFL],
        );
        self::changePuzzleBrandCode(PuzzleFixture::PUZZLE_6000, 'VILLAGER');

        $results = $this->search('villager');

        self::assertSame(SiteSearchResults::BRANDS, $results->order[0]);
        self::assertSame($results->brands[0]->puzzlesCount ?? null, $results->counts[SiteSearchResults::PUZZLES], 'As many puzzles as the brand has');

        // A code of any other brand's puzzle stays the best match there is
        self::changePuzzleBrandCode(PuzzleFixture::PUZZLE_9000, 'VILLAGER');
        $results = $this->search('villager');

        self::assertSame(SiteSearchResults::PUZZLES, $results->order[0]);
        self::assertSame(PuzzleFixture::PUZZLE_9000, $results->puzzles[0]->puzzleId ?? null);
    }

    public function testAnOrganizerNamedExactlyAsTypedComesBeforeAPuzzleOfTheSameName(): void
    {
        $this->addPuzzleNamed(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME);

        $results = $this->search(mb_strtolower(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME));

        self::assertNotSame([], $results->puzzles);
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, ($results->organizers[0] ?? null)?->name);
        self::assertSame(SiteSearchResults::ORGANIZERS, $results->order[0]);
    }

    public function testAnExactBrandNameIsTheFirstBrandEvenWithFewerPuzzles(): void
    {
        // "_" is a LIKE wildcard - the exact name must still be compared as typed
        $this->addBrand('Mega_Box', 'mega-box', puzzles: 1);
        $this->addBrand('Mega_Box Plus', 'mega-box-plus', puzzles: 30);

        $brands = array_map(static fn (SiteSearchBrand $brand): string => $brand->name, $this->search('mega_box')->brands);

        self::assertSame(['Mega_Box', 'Mega_Box Plus'], $brands);
    }

    public function testWithoutAnExactBrandOrOrganizerNameTheOrderStaysByTheBestMatch(): void
    {
        $this->addPuzzleNamed('Trefl Sunset');

        // "trefl sunset": the puzzle's name is exact, no brand is named so - the puzzles stay first
        self::assertSame(SiteSearchResults::PUZZLES, $this->search('trefl sunset')->order[0]);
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
     * The filter chips' numbers (Jan's F18): real totals, not the capped rows - and exactly what the chosen type lists
     * (up to TYPE_LIMIT), so a number never holds an item the rows would not show
     */
    public function testEveryCountIsTheWholeListTheChosenTypeShows(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->addBrand('Zebrabox ' . $i, 'zebrabox-' . $i, puzzles: $i);
        }

        $all = $this->search('zebrabox');
        self::assertSame(SiteSearchResults::ALL, $all->type);
        self::assertCount(SiteSearch::BRANDS_LIMIT, $all->brands);
        self::assertSame(5, $all->count(SiteSearchResults::BRANDS));
        // Their puzzles are named after them
        self::assertSame(15, $all->count(SiteSearchResults::PUZZLES));
        self::assertTrue($all->showsFilters());
        self::assertSame([SiteSearchResults::PUZZLES, SiteSearchResults::BRANDS], $all->types());

        foreach ([SiteSearchResults::BRANDS, SiteSearchResults::PUZZLES] as $type) {
            $chosen = $this->searchType('zebrabox', $type);
            self::assertSame($type, $chosen->type);
            self::assertSame([$type], $chosen->shownGroups());
            self::assertSame($all->counts, $chosen->counts, 'The numbers do not depend on the chip');
            self::assertSame($all->order, $chosen->order, 'Choosing a chip never reorders the chips');
        }

        self::assertCount(5, $this->searchType('zebrabox', SiteSearchResults::BRANDS)->brands);
        self::assertCount(15, $this->searchType('zebrabox', SiteSearchResults::PUZZLES)->puzzles);
    }

    public function testAChosenTypeShowsUpToThirty(): void
    {
        for ($i = 1; $i <= 35; $i++) {
            $this->addBrand('Quokkabox ' . $i, 'quokkabox-' . $i, puzzles: 1);
        }

        $brands = $this->searchType('quokkabox', SiteSearchResults::BRANDS);
        self::assertCount(SiteSearch::TYPE_LIMIT, $brands->brands);
        self::assertSame(35, $brands->count(SiteSearchResults::BRANDS));

        $puzzles = $this->searchType('quokkabox', SiteSearchResults::PUZZLES);
        self::assertCount(SiteSearch::TYPE_LIMIT, $puzzles->puzzles);
        self::assertSame(35, $puzzles->puzzlesCount(), 'Then "Show all 35 puzzles"');
    }

    /**
     * An exact name only the PHP fold sees (an invisible character Postgres keeps) far down the brands statement: the
     * Brands chip lists it first, but the chips keep the mixed view's order - decided by the statement's first brands
     */
    public function testAnExactBrandBroughtUpByTheChipNeverReordersTheChips(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->addBrand('Yakbox ' . $i, 'yakbox-' . $i, puzzles: 5);
        }
        // "yakbox" + a zero-width space: the statement's prefix tier, the fewest puzzles - fifth; SearchText::fold() exact
        $this->addBrand("Yakbox\u{200B}", 'yakbox-zw', puzzles: 1);

        $all = $this->search('yakbox');
        $brands = $this->searchType('yakbox', SiteSearchResults::BRANDS);

        self::assertNotContains("Yakbox\u{200B}", array_map(static fn (SiteSearchBrand $brand): string => $brand->name, $all->brands), 'No canary: the exact one is in the mixed view');
        self::assertSame("Yakbox\u{200B}", ($brands->brands[0] ?? null)?->name, 'The chosen chip lists the exact name first');
        self::assertSame(SiteSearchResults::PUZZLES, $all->order[0]);
        self::assertSame($all->order, $brands->order, 'Choosing a chip never reorders the chips');
    }

    public function testATypeWithNothingForTheTextAnswersAll(): void
    {
        $results = $this->searchType('riverbend', SiteSearchResults::ARTISTS);

        self::assertSame(SiteSearchResults::ALL, $results->type);
        self::assertSame($results->order, $results->shownGroups());
        self::assertSame(SiteSearchResults::ALL, SiteSearchResults::type('drop table'));
        self::assertSame(SiteSearchResults::ALL, SiteSearchResults::type(['events']));
        self::assertSame(SiteSearchResults::EVENTS, SiteSearchResults::type('events'));
    }

    /**
     * Organizers and events are counted from the publicly visible lists after the series rule - the same list the
     * chosen type shows, never a draft or an unapproved item
     */
    public function testOrganizersAndEventsCountWhatTheListShows(): void
    {
        $all = $this->search('riverbend');

        foreach ([SiteSearchResults::EVENTS, SiteSearchResults::ORGANIZERS] as $type) {
            $chosen = $this->searchType('riverbend', $type);
            $rows = $type === SiteSearchResults::EVENTS ? $chosen->events : $chosen->organizers;
            self::assertLessThan(SiteSearch::TYPE_LIMIT, count($rows));
            self::assertSame(count($rows), $all->count($type), $type);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideItemsNeverFound')]
    public function testADraftOrAnUnapprovedItemIsNeverCounted(string $name): void
    {
        $all = $this->search($name);
        $events = $this->searchType($name, SiteSearchResults::EVENTS);
        $organizers = $this->searchType($name, SiteSearchResults::ORGANIZERS);

        self::assertSame(count($events->type === SiteSearchResults::EVENTS ? $events->events : []), $all->count(SiteSearchResults::EVENTS));
        self::assertSame(count($organizers->type === SiteSearchResults::ORGANIZERS ? $organizers->organizers : []), $all->count(SiteSearchResults::ORGANIZERS));
        self::assertNotContains($name, $this->eventNames($events));
        self::assertNotContains($name, $this->organizerNames($organizers));
    }

    private function searchType(string $query, string $type): SiteSearchResults
    {
        self::bootKernel();

        return self::getContainer()->get(SiteSearch::class)->search($query, 'en', $type);
    }

    private function addBrand(string $name, string $slug, int $puzzles): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $brand = new Manufacturer(
            Uuid::uuid7(),
            $name,
            approved: true,
            addedByUser: $entityManager->find(Player::class, Uuid::fromString(PlayerFixture::PLAYER_ADMIN)),
            addedAt: TestClock::now(),
            slug: $slug,
        );
        $entityManager->persist($brand);

        for ($i = 1; $i <= $puzzles; $i++) {
            $entityManager->persist(new Puzzle(Uuid::uuid7(), 500, $name . ' puzzle ' . $i, approved: true, manufacturer: $brand));
        }

        $entityManager->flush();
    }

    private function addPuzzleNamed(string $name): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Puzzle(
            Uuid::uuid7(),
            500,
            $name,
            approved: true,
            manufacturer: $entityManager->find(Manufacturer::class, Uuid::fromString(ManufacturerFixture::MANUFACTURER_RAVENSBURGER)),
        ));
        $entityManager->flush();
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
