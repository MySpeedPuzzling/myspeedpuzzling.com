<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\StartFreeTrial;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\Native\NativeWidgetToken;
use SpeedPuzzling\Web\Services\Statistics\PlayerStatisticsReportBuilder;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\FreeTrialSource;
use SpeedPuzzling\Web\Value\Statistics\StatisticsFilters;
use SpeedPuzzling\Web\Value\Statistics\StatisticsPeriod;
use SpeedPuzzling\Web\Value\Statistics\StatisticsScope;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The Android app's personal home-screen widget (docs/features/mobile-apps/widget.md "Personal widget"): only the
 * widget token opens `me_v1.json`, a new password, a new e-mail, a bumped sign-out generation or the expiry ends it, the answer is never cached, and the followed
 * puzzlers' results keep the site's read-side rules as the player's own pages do (blocklist, private profiles and
 * their allow list, suspicious times). "My puzzling" (`stats`, both apps): the Statistics page's numbers, the streak of
 * members who show it, on the player's own day.
 */
final class NativeWidgetPersonalTest extends WebTestCase
{
    use \SpeedPuzzling\Web\Tests\HomeFeedSeeding;

    private const string URL = '/native/widget/me_v1.json';
    private const string VIEWER = PlayerFixture::PLAYER_WITH_FAVORITES; // follows PLAYER_REGULAR and PLAYER_ADMIN
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE; // Europe/London
    private const string ANDROID_WITH_WIDGET = 'MySpeedPuzzling Android/1.0.0; build/1300; Hotwire Native Android; Turbo Native Android; bridge-components: [auth-state button widget]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)';
    private const string ANDROID_WITHOUT_WIDGET = 'MySpeedPuzzling Android/1.0.0; build/1240; Hotwire Native Android; Turbo Native Android; bridge-components: [auth-state button]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)';

    public function testWithoutAValidTokenThereIsNothing(): void
    {
        $browser = self::createClient();

        $browser->request('GET', self::URL);
        self::assertResponseStatusCodeSame(401);
        self::assertSame(['error' => 'invalid_token'], $this->decode($browser));
        self::assertTrue($browser->getResponse()->headers->hasCacheControlDirective('no-store'));

        // A signed-in session is not enough either: the widget has no cookies, and the page must not leak through one
        TestingLogin::asPlayer($browser, self::VIEWER);
        $browser->request('GET', self::URL);
        self::assertResponseStatusCodeSame(401);

        $token = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();
        foreach (
            [
            'Bearer nonsense',
            'Bearer ' . substr($token, 0, -3) . 'AAA',
            // another account's id under this account's signature
            'Bearer ' . preg_replace('/^mspw1\.[^.]+/', 'mspw1.' . rtrim(strtr(base64_encode(PlayerFixture::PLAYER_REGULAR_USER_ID), '+/', '-_'), '='), $token),
            // a remember-me style value is not a widget token
            'Basic ' . base64_encode('a:b'),
            ] as $header
        ) {
            $browser->request('GET', self::URL, server: ['HTTP_AUTHORIZATION' => $header]);
            self::assertResponseStatusCodeSame(401, $header);
        }
    }

    public function testTheShapeOfVersionOneAndItsCaching(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();

        $payload = $this->me($browser, $token);
        $response = $browser->getResponse();
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertNull($response->headers->get('Set-Cookie'), 'The widget keeps no session');

        // Frozen like community_v1.json: add keys, never rename or retype these (PersonalSnapshot.kt reads them)
        self::assertSame(['version', 'generatedAt', 'refreshAfterSeconds', 'player', 'month', 'progress', 'rating', 'following', 'stats'], array_keys($payload));
        self::assertSame(1, $payload['version']);
        self::assertIsArray($payload['player']);
        self::assertSame(['name', 'country'], array_keys($payload['player']));
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $payload['player']['name']);
        self::assertIsArray($payload['month']);
        self::assertSame(['month', 'solved'], array_keys($payload['month']));
        self::assertIsArray($payload['following']);

        // "My puzzling" on both apps (StatsSnapshot.kt, PersonalSnapshot.swift). Not a member: the numbers, no days
        $stats = $this->stats($payload);
        self::assertSame('today, month, year, streak', implode(', ', array_keys($stats)));
        self::assertSame(['key', 'solved', 'pieces', 'seconds', 'activeDays'], array_keys($stats['month']));
        self::assertSame(['key', 'solved', 'pieces', 'seconds', 'perMonth'], array_keys($stats['year']));
        self::assertNull($stats['month']['activeDays']);
        self::assertNull($stats['year']['perMonth']);
        self::assertNull($stats['streak']);
    }

    public function testANewPasswordOrASignOutEndsTheToken(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();
        $this->me($browser, $token);

        $connection = self::getContainer()->get(Connection::class);
        // A sign-out bumps the remember-me generation - best effort (RevokeRememberMeOnSignOutSubscriber: not for a
        // cross-site /logout, and the bump gives up after a 3 s lock timeout); when it does, the token is refused
        $connection->executeStatement('UPDATE user_account SET remember_me_generation = remember_me_generation + 1 WHERE user_id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID]);
        $browser->request('GET', self::URL, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertResponseStatusCodeSame(401);

        $fresh = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();
        $this->me($browser, $fresh);
        $connection->executeStatement("UPDATE user_account SET password = 'another-hash' WHERE user_id = :id", ['id' => PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID]);
        $browser->request('GET', self::URL, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $fresh]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testAnExpiredTokenIsRefused(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();
        // One kernel for every request: a reboot would bring a fresh clock
        $browser->disableReboot();
        $this->me($browser, $token);

        // Valid for VALID_DAYS whole UTC days after today; the day after that it is refused
        $clock = self::getContainer()->get(\Symfony\Component\Clock\ClockInterface::class);
        $clock->sleep(NativeWidgetToken::VALID_DAYS * 86400);
        $this->me($browser, $token);

        $clock->sleep(2 * 86400);
        $browser->request('GET', self::URL, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testANewEMailOrADeletedAccountEndsTheToken(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();
        $this->me($browser, $token);
        $connection = self::getContainer()->get(Connection::class);

        $connection->executeStatement("UPDATE user_account SET email = 'somebody-else@example.com' WHERE user_id = :id", ['id' => PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID]);
        $browser->request('GET', self::URL, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertResponseStatusCodeSame(401);

        $fresh = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();
        $this->me($browser, $fresh);
        $connection->executeStatement('DELETE FROM user_account WHERE user_id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID]);
        $browser->request('GET', self::URL, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $fresh]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testNoOtherFirewallTakesTheWidgetToken(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();
        $this->me($browser, $token);

        $browser->request('GET', '/api/v1/me', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(401);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_FAVORITES, (string) $browser->getResponse()->getContent());
    }

    public function testTheMonthCountsTheNewSolveAndOptOutsLeaveTheirPartOut(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();
        $connection = self::getContainer()->get(Connection::class);

        $before = $this->me($browser, $token)['month'];
        self::assertIsArray($before);
        $this->solve($connection, self::VIEWER, 1500);
        $this->solve($connection, self::VIEWER, 1400, suspicious: true);
        $after = $this->me($browser, $token)['month'];
        self::assertIsArray($after);
        self::assertSame($before['month'], $after['month'], 'No canary: the month changed during the test.');
        self::assertIsInt($before['solved']);
        self::assertIsInt($after['solved']);
        self::assertSame($before['solved'] + 1, $after['solved'], 'One solve more this month - the suspicious one is not counted');

        // The points of the MSP Rating page, not the stored number between 0 and 1
        $connection->executeStatement('DELETE FROM player_elo WHERE player_id = :id', ['id' => self::VIEWER]);
        $connection->insert('player_elo', ['id' => Uuid::uuid7()->toString(), 'player_id' => self::VIEWER, 'pieces_count' => 500, 'elo_rating' => 0.7416, 'computed_at' => TestClock::FROZEN_NOW]);
        $rating = $this->me($browser, $token)['rating'];
        self::assertIsArray($rating);
        self::assertSame([500, 742], [$rating['pieces'], $rating['rating']]);

        $connection->executeStatement('UPDATE player SET ranking_opted_out = true, experience_system_opted_out = true WHERE id = :id', ['id' => self::VIEWER]);
        $payload = $this->me($browser, $token);
        self::assertNull($payload['rating']);
        self::assertNull($payload['progress']);
    }

    /**
     * "My puzzling": every number is the one on the player's own Statistics page (scope All) - with every kind of
     * result that counts differently somewhere: a pair, a relax solve, an unfinished one (pieces and time, no solve), a
     * suspicious one, results known to their month or year only (both stand on the 1st) and one without a date
     */
    public function testTheStatsAreTheStatisticsPagesNumbers(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::MEMBER);
        $browser->restart();
        $connection = self::getContainer()->get(Connection::class);
        $this->startFromNothing($connection, self::MEMBER);

        $this->finished($connection, self::MEMBER, '2026-10-13 00:00:00', 1500);
        $this->finished($connection, self::MEMBER, '2026-10-02 00:00:00', null);
        $this->finished($connection, self::MEMBER, '2026-10-05 00:00:00', null, ['pieces_placed' => 412, 'seconds_spent' => 3600]);
        $this->finished($connection, self::MEMBER, '2026-10-07 00:00:00', 900, ['suspicious' => 'true']);
        $this->finished($connection, self::MEMBER, '2026-10-01 00:00:00', 1700, ['finished_at_precision' => 'month']);
        $this->finished($connection, self::MEMBER, '2026-01-01 00:00:00', 1800, ['finished_at_precision' => 'year']);
        $this->finished($connection, self::MEMBER, '2026-03-20 00:00:00', 2000);
        $this->finished($connection, self::MEMBER, '2025-12-31 00:00:00', 2100);
        $this->finished($connection, self::MEMBER, null, 2200);
        // A pair tracked by the other one
        $this->finished($connection, PlayerFixture::PLAYER_ADMIN, '2026-10-09 00:00:00', 1200, [
            'puzzling_type' => 'duo',
            'puzzlers_count' => 2,
            'team' => json_encode(['team_id' => null, 'puzzlers' => array_map(
                static fn (string $id): array => ['player_id' => $id, 'player_name' => 'X', 'player_code' => 'x', 'player_country' => null, 'is_private' => false],
                [PlayerFixture::PLAYER_ADMIN, self::MEMBER],
            )], JSON_THROW_ON_ERROR),
        ]);

        $stats = $this->stats($this->me($browser, $token));
        ['today' => $today] = $stats;
        self::assertSame('2026-10-14', $today);
        self::assertSame(['2026-10', '2026'], [$stats['month']['key'], $stats['year']['key']]);

        foreach (['month' => StatisticsPeriod::month(2026, 10), 'year' => StatisticsPeriod::year(2026)] as $part => $period) {
            $page = self::getContainer()->get(PlayerStatisticsReportBuilder::class)
                ->build(self::MEMBER, $period, StatisticsScope::All, StatisticsFilters::none(), withHistory: false)
                ->totals;
            self::assertSame(
                ['solved' => $page->solves, 'pieces' => $page->pieces, 'seconds' => $page->seconds],
                array_intersect_key($stats[$part], ['solved' => 0, 'pieces' => 0, 'seconds' => 0]),
                "The {$part} says something else than the Statistics page",
            );
        }

        // Four solves: the day's, the relax one, the month's, the pair's. 412 = the pieces placed of the unfinished one;
        // the time of a result without a day is on no day, as on the page
        self::assertSame(4, $stats['month']['solved']);
        self::assertSame(4 * 500 + 412, $stats['month']['pieces']);
        self::assertSame(1500 + 3600 + 1200, $stats['month']['seconds']);
        self::assertSame(6, $stats['year']['solved']);

        // The calendar's days: the unfinished result's too, never the suspicious or the month's one
        self::assertSame([2, 5, 9, 13], $stats['month']['activeDays']);
        // The page's activity chart: the result known to its year is in no month
        self::assertSame([0, 0, 1, 0, 0, 0, 0, 0, 0, 4, 0, 0], $stats['year']['perMonth']);
    }

    public function testTheStreakRunsAcrossTheMonthAndIsForMembersWhoShowIt(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::MEMBER);
        $browser->restart();
        $connection = self::getContainer()->get(Connection::class);
        $this->startFromNothing($connection, self::MEMBER);

        // 28 September - 13 October without a gap, today (14 October) not solved yet: still running
        for ($day = new \DateTimeImmutable('2026-09-28'); $day <= new \DateTimeImmutable('2026-10-13'); $day = $day->modify('+1 day')) {
            $this->finished($connection, self::MEMBER, $day->format('Y-m-d 00:00:00'), 1500);
        }
        // A mistyped year in the future is not the streak's last day
        $this->finished($connection, self::MEMBER, '2027-03-01 00:00:00', 1500);

        $stats = $this->stats($this->me($browser, $token));
        self::assertSame(['current' => 16, 'longest' => 16, 'lastDay' => '2026-10-13'], $stats['streak']);
        self::assertSame(range(1, 13), $stats['month']['activeDays']);

        // A gap of a day: the old one is over, the longest stays
        $connection->executeStatement("DELETE FROM puzzle_solving_time WHERE player_id = :id AND finished_at = '2026-10-12'", ['id' => self::MEMBER]);
        self::assertSame(['current' => 1, 'longest' => 14, 'lastDay' => '2026-10-13'], $this->stats($this->me($browser, $token))['streak']);
        $connection->executeStatement("DELETE FROM puzzle_solving_time WHERE player_id = :id AND finished_at = '2026-10-13'", ['id' => self::MEMBER]);
        self::assertSame(['current' => 0, 'longest' => 14, 'lastDay' => '2026-10-11'], $this->stats($this->me($browser, $token))['streak']);

        // "Hide my streak": no streak, the days stay (as on the calendar)
        $connection->executeStatement('UPDATE player SET streak_opted_out = true WHERE id = :id', ['id' => self::MEMBER]);
        $stats = $this->stats($this->me($browser, $token));
        self::assertNull($stats['streak']);
        self::assertSame(range(1, 11), $stats['month']['activeDays']);
        $connection->executeStatement('UPDATE player SET streak_opted_out = false WHERE id = :id', ['id' => self::MEMBER]);

        // The membership ended: the numbers stay, nothing else
        $connection->executeStatement("UPDATE membership SET ends_at = '2026-10-01', billing_period_ends_at = NULL, granted_until = NULL WHERE player_id = :id", ['id' => self::MEMBER]);
        $stats = $this->stats($this->me($browser, $token));
        self::assertNull($stats['streak']);
        self::assertNull($stats['month']['activeDays']);
        self::assertNull($stats['year']['perMonth']);
        self::assertSame(11, $stats['month']['solved']);
    }

    public function testAFreeTrialShowsTheStreakLikeAMembership(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();
        $connection = self::getContainer()->get(Connection::class);
        $this->startFromNothing($connection, self::VIEWER);
        $this->finished($connection, self::VIEWER, '2026-10-14 00:00:00', 1500);

        self::assertNull($this->stats($this->me($browser, $token))['streak']);

        $connection->executeStatement("UPDATE player SET registered_at = '2026-01-01' WHERE id = :id", ['id' => self::VIEWER]);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new StartFreeTrial(self::VIEWER, FreeTrialSource::MembershipPage));

        $stats = $this->stats($this->me($browser, $token));
        self::assertSame(['current' => 1, 'longest' => 1, 'lastDay' => '2026-10-14'], $stats['streak']);
        self::assertSame([14], $stats['month']['activeDays']);
        self::assertSame([0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 0, 0], $stats['year']['perMonth']);
    }

    public function testNothingSolvedYetIsZeroes(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::MEMBER);
        $browser->restart();
        $this->startFromNothing(self::getContainer()->get(Connection::class), self::MEMBER);

        $stats = $this->stats($this->me($browser, $token));
        self::assertSame(['key' => '2026-10', 'solved' => 0, 'pieces' => 0, 'seconds' => 0, 'activeDays' => []], $stats['month']);
        self::assertSame(['current' => 0, 'longest' => 0, 'lastDay' => null], $stats['streak']);
    }

    /**
     * Around midnight "today", "this month" and the streak are the player's, not the server's (12:00 UTC on 14 October)
     */
    public function testTodayIsThePlayersOwnDay(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::MEMBER);
        $browser->restart();
        $browser->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $this->startFromNothing($connection, self::MEMBER);
        $this->finished($connection, self::MEMBER, '2026-10-12 00:00:00', 1500);
        $this->finished($connection, self::MEMBER, '2026-10-13 00:00:00', 1500);
        $zone = static fn (string $name): int => (int) $connection->executeStatement('UPDATE player SET timezone = :zone WHERE id = :id', ['zone' => $name, 'id' => self::MEMBER]);

        $zone('Europe/London');
        $stats = $this->stats($this->me($browser, $token));
        ['today' => $today] = $stats;
        self::assertSame('2026-10-14', $today);
        self::assertSame(2, $stats['streak']['current'] ?? null);

        // Kiritimati (+14) is already on the 15th: the 13th is the day before yesterday there
        $zone('Pacific/Kiritimati');
        $stats = $this->stats($this->me($browser, $token));
        ['today' => $today] = $stats;
        self::assertSame('2026-10-15', $today);
        self::assertSame(['current' => 0, 'longest' => 2, 'lastDay' => '2026-10-13'], $stats['streak']);

        // 04:00 UTC on 1 November is still the evening of 31 October in Los Angeles - and the form has stored tonight's
        // result under UTC's day, the 1st: the streak runs, the month is October
        $clock = self::getContainer()->get(\Symfony\Component\Clock\ClockInterface::class);
        $clock->sleep((new \DateTimeImmutable('2026-11-01 04:00:00 UTC'))->getTimestamp() - TestClock::timestamp());
        $token = $this->issueToken(self::MEMBER);
        $this->finished($connection, self::MEMBER, '2026-10-31 00:00:00', 1500);
        $this->finished($connection, self::MEMBER, '2026-11-01 00:00:00', 1500);
        $zone('America/Los_Angeles');
        $stats = $this->stats($this->me($browser, $token));
        ['today' => $today] = $stats;
        self::assertSame('2026-10-31', $today);
        self::assertSame(['2026-10', 3], [$stats['month']['key'], $stats['month']['solved']]);
        self::assertSame(['current' => 2, 'longest' => 2, 'lastDay' => '2026-11-01'], $stats['streak']);

        $zone('Europe/London');
        $stats = $this->stats($this->me($browser, $token));
        self::assertSame(['2026-11', 1], [$stats['month']['key'], $stats['month']['solved']]);
    }

    public function testFollowedPuzzlersKeepTheBlocklistAndPrivateProfiles(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE player SET name = 'Canary Followed Admin' WHERE id = :id", ['id' => PlayerFixture::PLAYER_ADMIN]);

        $this->solve($connection, PlayerFixture::PLAYER_REGULAR, 2200);
        $this->solve($connection, PlayerFixture::PLAYER_ADMIN, 2100);
        $content = $this->meRaw($browser, $token);
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $content, 'No canary: the widget names nobody it follows.');
        self::assertStringContainsString('Canary Followed Admin', $content, 'No canary: the second followed player is not shown.');

        // Blocked by the viewer: gone, as on their own pages
        $connection->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::VIEWER, 'blocked' => PlayerFixture::PLAYER_ADMIN],
        );
        $content = $this->meRaw($browser, $token);
        self::assertStringNotContainsString('Canary Followed Admin', $content, 'The widget names a player the viewer blocked.');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_ADMIN, $content);

        // Private: left out (not masked), until the player lets the viewer see them
        $connection->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $content = $this->meRaw($browser, $token);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $content, 'The widget names a private player.');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR, $content);

        $connection->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => PlayerFixture::PLAYER_REGULAR, 'viewer' => self::VIEWER],
        );
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $this->meRaw($browser, $token), 'The allow list reveals her to the viewer, as on the site.');
    }

    /**
     * A followed player's pair or team: only the members the viewer may see are named, the rest only counted - a
     * private member (not on the allow list) and a member the viewer blocked leave no name, code or id behind.
     */
    public function testAPairOrTeamNamesOnlyTheMembersTheViewerMaySee(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $connection->executeStatement("UPDATE player SET name = 'Canary Blocked Admin' WHERE id = :id", ['id' => PlayerFixture::PLAYER_ADMIN]);
        $privateCode = $connection->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        $adminCode = $connection->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);
        self::assertIsString($privateCode);
        self::assertIsString($adminCode);
        // The fixtures put the viewer on Jane's allow list - take it away for this test
        $connection->executeStatement('DELETE FROM private_profile_viewer WHERE owner_id = :owner AND viewer_id = :viewer', ['owner' => PlayerFixture::PLAYER_PRIVATE, 'viewer' => self::VIEWER]);

        // A pair of the followed (public) player with a private player the viewer may not see
        self::insertFeedTime($container, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 2345, 5, [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE]);

        $payload = $this->me($browser, $token);
        self::assertIsArray($payload['following']);
        $pair = array_values(array_filter($payload['following'], static fn (mixed $row): bool => is_array($row) && $row['seconds'] === 2345));
        self::assertCount(1, $pair, 'No canary: the followed player\'s pair is not shown.');
        self::assertSame([PlayerFixture::PLAYER_REGULAR_NAME], $pair[0]['players']);
        self::assertSame(2, $pair[0]['groupSize']);

        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('Jane Smith', $content, 'The widget names a private member.');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $content);
        self::assertStringNotContainsString('"' . $privateCode . '"', $content);

        // A team with a member the viewer blocked: that member leaves nothing behind (or the result goes, as on the site)
        $connection->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::VIEWER, 'blocked' => PlayerFixture::PLAYER_ADMIN],
        );
        self::insertFeedTime($container, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 3456, 3, [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE]);

        $content = $this->meRaw($browser, $token);
        self::assertStringContainsString('"seconds":2345', $content, 'No canary: the pair went missing.');
        self::assertStringNotContainsString('Canary Blocked Admin', $content, 'The widget names a member the viewer blocked.');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_ADMIN, $content);
        self::assertStringNotContainsString('"' . $adminCode . '"', $content);
        self::assertStringNotContainsString('Jane Smith', $content);
    }

    /**
     * A result on a puzzle a competition still keeps secret: the recent activity names it (only its picture hidden),
     * the widget leaves the whole row out - as Home's feed does.
     */
    public function testASecretPuzzleIsLeftOut(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();
        $connection = self::getContainer()->get(Connection::class);

        $this->solve($connection, PlayerFixture::PLAYER_REGULAR, 2233);
        self::assertStringContainsString('"seconds":2233', $this->meRaw($browser, $token), 'No canary: the followed result is not shown.');

        $connection->executeStatement(
            'UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '1 day', approved = false WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_500_02],
        );
        self::assertStringNotContainsString('"seconds":2233', $this->meRaw($browser, $token), 'The widget shows a result on a secret puzzle.');
    }

    /**
     * The feed's LIMIT runs before the widget's filters: 16 newer results of a followed player who turned private must
     * not push the older results of the public one out of the widget
     */
    public function testLeftOutRowsDoNotEmptyTheList(): void
    {
        $browser = self::createClient();
        $token = $this->tokenFor($browser, self::VIEWER);
        $browser->restart();
        $connection = self::getContainer()->get(Connection::class);

        for ($i = 0; $i < 16; ++$i) {
            $this->solve($connection, PlayerFixture::PLAYER_ADMIN, 3000 + $i);
        }
        $connection->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);

        $payload = $this->me($browser, $token);
        self::assertIsArray($payload['following']);
        self::assertNotSame([], $payload['following'], 'The private player\'s newer results emptied the list.');
        foreach ($payload['following'] as $row) {
            self::assertIsArray($row);
            self::assertSame([PlayerFixture::PLAYER_REGULAR_NAME], $row['players']);
        }
    }

    public function testOnlyAnAppShellWithTheComponentGetsTheToken(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::VIEWER);

        $crawler = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::ANDROID_WITH_WIDGET]);
        self::assertResponseIsSuccessful();
        $element = $crawler->filter('[data-controller="native-widget"]');
        self::assertCount(1, $element);
        $token = (string) $element->attr('data-native-widget-token-value');
        self::assertStringStartsWith('mspw1.', $token);
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, NativeWidgetToken::claimedUserId($token));
        self::assertSame(self::VIEWER, $element->attr('data-native-widget-account-value'));

        // The token from the page opens the widget's JSON
        $browser->restart();
        $this->me($browser, $token);

        // A guest's page says "nobody": the shell forgets the token it had
        $crawler = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::ANDROID_WITH_WIDGET]);
        self::assertSame('', $crawler->filter('[data-controller="native-widget"]')->attr('data-native-widget-token-value'));

        // Never for the web or an app binary without the widget's component
        TestingLogin::asPlayer($browser, self::VIEWER);
        foreach ([null, self::ANDROID_WITHOUT_WIDGET] as $userAgent) {
            $browser->request('GET', '/en/faq', server: $userAgent === null ? [] : ['HTTP_USER_AGENT' => $userAgent]);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('mspw1.', (string) $browser->getResponse()->getContent());
        }
    }

    public function testATapOpensThePageOfWhatTheWidgetShowed(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/native/widget/open?show=me');
        self::assertResponseRedirects('/en/recent-activity', message: 'A guest gets the community feed');
        $browser->request('GET', '/native/widget/open?show=following');
        self::assertResponseRedirects('/native/en/welcome', message: 'It starts Home over: a guest gets a guest\'s Home');

        TestingLogin::asPlayer($browser, self::VIEWER);
        $browser->request('GET', '/native/widget/open?show=me');
        self::assertResponseRedirects('/en/player-statistics/' . self::VIEWER);
        $browser->request('GET', '/native/widget/open?show=following');
        self::assertStringStartsWith('/en/hub?chip=following&tap=', (string) $browser->getResponse()->headers->get('Location'));
        $browser->request('GET', '/native/widget/open');
        self::assertResponseRedirects('/en/recent-activity');
    }

    /**
     * The apps keep the address a tap opened as Home's own and load it again on every pull to refresh: the tap's chip
     * holds until the player picks one, then theirs does - and the tap itself never changes the chip Home remembers
     */
    public function testTheChipPickedAfterAWidgetTapWinsOnRefresh(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, self::VIEWER);
        $clock = self::getContainer()->get(\Symfony\Component\Clock\ClockInterface::class);
        $chipOf = static function (string $url) use ($browser): null|string {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();

            return $crawler->filter('[data-home-feed-chip-value]')->attr('data-home-feed-chip-value');
        };
        $tap = static function () use ($browser, $clock): string {
            $clock->sleep(5);
            $browser->request('GET', '/native/widget/open?show=following');

            return (string) $browser->getResponse()->headers->get('Location');
        };
        $pick = static function (string $chip) use ($browser, $clock): void {
            $clock->sleep(5);
            $browser->request('POST', '/en/hub/feed/settings/change', ['_token' => 'csrf-token', 'setting' => 'chip', 'value' => $chip, 'script' => '1'], server: ['HTTP_ORIGIN' => 'http://localhost']);
            self::assertResponseStatusCodeSame(204);
        };

        $pick('photos');
        $tapped = $tap();
        self::assertSame('following', $chipOf($tapped), 'A tap wins over a chip picked before it');
        self::assertSame('following', $chipOf($tapped), 'A refresh without a pick stays on it');
        self::assertSame('photos', $chipOf('/en/hub'), 'The tap did not change the remembered chip');

        $pick('all');
        self::assertSame('all', $chipOf($tapped), 'A refresh after picking All stays on All');
        self::assertSame('market', $chipOf('/en/hub?chip=market'), 'The site\'s own ?chip= links win as before');

        $again = $tap();
        self::assertNotSame($tapped, $again);
        self::assertSame('following', $chipOf($again), 'The next tap is on Following again');
        self::assertSame('following', $chipOf('/en/hub?chip=following&tap[]=1'), 'A made-up tap is an ordinary ?chip=');
    }

    /**
     * "My puzzling" opens the Statistics page in the period it showed - one redirect, only the two named periods
     */
    public function testMyPuzzlingOpensTheStatisticsPageInItsPeriod(): void
    {
        $browser = self::createClient();

        foreach (['month', 'year'] as $period) {
            $browser->request('GET', '/native/widget/open?show=me&period=' . $period);
            self::assertResponseRedirects('/en/recent-activity', message: 'A guest gets the community feed');
        }

        TestingLogin::asPlayer($browser, self::VIEWER);
        $page = '/en/player-statistics/' . self::VIEWER;
        $browser->request('GET', '/native/widget/open?show=me&period=month');
        self::assertResponseRedirects($page . '?year=2026&month=10');
        $browser->followRedirect();
        self::assertResponseIsSuccessful('The page takes the address as it is');
        $browser->request('GET', '/native/widget/open?show=me&period=year');
        self::assertResponseRedirects($page . '?year=2026');
        $browser->followRedirect();
        self::assertResponseIsSuccessful();

        // Anything else is the page as "My stats" opens it
        foreach (['', '&period=', '&period=week', '&period[]=month', '&year=2020'] as $rest) {
            $browser->request('GET', '/native/widget/open?show=me' . $rest);
            self::assertResponseRedirects($page, message: $rest);
        }
        $browser->request('GET', '/native/widget/open?show=following&period=month');
        self::assertStringStartsWith('/en/hub?chip=following&tap=', (string) $browser->getResponse()->headers->get('Location'));

        // The player's own month and year, never one the page does not know yet
        $browser->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $clock = self::getContainer()->get(\Symfony\Component\Clock\ClockInterface::class);
        $clock->sleep((new \DateTimeImmutable('2027-01-01 04:00:00 UTC'))->getTimestamp() - TestClock::timestamp());
        TestingLogin::asPlayer($browser, self::VIEWER);
        $connection->executeStatement("UPDATE player SET timezone = 'America/Los_Angeles' WHERE id = :id", ['id' => self::VIEWER]);
        $browser->request('GET', '/native/widget/open?show=me&period=month');
        self::assertResponseRedirects($page . '?year=2026&month=12');
        $browser->request('GET', '/native/widget/open?show=me&period=year');
        self::assertResponseRedirects($page . '?year=2026');
        $clock->sleep(30 * 86400 + 8 * 3600);
        TestingLogin::asPlayer($browser, self::VIEWER);
        $connection->executeStatement("UPDATE player SET timezone = 'Pacific/Kiritimati' WHERE id = :id", ['id' => self::VIEWER]);
        $browser->request('GET', '/native/widget/open?show=me&period=month');
        self::assertResponseRedirects($page . '?year=2027&month=1', message: 'Already February there, not yet for the page');
    }

    private function tokenFor(KernelBrowser $browser, string $playerId): string
    {
        TestingLogin::asPlayer($browser, $playerId);

        return $this->issueToken($playerId);
    }

    private function issueToken(string $playerId): string
    {
        $container = self::getContainer();
        $userId = $container->get(Connection::class)->fetchOne('SELECT user_id FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsString($userId);
        $account = $container->get(UserAccountRepository::class)->findByUserId($userId);
        self::assertNotNull($account);
        $container->get('doctrine')->getManager()->refresh($account);

        return $container->get(NativeWidgetToken::class)->issue($account);
    }

    /**
     * @phpstan-impure another answer once the rows changed
     * @return array<string, mixed>
     */
    private function me(KernelBrowser $browser, string $token): array
    {
        $browser->request('GET', self::URL, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertResponseIsSuccessful();

        return $this->decode($browser);
    }

    private function meRaw(KernelBrowser $browser, string $token): string
    {
        $this->me($browser, $token);

        return (string) $browser->getResponse()->getContent();
    }

    /**
     * @phpstan-impure
     * @param array<string, mixed> $payload
     * @return array{
     *     today: string,
     *     month: array{key: string, solved: int, pieces: int, seconds: int, activeDays: null|list<int>},
     *     year: array{key: string, solved: int, pieces: int, seconds: int, perMonth: null|list<int>},
     *     streak: null|array{current: int, longest: int, lastDay: null|string},
     * }
     */
    private function stats(array $payload): array
    {
        self::assertIsArray($payload['stats'] ?? null);

        /** @phpstan-ignore return.type (the shape is what the tests pin) */
        return $payload['stats'];
    }

    /** The player's fixture results leave the calendar and the statistics: without a finished date they are in no period */
    private function startFromNothing(Connection $connection, string $playerId): void
    {
        $connection->executeStatement(
            "UPDATE puzzle_solving_time SET finished_at = NULL
             WHERE player_id = :id OR (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:id AS UUID)))",
            ['id' => $playerId],
        );
    }

    /**
     * @param array<string, mixed> $more columns that differ from a plain timed solo result of 500 pieces
     */
    private function finished(Connection $connection, string $playerId, null|string $finishedAt, null|int $seconds, array $more = []): void
    {
        $connection->insert('puzzle_solving_time', [
            'id' => Uuid::uuid7()->toString(),
            'player_id' => $playerId,
            'puzzle_id' => PuzzleFixture::PUZZLE_500_02,
            'seconds_to_solve' => $seconds,
            'tracked_at' => TestClock::sqlParameter(),
            'finished_at' => $finishedAt,
            'verified' => 'true',
            'first_attempt' => 'false',
            'puzzling_type' => 'solo',
            'puzzlers_count' => 1,
            'suspicious' => 'false',
            ...$more,
        ]);
    }

    private function solve(Connection $connection, string $playerId, int $seconds, bool $suspicious = false): void
    {
        $connection->executeStatement(
            "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count, suspicious)
             VALUES (:id, :player, :puzzle, :seconds, " . TestClock::SQL_NOW . " - INTERVAL '10 minutes', " . TestClock::SQL_NOW . " - INTERVAL '10 minutes', true, false, 'solo', 1, :suspicious)",
            ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'seconds' => $seconds, 'suspicious' => $suspicious ? 'true' : 'false'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(KernelBrowser $browser): array
    {
        /** @var array<string, mixed> */
        return json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
