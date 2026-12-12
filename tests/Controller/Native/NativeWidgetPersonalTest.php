<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Services\Native\NativeWidgetToken;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Android app's personal home-screen widget (docs/features/mobile-apps/widget.md "Personal widget"): only the
 * widget token opens `me_v1.json`, a new password, a new e-mail, a bumped sign-out generation or the expiry ends it, the answer is never cached, and the followed
 * puzzlers' results keep the site's read-side rules as the player's own pages do (blocklist, private profiles and
 * their allow list, suspicious times).
 */
final class NativeWidgetPersonalTest extends WebTestCase
{
    use \SpeedPuzzling\Web\Tests\HomeFeedSeeding;

    private const string URL = '/native/widget/me_v1.json';
    private const string VIEWER = PlayerFixture::PLAYER_WITH_FAVORITES; // follows PLAYER_REGULAR and PLAYER_ADMIN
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
        self::assertSame(['version', 'generatedAt', 'refreshAfterSeconds', 'player', 'month', 'progress', 'rating', 'following'], array_keys($payload));
        self::assertSame(1, $payload['version']);
        self::assertIsArray($payload['player']);
        self::assertSame(['name', 'country'], array_keys($payload['player']));
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $payload['player']['name']);
        self::assertIsArray($payload['month']);
        self::assertSame(['month', 'solved'], array_keys($payload['month']));
        self::assertIsArray($payload['following']);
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

        $connection->executeStatement('UPDATE player SET ranking_opted_out = true, experience_system_opted_out = true WHERE id = :id', ['id' => self::VIEWER]);
        $payload = $this->me($browser, $token);
        self::assertNull($payload['rating']);
        self::assertNull($payload['progress']);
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

        TestingLogin::asPlayer($browser, self::VIEWER);
        $browser->request('GET', '/native/widget/open?show=me');
        self::assertResponseRedirects('/en/player-statistics/' . self::VIEWER);
        $browser->request('GET', '/native/widget/open?show=following');
        self::assertResponseRedirects('/en/hub');
        $browser->request('GET', '/native/widget/open');
        self::assertResponseRedirects('/en/recent-activity');
    }

    private function tokenFor(KernelBrowser $browser, string $playerId): string
    {
        TestingLogin::asPlayer($browser, $playerId);
        $container = self::getContainer();
        $userId = $container->get(Connection::class)->fetchOne('SELECT user_id FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsString($userId);
        $account = $container->get(UserAccountRepository::class)->findByUserId($userId);
        self::assertNotNull($account);
        $container->get('doctrine')->getManager()->refresh($account);

        return $container->get(NativeWidgetToken::class)->issue($account);
    }

    /**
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
