<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Message\RejectCompetition;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\SeriesEditionScenario;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class GetCompetitionEventsTest extends KernelTestCase
{
    private GetCompetitionEvents $query;
    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->query = self::getContainer()->get(GetCompetitionEvents::class);
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testUnapprovedListContainsUnapprovedCompetition(): void
    {
        $unapproved = $this->query->allUnapproved();

        $ids = array_map(static fn($c) => $c->id, $unapproved);
        self::assertContains(CompetitionFixture::COMPETITION_UNAPPROVED, $ids);
    }

    public function testRejectedCompetitionExcludedFromUnapprovedList(): void
    {
        $this->messageBus->dispatch(new RejectCompetition(
            competitionId: CompetitionFixture::COMPETITION_UNAPPROVED,
            rejectedByPlayerId: PlayerFixture::PLAYER_ADMIN,
            reason: 'Not a real event',
        ));

        $unapproved = $this->query->allUnapproved();

        $ids = array_map(static fn($c) => $c->id, $unapproved);
        self::assertNotContains(CompetitionFixture::COMPETITION_UNAPPROVED, $ids);
    }

    /**
     * The API's `status` of a league's event of a whole season: live on a night, upcoming while one is to come
     */
    public function testAnEventOfAWholeSeasonIsLiveOnItsRoundsOnly(): void
    {
        $between = $this->insertSeason('Harbour Season', [-60, -5, 90]);
        $tonight = $this->insertSeason('Old Mill Season', [-60, 0, 90]);
        // Its rounds are played, its last day is not over yet
        $played = $this->insertSeason('Lantern Season', [-90, -20], lastDay: 10);

        $ids = fn (string $period): array => array_map(static fn (CompetitionEvent $event): string => $event->id, $this->query->search($period));

        self::assertSame([$tonight], array_values(array_intersect($ids('live'), [$between, $tonight, $played])));
        self::assertSame([$between], array_values(array_intersect($ids('upcoming'), [$between, $tonight, $played])));
        self::assertSame([$played], array_values(array_intersect($ids('past'), [$between, $tonight, $played])));
    }

    /**
     * @param non-empty-list<int> $rounds the days of its rounds, from today
     */
    private function insertSeason(string $name, array $rounds, null|int $lastDay = null): string
    {
        $today = self::getContainer()->get(ClockInterface::class)->now();
        $day = static fn (int $offset): string => $today->modify(sprintf('%+d days', $offset))->format('Y-m-d');
        $id = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            'INSERT INTO competition (id, name, is_online, approved_at, date_from, date_to) VALUES (:id, :name, true, ' . TestClock::SQL_NOW . ', :from, :to)',
            ['id' => $id, 'name' => $name, 'from' => $day($rounds[0]), 'to' => $day($lastDay ?? $rounds[count($rounds) - 1])],
        );
        $scenario = new SeriesEditionScenario(self::getContainer());

        foreach ($rounds as $round) {
            $scenario->round($id, RoundCategory::Solo, $day($round) . ' 18:00');
        }

        return $id;
    }

    public function testSeriesEditionsExcludedFromUpcomingAndPast(): void
    {
        $upcoming = $this->query->search('upcoming');
        $past = $this->query->search('past');

        $upcomingIds = array_map(static fn($c) => $c->id, $upcoming);
        $pastIds = array_map(static fn($c) => $c->id, $past);

        self::assertNotContains(CompetitionSeriesFixture::EDITION_EJJ_68, $pastIds);
        self::assertNotContains(CompetitionSeriesFixture::EDITION_EJJ_69, $upcomingIds);
    }

    public function testSearchCountryFilterIsCaseInsensitive(): void
    {
        $now = TestClock::SQL_NOW;

        // Legacy/imported rows carry uppercase ISO codes ('CH'), while the UI
        // filter submits lowercase enum names ('ch') — both must match.
        $this->database->executeStatement(
            <<<SQL
            INSERT INTO competition (id, name, location, location_country_code, date_from, date_to, is_online, approved_at)
            VALUES ('018d0004-0000-0000-0000-00000000ffff', 'Swiss Uppercase Championship', 'Zurich', 'CH', {$now} + INTERVAL '20 days', {$now} + INTERVAL '21 days', false, {$now})
            SQL,
        );

        $results = $this->query->search(country: 'ch');

        $ids = array_map(static fn($c) => $c->id, $results);
        self::assertContains('018d0004-0000-0000-0000-00000000ffff', $ids);
    }

    public function testSearchCountryFilterMatchesLowercaseRowsWithUppercaseInput(): void
    {
        // WJPC 2024 fixture is stored with lowercase 'cz'.
        $results = $this->query->search(country: 'CZ');

        $ids = array_map(static fn($c) => $c->id, $results);
        self::assertContains(CompetitionFixture::COMPETITION_WJPC_2024, $ids);
    }

    public function testSeriesEditionsExcludedFromUnapprovedList(): void
    {
        $unapproved = $this->query->allUnapproved();

        $ids = array_map(static fn($c) => $c->id, $unapproved);
        self::assertNotContains(CompetitionSeriesFixture::EDITION_EJJ_68, $ids);
        self::assertNotContains(CompetitionSeriesFixture::EDITION_EJJ_69, $ids);
        self::assertNotContains(CompetitionSeriesFixture::EDITION_OFFLINE_1, $ids);
    }

    public function testReferenceOfStandaloneEventRoutesToEventDetail(): void
    {
        $reference = $this->query->referenceById(CompetitionFixture::COMPETITION_WJPC_2024);

        self::assertSame('event_detail', $reference->routeName());
        self::assertSame(['slug' => 'wjpc-2024'], $reference->routeParameters());
    }

    public function testReferenceOfEditionRoutesThroughItsSeries(): void
    {
        $reference = $this->query->referenceById(CompetitionSeriesFixture::EDITION_EJJ_69);

        self::assertSame('edition_detail', $reference->routeName());
        self::assertSame(
            ['seriesSlug' => 'euro-jigsaw-jam-series', 'editionSlug' => 'ejj-69-may-2026'],
            $reference->routeParameters(),
        );
    }

    public function testReferenceOfUnknownCompetitionIsNotFound(): void
    {
        $this->expectException(CompetitionNotFound::class);

        $this->query->referenceById('018d0000-0000-0000-0000-00000000dead');
    }
}
