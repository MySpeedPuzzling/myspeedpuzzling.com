<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Community;

use Doctrine\DBAL\Connection;
use LogicException;
use SpeedPuzzling\Web\Query\GetMostActivePeople;
use SpeedPuzzling\Web\Query\GetSpotlightPeople;
use SpeedPuzzling\Web\Results\MostActivePerson;
use SpeedPuzzling\Web\Results\SpotlightPerson;
use SpeedPuzzling\Web\Services\Community\CommunityPeopleLists;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\SpotlightSeeding;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\CommunityPeriod;
use SpeedPuzzling\Web\Value\CommunityScope;
use SpeedPuzzling\Web\Value\CountryCode;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * docs/features/home-feed/phase-1-community.md "Caching": the Community page's person lists come from a shared cache of
 * one community stats run, behind a read-time guard. UserBlockFixture: PLAYER_REGULAR blocks PLAYER_PRIVATE.
 */
final class CommunityPeopleListsTest extends KernelTestCase
{
    use SpotlightSeeding;

    private CommunityPeopleLists $lists;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->lists = self::getContainer()->get(CommunityPeopleLists::class);
        $this->database = self::getContainer()->get(Connection::class);
        // community_period_stats holds the run (computed_at) - nothing is cached before a run
        $this->recalculateCommunityStats();
        $this->database->executeStatement(
            'UPDATE community_player_stats SET solves7d = 0, pieces7d = 0, solves30d = 0, pieces30d = 0, solves_last_month = 0, pieces_last_month = 0, solved_total = 0, pieces_total = 0, favorites_count = 0',
        );
    }

    public function testTheCachedListsAreTheLiveLists(): void
    {
        $this->seedBusyPuzzlers(7);
        $this->setSpotlightNumbers(PlayerFixture::PLAYER_ADMIN, ['solves30d' => 3, 'pieces30d' => 1500, 'solved_total' => 3, 'favorites_count' => 2]);
        $this->setSpotlightNumbers(PlayerFixture::PLAYER_REGULAR, ['solves30d' => 3, 'pieces30d' => 1500, 'solved_total' => 3, 'favorites_count' => 2]);
        $this->lists->refresh();

        $mostActive = self::getContainer()->get(GetMostActivePeople::class);
        $spotlight = self::getContainer()->get(GetSpotlightPeople::class);

        foreach ([CommunityScope::world(), CommunityScope::country(CountryCode::cz)] as $scope) {
            self::assertEquals($mostActive->forScope($scope), $this->lists->mostActive($scope), $scope->key());
            self::assertEquals($spotlight->forScope($scope), $this->lists->spotlight($scope), $scope->key());
        }
    }

    public function testTheNumbersAreThoseOfTheRunTheDatabaseHolds(): void
    {
        [$first, $second] = $this->seedBusyPuzzlers(2);
        $cz = CommunityScope::country(CountryCode::cz);
        self::assertSame([$first, $second], self::ids($this->lists->mostActive($cz)->forPeriod(CommunityPeriod::Month)));

        // Numbers change only with a run: until the run changes, the cached entry is what the page shows
        $this->setSpotlightNumbers($second, ['solves30d' => 150]);
        self::assertSame([$first, $second], self::ids($this->lists->mostActive($cz)->forPeriod(CommunityPeriod::Month)));

        // Another run: the entry is rebuilt on the spot
        $this->database->executeStatement("UPDATE community_period_stats SET computed_at = computed_at + INTERVAL '1 second'");
        self::assertSame([$second, $first], self::ids($this->lists->mostActive($cz)->forPeriod(CommunityPeriod::Month)));
    }

    public function testWhatChangedOnAProfileSinceTheEntryWasBuiltShowsAtOnce(): void
    {
        [$first, $second, $third] = $this->seedBusyPuzzlers(3);
        $this->database->executeStatement('UPDATE community_player_stats SET solves30d = 5, pieces30d = 1000 WHERE player_id IN (:a, :b)', ['a' => $second, 'b' => $third]);
        $this->setSpotlightNumbers($first, ['favorites_count' => 3]);
        $this->setSpotlightNumbers($second, ['favorites_count' => 2]);
        $cz = CommunityScope::country(CountryCode::cz);
        $this->lists->refresh();

        $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => $first]);
        $this->database->executeStatement("UPDATE player SET name = 'Renamed puzzler', avatar = 'new.jpg' WHERE id = :id", ['id' => $second]);

        $month = $this->lists->mostActive($cz)->forPeriod(CommunityPeriod::Month);
        // The private profile is gone, the ranks close up (equal results and pieces share one)
        self::assertSame([$second, $third], self::ids($month));
        self::assertSame([1, 1], array_map(static fn (MostActivePerson $person): int => $person->rank, $month));
        self::assertSame('Renamed puzzler', $month[0]->playerName);
        self::assertSame('new.jpg', $month[0]->playerAvatar);

        $followed = $this->lists->spotlight($cz)->mostFollowed;
        self::assertSame([$second], array_map(static fn (SpotlightPerson $person): string => $person->playerId, $followed));
        self::assertSame(1, $followed[0]->rank);

        // Moved to another country: off this country's lists
        $this->database->executeStatement("UPDATE player SET country = 'de' WHERE id = :id", ['id' => $third]);
        self::assertSame([$second], self::ids($this->lists->mostActive($cz)->forPeriod(CommunityPeriod::Month)));
    }

    public function testAListTheGuardLeftShortIsReadLive(): void
    {
        $ids = $this->seedBusyPuzzlers(GetMostActivePeople::LIMIT + CommunityPeopleLists::SPARE_ROWS + 2);
        $cz = CommunityScope::country(CountryCode::cz);
        $this->lists->refresh();

        // More people went private than the entry has spare rows: the next ones were never cached
        $gone = array_slice($ids, 0, CommunityPeopleLists::SPARE_ROWS + 1);
        foreach ($gone as $id) {
            $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => $id]);
        }

        $month = $this->lists->mostActive($cz)->forPeriod(CommunityPeriod::Month);
        self::assertSame(array_slice($ids, CommunityPeopleLists::SPARE_ROWS + 1, GetMostActivePeople::LIMIT), self::ids($month));
        self::assertSame([1, 2, 3, 4, 5], array_map(static fn (MostActivePerson $person): int => $person->rank, $month));
    }

    public function testAViewerWhoHidesSomebodyReadsLiveAndNeverChangesTheSharedLists(): void
    {
        $this->database->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        $this->setSpotlightNumbers(PlayerFixture::PLAYER_PRIVATE, ['solves30d' => 9, 'solved_total' => 9, 'favorites_count' => 4]);
        $this->setSpotlightNumbers(PlayerFixture::PLAYER_ADMIN, ['solves30d' => 4, 'solved_total' => 4, 'favorites_count' => 1]);
        $world = CommunityScope::world();

        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);
        $month = $this->lists->mostActive($world)->forPeriod(CommunityPeriod::Month);
        self::assertSame([PlayerFixture::PLAYER_ADMIN], self::ids($month));
        self::assertSame(1, $month[0]->rank);
        self::assertNotContains(PlayerFixture::PLAYER_PRIVATE, array_map(static fn (SpotlightPerson $person): string => $person->playerId, $this->lists->spotlight($world)->mostFollowed));

        // An entry is never built for such a viewer
        try {
            $this->lists->refresh();
            self::fail('refresh() must refuse a viewer who hides somebody.');
        } catch (LogicException) {
        }

        TestingViewer::signOut(self::getContainer());
        self::assertSame([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN], self::ids($this->lists->mostActive($world)->forPeriod(CommunityPeriod::Month)));

        // And a cached entry is not what such a viewer sees
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);
        self::assertSame([PlayerFixture::PLAYER_ADMIN], self::ids($this->lists->mostActive($world)->forPeriod(CommunityPeriod::Month)));
    }

    /**
     * Czech puzzlers, the first with the most results this month.
     *
     * @return list<string>
     */
    private function seedBusyPuzzlers(int $count): array
    {
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $id = $this->seedSpotlightPlayer('Busy puzzler ' . ($i + 1), 'cz');
            $this->setSpotlightNumbers($id, ['solves30d' => 100 - $i, 'pieces30d' => 1000, 'solved_total' => 100 - $i]);
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * @param list<MostActivePerson> $people
     * @return list<string>
     */
    private static function ids(array $people): array
    {
        return array_map(static fn (MostActivePerson $person): string => $person->playerId, $people);
    }
}
