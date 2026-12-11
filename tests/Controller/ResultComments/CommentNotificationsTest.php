<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultComments;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\EditMessagingSettings;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\EmailNotificationFrequency;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Who is told about a comment (CommentNotifications, docs/features/home-feed/phase-4-comments.md "Notifications") and
 * what the bell row and the push say: the two switches, an opted-out reply receiver, blocks either way, a receiver who
 * may no longer open the result, and the quote always under its own author's name (never a private author's words
 * under somebody else's name).
 */
final class CommentNotificationsTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    // PLAYER_WITH_FAVORITES's solo result - public owner, on PLAYER_PRIVATE's allow list
    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;
    // PLAYER_ADMIN's solo result - an owner NOT on PLAYER_PRIVATE's allow list: she is a Hidden Puzzler there
    private const string ADMINS_TIME = PuzzleSolvingTimeFixture::TIME_17;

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

    public function testTheBellRowOpensTheResultPageAtTheThread(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->comment(self::TIME, 'Lovely picture');
        self::assertResponseIsSuccessful();

        // Jan 2026-12-10: the row could not be opened - the whole text is now a link to the page (not the modal)
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $crawler = $this->browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $link = $crawler->filter('[data-notification-kind="comments"] a.stretched-link');
        self::assertCount(1, $link);
        self::assertSame('/en/result/' . self::TIME . '?focus=comments', $link->attr('href'));
        self::assertSame('_top', $link->attr('data-turbo-frame'));
    }

    public function testTheOwnersSwitchOffWritesNoCommentRow(): void
    {
        $this->switches(self::OWNER, comments: false, replies: true);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->comment(self::TIME, 'Nice one');
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->rows(self::OWNER, 'ResultComments'));
    }

    public function testTheRepliesSwitchOffWritesNoReplyRow(): void
    {
        $top = $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'Top level');
        $this->switches(PlayerFixture::PLAYER_REGULAR, comments: true, replies: false);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->comment(self::TIME, 'A reply', $top);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->rows(PlayerFixture::PLAYER_REGULAR, 'ResultCommentReplies'));
        self::assertSame(1, $this->rows(self::OWNER, 'ResultComments'), 'the owner is still told');
    }

    public function testAReceiverWhoHidCommentsGetsNoReplyRow(): void
    {
        $top = $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'Top level');
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET comments_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->comment(self::TIME, 'A reply', $top);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->rows(PlayerFixture::PLAYER_REGULAR, 'ResultCommentReplies'));
    }

    public function testABlockEitherWayBetweenReplierAndReceiverWritesNoReplyRow(): void
    {
        $top = $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'Top level');

        // The receiver blocks the replier
        $this->block(PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->comment(self::TIME, 'A reply from somebody blocked', $top);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->rows(PlayerFixture::PLAYER_REGULAR, 'ResultCommentReplies'));

        // The replier blocks a receiver (PLAYER_WITH_STRIPE replied before - part of the sub-thread)
        $this->block(PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->comment(self::TIME, 'A reply from a blocker', $top);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->rows(PlayerFixture::PLAYER_WITH_STRIPE, 'ResultCommentReplies'));
        self::assertSame(1, $this->rows(PlayerFixture::PLAYER_REGULAR, 'ResultCommentReplies'), 'the others are told');
    }

    /**
     * A shadowed reply (its author blocked by the result's owner) tells nobody - not the owner, not the sub-thread
     */
    public function testAShadowedReplyTellsNobody(): void
    {
        $top = $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'Top level');
        $this->block(self::OWNER, PlayerFixture::PLAYER_WITH_STRIPE);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->comment(self::TIME, 'Shadowed reply', $top);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->rows(self::OWNER, 'ResultComments'));
        self::assertSame(0, $this->rows(PlayerFixture::PLAYER_REGULAR, 'ResultCommentReplies'));
    }

    /**
     * The tracker went private after P commented (P is not on the allow list): a reply under P's comment writes no row
     * for P (no bell, no push quoting the reply), and a reply row P already had leaves list and badge
     */
    public function testAReceiverWhoMayNoLongerOpenTheResultIsNotTold(): void
    {
        $top = $this->seedComment(self::TIME, PlayerFixture::PLAYER_REGULAR, 'Top level while public');

        // A reply while the result is public: P gets the row
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->comment(self::TIME, 'An early reply', $top);
        self::assertSame(1, $this->rows(PlayerFixture::PLAYER_REGULAR, 'ResultCommentReplies'));
        self::assertSame(1, $this->badge(PlayerFixture::PLAYER_REGULAR));

        // The owner goes private: the existing row leaves the list and the badge at once
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);
        self::assertSame(0, $this->badge(PlayerFixture::PLAYER_REGULAR));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $html = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('data-notification-kind="comments"', $html);
        self::assertStringNotContainsString('An early reply', $html);

        // The owner answers: P is told nothing new (the row is not reopened)
        $database->executeStatement('UPDATE notification SET read_at = ' . TestClock::SQL_NOW . ' WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->comment(self::TIME, 'The owner answers privately', $top);
        self::assertResponseIsSuccessful();
        self::assertSame(0, self::int($database->fetchOne(
            "SELECT COUNT(*) FROM notification WHERE player_id = :id AND type = 'ResultCommentReplies' AND read_at IS NULL",
            ['id' => PlayerFixture::PLAYER_REGULAR],
        )));
    }

    /**
     * The newest comment is by a private player masked for the owner, the one before by a public player: the bell row
     * and the push never put the private player's words under the public player's name
     */
    public function testAPrivateCommentersWordsNeverSitUnderAPublicName(): void
    {
        $this->seedComment(self::ADMINS_TIME, PlayerFixture::PLAYER_WITH_STRIPE, 'Public words', minutesAgo: 10);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        $this->comment(self::ADMINS_TIME, 'Private words');
        self::assertResponseIsSuccessful();

        $notifications = self::getContainer()->get(GetNotifications::class);
        $row = null;

        foreach ($notifications->forPlayer(PlayerFixture::PLAYER_ADMIN, 50) as $notification) {
            if ($notification->resultTimeId !== null && strtolower($notification->resultTimeId) === self::ADMINS_TIME && $notification->commentText !== null) {
                $row = $notification;
            }
        }

        self::assertNotNull($row, 'the owner has a comments row');
        self::assertSame('Private words', $row->commentText);
        self::assertNull($row->commentNamedPlayerId, 'the quoted comment\'s author is masked - nobody is named with it');
        self::assertNull($row->commentNamedPlayerName);

        $push = self::getContainer()->get(PushComposer::class)->forNotification($row, Uuid::uuid7()->toString(), 'en');
        self::assertNotNull($push);
        self::assertStringContainsString('Private words', $push->body);
        $publicName = self::getContainer()->get(Connection::class)->fetchOne('SELECT name FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        self::assertIsString($publicName);
        self::assertStringNotContainsString($publicName, $push->body);
        self::assertStringNotContainsString('Public words', $push->body);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/notifications');
        $html = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Private words', $html);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE, $html, 'no public name next to the private words');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $html);

        // The other way round: the newest by the public player - named, with their own words
        $this->seedComment(self::ADMINS_TIME, PlayerFixture::PLAYER_WITH_STRIPE, 'Newest public words', minutesAgo: -1);
        $named = null;

        foreach ($notifications->forPlayer(PlayerFixture::PLAYER_ADMIN, 50) as $notification) {
            if ($notification->resultTimeId !== null && strtolower($notification->resultTimeId) === self::ADMINS_TIME && $notification->commentText !== null) {
                $named = $notification;
            }
        }

        self::assertNotNull($named);
        self::assertSame('Newest public words', $named->commentText);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $named->commentNamedPlayerId);
    }

    public function testNullKeepsTheStoredSwitches(): void
    {
        $this->switches(self::OWNER, comments: false, replies: false);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditMessagingSettings(
            playerId: self::OWNER,
            allowDirectMessages: true,
            emailNotificationsEnabled: true,
            emailNotificationFrequency: EmailNotificationFrequency::TwentyFourHours,
            newsletterEnabled: false,
            resultEmailsEnabled: true,
        ));

        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT notify_comments, notify_comment_replies FROM feed_settings WHERE player_id = :id',
            ['id' => self::OWNER],
        );
        self::assertSame(['notify_comments' => false, 'notify_comment_replies' => false], $row);
    }

    private function switches(string $playerId, bool $comments, bool $replies): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditMessagingSettings(
            playerId: $playerId,
            allowDirectMessages: true,
            emailNotificationsEnabled: true,
            emailNotificationFrequency: EmailNotificationFrequency::TwentyFourHours,
            newsletterEnabled: false,
            resultEmailsEnabled: true,
            notifyComments: $comments,
            notifyCommentReplies: $replies,
        ));
    }

    private function comment(string $timeId, string $text, null|string $parentId = null): void
    {
        $this->browser->request('POST', '/en/result/' . $timeId . '/comments', [
            '_token' => 'csrf-token',
            'text' => $text,
            'parent' => $parentId ?? '',
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
    }

    private function seedComment(string $timeId, string $playerId, string $text, int $minutesAgo = 60): string
    {
        $id = Uuid::uuid7()->toString();
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, '
            . TestClock::SQL_NOW . ' - make_interval(mins => CAST(:minutes AS INT)))',
            ['id' => $id, 'time' => $timeId, 'player' => $playerId, 'content' => $text, 'minutes' => $minutesAgo],
        );

        return $id;
    }

    private function rows(string $playerId, string $type): int
    {
        return self::int(self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM notification WHERE player_id = :player AND type = :type',
            ['player' => $playerId, 'type' => $type],
        ));
    }

    private function badge(string $playerId): int
    {
        return self::getContainer()->get(GetNotifications::class)->countUnreadForPlayer($playerId);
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
