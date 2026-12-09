<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultComments;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\PruneDeletedResultComments;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Comments on results end to end (docs/features/home-feed/phase-4-comments.md "Comments: the rules", "Notifications"):
 * who may comment, replies one level deep, edit window, deletes, the bell rows, and the privacy rules - a blocked
 * author's comment is shown to its author only and notifies nobody, a private author is a Hidden Puzzler.
 */
final class ResultCommentsTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    // PLAYER_WITH_FAVORITES's solo time on PUZZLE_1000_01 - public owner, not an admin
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

    public function testACommentIsPostedShownAndTheOwnerGetsOneRow(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->comment(self::TIME, 'Beautiful colours!');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Beautiful colours!', (string) $this->browser->getResponse()->getContent());

        $this->comment(self::TIME, 'And a second one');
        self::assertResponseIsSuccessful();

        self::assertSame(2, $this->comments(self::TIME));
        self::assertSame(1, $this->notifications(self::OWNER, 'ResultComments'), 'one row per receiver and result, reopened');
        self::assertSame(1, self::getContainer()->get(GetNotifications::class)->countUnreadForPlayer(self::OWNER) >= 1 ? 1 : 0);

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('#comments-' . self::TIME . ' .rc-text'));
    }

    public function testTheOwnerAnswersOnTheirOwnResultWithoutTellingThemself(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);

        $this->comment(self::TIME, 'Thank you all');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->comments(self::TIME));
        self::assertSame(0, $this->notifications(self::OWNER, 'ResultComments'));
    }

    public function testEmptyAndTooLongAreRefusedWithTheTextKept(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->comment(self::TIME, "  \n\n  ");
        self::assertResponseStatusCodeSame(422);

        $long = str_repeat('a', 1001);
        $this->comment(self::TIME, $long);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($long, (string) $this->browser->getResponse()->getContent());
        self::assertSame(0, $this->comments(self::TIME));
    }

    public function testRepliesStayOneLevelDeepAndTellTheSubThread(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment(self::TIME, 'Top level');
        $top = $this->lastCommentId(PlayerFixture::PLAYER_REGULAR);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->comment(self::TIME, 'A reply', $top);
        self::assertResponseIsSuccessful();
        $reply = $this->lastCommentId(PlayerFixture::PLAYER_ADMIN);
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_REGULAR, 'ResultCommentReplies'));

        // A reply to a reply goes under the same top-level comment and tells both earlier participants
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->comment(self::TIME, 'Another reply', $reply);
        self::assertResponseIsSuccessful();

        self::assertSame($top, self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT parent_id::text FROM result_comment WHERE player_id = :player ORDER BY created_at DESC LIMIT 1',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE],
        ));
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_ADMIN, 'ResultCommentReplies'));
        self::assertSame(1, $this->notifications(PlayerFixture::PLAYER_REGULAR, 'ResultCommentReplies'));
        // The owner hears about every comment through their own row, never a reply row
        self::assertSame(1, $this->notifications(self::OWNER, 'ResultComments'));
        self::assertSame(0, $this->notifications(self::OWNER, 'ResultCommentReplies'));
    }

    public function testTheAuthorEditsWithinFifteenMinutesOnly(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment(self::TIME, 'Typo here');
        $id = $this->lastCommentId(PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('POST', '/en/result-comment/' . $id . '/edit', ['_token' => 'csrf-token', 'text' => 'Fixed'], server: self::streamHeaders());
        self::assertResponseIsSuccessful();
        self::assertSame('Fixed', $this->content($id));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('POST', '/en/result-comment/' . $id . '/edit', ['_token' => 'csrf-token', 'text' => 'Not mine'], server: self::streamHeaders());
        self::assertResponseStatusCodeSame(404);

        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE result_comment SET created_at = ' . TestClock::SQL_NOW . " - INTERVAL '20 minutes' WHERE id = :id",
            ['id' => $id],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('POST', '/en/result-comment/' . $id . '/edit', ['_token' => 'csrf-token', 'text' => 'Too late'], server: self::streamHeaders());
        self::assertResponseStatusCodeSame(404);
        self::assertSame('Fixed', $this->content($id));
    }

    public function testDeletesBelongToTheAuthorAndTheOwnersAndAreSoft(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment(self::TIME, 'Delete me later');
        $id = $this->lastCommentId(PlayerFixture::PLAYER_REGULAR);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('POST', '/en/result-comment/' . $id . '/delete', ['_token' => 'csrf-token'], server: self::streamHeaders());
        self::assertResponseStatusCodeSame(404, 'a stranger');

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('POST', '/en/result-comment/' . $id . '/delete', ['_token' => 'csrf-token'], server: self::streamHeaders());
        self::assertResponseIsSuccessful();

        $row = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT deleted_by, content FROM result_comment WHERE id = :id', ['id' => $id]);
        self::assertIsArray($row);
        self::assertSame('owner', $row['deleted_by']);
        self::assertSame('Delete me later', $row['content'], 'kept 30 days for moderation');

        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertStringNotContainsString('Delete me later', (string) $this->browser->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('#comment-' . $id));
    }

    public function testThePruneErasesDeletedTextAfterThirtyDays(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $top = $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'Old deleted with a reply', deletedDaysAgo: 31);
        $this->seedComment(self::TIME, PlayerFixture::PLAYER_ADMIN, 'A live reply', parentId: $top);
        $alone = $this->seedComment(self::TIME, PlayerFixture::PLAYER_WITH_STRIPE, 'Old deleted alone', deletedDaysAgo: 31);
        $recent = $this->seedComment(self::TIME, PlayerFixture::PLAYER_WITH_STRIPE, 'Recently deleted', deletedDaysAgo: 2);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new PruneDeletedResultComments());

        self::assertSame('', $database->fetchOne('SELECT content FROM result_comment WHERE id = :id', ['id' => $top]), 'a tombstone for its reply');
        self::assertFalse($database->fetchOne('SELECT 1 FROM result_comment WHERE id = :id', ['id' => $alone]));
        self::assertSame('Recently deleted', $database->fetchOne('SELECT content FROM result_comment WHERE id = :id', ['id' => $recent]));
    }

    public function testAResultNeedingVerificationTakesNoComments(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => self::TIME]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->comment(self::TIME, 'Wow');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->comments(self::TIME));
    }

    public function testAMutedPlayerIsTold(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET messaging_muted = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->comment(self::TIME, 'Hello');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->comments(self::TIME));
    }

    /**
     * The shadow rule (D-shadow): the owner blocked the author - the author gets the same answer and sees their comment,
     * the owner and everybody else never do, and nobody is told
     */
    public function testABlockedAuthorsCommentIsShownToItsAuthorOnly(): void
    {
        $this->block(self::OWNER, PlayerFixture::PLAYER_REGULAR);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->comment(self::TIME, 'Shadowed words');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Shadowed words', (string) $this->browser->getResponse()->getContent());
        self::assertSame(0, $this->notifications(self::OWNER, 'ResultComments'));

        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertStringNotContainsString('Shadowed words', (string) $this->browser->getResponse()->getContent());

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertStringNotContainsString('Shadowed words', (string) $this->browser->getResponse()->getContent());
        $this->browser->request('GET', '/en/result-comments/counts?ids=' . self::TIME);
        self::assertStringContainsString('"' . self::TIME . '":0', (string) $this->browser->getResponse()->getContent());
    }

    public function testAPrivateAuthorIsAHiddenPuzzlerWithNoIdOrCode(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        $this->comment(self::TIME, 'From a private player');
        self::assertResponseIsSuccessful();

        // Not on her allow list: a Hidden Puzzler
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', '/en/result/' . self::TIME);
        $html = (string) $this->browser->getResponse()->getContent();

        self::assertStringContainsString('From a private player', $html);
        self::assertStringContainsString('Hidden Puzzler', $html);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $html);
        self::assertStringNotContainsString('Jane Smith', $html);
        self::assertStringNotContainsStringIgnoringCase('player2', $html);

        // On her allow list (the result's owner): named
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertStringContainsString('Jane Smith', (string) $this->browser->getResponse()->getContent());

        // PLAYER_REGULAR blocks her (UserBlockFixture): never shown at all
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/result/' . self::TIME);
        self::assertStringNotContainsString('From a private player', (string) $this->browser->getResponse()->getContent());
    }

    public function testAGuestSeesTheCountButNoText(): void
    {
        $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'Only for signed-in eyes');

        $crawler = $this->browser->request('GET', '/en/result/' . self::TIME);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#comments-' . self::TIME));
        self::assertStringNotContainsString('Only for signed-in eyes', (string) $this->browser->getResponse()->getContent());
    }

    public function testYourCommentsListsOnlyOwnWords(): void
    {
        $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'Mine to keep');
        $this->seedComment(self::TIME, PlayerFixture::PLAYER_ADMIN, 'Somebody else');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', '/en/my-comments');

        self::assertResponseIsSuccessful();
        $html = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Mine to keep', $html);
        self::assertStringNotContainsString('Somebody else', $html);
    }

    private function comment(string $timeId, string $text, null|string $parentId = null): void
    {
        $this->browser->request('POST', '/en/result/' . $timeId . '/comments', [
            '_token' => 'csrf-token',
            'text' => $text,
            'parent' => $parentId ?? '',
        ], server: self::streamHeaders());
    }

    /**
     * @return array<string, string>
     */
    private static function streamHeaders(): array
    {
        return ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost'];
    }

    private function seedComment(string $timeId, string $playerId, string $text, null|int $deletedDaysAgo = null, null|string $parentId = null): string
    {
        $id = Uuid::uuid7()->toString();
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, parent_id, content, created_at, deleted_at, deleted_by) VALUES (:id, :time, :player, :parent, :content, '
            . TestClock::SQL_NOW . " - INTERVAL '40 days', CASE WHEN CAST(:deleted AS INT) IS NULL THEN NULL ELSE " . TestClock::SQL_NOW . " - make_interval(days => CAST(:deleted AS INT)) END, CASE WHEN CAST(:deleted AS INT) IS NULL THEN NULL ELSE 'author' END)",
            ['id' => $id, 'time' => $timeId, 'player' => $playerId, 'parent' => $parentId, 'content' => $text, 'deleted' => $deletedDaysAgo],
        );

        return $id;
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

    private function content(string $commentId): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT content FROM result_comment WHERE id = :id', ['id' => $commentId]);
    }

    private function comments(string $timeId): int
    {
        return self::int(self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM result_comment WHERE solving_time_id = :time', ['time' => $timeId]));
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
}
