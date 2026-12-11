<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultComments;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\EditFeaturesOptions;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Hide comments" (docs/features/home-feed/phase-4-comments.md "The opt-out rules"), per path: the player sees no
 * comments UI anywhere and is told nothing. It never closes their results (Jan 2026-12-10, D-optout-reach): others
 * comment there as on any result, also on a pair with one opted-out member, whose other members are told as usual;
 * switching back shows everything, also what was written meanwhile, and brings the old rows back read.
 */
final class CommentsOptOutTest extends WebTestCase
{
    use HomeFeedSeeding;
    use OverridesFeatureFlagEnv;

    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', true);
        $this->browser = self::createClient();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testAnOptedOutViewerSeesNoThreadAndCannotPost(): void
    {
        $this->seedComment(self::TIME, PlayerFixture::PLAYER_ADMIN, 'Earlier words');
        $this->optOut(PlayerFixture::PLAYER_WITH_STRIPE);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#comments-' . self::TIME));
        self::assertStringNotContainsString('Earlier words', (string) $this->browser->getResponse()->getContent());

        $this->post(self::TIME, 'Let me in');
        self::assertResponseStatusCodeSame(404);

        $this->browser->request('GET', '/en/result-comments/counts?ids=' . self::TIME);
        self::assertResponseStatusCodeSame(404);

        // The settings of comments are gone, the switch to turn it back on is there
        $crawler = $this->browser->request('GET', '/en/edit-profile');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[name$="[notifyComments]"]'));
        self::assertCount(1, $crawler->filter('[name$="[commentsOptedOut]"]'));
    }

    public function testAnOptedOutOwnersResultStillTakesCommentsFromOthers(): void
    {
        $this->seedComment(self::TIME, PlayerFixture::PLAYER_ADMIN, 'Said before the switch');
        $this->optOut(self::OWNER);

        // Others write and read as on any result: the composer, Reply, no "turned off" line
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#rc-composer-' . self::TIME));
        self::assertGreaterThan(0, $crawler->filter('.rc-reply')->count());

        $this->post(self::TIME, 'Written while the owner hides comments');
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->comments(self::TIME));
        self::assertStringContainsString('Written while the owner hides comments', (string) $this->browser->getResponse()->getContent());

        // The owner sees none of it and is told nothing
        self::assertSame(0, $this->notifications(self::OWNER), 'no bell row, so no push either');
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#comments-' . self::TIME));
        $html = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('Said before the switch', $html);
        self::assertStringNotContainsString('Written while the owner hides comments', $html);

        // Switched back on: everything shows, also what was written meanwhile
        $this->switchBackOn(self::OWNER);
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertCount(1, $crawler->filter('#comments-' . self::TIME));
        $html = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Said before the switch', $html);
        self::assertStringContainsString('Written while the owner hides comments', $html);
    }

    public function testAPairWithOneOptedOutMemberTakesCommentsAndTellsTheOtherMember(): void
    {
        // TIME_12: a pair of PLAYER_REGULAR and PLAYER_PRIVATE
        $this->optOut(PlayerFixture::PLAYER_PRIVATE);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $this->post(PuzzleSolvingTimeFixture::TIME_12, 'Nice pair');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->comments(PuzzleSolvingTimeFixture::TIME_12));
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_REGULAR), 'the member who did not opt out is told');
        self::assertSame(0, $this->notifications(PlayerFixture::PLAYER_PRIVATE), 'the opted-out member is not');
    }

    /**
     * The pair talks on its own result (Jan 2026-12-11: "when team/pair result was commented so all of them are notified
     * / in a feedback loop"): a member's comment tells the other member, never the writer; the answer tells the first
     */
    public function testPairMembersTellEachOtherOnTheirOwnResult(): void
    {
        // TIME_12: a pair of PLAYER_REGULAR and PLAYER_PRIVATE - the fixtures' block between them lifted for this test
        // (a block either way rightly stops every notification between the two)
        self::getContainer()->get(Connection::class)->executeStatement(
            'DELETE FROM user_block WHERE blocker_id = :regular AND blocked_id = :private',
            ['regular' => PlayerFixture::PLAYER_REGULAR, 'private' => PlayerFixture::PLAYER_PRIVATE],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->post(PuzzleSolvingTimeFixture::TIME_12, 'We did it!');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_PRIVATE), 'the other member is told');
        self::assertSame(0, $this->notifications(PlayerFixture::PLAYER_REGULAR), 'the writer is not');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        $this->post(PuzzleSolvingTimeFixture::TIME_12, 'Next time faster');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_REGULAR), 'the answer tells the first member');

        // Somebody else comments: both members are told (their one row per result reopened)
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->post(PuzzleSolvingTimeFixture::TIME_12, 'Great pair');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_REGULAR));
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_PRIVATE));
    }

    public function testRowsDisappearWhileOptedOutAndComeBackReadAfterwards(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->post(self::TIME, 'For the bell');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->notifications(self::OWNER));
        $badgeBefore = $this->badge(self::OWNER);

        $this->optOut(self::OWNER);
        self::assertSame($badgeBefore - 1, $this->badge(self::OWNER), 'left out of the badge at once');

        $this->switchBackOn(self::OWNER);

        self::assertSame($badgeBefore - 1, $this->badge(self::OWNER), 'back read, no old blip');
        self::assertNotFalse(self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT read_at FROM notification WHERE player_id = :player AND type = 'ResultComments'",
            ['player' => self::OWNER],
        ));
    }

    public function testYourCommentsAndOwnDeleteWorkWhileOptedOut(): void
    {
        $id = $this->seedComment(self::TIME, PlayerFixture::PLAYER_WITH_STRIPE, 'My earlier words');
        $this->optOut(PlayerFixture::PLAYER_WITH_STRIPE);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->browser->request('GET', '/en/my-comments');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('My earlier words', (string) $this->browser->getResponse()->getContent());

        $this->browser->request('POST', '/en/result-comment/' . $id . '/delete', ['_token' => 'csrf-token', 'from' => 'mine'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects();
        self::assertNotFalse(self::getContainer()->get(Connection::class)->fetchOne('SELECT deleted_at FROM result_comment WHERE id = :id AND deleted_at IS NOT NULL', ['id' => $id]));
    }

    public function testTheFeedPostHasNoCommentBubbleWhileOptedOut(): void
    {
        // The bubble is the post footer's, which shows while reactions are visible
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', true);
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $time = $this->feedTime();
        $this->seedComment($time, PlayerFixture::PLAYER_ADMIN, 'On the feed');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/hub/feed');
        self::assertResponseIsSuccessful();
        self::assertSame('1', trim($crawler->filter('.rc-entry-n-' . $time)->first()->text('')), 'No counted bubble before the opt-out - no test.');
        // Fresh counts when the page is shown again from a cache (result_comments_refresh_controller.js)
        $entry = $crawler->filter('a.post-comments[data-rc-time="' . $time . '"]')->first();
        self::assertSame('result-comments-refresh', $entry->attr('data-controller'));
        self::assertStringEndsWith('/result-comments/counts', (string) $entry->attr('data-result-comments-refresh-url-value'));

        $this->optOut(PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('GET', '/en/hub/feed');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.post-comments'));
        self::assertGreaterThan(0, $crawler->filter('.post-footer')->count(), 'The footer itself stays (Share, the stamp).');
    }

    public function testThePushPageHidesTheCommentsCategoryAndKeepsItsValue(): void
    {
        $this->browser->setServerParameter('HTTP_USER_AGENT', 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Hotwire Native iOS; MySpeedPuzzling iOS/1.0.0; build/1300; bridge-components: [button tab-links share haptic search overlay link-menu]');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/push-notifications');
        self::assertCount(1, $crawler->filter('#push-category-comments'), 'Not listed while shown - no test.');

        $this->storePush(PlayerFixture::PLAYER_REGULAR, '{"comments": false}');
        $this->optOut(PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('GET', '/en/push-notifications');
        self::assertCount(0, $crawler->filter('#push-category-comments'));
        $this->browser->submit($crawler->filter('[data-testid="push-settings-form"]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertFalse($this->storedPush(PlayerFixture::PLAYER_REGULAR)['comments']);
    }

    /**
     * A finish in the viewer's feed (the fixture finishes of these players, logged now)
     */
    private function feedTime(): string
    {
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_FAVORITES]);
        $time = self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT solving_time_id::text FROM feed_event WHERE kind = 'finish' AND actor_id = :actor ORDER BY occurred_at DESC LIMIT 1",
            ['actor' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        self::assertIsString($time, 'No finish in the feed - no test.');

        return $time;
    }

    private function storePush(string $playerId, string $json): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO push_settings (player_id, categories) VALUES (:id, CAST(:categories AS jsonb)) ON CONFLICT (player_id) DO UPDATE SET categories = EXCLUDED.categories',
            ['id' => $playerId, 'categories' => $json],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function storedPush(string $playerId): array
    {
        $categories = self::getContainer()->get(Connection::class)->fetchOne('SELECT categories FROM push_settings WHERE player_id = :id', ['id' => $playerId]);
        self::assertIsString($categories);
        $saved = json_decode($categories, true);
        self::assertIsArray($saved);

        /** @var array<string, mixed> $saved */
        return $saved;
    }

    private function switchBackOn(string $playerId): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditFeaturesOptions(
            playerId: $playerId,
            streakOptedOut: false,
            rankingOptedOut: false,
            timePredictionsOptedOut: false,
            commentsOptedOut: false,
        ));
    }

    private function optOut(string $playerId): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET comments_opted_out = true WHERE id = :id', ['id' => $playerId]);
    }

    private function post(string $timeId, string $text): void
    {
        $this->browser->request('POST', '/en/result/' . $timeId . '/comments', ['_token' => 'csrf-token', 'text' => $text], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
    }

    private function seedComment(string $timeId, string $playerId, string $text): string
    {
        $id = Uuid::uuid7()->toString();
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, ' . TestClock::SQL_NOW . " - INTERVAL '1 hour')",
            ['id' => $id, 'time' => $timeId, 'player' => $playerId, 'content' => $text],
        );

        return $id;
    }

    private function comments(string $timeId): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM result_comment WHERE solving_time_id = :time', ['time' => $timeId]);

        return is_numeric($count) ? (int) $count : 0;
    }

    private function notifications(string $playerId): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM notification WHERE player_id = :player AND type IN ('ResultComments', 'ResultCommentReplies')", ['player' => $playerId]);

        return is_numeric($count) ? (int) $count : 0;
    }

    private function badge(string $playerId): int
    {
        return self::getContainer()->get(GetNotifications::class)->countUnreadForPlayer($playerId);
    }
}
