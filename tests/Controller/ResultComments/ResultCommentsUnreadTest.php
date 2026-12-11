<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultComments;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The unread mark on the comments entry (docs/features/home-feed/phase-4-comments.md "Unread mark", Jan 2026-12-10:
 * "💬 5 (2 new) when I commented something until I open it and read"): for a participant of the thread only (an owner,
 * a commenter), cleared by the thread's seen beacon (which reads the bell rows too) and by writing, raised again by a
 * later comment of somebody else; never for anybody else, never counting a comment the viewer isn't shown.
 *
 * The test clock is frozen: every comment posted through the app and every mark land on the same instant, so a "later"
 * comment is seeded a minute after it.
 */
final class ResultCommentsUnreadTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    // PLAYER_WITH_FAVORITES's solo time on PUZZLE_1000_01 - public owner, not an admin
    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string DETAIL = '/en/result/' . self::TIME;
    private const string SEEN = '/en/result/' . self::TIME . '/comments/seen';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', true);
        // The result detail's footer (where the opened attempt's entry lives) comes with applause
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', true);
        $this->browser = self::createClient();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheOwnerSeesNewCommentsUntilTheThreadWasInView(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment('Beautiful colours!');
        $this->comment('And a second one');

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $crawler = $this->browser->request('GET', self::DETAIL);
        self::assertResponseIsSuccessful();
        $entry = $this->entry($crawler);
        self::assertSame('2', trim($entry->filter('.rc-entry-n-' . self::TIME)->text()));
        self::assertSame('2 new', trim($entry->filter('.rc-entry-unread-' . self::TIME)->text()));
        self::assertSame('Comments, 2, 2 new', $entry->attr('aria-label'));
        self::assertSame('Comments, 2', $entry->attr('data-rc-label'));
        self::assertSame(self::SEEN, $crawler->filter('#comments-' . self::TIME)->attr('data-result-comments-seen-url-value'), 'the thread carries its beacon');
        self::assertSame(1, $this->unreadBellRows(self::OWNER));

        // The counts refresh hands the same words over
        $this->browser->request('GET', '/en/result-comments/counts?ids=' . self::TIME);
        /** @var array{counts: array<string, int>, unread: array<string, string>, labels: array<string, string>} $answer */
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $answer['counts'][self::TIME] ?? null);
        self::assertSame('2 new', $answer['unread'][self::TIME] ?? null);
        self::assertSame('Comments, 2, 2 new', $answer['labels'][self::TIME] ?? null);

        // The thread came into view: read - the bell row too
        $this->seen();
        self::assertResponseStatusCodeSame(204);
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame(0, $this->unreadBellRows(self::OWNER), 'the bell and the mark agree');

        $crawler = $this->browser->request('GET', self::DETAIL);
        $entry = $this->entry($crawler);
        self::assertSame('', trim($entry->filter('.rc-entry-unread-' . self::TIME)->text()));
        self::assertSame('Comments, 2', $entry->attr('aria-label'));
        self::assertNull($crawler->filter('#comments-' . self::TIME)->attr('data-result-comments-seen-url-value'), 'nothing new: no beacon');

        // Idempotent - and one row per player and result
        $this->seen();
        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->marks(self::OWNER));

        // A later comment by somebody else is new again
        $this->seedComment(PlayerFixture::PLAYER_WITH_STRIPE, 'Later words', 1);
        $crawler = $this->browser->request('GET', self::DETAIL);
        self::assertSame('1 new', trim($this->entry($crawler)->filter('.rc-entry-unread-' . self::TIME)->text()));
    }

    public function testWritingIsReadingAndAReplyIsNewToTheCommenter(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment('First!');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->marks(PlayerFixture::PLAYER_REGULAR), 'writing sets the author\'s mark');
        // The stream answer clears this result's "N new" on the page
        self::assertStringContainsString('targets=".rc-entry-unread-' . self::TIME . '"', (string) $this->browser->getResponse()->getContent());

        $crawler = $this->browser->request('GET', self::DETAIL);
        self::assertSame('', trim($this->entry($crawler)->filter('.rc-entry-unread-' . self::TIME)->text()), 'own comments are never new');

        // The owner answers later: new to the commenter (the frozen clock: their comment and mark go 10 minutes back)
        $this->database()->executeStatement(
            'UPDATE result_comment SET created_at = ' . TestClock::SQL_NOW . " - INTERVAL '10 minutes' WHERE player_id = :player",
            ['player' => PlayerFixture::PLAYER_REGULAR],
        );
        $this->database()->executeStatement(
            'UPDATE result_comment_read SET read_at = ' . TestClock::SQL_NOW . " - INTERVAL '10 minutes' WHERE player_id = :player",
            ['player' => PlayerFixture::PLAYER_REGULAR],
        );
        $this->seedComment(self::OWNER, 'Thank you', -5);
        $crawler = $this->browser->request('GET', self::DETAIL);
        self::assertSame('1 new', trim($this->entry($crawler)->filter('.rc-entry-unread-' . self::TIME)->text()));

        // Writing again reads it
        $this->comment('You are welcome');
        self::assertResponseIsSuccessful();
        $crawler = $this->browser->request('GET', self::DETAIL);
        self::assertSame('', trim($this->entry($crawler)->filter('.rc-entry-unread-' . self::TIME)->text()));
    }

    public function testNobodyElseGetsAMarkAndTheBeaconWritesNothingForThem(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment('Beautiful colours!');

        // PLAYER_WITH_STRIPE neither owns the result nor wrote on it
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', self::DETAIL);
        self::assertResponseIsSuccessful();
        self::assertSame('1', trim($this->entry($crawler)->filter('.rc-entry-n-' . self::TIME)->text()));
        self::assertSame('', trim($this->entry($crawler)->filter('.rc-entry-unread-' . self::TIME)->text()));
        self::assertNull($crawler->filter('#comments-' . self::TIME)->attr('data-result-comments-seen-url-value'));

        $this->seen();
        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->marks(PlayerFixture::PLAYER_WITH_STRIPE), 'no row for a player who is no participant');

        // An unknown result answers the same, writes nothing
        $this->browser->request('POST', '/en/result/' . Uuid::uuid7()->toString() . '/comments/seen', ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(204);

        // A guest: 404
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $this->seen();
        self::assertResponseStatusCodeSame(404);
    }

    public function testACommentTheOwnerIsNotShownIsNeverNew(): void
    {
        // The owner blocks PLAYER_WITH_STRIPE: her comment is shadowed - shown to her only, counted for nobody else
        $this->database()->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::OWNER, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        $this->seedComment(PlayerFixture::PLAYER_WITH_STRIPE, 'Shadowed words', -5);
        $this->seedComment(PlayerFixture::PLAYER_REGULAR, 'Visible words', -3);

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $crawler = $this->browser->request('GET', self::DETAIL);
        self::assertSame('1', trim($this->entry($crawler)->filter('.rc-entry-n-' . self::TIME)->text()));
        self::assertSame('1 new', trim($this->entry($crawler)->filter('.rc-entry-unread-' . self::TIME)->text()));
    }

    public function testAnInvalidTokenWritesNothing(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment('Beautiful colours!');

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('POST', self::SEEN, ['_token' => 'nope']);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->marks(self::OWNER));
        self::assertSame(1, $this->unreadBellRows(self::OWNER));
    }

    private function comment(string $text): void
    {
        $this->browser->request('POST', '/en/result/' . self::TIME . '/comments', [
            '_token' => 'csrf-token',
            'text' => $text,
            'parent' => '',
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
    }

    private function seen(): void
    {
        $this->browser->request('POST', self::SEEN, ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);
    }

    // The opened attempt's comments entry in its footer
    private function entry(Crawler $crawler): Crawler
    {
        $entry = $crawler->filter('a.post-comments[data-rc-time="' . self::TIME . '"]');
        self::assertCount(1, $entry);

        return $entry;
    }

    // A comment `$minutesAhead` minutes after the frozen now (negative = before)
    private function seedComment(string $playerId, string $text, int $minutesAhead): void
    {
        $this->database()->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, '
            . TestClock::SQL_NOW . ' + make_interval(mins => CAST(:minutes AS INT)))',
            ['id' => Uuid::uuid7()->toString(), 'time' => self::TIME, 'player' => $playerId, 'content' => $text, 'minutes' => $minutesAhead],
        );
    }

    private function marks(string $playerId): int
    {
        return self::int($this->database()->fetchOne('SELECT COUNT(*) FROM result_comment_read WHERE player_id = :player AND solving_time_id = :time', ['player' => $playerId, 'time' => self::TIME]));
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function unreadBellRows(string $playerId): int
    {
        return self::int($this->database()->fetchOne(
            "SELECT COUNT(*) FROM notification WHERE player_id = :player AND target_solving_time_id = :time AND type IN ('ResultComments', 'ResultCommentReplies') AND read_at IS NULL",
            ['player' => $playerId, 'time' => self::TIME],
        ));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
