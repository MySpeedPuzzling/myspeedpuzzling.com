<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotFound;
use SpeedPuzzling\Web\Query\GetEventCollectionPuzzles;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionBringer;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionPuzzle;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionView;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\EventCollectionSeeding;
use SpeedPuzzling\Web\Tests\EventPhotoSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ListingType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * An event's collection as each viewer gets it (docs/features/collections/event-collections.md "Rules"): who sees it at
 * all, one card with everybody who brings a puzzle, blocks both ways, private profiles, people who left, secret puzzles and
 * "For sale here".
 *
 * The Puzzle Swap Fair: PLAYER_WITH_STRIPE (who brings two offers), PLAYER_ADMIN (its team) and PLAYER_REGULAR are going.
 */
final class GetEventCollectionPuzzlesTest extends KernelTestCase
{
    private const string EVENT = MarketplaceEventFixture::COMPETITION_SWAP_FAIR;
    private const string ADMIN = PlayerFixture::PLAYER_ADMIN;
    private const string ATTENDEE = PlayerFixture::PLAYER_REGULAR;
    private const string SELLER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string STRANGER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string PRIVATE = PlayerFixture::PLAYER_PRIVATE;

    /**
     * @param list<null|string> $allowed
     */
    #[DataProvider('viewers')]
    public function testWhoSeesIt(string $whoCanAdd, string $whoCanSee, array $allowed): void
    {
        self::bootKernel();
        $collectionId = EventCollectionSeeding::ofEvent($this->connection(), self::EVENT, $whoCanAdd, $whoCanSee);
        EventCollectionSeeding::person($this->connection(), $collectionId, self::PRIVATE);
        $seen = [];

        foreach ([null, self::ADMIN, self::ATTENDEE, self::STRANGER, self::PRIVATE] as $viewerId) {
            if ($this->sees($collectionId, $viewerId)) {
                $seen[] = $viewerId;
            }
        }

        self::assertSame($allowed, $seen);
    }

    /**
     * @return iterable<string, array{string, string, list<null|string>}>
     */
    public static function viewers(): iterable
    {
        yield 'everybody who sees the event' => ['organisers', 'everybody', [null, self::ADMIN, self::ATTENDEE, self::STRANGER, self::PRIVATE]];
        yield 'attendees only' => ['organisers', 'attendees', [self::ADMIN, self::ATTENDEE]];
        yield 'chosen people only' => ['organisers', 'chosen', [self::ADMIN, self::PRIVATE]];
        yield 'whoever adds also sees: attendees' => ['attendees', 'chosen', [self::ADMIN, self::ATTENDEE, self::PRIVATE]];
        yield 'whoever adds also sees: everybody signed in' => ['everybody', 'attendees', [self::ADMIN, self::ATTENDEE, self::STRANGER, self::PRIVATE]];
    }

    public function testNobodySeesItOnAnEventTheyCanNotSeeOrOnceItIsOff(): void
    {
        self::bootKernel();
        $connection = $this->connection();

        foreach ([OrganizationFixture::COMPETITION_DRAFT_NIGHT, CompetitionFixture::COMPETITION_UNAPPROVED] as $competitionId) {
            $collectionId = EventCollectionSeeding::ofEvent($connection, $competitionId, 'everybody');
            EventCollectionSeeding::person($connection, $collectionId, self::PRIVATE);
            self::assertFalse($this->sees($collectionId, null));
            self::assertFalse($this->sees($collectionId, self::PRIVATE));
            self::assertTrue($this->sees($collectionId, self::ADMIN));
        }

        $off = EventCollectionSeeding::ofEvent($connection, self::EVENT, 'everybody', enabled: false);
        self::assertFalse($this->sees($off, self::ADMIN));
        self::assertFalse($this->sees('nope', self::ADMIN));
    }

    public function testASeriesListStandsOnEveryDateUnlessTheDateHasItsOwn(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $access = self::getContainer()->get(EventCollectionAccess::class);
        $edition = CompetitionSeriesFixture::EDITION_OFFLINE_1;
        $series = EventCollectionSeeding::ofSeries($connection, CompetitionSeriesFixture::SERIES_OFFLINE);

        self::assertSame($series, $access->onEvent($edition, null)?->collectionId);
        self::assertSame($series, $access->onSeries(CompetitionSeriesFixture::SERIES_OFFLINE, null)?->collectionId);

        $own = EventCollectionSeeding::ofEvent($connection, $edition);
        $access->reset();
        self::assertSame($own, $access->onEvent($edition, null)?->collectionId);
        self::assertSame($series, $access->onSeries(CompetitionSeriesFixture::SERIES_OFFLINE, null)?->collectionId);
        self::assertTrue($this->view($own, self::SELLER)->canAdd(), 'Going to the date');

        $connection->executeStatement('UPDATE event_collection SET enabled = false WHERE id = :id', ['id' => $own]);
        $access->reset();
        self::assertSame($series, $access->onEvent($edition, null)?->collectionId);
    }

    public function testOneCardPerPuzzleWithEverybodyWhoBringsItAndTheLastAddedFirst(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        EventCollectionSeeding::entry($connection, $collectionId, self::SELLER, PuzzleFixture::PUZZLE_500_01, 300);
        EventCollectionSeeding::entry($connection, $collectionId, self::ATTENDEE, PuzzleFixture::PUZZLE_500_02, 200);
        EventCollectionSeeding::entry($connection, $collectionId, self::ATTENDEE, PuzzleFixture::PUZZLE_500_01, 100);
        EventCollectionSeeding::entry($connection, $collectionId, self::ADMIN, PuzzleFixture::PUZZLE_HIDDEN_IMAGE, 400);

        $view = $this->view($collectionId, self::ATTENDEE);
        $list = $this->puzzles()->newest($view, 2);

        self::assertSame(3, $list->total);
        self::assertSame([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02], array_column($list->puzzles, 'puzzleId'));
        self::assertSame([self::SELLER, self::ATTENDEE], array_column($list->puzzles[0]->bringers, 'playerId'));
        self::assertSame([false, true], array_column($list->puzzles[0]->bringers, 'isMine'));

        // "For sale here": only who marked the listing as brought to this event
        self::assertSame([ListingType::Sell, null], array_column($list->puzzles[0]->bringers, 'listingType'));
        self::assertSame(self::EVENT, $list->puzzles[0]->bringers[0]->listingEventId);
        self::assertNull($this->puzzles()->newest($view, 1, CompetitionSeriesFixture::EDITION_OFFLINE_1)->puzzles[0]->bringers[0]->listingType, 'Another date has its own offers');

        // A picture that is still kept back
        self::assertNull($this->puzzles()->newest($view, 10)->puzzles[2]->image);

        $own = $this->puzzles()->ownPuzzles($view);
        self::assertSame([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02], array_column($own, 'puzzleId'));
        self::assertEqualsCanonicalizing([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_HIDDEN_IMAGE], $this->puzzles()->idsOf($view));
        self::assertSame([PuzzleFixture::PUZZLE_500_02], array_keys($this->puzzles()->bringersOf($view, [PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_9000])));
    }

    public function testBlockedPlayersDoNotSeeEachOthersPuzzlesAndTheTeamSeesThemWithoutAName(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        EventCollectionSeeding::entry($connection, $collectionId, self::SELLER, PuzzleFixture::PUZZLE_500_01);
        EventCollectionSeeding::entry($connection, $collectionId, self::ATTENDEE, PuzzleFixture::PUZZLE_500_02);
        EventPhotoSeeding::block($connection, self::ATTENDEE, self::SELLER);

        self::assertSame([PuzzleFixture::PUZZLE_500_02], $this->shownTo($collectionId, self::ATTENDEE));
        self::assertSame([PuzzleFixture::PUZZLE_500_01], $this->shownTo($collectionId, self::SELLER));
        self::assertCount(2, $this->shownTo($collectionId, null));
        self::assertSame([PuzzleFixture::PUZZLE_500_02], $this->puzzles()->idsOf($this->view($collectionId, self::ATTENDEE)), '"Pick one for us" picks from the same list');

        // The organiser looks after the whole list, also after somebody they blocked - without their name
        EventPhotoSeeding::block($connection, self::ADMIN, self::SELLER);
        self::assertTrue($this->bringer($collectionId, self::ADMIN, PuzzleFixture::PUZZLE_500_01)?->isMasked());
    }

    public function testAPrivateProfileStandsByNameOnlyWhereTheListOfParticipantsNamesItAnyway(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT, 'everybody');
        EventCollectionSeeding::entry($connection, $collectionId, self::PRIVATE, PuzzleFixture::PUZZLE_500_01);

        foreach ([null, self::SELLER, self::ADMIN] as $viewerId) {
            $bringer = $this->bringer($collectionId, $viewerId, PuzzleFixture::PUZZLE_500_01);
            self::assertNotNull($bringer);
            self::assertSame([null, null, null, null, null], [$bringer->playerId, $bringer->playerName, $bringer->playerCode, $bringer->playerCountry, $bringer->listingType]);
        }

        self::assertFalse($this->view($collectionId, self::PRIVATE)->isListed);
        self::assertSame(self::PRIVATE, $this->bringer($collectionId, self::PRIVATE, PuzzleFixture::PUZZLE_500_01)?->playerId, 'They see themselves');

        EventCollectionSeeding::going($connection, self::EVENT, self::PRIVATE);
        self::assertTrue($this->view($collectionId, self::PRIVATE)->isListed);
        self::assertSame(self::PRIVATE, $this->bringer($collectionId, null, PuzzleFixture::PUZZLE_500_01)?->playerId);
    }

    public function testSomebodyWhoLeftBringsNothingUntilTheyAreGoingAgain(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        EventCollectionSeeding::entry($connection, $collectionId, self::ATTENDEE, PuzzleFixture::PUZZLE_500_01);
        $connection->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => MarketplaceEventFixture::PARTICIPANT_FAIR_BUYER_C]);

        self::assertSame([], $this->shownTo($collectionId, null));
        self::assertSame([], $this->shownTo($collectionId, self::ADMIN));
        self::assertSame([PuzzleFixture::PUZZLE_500_01], $this->shownTo($collectionId, self::ATTENDEE), 'Their own, to take off');
        self::assertTrue($this->view($collectionId, self::ATTENDEE)->hasLeft);
        self::assertTrue($this->view($collectionId, self::ATTENDEE)->canAddOnceGoing());

        $connection->executeStatement('UPDATE competition_participant SET deleted_at = NULL WHERE id = :id', ['id' => MarketplaceEventFixture::PARTICIPANT_FAIR_BUYER_C]);
        self::assertSame([PuzzleFixture::PUZZLE_500_01], $this->shownTo($collectionId, null));
    }

    public function testAPuzzleThatBecameSecretIsShownToNobodyNotEvenWhoAddedIt(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        EventCollectionSeeding::entry($connection, $collectionId, self::ATTENDEE, PuzzleFixture::PUZZLE_1000_04);
        EventCollectionSeeding::keepSecret($connection, PuzzleFixture::PUZZLE_1000_04);

        foreach ([null, self::ATTENDEE, self::ADMIN] as $viewerId) {
            self::assertSame([], $this->shownTo($collectionId, $viewerId));
        }

        self::assertSame([], $this->puzzles()->ownPuzzles($this->view($collectionId, self::ATTENDEE)));
        self::assertSame(0, $this->puzzles()->countKept($collectionId), 'Not even counted');
    }

    /**
     * Open through the last day wherever it is played; an event without a date never closes
     */
    public function testAddingClosesAfterTheLastDay(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);

        foreach (["'2026-10-14 10:00'" => false, "'2026-10-13 18:00'" => true, "'2026-10-13 00:00'" => true, 'NULL' => false] as $day => $isOver) {
            $connection->executeStatement("UPDATE competition SET date_from = {$day}, date_to = NULL WHERE id = :id", ['id' => self::EVENT]);
            $view = $this->view($collectionId, self::ATTENDEE);
            self::assertSame($isOver, $view->isOver, $day);
            self::assertSame($isOver === false, $view->canAdd(), $day);
            self::assertTrue($view->canSee(), 'The list stays');
        }
    }

    public function testAddToEventOffersTheEventsAPlayerHasToDoWith(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $access = self::getContainer()->get(EventCollectionAccess::class);
        $fair = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        $open = EventCollectionSeeding::ofEvent($connection, OrganizationFixture::COMPETITION_RIVERBEND_OPEN, 'everybody');

        self::assertSame([$fair], array_column($access->addableBy(self::ATTENDEE), 'collectionId'));
        self::assertSame([], $access->addableBy(self::PRIVATE));
        // Open to everybody signed in: offered to who came from it, and once they added something there
        self::assertSame([$open], array_column($access->addableBy(self::PRIVATE, $open), 'collectionId'));
        self::assertSame([], $access->addableBy(self::PRIVATE, $fair), 'Not going - nothing to offer');
        EventCollectionSeeding::entry($connection, $open, self::PRIVATE, PuzzleFixture::PUZZLE_500_01);
        self::assertSame([$open], array_column($access->addableBy(self::PRIVATE), 'collectionId'));
    }

    /**
     * @return list<string>
     */
    private function shownTo(string $collectionId, null|string $viewerId): array
    {
        return array_column($this->puzzles()->newest($this->view($collectionId, $viewerId), 50)->puzzles, 'puzzleId');
    }

    private function bringer(string $collectionId, null|string $viewerId, string $puzzleId): null|EventCollectionBringer
    {
        $puzzle = array_find(
            $this->puzzles()->newest($this->view($collectionId, $viewerId), 50)->puzzles,
            static fn (EventCollectionPuzzle $puzzle): bool => $puzzle->puzzleId === $puzzleId,
        );

        return $puzzle?->bringers[0];
    }

    private function sees(string $collectionId, null|string $viewerId): bool
    {
        try {
            $this->view($collectionId, $viewerId);

            return true;
        } catch (EventCollectionNotFound) {
            return false;
        }
    }

    private function view(string $collectionId, null|string $viewerId): EventCollectionView
    {
        // Each look is a request of its own
        $access = self::getContainer()->get(EventCollectionAccess::class);
        $access->reset();

        return $access->get($collectionId, $viewerId);
    }

    private function puzzles(): GetEventCollectionPuzzles
    {
        return self::getContainer()->get(GetEventCollectionPuzzles::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
