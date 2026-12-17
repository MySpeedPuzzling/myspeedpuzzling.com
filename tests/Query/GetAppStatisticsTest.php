<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Query\GetAppStatistics;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A period long before every fixture row, so each number comes from the rows written here.
 */
final class GetAppStatisticsTest extends KernelTestCase
{
    private Connection $database;
    private GetAppStatistics $query;
    private DateTimeImmutable $from;
    private DateTimeImmutable $to;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->database = $container->get(Connection::class);
        $this->query = $container->get(GetAppStatistics::class);
        $this->from = new DateTimeImmutable('2020-01-10');
        $this->to = new DateTimeImmutable('2020-03-10');
    }

    public function testAPlayerWithBothAppsIsOneNewAppPlayerInTheFirstOfThem(): void
    {
        $this->app(PlayerFixture::PLAYER_REGULAR, 'ios', '2020-01-12 10:00', '2020-01-12 10:00', 'paid');
        $this->app(PlayerFixture::PLAYER_REGULAR, 'android', '2020-01-20 10:00', '2020-01-20 10:00', 'paid');
        $this->app(PlayerFixture::PLAYER_PRIVATE, 'android', '2020-01-12 10:00', '2020-01-12 10:00', null);
        // The day before the period: a tester
        $this->app(PlayerFixture::PLAYER_ADMIN, 'ios', '2020-01-09 23:59', '2020-03-01 10:00', 'free');

        self::assertSame([
            ['day' => '2020-01-12', 'platform' => 'android', 'type' => 'unknown', 'players' => 1],
            ['day' => '2020-01-12', 'platform' => 'ios', 'type' => 'paid', 'players' => 1],
        ], $this->query->newAppPlayers($this->from, $this->to));
    }

    #[TestWith(['app-review-new@myspeedpuzzling.com'])]
    #[TestWith(['play-review@myspeedpuzzling.com'])]
    public function testTheStoresReviewAccountsAreNeverCounted(string $email): void
    {
        $this->app(PlayerFixture::PLAYER_REGULAR, 'ios', '2020-01-12 10:00', '2020-01-12 10:00', 'free');
        $this->activity(PlayerFixture::PLAYER_REGULAR, '2020-01-12', ['seen_ios']);
        $this->database->executeStatement(
            'UPDATE user_account SET email = :email WHERE user_id = (SELECT user_id FROM player WHERE id = :id)',
            ['email' => $email, 'id' => PlayerFixture::PLAYER_REGULAR],
        );

        self::assertSame([], $this->query->newAppPlayers($this->from, $this->to));
        self::assertSame([], $this->query->activeByDay($this->from, $this->to));
        self::assertSame([], $this->query->retention($this->from, $this->to));
    }

    public function testSignUpsByDevice(): void
    {
        $this->database->executeStatement(
            "UPDATE player SET registered_at = '2020-01-15 23:59:59', registered_from = 'ios_app' WHERE id = :id",
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        $this->database->executeStatement(
            "UPDATE player SET registered_at = '2020-03-10 12:00:00' WHERE id = :id",
            ['id' => PlayerFixture::PLAYER_PRIVATE],
        );

        self::assertSame([
            ['day' => '2020-01-15', 'device' => 'ios_app', 'players' => 1],
            ['day' => '2020-03-10', 'device' => 'unknown', 'players' => 1],
        ], $this->query->signUps($this->from, $this->to));
    }

    public function testActivePlayersByDayAndByWhatTheyUsed(): void
    {
        $this->activity(PlayerFixture::PLAYER_REGULAR, '2020-01-12', ['seen_web', 'seen_web_ios']);
        $this->activity(PlayerFixture::PLAYER_REGULAR, '2020-01-13', ['seen_ios']);
        $this->activity(PlayerFixture::PLAYER_PRIVATE, '2020-01-12', ['seen_web', 'seen_web_computer']);
        $this->activity(PlayerFixture::PLAYER_ADMIN, '2020-01-12', ['seen_android']);
        $this->paidDay(PlayerFixture::PLAYER_REGULAR, '2020-01-13', 'app_store');

        self::assertSame([
            ['day' => '2020-01-12', 'ios_app' => 0, 'android_app' => 1, 'web_phone' => 1, 'web_computer' => 1, 'web' => 2],
            ['day' => '2020-01-13', 'ios_app' => 1, 'android_app' => 0, 'web_phone' => 0, 'web_computer' => 0, 'web' => 0],
        ], $this->query->activeByDay($this->from, $this->to));

        self::assertSame([
            'web' => ['players' => 1, 'paid' => 0],
            'app' => ['players' => 1, 'paid' => 0],
            'both' => ['players' => 1, 'paid' => 1],
        ], $this->query->activeByUse($this->from, $this->to));
    }

    public function testAppUsersAreDistinctPlayersOfTheAppInThePeriod(): void
    {
        $this->activity(PlayerFixture::PLAYER_REGULAR, '2020-01-12', ['seen_ios', 'seen_web']);
        $this->activity(PlayerFixture::PLAYER_REGULAR, '2020-01-13', ['seen_ios']);
        $this->activity(PlayerFixture::PLAYER_PRIVATE, '2020-01-13', ['seen_ios', 'seen_android']);
        // The day before the period
        $this->activity(PlayerFixture::PLAYER_ADMIN, '2020-01-09', ['seen_ios']);

        self::assertSame(2, $this->query->appUsers(Platform::Ios, $this->from, $this->to));
        self::assertSame(1, $this->query->appUsers(Platform::Android, $this->from, $this->to));
        // A player of many days is one player; a period of one day
        self::assertSame(1, $this->query->appUsers(Platform::Ios, new DateTimeImmutable('2020-01-12'), new DateTimeImmutable('2020-01-12')));
        self::assertSame(0, $this->query->appUsers(Platform::Android, new DateTimeImmutable('2020-01-12'), new DateTimeImmutable('2020-01-12')));
    }

    public function testTheLastDayEachStoreHasReported(): void
    {
        $this->database->executeStatement("DELETE FROM app_metric_day WHERE metric = 'store_installs'");
        $this->database->executeStatement(
            "INSERT INTO app_metric_day (id, day, metric, device, segment, value) VALUES
                ('018d0000-0000-0000-0000-0000000000d1', '2020-01-12', 'store_installs', 'ios_app', '', 3),
                ('018d0000-0000-0000-0000-0000000000d2', '2020-01-14', 'store_installs', 'ios_app', '', 0),
                ('018d0000-0000-0000-0000-0000000000d3', '2020-01-20', 'store_page_views', 'android_app', '', 9),
                ('018d0000-0000-0000-0000-0000000000d4', '2020-01-11', 'store_installs', 'android_app', '', 1)",
        );

        $days = array_map(static fn (DateTimeImmutable $day): string => $day->format('Y-m-d'), $this->query->lastStoreDays());
        ksort($days);

        self::assertSame(['android_app' => '2020-01-11', 'ios_app' => '2020-01-14'], $days);
    }

    public function testRetentionCountsOnlyPlayersWhoHaveHadTheAppLongEnough(): void
    {
        // Came back after 40 days, after 3 days, and started 5 days before the end
        $this->app(PlayerFixture::PLAYER_REGULAR, 'ios', '2020-01-12 10:00', '2020-02-21 10:00', 'free');
        $this->app(PlayerFixture::PLAYER_PRIVATE, 'ios', '2020-01-12 10:00', '2020-01-15 10:00', 'free');
        $this->app(PlayerFixture::PLAYER_ADMIN, 'ios', '2020-03-05 10:00', '2020-03-05 10:00', 'free');

        $retention = $this->query->retention($this->from, $this->to);

        self::assertCount(1, $retention);
        self::assertSame(3, $retention[0]->players);
        self::assertSame(['of' => 3, 'kept' => 2], $retention[0]->kept[1]);
        self::assertSame(['of' => 2, 'kept' => 1], $retention[0]->kept[7]);
        self::assertSame(['of' => 2, 'kept' => 1], $retention[0]->kept[30]);
        self::assertSame(50, $retention[0]->percent(30));
    }

    public function testTheSamePlayersBeforeAndAfterTheApp(): void
    {
        $this->database->executeStatement(
            "UPDATE player SET registered_at = '2019-01-01' WHERE id IN (:regular, :private)",
            ['regular' => PlayerFixture::PLAYER_REGULAR, 'private' => PlayerFixture::PLAYER_PRIVATE],
        );
        $this->app(PlayerFixture::PLAYER_REGULAR, 'ios', '2020-02-01 10:00', '2020-03-01 10:00', 'free');
        // 28 days after have not passed
        $this->app(PlayerFixture::PLAYER_PRIVATE, 'ios', '2020-03-01 10:00', '2020-03-01 10:00', 'free');
        $this->activity(PlayerFixture::PLAYER_REGULAR, '2020-01-20', ['seen_web']);
        $this->activity(PlayerFixture::PLAYER_REGULAR, '2020-02-01', ['seen_ios']);
        $this->activity(PlayerFixture::PLAYER_REGULAR, '2020-02-28', ['seen_ios']);
        // The 29th day
        $this->activity(PlayerFixture::PLAYER_REGULAR, '2020-02-29', ['seen_ios']);

        $mine = $this->database->fetchFirstColumn('SELECT id FROM puzzle_solving_time WHERE player_id = :player ORDER BY id LIMIT 3', ['player' => PlayerFixture::PLAYER_REGULAR]);
        self::assertCount(3, $mine);
        $this->database->executeStatement("UPDATE puzzle_solving_time SET tracked_at = '2019-06-01 10:00' WHERE player_id = :player", ['player' => PlayerFixture::PLAYER_REGULAR]);
        // An old result imported from a spreadsheet stands on its own day - it was not added before the app
        foreach ([['2020-01-20 10:00', 'spreadsheet_import'], ['2020-02-10 10:00', 'form'], ['2020-02-11 10:00', null]] as $index => [$trackedAt, $createdVia]) {
            $this->database->update('puzzle_solving_time', ['tracked_at' => $trackedAt, 'created_via' => $createdVia], ['id' => $mine[$index]]);
        }

        $comparison = $this->query->switchComparison($this->from, $this->to);

        self::assertSame(1, $comparison->players);
        self::assertSame(0.0, $comparison->resultsBefore);
        self::assertSame(2.0, $comparison->resultsAfter);
        self::assertSame(1.0, $comparison->activeDaysBefore);
        self::assertSame(2.0, $comparison->activeDaysAfter);
    }

    public function testMembershipsThatStartedChangedTheirBillerAndEnded(): void
    {
        // The first recorded day of all starts nothing
        $this->paidDay(PlayerFixture::PLAYER_ADMIN, '2020-01-10', 'stripe');
        $this->paidDay(PlayerFixture::PLAYER_ADMIN, '2020-01-11', 'stripe');
        // Moved from the web to the app, then began to pay there; a gap of two days is no new membership
        $this->app(PlayerFixture::PLAYER_REGULAR, 'ios', '2020-01-12 10:00', '2020-02-01 10:00', 'free');
        $this->paidDay(PlayerFixture::PLAYER_REGULAR, '2020-01-20', 'app_store');
        $this->paidDay(PlayerFixture::PLAYER_REGULAR, '2020-01-22', 'app_store');
        // Began on the web, an app only later, then billed by Google Play
        $this->paidDay(PlayerFixture::PLAYER_PRIVATE, '2020-02-01', 'stripe');
        $this->paidDay(PlayerFixture::PLAYER_PRIVATE, '2020-02-02', 'google_play');
        $this->app(PlayerFixture::PLAYER_PRIVATE, 'android', '2020-02-02 10:00', '2020-02-02 10:00', 'paid');

        $byBiller = [];

        foreach ($this->query->membershipStarts($this->from, $this->to) as $row) {
            $byBiller[$row->billedBy] = [$row->started, $row->hadApp, $row->movedFromWeb, $row->changedBiller];
        }

        ksort($byBiller);

        self::assertSame([
            'app_store' => [1, 1, 1, 0],
            'google_play' => [0, 0, 0, 1],
            'stripe' => [1, 0, 0, 0],
        ], $byBiller);

        // Google Play's last day is the last recorded one - whether it ended is not known yet
        $ends = $this->query->membershipEnds($this->from, $this->to);
        ksort($ends);
        self::assertSame(['app_store' => 1, 'stripe' => 1], $ends);
    }

    public function testResultsAndPushes(): void
    {
        foreach (['ios_app', 'ios_app', 'web_computer'] as $device) {
            $this->database->insert('result_entry', [
                'result_id' => Uuid::uuid7()->toString(),
                'player_id' => PlayerFixture::PLAYER_REGULAR,
                'device' => $device,
                'added_at' => '2020-03-10 23:00:00+00',
            ]);
        }

        $this->app(PlayerFixture::PLAYER_REGULAR, 'ios', '2020-01-12 10:00', '2020-02-21 10:00', 'free');

        self::assertSame([
            ['device' => 'ios_app', 'results' => 2, 'players' => 1],
            ['device' => 'web_computer', 'results' => 1, 'players' => 1],
        ], $this->query->resultsByDevice($this->from, $this->to));

        $push = $this->query->push($this->from, $this->to);
        self::assertSame(1, $push['players_with_app']);
        self::assertSame(0, $push['sent']);
    }

    private function app(string $playerId, string $platform, string $first, string $last, null|string $startedAs): void
    {
        $this->database->insert('player_app', [
            'id' => Uuid::uuid7()->toString(),
            'player_id' => $playerId,
            'platform' => $platform,
            'first_seen_at' => $first . '+00',
            'last_seen_at' => $last . '+00',
            'started_as' => $startedAs,
        ]);
    }

    /**
     * @param list<string> $flags
     */
    private function activity(string $playerId, string $day, array $flags): void
    {
        $row = ['id' => Uuid::uuid7()->toString(), 'player_id' => $playerId, 'day' => $day, 'first_seen_at' => $day . ' 10:00:00+00'];

        foreach (['seen_web', 'seen_ios', 'seen_android', 'seen_web_ios', 'seen_web_android', 'seen_web_computer'] as $flag) {
            $row[$flag] = in_array($flag, $flags, true) ? 'true' : 'false';
        }

        $this->database->insert('player_activity_day', $row);
    }

    private function paidDay(string $playerId, string $day, string $billedBy): void
    {
        $this->database->insert('membership_day', [
            'id' => Uuid::uuid7()->toString(),
            'player_id' => $playerId,
            'day' => $day,
            'paid' => 'true',
            'trial' => 'false',
            'granted' => 'false',
            'recorded_at' => $day . ' 10:00:00',
            'billed_by' => $billedBy,
        ]);
    }
}
