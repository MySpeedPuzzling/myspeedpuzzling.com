<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultSocial;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Reactions on results end to end (docs/features/home-feed/phase-3-reactions-share.md "Reactions: the rules",
 * "ResultReactions"): who may applaud ("Want it" is gone), the one batched bell row per receiver and result, and the
 * privacy rules - a blocked reactor gets the same answer and notifies nobody, a private applauder is never named.
 */
final class ResultReactionsTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    // PLAYER_WITH_FAVORITES's solo time on PUZZLE_1000_01 - public owner, not an admin
    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;
    // PLAYER_REGULAR's own solo time
    private const string REGULARS_OWN_TIME = PuzzleSolvingTimeFixture::TIME_06;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', true);
        $this->browser = self::createClient();

        // The per-reactor notification limiter outlives the test (the cache is not rolled back)
        $limiter = self::getContainer()->get('limiter.reaction_notify_per_reactor');
        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_WITH_STRIPE] as $reactor) {
            $limiter->create(strtolower($reactor) . '|' . self::TIME)->reset();
        }
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testApplauseIsIdempotentAndNotifiesTheOwnerOnce(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->react(self::TIME, 'applause', true);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('text/vnd.turbo-stream.html', (string) $this->browser->getResponse()->headers->get('Content-Type'));
        $this->react(self::TIME, 'applause', true);

        self::assertSame(1, $this->reactions(self::TIME, 'applause'));
        self::assertSame(1, $this->notifications(self::OWNER, 'ResultReactions'));

        $this->react(self::TIME, 'applause', false);
        self::assertSame(0, $this->reactions(self::TIME, 'applause'));
        // Withdrawing never touches the row
        self::assertSame(1, $this->notifications(self::OWNER, 'ResultReactions'));
    }

    public function testASecondReactionReopensTheSameRowInsteadOfAddingOne(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->react(self::TIME, 'applause', true);

        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE notification SET read_at = " . TestClock::SQL_NOW . ", notified_at = notified_at - INTERVAL '2 hours' WHERE player_id = :owner AND type = 'ResultReactions'", ['owner' => self::OWNER]);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->react(self::TIME, 'applause', true);

        self::assertSame(1, $this->notifications(self::OWNER, 'ResultReactions'));
        self::assertSame(1, self::int($database->fetchOne("SELECT COUNT(*) FROM notification WHERE player_id = :owner AND type = 'ResultReactions' AND read_at IS NULL", ['owner' => self::OWNER])));
    }

    public function testNobodyApplaudsTheirOwnResult(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->react(self::REGULARS_OWN_TIME, 'applause', true);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->reactions(self::REGULARS_OWN_TIME, 'applause'));
    }

    public function testAResultNeedingVerificationGetsNoReactions(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => self::TIME]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->react(self::TIME, 'applause', true);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * D-blocked: the owner blocked the reactor - the reaction is accepted and answered exactly like anyone else's, but it
     * never creates (or reopens) the owner's notification
     */
    public function testABlockedReactorGetsTheSameAnswerAndNotifiesNobody(): void
    {
        $this->block(self::OWNER, PlayerFixture::PLAYER_WITH_STRIPE);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->react(self::TIME, 'applause', true);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('rx-' . self::TIME, (string) $this->browser->getResponse()->getContent());
        self::assertSame(1, $this->reactions(self::TIME, 'applause'));
        self::assertSame(0, $this->notifications(self::OWNER, 'ResultReactions'));
    }

    public function testNoNotificationWhileTheFlagIsOffForTheReceiver(): void
    {
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', false);
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        // An admin reacts while dark: the row is kept, the (non-admin) owner is told nothing
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $this->react(self::TIME, 'applause', true);

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->reactions(self::TIME, 'applause'));
        self::assertSame(0, $this->notifications(self::OWNER, 'ResultReactions'));
    }

    public function testTheOwnersSwitchKeepsTheBellQuiet(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO feed_settings (player_id, updated_at, finishes_from, kinds, piece_buckets, hidden_player_ids, dismissed_beaten, seen_until_at, settings_version, notify_reactions)
            VALUES (:owner, " . TestClock::SQL_NOW . ", 'everyone', '[]', NULL, '[]', '[]', NULL, 0, false)",
            ['owner' => self::OWNER],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->react(self::TIME, 'applause', true);

        self::assertSame(0, $this->notifications(self::OWNER, 'ResultReactions'));
    }

    /**
     * "Want it" was removed (2026-12-09): the kind is not a reaction any more - its POST is a 404 and writes nothing, not
     * even a wishlist entry
     */
    public function testWantItIsGone(): void
    {
        $database = self::getContainer()->get(Connection::class);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $this->react(self::TIME, 'want', true);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->reactions(self::TIME, 'want'));
        self::assertFalse($database->fetchOne('SELECT 1 FROM wish_list_item WHERE player_id = :player AND puzzle_id = :puzzle', ['player' => PlayerFixture::PLAYER_ADMIN, 'puzzle' => PuzzleFixture::PUZZLE_1000_01]));
    }

    /**
     * An old `want` row (before the release-2 cleanup) is never counted, listed or exported - every reader asks for
     * applause only
     */
    public function testAnOldWantRowCountsNowhere(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at, puzzle_id) VALUES (:id, :time, :player, 'want', " . TestClock::SQL_NOW . ', :puzzle)',
            ['id' => Uuid::uuid7()->toString(), 'time' => self::TIME, 'player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => PuzzleFixture::PUZZLE_1000_01],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->browser->request('GET', '/en/result-reactions/counts?ids=' . self::TIME);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"applause":0', (string) $this->browser->getResponse()->getContent());

        $this->browser->request('GET', '/en/result/' . self::TIME . '/applause');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, (string) $this->browser->getResponse()->getContent());
    }

    /**
     * The result detail's footer (phase-3-reactions-share.md "The post's footer"): applause on every attempt that gets
     * it, the opened attempt's footer also shares; the date sits at the footer's right end, never on the first line
     */
    public function testTheDetailFooterCarriesApplauseShareAndTheDate(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);

        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertResponseIsSuccessful();

        self::assertGreaterThan(1, $crawler->filter('.pr-attempt .post-footer .rx-row')->count(), 'One attempt only - the test needs two.');
        self::assertCount(1, $crawler->filter('.pr-attempt[aria-current] .post-footer .post-share'));
        self::assertCount(1, $crawler->filter('.pr-attempt .post-share'));
        self::assertCount(0, $crawler->filter('.pr-attempt-line .pr-attempt-date'));
        self::assertCount($crawler->filter('.pr-attempt')->count(), $crawler->filter('.pr-attempt .post-footer .post-stamp'));
        self::assertStringContainsString('Applaud ', (string) $crawler->filter('.rx-' . self::TIME . ' .rx-clap')->attr('aria-label'));
    }

    /**
     * "Who applauded": a private applauder is one closing line - no name, code or id in the page; a player the viewer
     * blocks is left out entirely
     */
    public function testWhoApplaudedMasksPrivateAndLeavesOutBlockedPlayers(): void
    {
        $this->seedApplause(self::TIME, [PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR]);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', '/en/result/' . self::TIME . '/applause');
        self::assertResponseIsSuccessful();
        $page = (string) $this->browser->getResponse()->getContent();

        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $page);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $page);
        self::assertStringNotContainsStringIgnoringCase('player2', $page);
        self::assertStringNotContainsString('Jane Smith', $page);
        self::assertStringContainsString('and 1 private puzzler', $page);

        $this->block(PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR);
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', '/en/result/' . self::TIME . '/applause');
        $page = (string) $this->browser->getResponse()->getContent();

        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $page);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR, $page);
    }

    /**
     * "Who applauded" lists the viewer first as "You", then the people they follow (★), then the newest - PLAYER_ADMIN
     * applauded last (newest), yet PLAYER_REGULAR, a favourite of the viewer, comes right after "You"
     */
    public function testWhoApplaudedPutsYouAndTheFollowedFirst(): void
    {
        $this->seedApplause(self::TIME, [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE player SET favorite_players = :favorites WHERE id = :viewer",
            ['favorites' => json_encode([PlayerFixture::PLAYER_REGULAR]), 'viewer' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME . '/applause');
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('.rx-who-row');

        self::assertSame('You', trim($rows->eq(0)->filter('.rx-who-name')->text()));
        self::assertStringContainsString('is-you', (string) $rows->eq(0)->attr('class'));
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, trim($rows->eq(1)->filter('.rx-who-name')->text()));
        self::assertCount(1, $rows->eq(1)->filter('.rx-who-star'));
        self::assertStringContainsString('3 puzzlers', $crawler->filter('h1')->text());

        // The desktop popover: the same order, 8 rows at most, the number in its head
        $this->browser->request('GET', '/en/result/' . self::TIME . '/applause?popover=1', server: ['HTTP_TURBO_FRAME' => 'rx-popover']);
        self::assertResponseIsSuccessful();
        $popover = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('rx-popover-head', $popover);
        self::assertStringContainsString('3 puzzlers', $popover);
        self::assertStringNotContainsString('<html', $popover);
    }

    /**
     * A private player's own applause is hers to see: her own row ("You"), never "and 1 private puzzler" for herself
     */
    public function testAPrivateApplauderSeesHerOwnRow(): void
    {
        $this->seedApplause(self::TIME, [PlayerFixture::PLAYER_PRIVATE]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);

        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME . '/applause');
        self::assertResponseIsSuccessful();
        $page = (string) $this->browser->getResponse()->getContent();

        // Her own row, as "You"
        self::assertCount(1, $crawler->filter('.rx-who-row.is-you'));
        self::assertStringNotContainsString('private puzzler', $page);

        // Anybody else still gets the closing line only
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', '/en/result/' . self::TIME . '/applause');
        $page = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('Jane Smith', $page);
        self::assertStringContainsString('1 private puzzler', $page);
    }

    /**
     * The bell row names only an applauder the reader may see: a private applauder makes it "1 puzzler applauded…" -
     * unless the private player put the reader on their allow list (PLAYER_WITH_FAVORITES is on PLAYER_PRIVATE's)
     */
    public function testTheBellRowNeverNamesAPrivateApplauder(): void
    {
        self::getContainer()->get('limiter.reaction_notify_per_reactor')->create(strtolower(PlayerFixture::PLAYER_PRIVATE) . '|' . PuzzleSolvingTimeFixture::TIME_24)->reset();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        // PLAYER_WITH_STRIPE's solo time - not on PLAYER_PRIVATE's allow list
        $this->react(PuzzleSolvingTimeFixture::TIME_24, 'applause', true);
        self::assertResponseIsSuccessful();

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $page = (string) $this->browser->getResponse()->getContent();

        self::assertStringContainsString('data-notification-kind="reactions"', $page);
        self::assertStringContainsString('1 puzzler applauded your finish of', $page);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $page);
        self::assertStringNotContainsString('Jane Smith', $page);
    }

    public function testTheBellRowNamesAPrivateApplauderWhoRevealedThemself(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        $this->react(self::TIME, 'applause', true);

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('GET', '/en/notifications');

        self::assertStringContainsString('Jane Smith</a> applauded your finish of', (string) $this->browser->getResponse()->getContent());
    }

    public function testTheBellRowNamesAPublicApplauder(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->react(self::TIME, 'applause', true);

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('GET', '/en/notifications');
        $page = (string) $this->browser->getResponse()->getContent();

        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME . '</a> applauded your finish of', $page);
    }

    /**
     * The counts endpoint answers only for results the viewer may open: a result of a player they block is left out
     */
    public function testCountsLeaveOutAResultTheViewerCannotOpen(): void
    {
        $this->seedApplause(self::TIME, [PlayerFixture::PLAYER_ADMIN]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', '/en/result-reactions/counts?ids=' . self::TIME);
        self::assertStringContainsString('"' . self::TIME . '":{"applause":1,', (string) $this->browser->getResponse()->getContent());

        $this->block(PlayerFixture::PLAYER_REGULAR, self::OWNER);
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/result-reactions/counts?ids=' . self::TIME);

        self::assertSame('{"counts":{}}', (string) $this->browser->getResponse()->getContent());
    }

    public function testAPrivateOwnerGetsNoShare(): void
    {
        // PLAYER_PRIVATE's own solo time
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);

        $this->browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_16 . '/share');
        self::assertResponseStatusCodeSame(404);

        $crawler = $this->browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_16);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="story-share"]'));
    }

    public function testTheTrackerOfAPublicResultGetsTheSharePage(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);

        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertCount(1, $crawler->filter('[data-testid="story-share"]'));

        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME . '/share');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('img[src*="/story/"]'));

        // Nobody else shares somebody's card
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/result/' . self::TIME . '/share');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * The bell row stays, but it is left out of the list AND the badge once every reaction was withdrawn - a later
     * reaction reuses it (one row per receiver and result, ever)
     */
    public function testTheBellRowIsLeftOutOnceEveryReactionWasWithdrawn(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->react(self::TIME, 'applause', true);

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('GET', '/en/notifications');
        self::assertStringContainsString('data-notification-kind="reactions"', (string) $this->browser->getResponse()->getContent(), 'No reactions row - no test.');
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE notification SET read_at = NULL WHERE player_id = :owner AND type = 'ResultReactions'", ['owner' => self::OWNER]);
        $badge = $this->unreadBadge();
        self::assertGreaterThanOrEqual(1, $badge);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->react(self::TIME, 'applause', false);

        TestingLogin::asPlayer($this->browser, self::OWNER);
        self::assertSame($badge - 1, $this->unreadBadge(), 'The badge still counts the row the list leaves out.');
        $this->browser->request('GET', '/en/notifications');
        self::assertStringNotContainsString('data-notification-kind="reactions"', (string) $this->browser->getResponse()->getContent());
        self::assertSame(1, $this->notifications(self::OWNER, 'ResultReactions'));
    }

    /**
     * A pair/team result: no applause from its own members, and every registered member is told about somebody else's
     */
    public function testPairMembersNeverApplaudTheirOwnResultAndAllAreNotified(): void
    {
        $pairTime = PuzzleSolvingTimeFixture::TIME_12;
        self::getContainer()->get('limiter.reaction_notify_per_reactor')->create(strtolower(PlayerFixture::PLAYER_ADMIN) . '|' . $pairTime)->reset();

        // PLAYER_PRIVATE is the member who did not track it
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        $this->react($pairTime, 'applause', true);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->reactions($pairTime, 'applause'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->react($pairTime, 'applause', true);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_REGULAR, 'ResultReactions'));
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_PRIVATE, 'ResultReactions'));
    }

    private function unreadBadge(): int
    {
        return self::getContainer()->get(GetNotifications::class)->countUnreadForPlayer(self::OWNER);
    }

    private function react(string $timeId, string $kind, bool $on): void
    {
        $this->browser->request('POST', '/en/result/' . $timeId . '/react', [
            '_token' => 'csrf-token',
            'kind' => $kind,
            'on' => $on ? '1' : '0',
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
    }

    private function reactions(string $timeId, string $kind): int
    {
        return self::int(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM result_reaction WHERE solving_time_id = :time AND kind = :kind', ['time' => $timeId, 'kind' => $kind]));
    }

    private function notifications(string $playerId, string $type): int
    {
        return self::int(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM notification WHERE player_id = :player AND type = :type', ['player' => $playerId, 'type' => $type]));
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function block(string $blocker, string $blocked): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
        );
    }

    /**
     * @param list<string> $playerIds oldest first
     */
    private function seedApplause(string $timeId, array $playerIds): void
    {
        foreach ($playerIds as $index => $playerId) {
            self::getContainer()->get(Connection::class)->executeStatement(
                "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (:id, :time, :player, 'applause', " . TestClock::SQL_NOW . " - make_interval(mins => :ago))",
                ['id' => Uuid::uuid7()->toString(), 'time' => $timeId, 'player' => $playerId, 'ago' => 60 - $index],
            );
        }
    }
}
