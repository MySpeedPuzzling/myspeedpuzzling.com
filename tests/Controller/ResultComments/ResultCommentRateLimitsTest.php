<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultComments;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The comment rate limits at their limit (docs/features/home-feed/phase-4-comments.md "Rate limits"): over a limit the
 * POST answers 429, keeps the typed text in the composer and stores nothing; the result's owners get the larger
 * per-result limit. The test environment sets every comment limiter out of reach (its cache outlives the test and the
 * run, and the fixture players are the same in every run), so each test swaps the limiters for its own in-memory
 * factories on one kernel - never drains the shared ones.
 */
final class ResultCommentRateLimitsTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    // PLAYER_WITH_FAVORITES's solo time - public owner, not an admin
    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const int OUT_OF_REACH = 100000;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', true);
        $this->browser = self::createClient();
        // One kernel for the whole test: the swapped limiters must outlive each request (a reboot builds new ones)
        $this->browser->disableReboot();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheEleventhCommentInTenMinutesIsRefusedAndKeepsItsText(): void
    {
        // Production's numbers: 10 in 10 minutes
        $this->limits(perPlayer: 10);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        for ($i = 1; $i <= 10; $i++) {
            $this->comment('Comment number ' . $i);
            self::assertResponseIsSuccessful();
        }

        $this->comment('One too many');
        self::assertResponseStatusCodeSame(429);
        $answer = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('a lot of comments in a short time', $answer);
        self::assertStringContainsString('One too many', $answer, 'the composer keeps the typed text');
        // A calm notice under the field (Jan 2026-12-10): no red field, no toast covering the composer
        self::assertStringContainsString('class="rc-notice"', $answer);
        self::assertStringNotContainsString('is-invalid', $answer);
        self::assertStringNotContainsString('target="toast-container"', $answer);
        self::assertSame(10, $this->comments(PlayerFixture::PLAYER_REGULAR));
    }

    public function testTheDailyLimitRefusesAcrossResults(): void
    {
        $this->limits(perPlayerDay: 2);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->comment('First');
        self::assertResponseIsSuccessful();
        $this->comment('Second', PuzzleSolvingTimeFixture::TIME_24);
        self::assertResponseIsSuccessful();

        $this->comment('Third');
        self::assertResponseStatusCodeSame(429);
        self::assertSame(2, $this->comments(PlayerFixture::PLAYER_REGULAR));
    }

    public function testTheOwnerGetsMoreRoomOnTheirOwnResult(): void
    {
        // Production: 20 per result a day for anybody, 60 for its owners - the same ratio, smaller
        $this->limits(perResultPlayer: 2, perResultOwner: 6);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment('Hello');
        self::assertResponseIsSuccessful();
        $this->comment('Hello again');
        self::assertResponseIsSuccessful();
        $this->comment('And again');
        self::assertResponseStatusCodeSame(429);
        self::assertSame(2, $this->comments(PlayerFixture::PLAYER_REGULAR));

        // The per-result limit is per player: the owner is not charged for the commenter's comments
        TestingLogin::asPlayer($this->browser, self::OWNER);

        for ($i = 1; $i <= 6; $i++) {
            $this->comment('Thank you ' . $i);
            self::assertResponseIsSuccessful();
        }

        $this->comment('Thank you 7');
        self::assertResponseStatusCodeSame(429);
        self::assertSame(6, $this->comments(self::OWNER));
    }

    public function testEditsAreLimitedAndARefusedEditStoresNothing(): void
    {
        $this->limits(edits: 2);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment('Typo here');
        self::assertResponseIsSuccessful();
        $id = $this->lastCommentId(PlayerFixture::PLAYER_REGULAR);

        $this->edit($id, 'Fixed once');
        self::assertResponseIsSuccessful();
        $this->edit($id, 'Fixed twice');
        self::assertResponseIsSuccessful();

        $this->edit($id, 'Fixed three times');
        self::assertResponseStatusCodeSame(429);
        $answer = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('a lot of comments in a short time', $answer);
        self::assertStringContainsString('class="rc-notice"', $answer);
        self::assertStringContainsString('Fixed three times', $answer, 'the edit form keeps the typed text');
        self::assertSame('Fixed twice', self::getContainer()->get(Connection::class)->fetchOne('SELECT content FROM result_comment WHERE id = :id', ['id' => $id]));
    }

    private function limits(
        int $perPlayer = self::OUT_OF_REACH,
        int $perPlayerDay = self::OUT_OF_REACH,
        int $perResultPlayer = self::OUT_OF_REACH,
        int $perResultOwner = self::OUT_OF_REACH,
        int $edits = self::OUT_OF_REACH,
    ): void {
        $container = self::getContainer();
        $container->set('limiter.comment_per_player', self::limiter('comment_per_player', $perPlayer, '10 minutes'));
        $container->set('limiter.comment_per_player_day', self::limiter('comment_per_player_day', $perPlayerDay, '24 hours'));
        $container->set('limiter.comment_per_result_player', self::limiter('comment_per_result_player', $perResultPlayer, '24 hours'));
        $container->set('limiter.comment_per_result_owner', self::limiter('comment_per_result_owner', $perResultOwner, '24 hours'));
        $container->set('limiter.comment_edit_per_player', self::limiter('comment_edit_per_player', $edits, '10 minutes'));
    }

    private static function limiter(string $id, int $limit, string $interval): RateLimiterFactory
    {
        return new RateLimiterFactory(['id' => $id, 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => $interval], new InMemoryStorage());
    }

    private function comment(string $text, string $timeId = self::TIME): void
    {
        $this->browser->request('POST', '/en/result/' . $timeId . '/comments', [
            '_token' => 'csrf-token',
            'text' => $text,
            'parent' => '',
        ], server: self::streamHeaders());
    }

    private function edit(string $commentId, string $text): void
    {
        $this->browser->request('POST', '/en/result-comment/' . $commentId . '/edit', ['_token' => 'csrf-token', 'text' => $text], server: self::streamHeaders());
    }

    /**
     * @return array<string, string>
     */
    private static function streamHeaders(): array
    {
        return ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost'];
    }

    private function comments(string $playerId): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM result_comment WHERE player_id = :player', ['player' => $playerId]);

        return is_numeric($count) ? (int) $count : 0;
    }

    private function lastCommentId(string $playerId): string
    {
        $id = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT id::text FROM result_comment WHERE player_id = :player ORDER BY created_at DESC, id DESC LIMIT 1',
            ['player' => $playerId],
        );
        self::assertIsString($id);

        return $id;
    }
}
