<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\RejectPuzzleChangeRequest;
use SpeedPuzzling\Web\Tests\DataFixtures\LentPuzzleTransferFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OwnIconFinder;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * The rows of the bell and the page (docs/features/notifications.md "The rows"): a finish names its puzzle, opens its
 * result and can be applauded and commented on in place - with the rules of every other place
 */
final class NotificationRowsTest extends WebTestCase
{
    private const string READER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string TIME = PuzzleSolvingTimeFixture::TIME_01;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->db()->executeStatement('DELETE FROM notification WHERE player_id = :reader', ['reader' => self::READER]);
    }

    public function testAFinishNamesThePuzzleOpensTheResultAndIsApplaudedInPlace(): void
    {
        $row = $this->finishRow(self::TIME);

        self::assertStringStartsWith('New:', trim($row->text()));
        self::assertSame('/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, $row->filter('.ntf-names a')->attr('href'));
        // On the page the name and the picture open the player card; in the bell's dropdown a tap goes to the profile
        self::assertSame(array_fill(0, 2, '/en/puzzler-card/' . PlayerFixture::PLAYER_REGULAR), $row->filter('a[data-player-card]')->extract(['data-player-card']));
        $opens = $row->filter('a[data-row-link-target="link"]');
        self::assertSame($this->puzzleNameOf(self::TIME), trim($opens->text()));
        self::assertSame('/en/result/' . self::TIME, $opens->attr('href'));
        self::assertSame('modal-frame', $opens->attr('data-turbo-frame'));
        self::assertSame('row-link', $row->attr('data-controller'));
        // The flag is on the avatar (or is the avatar), never in the text
        self::assertCount(1, $row->filter('.ntf-who .fi-cz'));
        self::assertCount(0, $row->filter('.ntf-main .fi'));
        // Applause and comments: the one control of every list
        self::assertCount(1, $row->filter('#sc-notifications-' . self::TIME . ' .rx-clap'));
        self::assertCount(1, $row->filter('#sc-notifications-' . self::TIME . ' a[href="/en/result/' . self::TIME . '?focus=comments"]'));
    }

    public function testAHiddenPuzzlersFinishOpensAndOffersNothing(): void
    {
        $this->db()->executeStatement('DELETE FROM private_profile_viewer');
        $row = $this->finishRow(PuzzleSolvingTimeFixture::TIME_44);

        self::assertStringContainsString('Hidden Puzzler', $row->text());
        self::assertCount(0, $row->filter('a'));
        self::assertCount(0, $row->filter('.social-compact'));
        self::assertNull($row->attr('data-controller'));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $row->outerHtml());
    }

    public function testASecretPuzzleIsNeitherNamedNorPicturedNorOpened(): void
    {
        $name = $this->puzzleNameOf(self::TIME);
        $this->db()->executeStatement(
            "UPDATE puzzle SET image = 'told-too-early.jpg', hide_until = " . TestClock::SQL_NOW . " + INTERVAL '3 days' WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :time)",
            ['time' => self::TIME],
        );
        $row = $this->finishRow(self::TIME);

        self::assertStringContainsString('A puzzle kept secret for now', $row->text());
        self::assertStringNotContainsString($name, $row->outerHtml());
        self::assertStringNotContainsString('told-too-early', $row->outerHtml());
        self::assertCount(0, $row->filter('a[data-row-link-target], .social-compact'));
    }

    /** Saved by a partner: news about the reader, never behind the line */
    public function testATimeAddedWithTheReaderIsAmongTheNewsAboutThem(): void
    {
        $this->db()->executeStatement('DELETE FROM private_profile_viewer');
        $this->notify(NotificationType::TimeAddedWithYou->value, self::TIME);
        TestingLogin::asPlayer($this->browser, self::READER);
        $list = $this->open();
        $row = $list->filter('.ntf-row[data-type="TimeAddedWithYou"]');

        self::assertCount(1, $row);
        self::assertCount(0, $list->filter('.ntf-times-line'));
        self::assertStringContainsString('John Doe added your shared result for ' . $this->puzzleNameOf(self::TIME), $row->text());
        self::assertSame('/en/result/' . self::TIME, $row->filter('a[data-row-link-target="link"]')->attr('href'));

        // Neither who hides themselves nor what is secret is told here either
        $this->db()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $this->db()->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '1 day' WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :time)", ['time' => self::TIME]);
        $row = $this->open()->filter('.ntf-row[data-type="TimeAddedWithYou"]');
        self::assertStringContainsString('Hidden Puzzler added your shared result for A puzzle kept secret for now', $row->text());
        self::assertStringNotContainsString('John Doe', $row->outerHtml());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR, $row->outerHtml());
        self::assertStringNotContainsString($this->puzzleNameOf(self::TIME), $row->outerHtml());
    }

    public function testAPuzzlePassedToSomebodyWithoutAnAccountKeepsTheNameTyped(): void
    {
        $this->db()->executeStatement(
            "UPDATE lent_puzzle_transfer SET to_player_id = NULL, to_player_name = 'Aunt <Vera>' WHERE id = :id",
            ['id' => LentPuzzleTransferFixture::TRANSFER_01],
        );
        $row = $this->transferRow('PuzzlePassedFromYou');

        self::assertStringContainsString('Puzzle was passed to Aunt <Vera>', $row->text());
        self::assertCount(0, $row->filter('.ntf-who a'));
    }

    /** Somebody without an account has no picture: the icon says that a puzzle goes out or comes in, the plain arrows the rest */
    public function testALoanWithSomebodyWithoutAnAccountShowsWhichWayThePuzzleGoes(): void
    {
        $this->db()->executeStatement(
            "UPDATE lent_puzzle_transfer SET from_player_id = NULL, from_player_name = 'Aunt Vera', to_player_id = NULL, to_player_name = 'Aunt Vera', owner_player_id = NULL WHERE id = :id",
            ['id' => LentPuzzleTransferFixture::TRANSFER_01],
        );
        $this->db()->executeStatement('UPDATE lent_puzzle SET owner_player_id = NULL, owner_name = :name', ['name' => 'Aunt Vera']);
        $icons = [
            'PuzzleBorrowedFromYou' => 'lent',
            'PuzzleLentToYou' => 'borrowed',
            'PuzzlePassedToYou' => 'borrowed',
            'PuzzleReturnedToYou' => null,
            'PuzzleTakenBack' => null,
            'PuzzlePassedFromYou' => null,
            'YourPuzzleWasPassed' => null,
        ];
        foreach (array_keys($icons) as $minute => $type) {
            $this->addTransferNotification($type, $minute);
        }
        TestingLogin::asPlayer($this->browser, self::READER);
        $rows = $this->open()->filter('.ntf-row');
        self::assertCount(count($icons), $rows);

        foreach (array_values($icons) as $i => $icon) {
            $who = $rows->eq($i)->filter('.ntf-who');
            self::assertCount(1, $icon === null ? $who->filter('.bi-arrow-left-right') : OwnIconFinder::find($who, $icon), array_keys($icons)[$i]);
        }
    }

    public function testAPrivatePuzzlerOnTheOtherSideOfALoanIsOnlyNamed(): void
    {
        $other = PlayerFixture::PLAYER_PRIVATE;
        $this->db()->executeStatement('DELETE FROM private_profile_viewer');
        $this->db()->executeStatement("UPDATE player SET name = 'Iris Quiet', avatar = 'iris.jpg', country = 'pl' WHERE id = :id", ['id' => $other]);
        $this->db()->executeStatement(
            'UPDATE lent_puzzle_transfer SET to_player_id = :other WHERE id = :id',
            ['other' => $other, 'id' => LentPuzzleTransferFixture::TRANSFER_01],
        );
        $row = $this->transferRow('PuzzlePassedFromYou');

        self::assertStringContainsString('Puzzle was passed to Iris Quiet', $row->text());
        foreach ([$other, 'iris.jpg', 'fi-pl'] as $closed) {
            self::assertStringNotContainsString($closed, $row->outerHtml());
        }
    }

    public function testApplauseAndCommentsSwitchedOffAreNotInTheRows(): void
    {
        $this->db()->executeStatement('UPDATE player SET reactions_opted_out = true, comments_opted_out = true WHERE id = :id', ['id' => self::READER]);

        self::assertCount(0, $this->finishRow(self::TIME)->filter('.social-compact'));
    }

    public function testATypeThisReleaseDoesNotKnowIsLeftOut(): void
    {
        $this->notify('SomethingFromTheNextRelease', self::TIME);
        $this->notify(NotificationType::TimeAddedWithYou->value, self::TIME);
        TestingLogin::asPlayer($this->browser, self::READER);

        self::assertCount(1, $this->open()->filter('.ntf-row'));
    }

    public function testMoreRowsCostNoMoreQueries(): void
    {
        $times = array_values(array_filter(
            $this->db()->fetchFirstColumn('SELECT id FROM puzzle_solving_time WHERE team IS NULL AND player_id <> :reader ORDER BY id LIMIT 8', ['reader' => self::READER]),
            is_string(...),
        ));
        self::assertCount(8, $times);
        $this->notify('SubscribedPlayerAddedTime', $times[0]);
        TestingLogin::asPlayer($this->browser, self::READER);
        // The first request of a process fills the caches
        $this->openTimes();
        $this->openTimes();
        $one = $this->queriesOf();

        foreach (array_slice($times, 1) as $time) {
            $this->notify('SubscribedPlayerAddedTime', $time);
        }

        // This one marks them read, the next only lists
        $this->openTimes();
        self::assertGreaterThanOrEqual(8, $this->openTimes()->filter('.ntf-row, .ntf-fold-row')->count());
        self::assertSame($one, $this->queriesOf());
    }

    /**
     * Another suggestion went in: nobody was wrong, so the row is calm and says it in the reader's words - not "rejected", and
     * not the moderator's ready English reason a second time
     */
    public function testASuggestionThatLostToAnotherOneIsNotCalledRejected(): void
    {
        $row = $this->rejectionRow(RejectPuzzleChangeRequest::ANOTHER_WENT_IN);

        self::assertStringContainsString('Another suggestion was used this time. Thank you!', $row->text());
        self::assertStringNotContainsString('rejected', $row->text());
        self::assertStringNotContainsString(RejectPuzzleChangeRequest::ANOTHER_WENT_IN, $row->text());
        self::assertCount(0, $row->filter('.ntf-icon-bad'));
    }

    public function testAnyOtherRejectionStaysOneWithItsReason(): void
    {
        $row = $this->rejectionRow(RejectPuzzleChangeRequest::ANOTHER_WENT_IN . ' The box says 1000.');

        self::assertStringContainsString('Your suggested changes were rejected', $row->text());
        self::assertStringContainsString('went in. The box says 1000.', $row->text());
        self::assertCount(1, $row->filter('.ntf-icon-bad'));
    }

    private function rejectionRow(string $reason): Crawler
    {
        $this->db()->executeStatement('UPDATE puzzle_change_request SET rejection_reason = :reason WHERE id = :id', ['reason' => $reason, 'id' => PuzzleReportFixture::CHANGE_REQUEST_REJECTED]);
        $this->db()->executeStatement(
            "INSERT INTO notification (id, player_id, type, notified_at, target_change_request_id) VALUES (:id, :player, 'PuzzleChangeRequestRejected', " . TestClock::SQL_NOW . ', :request)',
            ['id' => Uuid::uuid7()->toString(), 'player' => self::READER, 'request' => PuzzleReportFixture::CHANGE_REQUEST_REJECTED],
        );
        TestingLogin::asPlayer($this->browser, self::READER);
        $rows = $this->open()->filter('.ntf-row');
        self::assertCount(1, $rows);

        return $rows;
    }

    /** A followed puzzler's time, in the list behind the bell's line */
    private function finishRow(string $timeId): Crawler
    {
        $this->notify('SubscribedPlayerAddedTime', $timeId);
        TestingLogin::asPlayer($this->browser, self::READER);
        $rows = $this->openTimes()->filter('.ntf-row');
        self::assertCount(1, $rows);
        self::assertSame('finish', $rows->attr('data-notification-kind'));

        return $rows;
    }

    private function transferRow(string $type): Crawler
    {
        $this->addTransferNotification($type);
        TestingLogin::asPlayer($this->browser, self::READER);
        $rows = $this->open()->filter('.ntf-row');
        self::assertCount(1, $rows);

        return $rows;
    }

    private function addTransferNotification(string $type, int $minutesAgo = 0): void
    {
        $this->db()->executeStatement(
            'INSERT INTO notification (id, player_id, type, notified_at, target_transfer_id) VALUES (:id, :player, :type, ' . TestClock::SQL_NOW . " - make_interval(mins => :minutes), :transfer)",
            ['id' => Uuid::uuid7()->toString(), 'player' => self::READER, 'type' => $type, 'minutes' => $minutesAgo, 'transfer' => LentPuzzleTransferFixture::TRANSFER_01],
        );
    }

    private function openTimes(): Crawler
    {
        $this->browser->enableProfiler();
        $crawler = $this->browser->request('GET', '/en/notifications/times');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function open(): Crawler
    {
        $this->browser->enableProfiler();
        $crawler = $this->browser->request('GET', '/en/notifications-dropdown', server: ['HTTP_TURBO_FRAME' => 'notifications-dropdown']);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function queriesOf(): int
    {
        $profile = $this->browser->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    private function notify(string $type, string $timeId): void
    {
        $this->db()->executeStatement(
            'INSERT INTO notification (id, player_id, type, notified_at, target_solving_time_id) VALUES (:id, :player, :type, ' . TestClock::SQL_NOW . ', :time)',
            ['id' => Uuid::uuid7()->toString(), 'player' => self::READER, 'type' => $type, 'time' => $timeId],
        );
    }

    private function puzzleNameOf(string $timeId): string
    {
        $name = $this->db()->fetchOne('SELECT p.name FROM puzzle p JOIN puzzle_solving_time t ON t.puzzle_id = p.id WHERE t.id = :id', ['id' => $timeId]);
        self::assertIsString($name);

        return $name;
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
