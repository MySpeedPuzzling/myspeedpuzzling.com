<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetMostActivePeople;
use SpeedPuzzling\Web\Results\MostActivePerson;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\SpotlightSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\CommunityPeriod;
use SpeedPuzzling\Web\Value\CommunityScope;
use SpeedPuzzling\Web\Value\CountryCode;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * docs/features/home-feed/phase-1-community.md - Most active per period. Fixture countries: PLAYER_REGULAR and
 * PLAYER_ADMIN cz, PLAYER_WITH_FAVORITES de, PLAYER_WITH_STRIPE gb, PLAYER_PRIVATE us (private).
 * UserBlockFixture: PLAYER_REGULAR blocks PLAYER_PRIVATE.
 */
final class GetMostActivePeopleTest extends KernelTestCase
{
    use SpotlightSeeding;

    private GetMostActivePeople $query;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->query = self::getContainer()->get(GetMostActivePeople::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->recalculateCommunityStats();
        $this->database->executeStatement(
            'UPDATE community_player_stats SET solves7d = 0, pieces7d = 0, solves30d = 0, pieces30d = 0, solves_last_month = 0, pieces_last_month = 0, solved_total = 0, pieces_total = 0',
        );
    }

    public function testEachPeriodRanksByItsResultsThenPieces(): void
    {
        $this->setSpotlightNumbers(PlayerFixture::PLAYER_REGULAR, ['solves30d' => 5, 'pieces30d' => 2500, 'solved_total' => 5]);
        $this->setSpotlightNumbers(PlayerFixture::PLAYER_ADMIN, ['solves30d' => 5, 'pieces30d' => 3000, 'solved_total' => 50]);
        $this->setSpotlightNumbers(PlayerFixture::PLAYER_WITH_FAVORITES, ['solves30d' => 7, 'pieces30d' => 3500, 'solves7d' => 1, 'solved_total' => 7]);
        $this->setSpotlightNumbers(PlayerFixture::PLAYER_WITH_STRIPE, ['solves30d' => 5, 'pieces30d' => 3000, 'solves_last_month' => 2, 'solved_total' => 5]);

        $people = $this->query->forScope(CommunityScope::world());
        $month = $people->forPeriod(CommunityPeriod::Month);

        self::assertSame(
            [PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR],
            self::ids($month),
        );
        // The same results and pieces share a rank
        self::assertSame([1, 2, 2, 4], array_map(static fn (MostActivePerson $person): int => $person->rank, $month));
        self::assertSame(7, $month[0]->puzzles);
        self::assertSame(3500, $month[0]->pieces);

        self::assertSame([PlayerFixture::PLAYER_WITH_FAVORITES], self::ids($people->forPeriod(CommunityPeriod::Week)));
        self::assertSame([PlayerFixture::PLAYER_WITH_STRIPE], self::ids($people->forPeriod(CommunityPeriod::LastMonth)));
        self::assertSame(PlayerFixture::PLAYER_ADMIN, self::ids($people->forPeriod(CommunityPeriod::AllTime))[0]);
    }

    public function testEveryListStopsAtFive(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $id = $this->seedSpotlightPlayer('Busy puzzler ' . $i, 'cz');
            $this->setSpotlightNumbers($id, ['solves7d' => $i, 'solves30d' => $i, 'solves_last_month' => $i, 'solved_total' => $i]);
        }

        $people = $this->query->forScope(CommunityScope::country(CountryCode::cz));

        foreach (CommunityPeriod::cases() as $period) {
            self::assertCount(GetMostActivePeople::LIMIT, $people->forPeriod($period), $period->value);
            self::assertSame('Busy puzzler 7', $people->forPeriod($period)[0]->playerName);
        }
    }

    public function testACountryListsOnlyItsOwnPlayers(): void
    {
        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE] as $playerId) {
            $this->setSpotlightNumbers($playerId, ['solves30d' => 2, 'solved_total' => 2]);
        }

        self::assertEqualsCanonicalizing(
            [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN],
            self::ids($this->query->forScope(CommunityScope::country(CountryCode::cz))->forPeriod(CommunityPeriod::Month)),
        );
        self::assertSame([PlayerFixture::PLAYER_WITH_FAVORITES], self::ids($this->query->forScope(CommunityScope::country(CountryCode::de))->forPeriod(CommunityPeriod::Month)));
        self::assertCount(4, $this->query->forScope(CommunityScope::world())->forPeriod(CommunityPeriod::Month));
    }

    public function testPrivateProfilesAreLeftOutForEverybodyInEveryPeriod(): void
    {
        $this->setSpotlightNumbers(PlayerFixture::PLAYER_PRIVATE, ['solves7d' => 99, 'solves30d' => 99, 'solves_last_month' => 99, 'solved_total' => 99]);

        self::assertNotContains(PlayerFixture::PLAYER_PRIVATE, $this->allListed(CommunityScope::world()));

        // Not even for a viewer on their allow list (PLAYER_ADMIN)
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        self::assertNotContains(PlayerFixture::PLAYER_PRIVATE, $this->allListed(CommunityScope::world()));

        // Only the setting kept them out
        $this->database->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        self::assertContains(PlayerFixture::PLAYER_PRIVATE, $this->allListed(CommunityScope::world()));
    }

    public function testPlayersTheViewerHidesAreLeftOutAndTheRanksCloseUp(): void
    {
        // The fixture's blocked player is a private profile, which the lists leave out anyway
        $this->database->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        $this->setSpotlightNumbers(PlayerFixture::PLAYER_PRIVATE, ['solves7d' => 9, 'solves30d' => 9, 'solves_last_month' => 9, 'solved_total' => 9]);
        $this->setSpotlightNumbers(PlayerFixture::PLAYER_ADMIN, ['solves7d' => 4, 'solves30d' => 4, 'solves_last_month' => 4, 'solved_total' => 4]);

        $guest = $this->query->forScope(CommunityScope::world());
        self::assertSame([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN], self::ids($guest->forPeriod(CommunityPeriod::Week)));

        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);
        $blocker = $this->query->forScope(CommunityScope::world());

        foreach (CommunityPeriod::cases() as $period) {
            self::assertSame([PlayerFixture::PLAYER_ADMIN], self::ids($blocker->forPeriod($period)), $period->value);
            self::assertSame(1, $blocker->forPeriod($period)[0]->rank);
        }

        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        self::assertSame([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN], self::ids($this->query->forScope(CommunityScope::world())->forPeriod(CommunityPeriod::Week)));
    }

    public function testMomentChipsOnlyForTheRecentPeriodsAndFromInsideTheWindow(): void
    {
        $this->setSpotlightNumbers(PlayerFixture::PLAYER_ADMIN, ['solves7d' => 3, 'solves30d' => 3, 'solves_last_month' => 3, 'solved_total' => 3]);
        // A milestone 3 days ago (in the week), a personal best 20 days ago (in the month, not in the week)
        $this->moment(PlayerFixture::PLAYER_ADMIN, 'puzzles_milestone', 'puzzles:100', '-3 days', value: 100);
        $this->moment(PlayerFixture::PLAYER_ADMIN, 'personal_best', 'pb:test', '-20 days', piecesCount: 500, value: 1800);

        $people = $this->query->forScope(CommunityScope::world());

        self::assertSame(['puzzles_milestone'], self::chipTypes($people->forPeriod(CommunityPeriod::Week)[0]));
        self::assertEqualsCanonicalizing(['puzzles_milestone', 'personal_best'], self::chipTypes($people->forPeriod(CommunityPeriod::Month)[0]));
        self::assertSame([], self::chipTypes($people->forPeriod(CommunityPeriod::LastMonth)[0]));
        self::assertSame([], self::chipTypes($people->forPeriod(CommunityPeriod::AllTime)[0]));
    }

    private function moment(string $playerId, string $type, string $key, string $when, null|int $piecesCount = null, null|int $value = null): void
    {
        $this->database->executeStatement(
            'INSERT INTO player_moment (id, player_id, type, dedupe_key, occurred_at, pieces_count, value, detected_at) VALUES (:id, :player, :type, :key, :at, :pieces, :value, :at)',
            [
                'id' => Uuid::uuid7()->toString(),
                'player' => $playerId,
                'type' => $type,
                'key' => $key,
                'at' => TestClock::now()->modify($when)->format('Y-m-d H:i:s'),
                'pieces' => $piecesCount,
                'value' => $value,
            ],
        );
    }

    /**
     * @return list<string>
     */
    private static function chipTypes(MostActivePerson $person): array
    {
        return array_map(static fn ($chip): string => $chip->type->value, $person->chips);
    }

    /**
     * @return list<string>
     */
    private function allListed(CommunityScope $scope): array
    {
        $people = $this->query->forScope($scope);
        $ids = [];

        foreach (CommunityPeriod::cases() as $period) {
            $ids = [...$ids, ...self::ids($people->forPeriod($period))];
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
