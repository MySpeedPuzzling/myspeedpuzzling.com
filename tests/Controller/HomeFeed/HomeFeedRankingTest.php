<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\HomeFeed;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\BackfillFeedEvents;
use SpeedPuzzling\Web\MessageHandler\BackfillFeedEventsHandler;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Results\HomeFeed\FeedCard;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPage;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Services\HomeFeed\FeedAssembler;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedReader;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\FeedChip;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The All chip's "Balanced" ranking end to end (docs/features/home-feed/ranking.md): pages end at fixed time edges and
 * share one page mark - pages 1..n hold every row of the day once; a row written between two pages is on no later page
 * but in "↑ N new", which brings exactly the rows it counted as a block of its own; the viewer's own best time on a
 * puzzle they solved ("You: 41:12") and a new puzzler's first result on the cards.
 */
final class HomeFeedRankingTest extends WebTestCase
{
    use HomeFeedSeeding;

    private const string VIEWER = PlayerFixture::PLAYER_REGULAR;

    public function testPagesHoldEveryRowOnceAndALateRowOnlyComesAsNew(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        /** @var list<string> $puzzles */
        $puzzles = $database->fetchFirstColumn('SELECT id FROM puzzle WHERE hide_until IS NULL ORDER BY id LIMIT 40');

        // The viewer's own 30 finishes 47 minutes apart (each its own card - no session) and others' between them
        for ($i = 0; $i < 30; $i++) {
            self::insertFeedTime($container, self::VIEWER, $puzzles[$i], 3000 + $i, 5 + 47 * $i);
            self::insertFeedTime($container, [PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE][$i % 2], $puzzles[$i + 5], 2500 + $i, 20 + 47 * $i);
        }

        self::backfillHomeFeed($container);
        TestingViewer::signIn($container, self::VIEWER);
        $viewer = $container->get(GetPlayerProfile::class)->byId(self::VIEWER);
        $reader = $container->get(HomeFeedReader::class);
        $preferences = new FeedPreferences();

        $first = $reader->page($viewer, FeedChip::All, null, $preferences, null);
        self::assertNotNull($first->nextCursor);
        self::assertNotNull($first->nextCursor->pageMark, 'A planned page carries its page mark');
        $withRows = array_values(array_filter($first->cards, static fn (FeedCard $card): bool => $card->row !== null || $card->rows !== []));
        self::assertNotSame([], $withRows);
        self::assertEquals($withRows[count($withRows) - 1]->at, $first->nextCursor->occurredAt, 'The next page starts under this page\'s last card');

        // Most recent first: no card above a newer one
        $moments = array_map(static fn (FeedCard $card): int => $card->at->getTimestamp(), array_values(array_filter($first->cards, static fn (FeedCard $card): bool => $card->row !== null || $card->rows !== [])));
        $sorted = $moments;
        rsort($sorted);
        self::assertSame($sorted, $moments);
        self::assertNotNull($first->topCursor);

        // A row written after page 1 was read, with a moment deep inside the day: never on a later page
        $late = self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzles[39], 2222, 60 * 20);
        self::backfillHomeFeed($container);
        /** @var string $lateEvent */
        $lateEvent = $database->fetchOne('SELECT id FROM feed_event WHERE solving_time_id = :id', ['id' => $late]);

        $seen = self::rowIds($first);
        $pages = 1;
        $cursor = $first->nextCursor;

        while ($cursor !== null && $cursor->pageMark !== null && $pages < 20) {
            $page = $reader->page($viewer, FeedChip::All, $cursor, $preferences, null);
            $ids = self::rowIds($page);
            self::assertSame([], array_values(array_intersect($ids, $seen)), 'A row on two pages');
            self::assertNotContains($lateEvent, $ids, 'A row written after page 1 slipped into page ' . ($pages + 1));
            $seen = [...$seen, ...$ids];
            $cursor = $page->nextCursor;
            $pages++;
        }

        self::assertGreaterThan(1, $pages, 'The fixture fits one page - nothing paged');
        /** @var list<string> $day */
        $day = $database->fetchFirstColumn(
            "SELECT id FROM feed_event WHERE kind = 'finish' AND occurred_at >= " . TestClock::SQL_NOW . " - INTERVAL '24 hours' AND id <> :late",
            ['late' => $lateEvent],
        );
        self::assertEqualsCanonicalizing($day, $seen, 'Pages 1..n are not the day, each row once');

        // "↑ N new": counted, and brought as a block of its own with exactly the counted rows
        self::assertSame(1, $reader->newerCount($viewer, FeedChip::All, $first->topCursor, $preferences));
        $new = $reader->newerPage($viewer, FeedChip::All, $first->topCursor, $preferences);
        self::assertSame([$lateEvent], self::rowIds($new));
        self::assertNotSame($first->topCursor->id, $new->topCursor?->id, 'The pill moves the top');

        TestingViewer::signOut($container);
    }

    public function testEarlierDaysAreCompleteMostRecentFirstGroupedAndPagedOnce(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        /** @var list<string> $puzzles */
        $puzzles = $database->fetchFirstColumn('SELECT id FROM puzzle WHERE hide_until IS NULL ORDER BY id LIMIT 40');
        $players = [PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES];
        $inserted = [];

        // 70 finishes of three players 31 minutes apart over the three days before the 24 hours (no session, no puzzle
        // group: every one a card of its own) - more than two pages of earlier days
        for ($i = 0; $i < 70; $i++) {
            $inserted[] = self::insertFeedTime($container, $players[$i % 3], $puzzles[$i % 30], 2000 + $i, 24 * 60 + 7 + 31 * $i);
        }

        // A session of 4 on the day before yesterday (one busy card) and one puzzle finished by three people (a group)
        for ($i = 0; $i < 4; $i++) {
            $inserted[] = self::insertFeedTime($container, self::VIEWER, $puzzles[31 + $i], 2900 + $i, 50 * 60 + 3 + 6 * $i);
        }

        foreach ($players as $index => $player) {
            $inserted[] = self::insertFeedTime($container, $player, $puzzles[39], 3100 + $index, 60 * 60 + 4 + 9 * $index);
        }

        self::backfillHomeFeed($container);
        $handler = $container->get(BackfillFeedEventsHandler::class);

        for ($day = 2; $day <= 4; $day++) {
            $handler(new BackfillFeedEvents(TestClock::now()->modify("-{$day} days")->format('Y-m-d')));
        }

        /** @var array<string, string> $events solving time id => feed_event id */
        $events = $database->fetchAllKeyValue('SELECT solving_time_id, id FROM feed_event WHERE solving_time_id IN (:ids)', ['ids' => $inserted], ['ids' => ArrayParameterType::STRING]);
        self::assertCount(count($inserted), $events);

        TestingViewer::signIn($container, self::VIEWER);
        $viewer = $container->get(GetPlayerProfile::class)->byId(self::VIEWER);
        $reader = $container->get(HomeFeedReader::class);
        $preferences = new FeedPreferences();
        $zone = HomeFeedReader::zoneOf($viewer);

        $page = $reader->page($viewer, FeedChip::All, null, $preferences, null);
        $windowEdge = TestClock::now()->modify('-24 hours');
        $cards = [];
        $late = null;
        $pages = 1;

        while ($page->nextCursor !== null && $pages < 40) {
            $cursor = $page->nextCursor;
            $page = $reader->page($viewer, FeedChip::All, $cursor, $preferences, null);
            // The web loads a week of earlier days by itself, then waits for "Show more"
            self::assertSame($page->nextCursor !== null && $page->nextCursor->occurredAt < $windowEdge->modify('-' . HomeFeedReader::ENDLESS_EARLIER_DAYS . ' days'), $page->showMore);
            self::assertLessThanOrEqual(FeedAssembler::CARDS_PER_PAGE + 2, count($page->cards));
            $cards = [...$cards, ...$page->cards];
            $pages++;

            // A row written after the first earlier page was read, deep inside an earlier day: never on a later page
            if ($late === null && $page->cards !== [] && $page->cards[0]->type === FeedCard::EARLIER_DAY) {
                $late = self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzles[38], 2222, 60 * 60 + 30);
                $handler(new BackfillFeedEvents(TestClock::now()->modify('-2 days')->format('Y-m-d')));
                $handler(new BackfillFeedEvents(TestClock::now()->modify('-3 days')->format('Y-m-d')));
            }
        }

        self::assertLessThan(40, $pages, 'The cursors never end.');
        self::assertNotNull($late);
        self::assertSame(FeedCard::END, $cards[count($cards) - 1]->type, 'The log ends with its end');

        $earlier = array_values(array_filter($cards, static fn (FeedCard $card): bool => $card->row !== null || $card->rows !== []));
        $ids = [];

        foreach ($earlier as $card) {
            foreach ($card->row !== null ? [$card->row] : $card->rows as $row) {
                $ids[] = $row->id;
            }
        }

        // Complete and once: every finish of ours older than the 24 hours, none twice, the late one nowhere
        self::assertSame(array_values(array_unique($ids)), $ids, 'A row on two earlier pages');
        $older = array_values(array_filter($inserted, static fn (string $timeId): bool => (bool) $database->fetchOne(
            'SELECT tracked_at < CAST(:edge AS TIMESTAMP) FROM puzzle_solving_time WHERE id = :id',
            ['edge' => $windowEdge->format('Y-m-d H:i:s'), 'id' => $timeId],
        )));
        self::assertGreaterThan(60, count($older));

        foreach ($older as $timeId) {
            self::assertContains($events[$timeId], $ids, 'An earlier finish is missing');
        }

        $lateEvent = $database->fetchOne('SELECT id FROM feed_event WHERE solving_time_id = :id', ['id' => $late]);
        self::assertIsString($lateEvent);
        self::assertNotContains($lateEvent, $ids, 'A row written after the reading slipped into an earlier day');

        // Most recent first across pages and days, every card under its day's header, each day once
        $moments = array_map(static fn (FeedCard $card): int => $card->at->getTimestamp(), $earlier);
        $sorted = $moments;
        rsort($sorted);
        self::assertSame($sorted, $moments, 'Earlier days are not most recent first');
        $day = null;
        $headers = [];

        foreach ($cards as $card) {
            if ($card->type === FeedCard::EARLIER_DAY) {
                $day = $card->at->format('Y-m-d');
                self::assertNotContains($card->domId, $headers, 'A day header twice');
                $headers[] = $card->domId;
            } elseif ($day !== null && ($card->row !== null || $card->rows !== [])) {
                self::assertSame($day, $card->at->setTimezone($zone)->format('Y-m-d'), 'A card under another day\'s header');
            }
        }

        self::assertGreaterThanOrEqual(3, count($headers));

        // The same grouping as the 24 hours: the viewer's session is one busy card, the puzzle of three one group
        $busy = array_values(array_filter($earlier, static fn (FeedCard $card): bool => $card->type === FeedCard::BUSY));
        self::assertCount(1, $busy);
        self::assertCount(4, $busy[0]->rows);
        $groups = array_values(array_filter($earlier, static fn (FeedCard $card): bool => $card->type === FeedCard::PUZZLE_GROUP));
        self::assertCount(1, $groups);
        self::assertCount(3, $groups[0]->rows);

        TestingViewer::signOut($container);
    }

    public function testNewItemsComeAloneWhateverIsOnTheList(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        /** @var list<string> $puzzles */
        $puzzles = $database->fetchFirstColumn('SELECT id FROM puzzle ORDER BY id LIMIT 3');
        $database->executeStatement('UPDATE player SET favorite_players = :ids WHERE id = :id', ['ids' => json_encode([PlayerFixture::PLAYER_ADMIN]), 'id' => self::VIEWER]);

        // A followed player's finish 50 minutes ago and somebody's 40 minutes ago
        self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzles[0], 2000, 50);
        self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_STRIPE, $puzzles[1], 2100, 40);
        self::backfillHomeFeed($container);
        TestingViewer::signIn($container, self::VIEWER);
        $viewer = $container->get(GetPlayerProfile::class)->byId(self::VIEWER);
        $reader = $container->get(HomeFeedReader::class);
        $first = $reader->page($viewer, FeedChip::All, null, new FeedPreferences(), null);
        self::assertNotNull($first->topCursor);
        self::assertNotSame(FeedCard::REASON_FOLLOWED, $first->cards[0]->reason, 'Most recent first: following lifts nothing');

        // Somebody's plain finish arrives (written after the read, a moment between the two)
        $new = self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_STRIPE, $puzzles[2], 2200, 45);
        self::backfillHomeFeed($container);
        /** @var string $newEvent */
        $newEvent = $database->fetchOne('SELECT id FROM feed_event WHERE solving_time_id = :id', ['id' => $new]);

        // "↑ N new" brings it alone - the controller puts it above everything (HomeFeedNewItemsScriptTest); nothing of the
        // list is in it
        $block = $reader->newerPage($viewer, FeedChip::All, $first->topCursor, new FeedPreferences());
        self::assertSame([$newEvent], self::rowIds($block));
        self::assertSame([], $block->replaces);

        TestingViewer::signOut($container);
    }

    public function testASessionThatGrewIsOneCardOnTopAndLeavesTheList(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        /** @var list<string> $puzzles */
        $puzzles = $database->fetchFirstColumn('SELECT id FROM puzzle ORDER BY id LIMIT 3');
        $database->executeStatement('UPDATE player SET favorite_players = :ids WHERE id = :id', ['ids' => json_encode([PlayerFixture::PLAYER_ADMIN]), 'id' => self::VIEWER]);

        // Two finishes 20 minutes apart: two cards of their own on the list
        $older = self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzles[0], 2000, 40);
        $newer = self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzles[1], 2100, 20);
        self::backfillHomeFeed($container);
        TestingViewer::signIn($container, self::VIEWER);
        $viewer = $container->get(GetPlayerProfile::class)->byId(self::VIEWER);
        $reader = $container->get(HomeFeedReader::class);
        $first = $reader->page($viewer, FeedChip::All, null, new FeedPreferences(), null);
        self::assertNotNull($first->topCursor);
        /** @var array<string, string> $events */
        $events = $database->fetchAllKeyValue('SELECT solving_time_id, id FROM feed_event WHERE solving_time_id IN (:a, :b)', ['a' => $older, 'b' => $newer]);
        $onScreen = array_map(static fn (FeedCard $card): string => $card->domId, $first->cards);
        self::assertContains('feed-card-' . $events[$older], $onScreen);
        self::assertContains('feed-card-' . $events[$newer], $onScreen);

        // A third, 5 minutes ago: the session is a busy card of all three, on top, and the two cards leave the list
        $third = self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzles[2], 2200, 5);
        self::backfillHomeFeed($container);
        $block = $reader->newerPage($viewer, FeedChip::All, $first->topCursor, new FeedPreferences());

        self::assertSame(FeedCard::BUSY, $block->cards[0]->type);
        self::assertCount(3, $block->cards[0]->rows);
        self::assertCount(3, self::rowIds($block), 'Every finish once');
        self::assertContains('feed-card-' . $events[$older], $block->replaces);
        self::assertContains('feed-card-' . $events[$newer], $block->replaces);
        self::assertNotEmpty($third);

        TestingViewer::signOut($container);
    }

    public function testYourOwnTimeAndANewPuzzlerOnTheCards(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        /** @var string $puzzle */
        $puzzle = $database->fetchOne('SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id LIMIT 1');
        /** @var string $other */
        $other = $database->fetchOne('SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id OFFSET 1 LIMIT 1');

        // The viewer solved the puzzle in 41:12 three days ago; a player they follow finishes it now (always a card)
        self::insertFeedTime($container, self::VIEWER, $puzzle, 2472, 60 * 24 * 3);
        self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzle, 2300, 30);
        $database->executeStatement('UPDATE player SET favorite_players = :ids WHERE id = :id', ['ids' => json_encode([PlayerFixture::PLAYER_ADMIN]), 'id' => self::VIEWER]);
        // Somebody's first result ever (written so since the ranking: the first_result fact)
        $newcomer = self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_STRIPE, $other, 3600, 50);
        self::backfillHomeFeed($container);
        $database->executeStatement("UPDATE feed_event SET facts = facts || '{\"first_result\": true}'::jsonb WHERE solving_time_id = :id", ['id' => $newcomer]);

        TestingLogin::asPlayer($browser, self::VIEWER);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();

        self::assertStringContainsString('You: 41:12', $html, 'No "You: 41:12" on a puzzle the viewer solved');
        self::assertSame(1, substr_count($html, 'You: 41:12'), 'Only on the card of the puzzle they solved');
        self::assertStringContainsString('New puzzler, first puzzle logged', $html);
        self::assertGreaterThan(0, $crawler->filter('#home-feed article.hf-card')->count());

        // A guest sees the new puzzler, never anybody's own time
        $browser->getCookieJar()->clear();
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('You: ', (string) $browser->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('.hf-own-time'));

        // The other chips say it too - Market has no finishes and asks nothing
        $this->markAsPersonalBest($database, PlayerFixture::PLAYER_ADMIN, $puzzle);
        TestingLogin::asPlayer($browser, self::VIEWER);

        foreach (['following', 'records'] as $chip) {
            $browser->request('GET', '/en/hub/feed?chip=' . $chip);
            self::assertResponseIsSuccessful();
            self::assertSame(1, substr_count((string) $browser->getResponse()->getContent(), 'You: 41:12'), $chip);
        }

        $browser->getCookieJar()->clear();
        $crawler = $browser->request('GET', '/en/hub/feed?chip=records');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('You: ', (string) $browser->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('.hf-own-time'));
    }

    private function markAsPersonalBest(Connection $database, string $playerId, string $puzzleId): void
    {
        $changed = $database->executeStatement(
            "UPDATE feed_event SET facts = facts || '{\"pb_previous\": 2900}'::jsonb
            WHERE solving_time_id IN (SELECT id FROM puzzle_solving_time WHERE player_id = :player AND puzzle_id = :puzzle)",
            ['player' => $playerId, 'puzzle' => $puzzleId],
        );
        self::assertSame(1, $changed);
    }

    public function testAPuzzleGroupCountsResultsAndShowsThePieces(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        /** @var list<string> $puzzles */
        $puzzles = $database->fetchFirstColumn('SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id LIMIT 2');
        $database->executeStatement('UPDATE puzzle SET pieces_count = 777 WHERE id IN (:a, :b)', ['a' => $puzzles[0], 'b' => $puzzles[1]]);

        // One puzzle: a pair's result and three solo results close together - one of them by a private player this
        // viewer may not see: 3 results shown, 4 people in them
        self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzles[0], 2000, 30, [PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_FAVORITES]);
        self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_STRIPE, $puzzles[0], 2100, 40);
        self::insertFeedTime($container, self::VIEWER, $puzzles[0], 2150, 45);
        self::insertFeedTime($container, PlayerFixture::PLAYER_PRIVATE, $puzzles[0], 2200, 50);
        // Another puzzle: one result of a pair only - a finish card, never a group
        $pairOnly = self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_STRIPE, $puzzles[1], 2300, 20, [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);
        self::backfillHomeFeed($container);
        /** @var string $pairEvent */
        $pairEvent = $database->fetchOne('SELECT id FROM feed_event WHERE solving_time_id = :id', ['id' => $pairOnly]);

        TestingLogin::asPlayer($browser, self::VIEWER);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();

        $groups = $crawler->filter('article.hf-card-group:not(.hf-card-busy)');
        self::assertCount(1, $groups, 'One puzzle group');
        $group = $groups->first();
        // The private player's result is hidden from this viewer: the group holds what it shows
        $results = $group->filter('.hf-compact-list > li')->count();
        self::assertSame(3, $results);
        self::assertStringContainsString($results . ' finishes of', $group->filter('.hf-group-title')->text());
        self::assertStringContainsString('777', $group->filter('.hf-meta')->text(), 'The pieces on the group card');
        $pictured = $group->filter('.hf-stack > .lb-avatar')->count();
        $more = $group->filter('.hf-stack-more');
        self::assertSame($results, $pictured + ($more->count() > 0 ? (int) ltrim($more->text(), '+') : 0), 'The stack and its "+N" are the rows');

        // The pair's lone result is a finish card with both members
        self::assertCount(1, $crawler->filter('#feed-card-' . $pairEvent));
    }

    /**
     * @return list<string>
     */
    private static function rowIds(FeedPage $page): array
    {
        $ids = [];

        foreach ($page->cards as $card) {
            if ($card->type === FeedCard::BEAT || $card->type === FeedCard::BEAT_MORE) {
                continue;
            }

            foreach ($card->row !== null ? [$card->row] : $card->rows as $row) {
                $ids[] = $row->id;
            }
        }

        return $ids;
    }
}
