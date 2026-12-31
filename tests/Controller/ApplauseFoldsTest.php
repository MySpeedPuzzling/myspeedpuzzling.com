<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeZone;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\NotificationsDropdownController;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\NotificationList;
use SpeedPuzzling\Web\Value\NotificationLook;
use SpeedPuzzling\Web\Value\NotificationSection;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Applause and "faster than you" of one heading and month are one row of the bell (docs/features/notifications.md
 * "Folding"), counted as one place by the query, so nothing is cut in two or shown twice.
 */
final class ApplauseFoldsTest extends WebTestCase
{
    private const string READER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string NEWS = NotificationType::UnlistedPuzzlesFound->value;
    private const string APPLAUSE = NotificationType::ResultReactions->value;
    private const int DAY = 60 * 24;

    private KernelBrowser $browser;
    private int $finishes = 0;

    /** @var list<string> those the reader has no result of */
    private array $puzzles = [];

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->db()->executeStatement('DELETE FROM notification WHERE player_id = :reader', ['reader' => self::READER]);
        // The fixtures let the reader see the private player
        $this->db()->executeStatement('DELETE FROM private_profile_viewer');
        /** @var list<string> $puzzles */
        $puzzles = $this->db()->fetchFirstColumn('SELECT id FROM puzzle WHERE approved AND hide_until IS NULL AND NOT EXISTS (SELECT 1 FROM puzzle_solving_time own WHERE own.puzzle_id = puzzle.id AND own.player_id = :reader) ORDER BY id', ['reader' => self::READER]);
        $this->puzzles = $puzzles;
        TestingLogin::asPlayer($this->browser, self::READER);
    }

    public function testThirtyApplaudedFinishesAreOneOfTheEightPlaces(): void
    {
        $applauded = [];

        for ($i = 0; $i < 30; ++$i) {
            $applauded[] = $this->applauded(minutesAgo: $i, by: [PlayerFixture::PLAYER_REGULAR]);
        }

        for ($i = 0; $i < 9; ++$i) {
            $this->notify(self::NEWS, minutesAgo: 60 + $i);
        }

        $list = $this->dropdown();
        self::assertCount(NotificationsDropdownController::SIZE, $list->filter('.ntf-row'));
        $fold = $list->filter('.ntf-row')->first();
        self::assertSame('applause-you-2026-10', $fold->attr('data-fold'));
        self::assertSame('John Doe applauded 30 of your finishes', $this->sentence($fold));
        self::assertSame('Show the 30 finishes', $fold->filter('button')->attr('aria-label'));
        self::assertSame('Show all, 2 more new', $list->filter('[data-all]')->attr('data-all'), 'The 28 other finishes of the fold are in the list');

        // Its newest come with it, the rest when the reader gets there
        $shown = $this->resultsOf($fold);
        self::assertSame(array_slice($applauded, 0, GetNotifications::FOLD_ROWS), $shown);
        $frame = $fold->filter('turbo-frame');
        self::assertSame('lazy', $frame->attr('loading'));
        self::assertCount(1, $frame->filter('[data-loading-place-target="shapes"]'), 'Says so when it does not load');
        $more = $this->frame($frame);
        self::assertSame(array_slice($applauded, GetNotifications::FOLD_ROWS), $this->resultsOf($more));
        self::assertCount(0, $more->filter('turbo-frame turbo-frame'), 'Nothing is left');
    }

    public function testShowMoreNeitherRepeatsNorLeavesOut(): void
    {
        for ($i = 0; $i < 34; ++$i) {
            $this->notify(self::NEWS, minutesAgo: 5 + $i);
        }

        // On both sides of the page's end
        foreach ([0, 20, 36, 40, 41] as $minutesAgo) {
            $this->applauded($minutesAgo, by: [PlayerFixture::PLAYER_REGULAR]);
        }

        $this->applauded(32, by: [PlayerFixture::PLAYER_ADMIN]);

        foreach ([45 * self::DAY, 46 * self::DAY] as $minutesAgo) {
            $this->applauded($minutesAgo, by: [PlayerFixture::PLAYER_ADMIN], read: true);
        }

        $page = $this->browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $rows = $page->filter('.ntf-row')->each(static fn (Crawler $row): null|string => $row->attr('data-ntf'));
        $links = $page->filter('a[data-turbo-frame="notifications-from-30"]');
        self::assertCount(30, $rows);
        $more = $this->browser->request('GET', (string) $links->attr('href'), server: ['HTTP_TURBO_FRAME' => 'notifications-from-30']);
        $rows = [...$rows, ...$more->filter('.ntf-row')->each(static fn (Crawler $row): null|string => $row->attr('data-ntf'))];

        self::assertCount(34 + 2, $rows, 'Every news row, applause for the reader and that of August');
        self::assertCount(34 + 2, array_unique($rows));
        self::assertCount(1, $page->filter('[data-fold="applause-you-2026-10"]'));
        self::assertSame('applause-earlier-2026-08', $more->filter('.ntf-row')->last()->attr('data-fold'));
    }

    /**
     * The headings are worked out twice: by the query that picks the page and by NotificationLook that writes them
     */
    public function testTheQueryAndTheListAgreeOnTheHeadings(): void
    {
        // 14 October, midday UTC: 16 hours ago is yesterday in Prague, 6 days and 14 hours ago the day before the week
        foreach ([1, 13 * 60, 16 * 60, 5 * self::DAY, 6 * self::DAY + 13 * 60, 6 * self::DAY + 15 * 60, 14 * self::DAY, 45 * self::DAY] as $minutesAgo) {
            foreach ([false, true] as $read) {
                $this->applauded($minutesAgo, by: [PlayerFixture::PLAYER_REGULAR], read: $read);
                $this->notify(self::NEWS, $minutesAgo, $read);
                $this->notify(NotificationType::SubscribedPlayerAddedTime->value, $minutesAgo, $read, $this->finish(PlayerFixture::PLAYER_REGULAR, $minutesAgo));
            }
        }

        $look = new NotificationLook(TestClock::now(), new DateTimeZone('Europe/Prague'));
        $headings = ['you' => NotificationSection::ForYou, 'week' => NotificationSection::ThisWeek, 'earlier' => NotificationSection::Earlier];
        $order = array_flip(array_column(NotificationSection::cases(), 'value'));
        $folded = 0;

        foreach ([null, NotificationList::AboutYou, NotificationList::FollowedTimes] as $list) {
            $last = 0;

            foreach (self::getContainer()->get(GetNotifications::class)->forPlayer(self::READER, 100, look: $look, list: $list) as $notification) {
                $section = $look->sectionOf($notification->isFollowedFinish(), $notification->readAt, $notification->notifiedAt);
                self::assertGreaterThanOrEqual($last, $order[$section->value], 'The query picks in the order of the headings');
                $last = $order[$section->value];

                if ($notification->place->fold !== null) {
                    ++$folded;
                    self::assertSame($headings[explode('-', $notification->place->fold)[1]], $section, $notification->place->fold);
                }
            }
        }

        self::assertSame(2 * 16, $folded);
    }

    /**
     * The month of a fold and the dates in it are both of the reader's own days
     */
    public function testAtTheEdgeOfAMonthTheDateBelongsToTheReadersMonth(): void
    {
        $this->db()->executeStatement("UPDATE player SET timezone = 'America/New_York' WHERE id = :reader", ['reader' => self::READER]);
        // 1 September, 2:00 UTC: still 31 August, 22:00 in New York, and 4:00 of the first in Prague
        $edge = 43 * self::DAY + 10 * 60;
        $this->applauded($edge, by: [PlayerFixture::PLAYER_REGULAR], read: true);

        for ($finish = 1; $finish <= GetNotifications::FOLD_ROWS; $finish++) {
            $this->applauded($edge + $finish, by: [PlayerFixture::PLAYER_REGULAR], read: true);
        }

        $this->notify(self::NEWS, $edge, read: true);
        $list = $this->dropdown();
        $fold = $list->filter('.ntf-fold');
        self::assertSame('applause-earlier-2026-08', $fold->attr('data-fold'));
        $more = $this->frame($fold->filter('turbo-frame'));

        foreach ([$fold->filter('time'), $more->filter('time'), $list->filter('[data-type="' . self::NEWS . '"] time')] as $dates) {
            self::assertGreaterThan(0, count($dates));
            self::assertSame(['31 Aug'], array_values(array_unique($dates->each(static fn (Crawler $date): string => $date->text()))));
            self::assertStringContainsString('31 Aug 2026, 2', (string) $dates->first()->attr('title'));
        }
    }

    public function testEverybodyIsCountedOnceAndOnlyWhoTheReaderMaySeeIsNamed(): void
    {
        $this->applauded(minutesAgo: 1, by: [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE]);
        $this->applauded(minutesAgo: 2, by: [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE]);
        $this->applauded(minutesAgo: 3, by: [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);

        $fold = $this->dropdown()->filter('.ntf-fold');
        self::assertSame('John Doe, Sarah Williams and 2 others applauded 3 of your finishes', $this->sentence($fold));
        self::assertCount(2, $fold->filter('.ntf-who a'));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $fold->outerHtml());

        // Whom the reader blocks is not there at all, whoever blocks the reader has no name
        $this->block(self::READER, PlayerFixture::PLAYER_REGULAR);
        $this->block(PlayerFixture::PLAYER_WITH_STRIPE, self::READER);
        $fold = $this->dropdown()->filter('.ntf-fold');
        self::assertSame('Admin User and 2 others applauded 3 of your finishes', $this->sentence($fold));
        self::assertStringNotContainsString('John Doe', $fold->text());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE, $fold->outerHtml());
    }

    public function testNobodyToNameIsANumber(): void
    {
        $this->applauded(minutesAgo: 1, by: [PlayerFixture::PLAYER_PRIVATE]);
        $this->applauded(minutesAgo: 2, by: [PlayerFixture::PLAYER_PRIVATE]);

        $fold = $this->dropdown()->filter('.ntf-fold');
        self::assertSame('1 puzzler applauded 2 of your finishes', $this->sentence($fold));
        self::assertCount(0, $fold->filter('.ntf-who a'));
    }

    public function testApplauseOfOneFinishIsNotFolded(): void
    {
        $this->applauded(minutesAgo: 1, by: [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);

        $list = $this->dropdown();
        self::assertCount(0, $list->filter('.ntf-fold'));
        self::assertSame(self::APPLAUSE, $list->filter('.ntf-row')->attr('data-type'));
    }

    public function testOneNewFinishMakesTheRowNewAndRemindersAndCommentsStandFirst(): void
    {
        $this->applauded(minutesAgo: 1, by: [PlayerFixture::PLAYER_REGULAR], read: true);
        $this->applauded(minutesAgo: 2, by: [PlayerFixture::PLAYER_REGULAR]);
        $comment = $this->finish(self::READER, minutesAgo: 90);
        $this->db()->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :text, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'time' => $comment, 'player' => PlayerFixture::PLAYER_REGULAR, 'text' => 'Lovely'],
        );
        $this->notify(NotificationType::ResultComments->value, minutesAgo: 80, time: $comment);
        // Older than both
        $this->notify(NotificationType::StopwatchStillRunning->value, minutesAgo: 100);
        $this->db()->executeStatement("UPDATE notification SET target_stopwatch_id = (SELECT id FROM stopwatch LIMIT 1) WHERE type = 'StopwatchStillRunning'");

        $rows = $this->dropdown()->filter('.ntf-row');
        self::assertSame(
            [NotificationType::StopwatchStillRunning->value, NotificationType::ResultComments->value],
            array_slice($rows->each(static fn (Crawler $row): null|string => $row->attr('data-type')), 0, 2),
            'A reminder still to come, then what somebody said',
        );
        self::assertCount(3, $rows);
        self::assertStringContainsString('is-new', (string) $rows->last()->attr('class'));
        self::assertSame('applause-you-2026-10', $rows->last()->attr('data-fold'));
    }

    public function testFasterThanYouIsAFoldOfItsOwn(): void
    {
        foreach ([1, 2] as $minutesAgo) {
            $mine = $this->finish(self::READER, minutesAgo: 3 * self::DAY, seconds: 7200);
            $theirs = $this->finish(PlayerFixture::PLAYER_REGULAR, $minutesAgo, seconds: 3600, puzzleOf: $mine);
            $this->notify(NotificationType::FasterThanYou->value, $minutesAgo, time: $theirs);
            $this->applauded($minutesAgo + 10, by: [PlayerFixture::PLAYER_ADMIN]);
        }

        $folds = $this->dropdown()->filter('.ntf-fold');
        self::assertCount(2, $folds);
        self::assertSame('John Doe was faster than you on 2 puzzles', $this->sentence($folds->first()));
        self::assertStringContainsString('John Doe · 01:00:00 vs your 02:00:00', $folds->first()->filter('.ntf-fold-who')->first()->text());
        self::assertSame('Admin User applauded 2 of your finishes', $this->sentence($folds->last()));
        // A number never stands at the end of a line without its word
        self::assertStringContainsString("2\u{00A0}puzzles", $folds->first()->text());
        self::assertStringContainsString("2\u{00A0}of your finishes", $folds->last()->text());

        // Somebody else on one of the two puzzles
        $theirs = $this->finish(PlayerFixture::PLAYER_ADMIN, minutesAgo: 0, seconds: 3500, puzzleOf: $mine);
        $this->notify(NotificationType::FasterThanYou->value, 0, time: $theirs);
        $fold = $this->dropdown()->filter('.ntf-fold')->first();
        self::assertSame('Admin User and John Doe were faster than you on 2 puzzles', $this->sentence($fold));
        self::assertCount(3, $fold->filter('.ntf-fold-row'));
        self::assertStringNotContainsString('×', $fold->filter('.ntf-fold-names')->text(), 'Nobody solved one twice');
    }

    public function testTheRowNamesWhoStandsInItsFirstLine(): void
    {
        // Both at the same moment
        $this->applauded(minutesAgo: 1, by: [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);
        $this->applauded(minutesAgo: 2, by: [PlayerFixture::PLAYER_WITH_STRIPE]);

        $fold = $this->dropdown()->filter('.ntf-fold');
        self::assertSame('Admin User, John Doe and 1 other applauded 2 of your finishes', $this->sentence($fold));
        self::assertSame('Admin User and 1 other', $fold->filter('.ntf-fold-who')->first()->text());
    }

    public function testAFoldAnswersOnlyItsOwnFrame(): void
    {
        $this->browser->request('GET', '/en/notifications-fold/applause-you-2026-10?offset=20');
        self::assertResponseRedirects('/en/notifications');

        $this->browser->request('GET', '/en/notifications-fold/applause-today');
        self::assertResponseStatusCodeSame(404);

        // Its name says a heading and a month, not whose: everybody gets their own
        $time = $this->applauded(minutesAgo: 1, by: [PlayerFixture::PLAYER_REGULAR]);
        $server = ['HTTP_TURBO_FRAME' => 'ntf-applause-you-2026-10-from-0'];

        foreach ([[self::READER, true], [PlayerFixture::PLAYER_ADMIN, false]] as [$player, $isTheirs]) {
            TestingLogin::asPlayer($this->browser, $player);
            $fold = $this->browser->request('GET', '/en/notifications-fold/applause-you-2026-10?offset=0', server: $server);
            self::assertResponseIsSuccessful();
            self::assertSame($isTheirs, in_array($time, $this->resultsOf($fold), true));
        }
    }

    private function sentence(Crawler $row): string
    {
        return str_replace(['New: ', "\u{00A0}"], ['', ' '], $row->filter('.ntf-fold-line')->text());
    }

    /**
     * @return list<string>
     */
    private function resultsOf(Crawler $fold): array
    {
        return $fold->filter('.ntf-fold-row .ntf-puzzle a')->each(static fn (Crawler $link): string => basename((string) $link->attr('href')));
    }

    private function dropdown(): Crawler
    {
        $list = $this->browser->request('GET', '/en/notifications-dropdown', server: ['HTTP_TURBO_FRAME' => 'notifications-dropdown']);
        self::assertResponseIsSuccessful();

        return $list;
    }

    private function frame(Crawler $frame): Crawler
    {
        $answer = $this->browser->request('GET', (string) $frame->attr('src'), server: ['HTTP_TURBO_FRAME' => (string) $frame->attr('id')]);
        self::assertResponseIsSuccessful();
        self::assertSame($frame->attr('id'), $answer->filter('turbo-frame')->first()->attr('id'));

        return $answer;
    }

    /**
     * @param list<string> $by
     */
    private function applauded(int $minutesAgo, array $by, bool $read = false): string
    {
        $time = $this->finish(self::READER, $minutesAgo + 30);

        foreach ($by as $player) {
            $this->db()->executeStatement(
                "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (:id, :time, :player, 'applause', " . TestClock::SQL_NOW . ' - make_interval(mins => :ago))',
                ['id' => Uuid::uuid7()->toString(), 'time' => $time, 'player' => $player, 'ago' => $minutesAgo],
            );
        }

        $this->notify(self::APPLAUSE, $minutesAgo, $read, $time);

        return $time;
    }

    /**
     * A finish of its own puzzle, or of the puzzle of another one
     */
    private function finish(string $player, int $minutesAgo, int $seconds = 7200, null|string $puzzleOf = null): string
    {
        $id = Uuid::uuid7()->toString();
        $puzzle = $puzzleOf === null
            ? $this->puzzles[$this->finishes++ % count($this->puzzles)]
            : $this->db()->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => $puzzleOf]);
        $this->db()->executeStatement(
            "INSERT INTO puzzle_solving_time SELECT (jsonb_populate_record(model, jsonb_build_object(
                'id', CAST(:id AS text), 'player_id', CAST(:player AS text), 'puzzle_id', CAST(:puzzle AS text), 'seconds_to_solve', CAST(:seconds AS int),
                'tracked_at', " . TestClock::SQL_NOW . ' - make_interval(mins => :ago), \'finished_at\', ' . TestClock::SQL_NOW . " - make_interval(mins => :ago)
            ))).*
            FROM puzzle_solving_time model
            WHERE model.player_id = :regular AND model.team IS NULL AND model.seconds_to_solve IS NOT NULL AND model.suspicious = false AND model.pieces_placed IS NULL AND model.competition_id IS NULL
            ORDER BY model.id LIMIT 1",
            ['id' => $id, 'player' => $player, 'puzzle' => $puzzle, 'seconds' => $seconds, 'ago' => $minutesAgo, 'regular' => PlayerFixture::PLAYER_REGULAR],
        );

        return $id;
    }

    private function notify(string $type, int $minutesAgo, bool $read = false, null|string $time = null): void
    {
        $this->db()->executeStatement(
            'INSERT INTO notification (id, player_id, type, notified_at, read_at, target_solving_time_id)
            VALUES (:id, :reader, :type, ' . TestClock::SQL_NOW . ' - make_interval(mins => :ago), CASE WHEN :read THEN ' . TestClock::SQL_NOW . " - INTERVAL '10 minutes' END, :time)",
            ['id' => Uuid::uuid7()->toString(), 'reader' => self::READER, 'type' => $type, 'ago' => $minutesAgo, 'read' => $read ? 'true' : 'false', 'time' => $time],
        );
    }

    private function block(string $blocker, string $blocked): void
    {
        $this->db()->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
        );
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
