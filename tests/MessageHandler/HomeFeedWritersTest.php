<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Events\OfficialRoundResultsPublished;
use SpeedPuzzling\Web\Events\PuzzleListedForSale;
use SpeedPuzzling\Web\Events\PuzzleSolved;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\BackfillFeedEvents;
use SpeedPuzzling\Web\Message\PruneFeedEvents;
use SpeedPuzzling\Web\Message\RecalculateFeedPlaces;
use SpeedPuzzling\Web\Message\ReweighFeedEvents;
use SpeedPuzzling\Web\Message\RecordResultInFeed;
use SpeedPuzzling\Web\Message\RefreshResultInFeed;
use SpeedPuzzling\Web\MessageHandler\BackfillFeedEventsHandler;
use SpeedPuzzling\Web\MessageHandler\PruneFeedEventsHandler;
use SpeedPuzzling\Web\MessageHandler\QueueFeedEventWhenPuzzleSolved;
use SpeedPuzzling\Web\MessageHandler\RecalculateFeedPlacesHandler;
use SpeedPuzzling\Web\MessageHandler\RecordListingInFeedWhenListed;
use SpeedPuzzling\Web\MessageHandler\RecordResultInFeedHandler;
use SpeedPuzzling\Web\MessageHandler\RecordRoundResultsInFeedWhenPublished;
use SpeedPuzzling\Web\MessageHandler\RefreshResultInFeedHandler;
use SpeedPuzzling\Web\MessageHandler\ReweighFeedEventsHandler;
use SpeedPuzzling\Web\Query\GetRanking;
use SpeedPuzzling\Web\Services\HomeFeed\FeedFactsCalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\FeedWeight;
use SpeedPuzzling\Web\Value\FirstTryResolution;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Home's feed log writers (docs/features/home-feed/phase-2-feed.md "Write path"):
 * - the add-result flow only queues RecordResultInFeed on `async` - no feed row, no facts in the request;
 * - the async handler writes one row with its facts, idempotent; an edit refreshes it and never creates one, and takes
 *   it away when the result no longer belongs (unfinished); imports and bulk backlogs queue nothing and get no row;
 * - a listing is news once per publish (one row per listing ever), a published round with results one row;
 * - the facts of a known history (rank, record - never on a tie -, personal best, own best, first try, weight);
 * - the place is the puzzle page's (private players out, opted out of rankings in), and the stored ones follow the rule;
 * - the backfill is idempotent and writes the same facts as the live path;
 * - the prune keeps 90 days.
 */
final class HomeFeedWritersTest extends KernelTestCase
{
    use HomeFeedSeeding;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testSavingATimeOnlyQueuesTheFeedRow(): void
    {
        $timeId = Uuid::uuid7();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: PuzzleFixture::PUZZLE_500_01,
            competitionId: null,
            time: '00:45:00',
            comment: 'Lovely one',
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
            firstTryResolution: FirstTryResolution::None,
        ));

        $queued = array_filter(
            $this->asyncTransport()->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof RecordResultInFeed,
        );
        self::assertCount(1, $queued, 'The add flow queues exactly one RecordResultInFeed on async.');
        self::assertSame(0, $this->feedRows('finish:' . $timeId->toString()), 'No feed row is written in the add request.');

        // The worker then writes it, once
        $handler = self::getContainer()->get(RecordResultInFeedHandler::class);
        $handler(new RecordResultInFeed($timeId->toString()));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $handler(new RecordResultInFeed($timeId->toString()));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertSame(1, $this->feedRows('finish:' . $timeId->toString()));

        /** @var array{facts: string, participant_ids: string, actor_id: string} $row */
        $row = $this->database->fetchAssociative("SELECT facts, participant_ids, actor_id FROM feed_event WHERE dedupe_key = :key", ['key' => 'finish:' . $timeId->toString()]);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $row['actor_id']);
        self::assertSame([PlayerFixture::PLAYER_REGULAR], json_decode($row['participant_ids'], true));
        $facts = json_decode($row['facts'], true);
        self::assertIsArray($facts);
        self::assertArrayHasKey('rank', $facts);

        // An edit refreshes the facts as of the original moment; it never creates a row for a time without one
        (self::getContainer()->get(RefreshResultInFeedHandler::class))(new RefreshResultInFeed($timeId->toString()));
        (self::getContainer()->get(RefreshResultInFeedHandler::class))(new RefreshResultInFeed(Uuid::uuid7()->toString()));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertSame(1, $this->feedRows('finish:' . $timeId->toString()));
    }

    public function testImportedBulkAndUnfinishedResultsGetNoRow(): void
    {
        // Copies of a finished solo result typed in at the time of solving: imported from a spreadsheet, marked as
        // solved in bulk, tracker-less, unfinished, logged a month late - and one unmodified copy, which does get a row
        $source = $this->scalar(
            "SELECT id FROM puzzle_solving_time WHERE player_id IS NOT NULL AND pieces_placed IS NULL AND relay_result_id IS NULL
                AND (created_via IS NULL OR created_via IN ('form', 'stopwatch', 'api')) AND finished_at IS NULL
            ORDER BY tracked_at DESC LIMIT 1",
        );
        $this->database->executeStatement('CREATE TEMP TABLE writer_seed AS SELECT * FROM puzzle_solving_time WHERE id = :id', ['id' => $source]);
        $variants = [
            'control' => 'suspicious = false',
            'spreadsheet' => "created_via = 'spreadsheet_import'",
            'bulk' => "created_via = 'bulk', seconds_to_solve = NULL",
            'tracker-less' => 'player_id = NULL',
            'unfinished' => 'pieces_placed = 100, seconds_to_solve = NULL',
            'late' => "finished_at = tracked_at - INTERVAL '30 days'",
        ];
        $ids = [];

        foreach ($variants as $name => $variant) {
            $id = Uuid::uuid7()->toString();
            $ids[$name] = $id;
            $this->database->executeStatement("UPDATE writer_seed SET id = :id, {$variant}", ['id' => $id]);
            $this->database->executeStatement('INSERT INTO puzzle_solving_time SELECT * FROM writer_seed');
            $this->database->executeStatement('TRUNCATE writer_seed');
            $this->database->executeStatement('INSERT INTO writer_seed SELECT * FROM puzzle_solving_time WHERE id = :id', ['id' => $source]);
        }

        $handler = self::getContainer()->get(RecordResultInFeedHandler::class);

        foreach ($ids as $timeId) {
            $handler(new RecordResultInFeed($timeId));
        }

        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertSame(1, $this->feedRows('finish:' . $ids['control']), 'The unmodified copy gets no row - the test proves nothing.');

        foreach ($ids as $name => $timeId) {
            if ($name !== 'control') {
                self::assertSame(0, $this->feedRows('finish:' . $timeId), $name);
            }
        }

        // The backfill skips the same ones
        $this->database->executeStatement('DELETE FROM feed_event');
        (self::getContainer()->get(BackfillFeedEventsHandler::class))(new BackfillFeedEvents((new \DateTimeImmutable($this->scalar('SELECT tracked_at FROM puzzle_solving_time WHERE id = :id', ['id' => $source])))->format('Y-m-d')));
        self::assertSame(1, $this->feedRows('finish:' . $ids['control']));

        foreach ($ids as $name => $timeId) {
            if ($name !== 'control') {
                self::assertSame(0, $this->feedRows('finish:' . $timeId), "backfill: {$name}");
            }
        }
    }

    public function testImportsAndBulkQueueNothing(): void
    {
        $queue = self::getContainer()->get(QueueFeedEventWhenPuzzleSolved::class);
        $queue(new PuzzleSolved(Uuid::uuid7(), Uuid::uuid7(), newsworthy: false));
        $queue(new PuzzleSolved(Uuid::uuid7(), Uuid::uuid7()));

        $queued = array_filter(
            $this->asyncTransport()->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof RecordResultInFeed,
        );
        self::assertCount(1, $queued, 'A result that is no news (an import, a bulk backlog) queues no feed message.');
    }

    public function testAnEditThatMakesTheResultUnfinishedTakesItsRowAway(): void
    {
        $timeId = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: PuzzleFixture::PUZZLE_500_01,
            competitionId: null,
            time: '00:45:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
            firstTryResolution: FirstTryResolution::None,
        ));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        (self::getContainer()->get(RecordResultInFeedHandler::class))(new RecordResultInFeed($timeId->toString()));
        $entityManager->flush();
        self::assertSame(1, $this->feedRows('finish:' . $timeId->toString()));

        $this->database->executeStatement('UPDATE puzzle_solving_time SET pieces_placed = 100, seconds_to_solve = NULL WHERE id = :id', ['id' => $timeId->toString()]);
        $entityManager->clear();
        (self::getContainer()->get(RefreshResultInFeedHandler::class))(new RefreshResultInFeed($timeId->toString()));
        $entityManager->flush();

        self::assertSame(0, $this->feedRows('finish:' . $timeId->toString()), 'An unfinished result keeps its finish row.');
    }

    public function testAListingIsNewsOncePerPublish(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $entityManager->getRepository(Player::class)->find(PlayerFixture::PLAYER_REGULAR);
        self::assertInstanceOf(Player::class, $player);
        $puzzleId = $this->scalar(
            'SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM sell_swap_list_item s WHERE s.puzzle_id = p.id AND s.player_id = :player) ORDER BY id LIMIT 1',
            ['player' => PlayerFixture::PLAYER_REGULAR],
        );
        $puzzle = $entityManager->getRepository(Puzzle::class)->find($puzzleId);
        self::assertInstanceOf(Puzzle::class, $puzzle);

        $listing = new SellSwapListItem(Uuid::uuid7(), $player, $puzzle, ListingType::Sell, 10.0, PuzzleCondition::LikeNew, null, TestClock::now());
        self::assertSame(1, self::listedEvents($listing->popEvents()), 'Created published: one PuzzleListedForSale');

        $listing->changePublishedOnMarketplace(true);
        self::assertSame(0, self::listedEvents($listing->popEvents()), 'Already published: nothing');
        $listing->changePublishedOnMarketplace(false);
        self::assertSame(0, self::listedEvents($listing->popEvents()));
        $listing->changePublishedOnMarketplace(true);
        self::assertSame(1, self::listedEvents($listing->popEvents()), 'Published again: one more');

        $hidden = new SellSwapListItem(Uuid::uuid7(), $player, $puzzle, ListingType::Swap, null, PuzzleCondition::LikeNew, null, TestClock::now(), publishedOnMarketplace: false);
        self::assertSame(0, self::listedEvents($hidden->popEvents()), 'Created unpublished: no news');

        $entityManager->persist($listing);
        $entityManager->flush();
        $writer = self::getContainer()->get(RecordListingInFeedWhenListed::class);
        $writer(new PuzzleListedForSale($listing->id));
        $entityManager->flush();
        $writer(new PuzzleListedForSale($listing->id));
        $entityManager->flush();

        self::assertSame(1, $this->feedRows('listing:' . $listing->id->toString()), 'One row per listing ever');
    }

    public function testPublishedRoundResultsGetOneRowAndAnEmptyRoundNone(): void
    {
        $round = CompetitionRoundFixture::ROUND_CZECH_FINAL;
        $this->database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $round]);
        $this->database->executeStatement('UPDATE puzzle_solving_time SET competition_round_id = NULL WHERE competition_round_id = :id', ['id' => $round]);
        $writer = self::getContainer()->get(RecordRoundResultsInFeedWhenPublished::class);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $writer(new OfficialRoundResultsPublished(Uuid::fromString($round)));
        $entityManager->flush();
        self::assertSame(0, $this->feedRows('round:' . $round), 'A round without a finished result is no news.');

        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET competition_round_id = :round WHERE id = (SELECT id FROM puzzle_solving_time WHERE pieces_placed IS NULL AND suspicious = false ORDER BY id LIMIT 1)',
            ['round' => $round],
        );
        $writer(new OfficialRoundResultsPublished(Uuid::fromString($round)));
        $entityManager->flush();
        $writer(new OfficialRoundResultsPublished(Uuid::fromString($round)));
        $entityManager->flush();

        self::assertSame(1, $this->feedRows('round:' . $round));
        self::assertSame(['results_count' => 1], json_decode($this->scalar('SELECT facts FROM feed_event WHERE dedupe_key = :key', ['key' => 'round:' . $round]), true));
    }

    public function testTheFactsOfAKnownHistory(): void
    {
        // A puzzle nobody solved, of a piece count nobody solved: only the times below count
        $puzzle = $this->scalar('SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id LIMIT 1');
        $this->database->executeStatement('UPDATE puzzle SET pieces_count = 777 WHERE id = :id', ['id' => $puzzle]);
        $container = self::getContainer();
        $me = PlayerFixture::PLAYER_REGULAR;

        // Nine other solvers (tracker-less: each its own solver), slower than everything below
        for ($i = 0; $i < 9; $i++) {
            $other = self::insertFeedTime($container, $me, $puzzle, 5000 + $i, 60 * 24 * 10);
            $this->database->executeStatement('UPDATE puzzle_solving_time SET player_id = NULL WHERE id = :id', ['id' => $other]);
        }

        self::insertFeedTime($container, $me, $puzzle, 3600, 60 * 24 * 5);
        self::insertFeedTime($container, $me, $puzzle, 3300, 60 * 24 * 3);
        $timeId = self::insertFeedTime($container, $me, $puzzle, 3200, 60);
        $this->database->executeStatement('UPDATE puzzle_solving_time SET first_attempt = true WHERE id = :id', ['id' => $timeId]);

        $calculator = $container->get(FeedFactsCalculator::class);
        $calculated = $calculator->calculate($timeId, $me);
        $facts = $calculated['facts'];

        self::assertSame(1, $facts->rank);
        self::assertSame(10, $facts->of);
        self::assertTrue($facts->puzzleRecord, 'Strictly faster than nine others: the puzzle record');
        self::assertSame(3300, $facts->recordPrevious, 'The record it beat: their own earlier time');
        self::assertSame(3300, $facts->pbPrevious, 'Personal best on 777 pieces, as of the time');
        self::assertSame(3300, $facts->ownBestPrevious);
        self::assertSame(3300, $facts->prevBestSeconds);
        self::assertTrue($facts->firstTry);
        self::assertSame(FeedWeight::RARE, $calculated['weight']);

        // Somebody else had exactly this time before: rank 1, but a tie is no record
        $tie = self::insertFeedTime($container, $me, $puzzle, 3200, 120);
        $this->database->executeStatement('UPDATE puzzle_solving_time SET player_id = NULL WHERE id = :id', ['id' => $tie]);
        $tied = $calculator->calculate($timeId, $me)['facts'];
        self::assertSame(1, $tied->rank);
        self::assertFalse($tied->puzzleRecord, 'Equalling the record is no puzzle record.');
        self::assertNull($tied->recordPrevious);
        self::assertArrayNotHasKey('record_previous', $tied->toArray());

        // The record holder solves it again, slower: nobody else is faster, but the record is their earlier time
        $this->database->executeStatement('DELETE FROM puzzle_solving_time WHERE id = :id', ['id' => $tie]);
        $repeat = self::insertFeedTime($container, $me, $puzzle, 3250, 30);
        $repeated = $calculator->calculate($repeat, $me)['facts'];
        self::assertSame([1, 10], [$repeated->rank, $repeated->of]);
        self::assertFalse($repeated->puzzleRecord, 'Slower than their own record is no new record.');
        self::assertNull($repeated->recordPrevious);
    }

    public function testTheRecordOfAPairKnowsTheOldOne(): void
    {
        $container = self::getContainer();
        $puzzle = $this->unsolvedPuzzle();
        $pair = [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE];

        for ($i = 0; $i < 9; $i++) {
            // Each its own pair: without a tracker and a puzzling team the result is the solver
            $other = self::insertFeedTime($container, PlayerFixture::PLAYER_REGULAR, $puzzle, 4000 + $i, 600 + $i, $pair);
            $this->database->executeStatement('UPDATE puzzle_solving_time SET player_id = NULL WHERE id = :id', ['id' => $other]);
        }

        // A faster solo time is another board's
        self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzle, 1000, 500);
        $timeId = self::insertFeedTime($container, PlayerFixture::PLAYER_REGULAR, $puzzle, 3500, 60, $pair);
        $facts = $container->get(FeedFactsCalculator::class)->calculate($timeId, PlayerFixture::PLAYER_REGULAR)['facts'];

        self::assertTrue($facts->puzzleRecord);
        self::assertSame(10, $facts->of);
        self::assertSame(4000, $facts->recordPrevious);
    }

    public function testThePlaceIsThePuzzlePagesOne(): void
    {
        $container = self::getContainer();
        [$puzzle, $timeId] = $this->puzzleWithAPrivateAndTwoOptedOutSolvers();
        $me = PlayerFixture::PLAYER_REGULAR;
        $calculator = $container->get(FeedFactsCalculator::class);

        $facts = $calculator->calculate($timeId, $me)['facts'];
        self::assertSame(1, $facts->rank, 'A faster private player is not on the puzzle page.');
        self::assertSame(3, $facts->of, 'Players opted out of rankings are.');

        $page = $container->get(GetRanking::class)->ofPuzzleForPlayer($puzzle, $me);
        self::assertNotNull($page);
        self::assertSame([$page->rank, $page->totalPlayers], [$facts->rank, $facts->of]);

        // The private player's own card (only they and the people they allow see it) still has a place
        $privateTime = $this->scalar('SELECT id FROM puzzle_solving_time WHERE puzzle_id = :puzzle AND player_id = :player', ['puzzle' => $puzzle, 'player' => PlayerFixture::PLAYER_PRIVATE]);
        self::assertSame(1, $calculator->calculate($privateTime, PlayerFixture::PLAYER_PRIVATE)['facts']->rank);

        // Opted out of rankings: counted for the others, no place on their own card
        $optedOutTime = $this->scalar('SELECT id FROM puzzle_solving_time WHERE puzzle_id = :puzzle AND player_id = :player', ['puzzle' => $puzzle, 'player' => PlayerFixture::PLAYER_ADMIN]);
        self::assertNull($calculator->calculate($optedOutTime, PlayerFixture::PLAYER_ADMIN)['facts']->rank);
    }

    public function testAPairIsLeftOutOnlyWhenEveryMemberIsPrivate(): void
    {
        $container = self::getContainer();
        $puzzle = $this->unsolvedPuzzle();
        $private = PlayerFixture::PLAYER_PRIVATE;
        $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]);

        self::insertFeedTime($container, $private, $puzzle, 1000, 600, [$private, PlayerFixture::PLAYER_WITH_FAVORITES]);
        $timeId = self::insertFeedTime($container, PlayerFixture::PLAYER_REGULAR, $puzzle, 3000, 60, [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE]);
        $calculator = $container->get(FeedFactsCalculator::class);

        $facts = $calculator->calculate($timeId, PlayerFixture::PLAYER_REGULAR)['facts'];
        self::assertSame([1, 1], [$facts->rank, $facts->of], 'Nobody of the faster pair is public.');

        // Each its own pair: without a puzzling team the tracker is the solver
        self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_FAVORITES, $puzzle, 1100, 500, [PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_ADMIN]);
        $facts = $calculator->calculate($timeId, PlayerFixture::PLAYER_REGULAR)['facts'];
        self::assertSame([2, 2], [$facts->rank, $facts->of], 'One public member shows the pair.');

        $withGuest = self::insertFeedTime($container, $private, $puzzle, 1200, 400, [$private, PlayerFixture::PLAYER_ADMIN]);
        $this->database->executeStatement(
            "UPDATE puzzle_solving_time SET team = jsonb_set(team::jsonb, '{puzzlers,1,player_id}', 'null'::jsonb)::json WHERE id = :id",
            ['id' => $withGuest],
        );
        $facts = $calculator->calculate($timeId, PlayerFixture::PLAYER_REGULAR)['facts'];
        self::assertSame([3, 3], [$facts->rank, $facts->of], 'A guest without a profile is not private.');
    }

    public function testTheStoredPlacesFollowTheRuleAndNothingElseChanges(): void
    {
        [, $timeId] = $this->puzzleWithAPrivateAndTwoOptedOutSolvers();
        self::backfillHomeFeed(self::getContainer());

        // As the old rule wrote it, with a fact that today's data would no longer give
        $this->database->executeStatement(
            "UPDATE feed_event SET facts = '{\"rank\": 2, \"of\": 12, \"first_try\": true, \"nth_of_brand\": 10, \"puzzle_record\": true, \"record_previous\": 3300}'::jsonb, weight = 3 WHERE solving_time_id = :id",
            ['id' => $timeId],
        );

        $handler = self::getContainer()->get(RecalculateFeedPlacesHandler::class);
        $day = substr($this->scalar('SELECT occurred_at::text FROM feed_event WHERE solving_time_id = :id', ['id' => $timeId]), 0, 10);
        self::assertGreaterThanOrEqual(1, $handler(new RecalculateFeedPlaces($day))['changed']);

        /** @var array{facts: string, weight: int} $row */
        $row = $this->database->fetchAssociative('SELECT facts, weight FROM feed_event WHERE solving_time_id = :id', ['id' => $timeId]);
        self::assertEquals(['rank' => 1, 'of' => 3, 'first_try' => true, 'nth_of_brand' => 10], json_decode($row['facts'], true));
        self::assertSame(FeedWeight::CARD, (int) $row['weight'], 'First of three is no top 3 of ten.');

        // Idempotent
        self::assertSame(0, $handler(new RecalculateFeedPlaces($day))['changed']);
    }

    public function testTheBackfillIsIdempotentAndMatchesTheLivePath(): void
    {
        $handler = self::getContainer()->get(BackfillFeedEventsHandler::class);
        $days = [];

        for ($day = 0; $day < 30; $day++) {
            $days[] = TestClock::now()->modify("-{$day} days")->format('Y-m-d');
        }

        foreach ($days as $day) {
            $handler(new BackfillFeedEvents($day));
        }

        $first = (int) $this->scalar('SELECT COUNT(*) FROM feed_event');
        self::assertGreaterThan(0, $first);

        foreach ($days as $day) {
            self::assertSame(0, $handler(new BackfillFeedEvents($day)), "{$day} twice wrote rows again");
        }

        // No achievements from history; tracker-less and unfinished results never
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM feed_event WHERE kind = 'badge'"));
        self::assertSame(0, (int) $this->scalar(
            'SELECT COUNT(*) FROM feed_event fe JOIN puzzle_solving_time pst ON pst.id = fe.solving_time_id WHERE pst.player_id IS NULL OR pst.pieces_placed IS NOT NULL',
        ));

        // The live writer computes the same facts for the same result
        /** @var array{solving_time_id: string, facts: string, weight: int} $backfilled */
        $backfilled = $this->database->fetchAssociative("SELECT solving_time_id, facts, weight FROM feed_event WHERE kind = 'finish' ORDER BY occurred_at DESC LIMIT 1");
        $this->database->executeStatement('DELETE FROM feed_event WHERE solving_time_id = :id', ['id' => $backfilled['solving_time_id']]);
        (self::getContainer()->get(RecordResultInFeedHandler::class))(new RecordResultInFeed($backfilled['solving_time_id']));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        /** @var array{facts: string, weight: int} $live */
        $live = $this->database->fetchAssociative('SELECT facts, weight FROM feed_event WHERE solving_time_id = :id', ['id' => $backfilled['solving_time_id']]);
        self::assertEquals(json_decode($backfilled['facts'], true), json_decode($live['facts'], true));
        self::assertSame((int) $backfilled['weight'], (int) $live['weight']);
    }

    public function testAFirstResultEverIsANewPuzzlersAndOnlyThatOne(): void
    {
        $container = self::getContainer();
        $newcomer = PlayerFixture::PLAYER_WITH_FAVORITES;
        $puzzle = $this->scalar('SELECT id FROM puzzle ORDER BY id LIMIT 1');
        // Their history no longer counts (a result needing verification is no solve): the next one is their first
        $this->database->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE player_id = :id OR (team IS NOT NULL AND team::text LIKE :like)', ['id' => $newcomer, 'like' => '%' . $newcomer . '%']);

        $first = self::insertFeedTime($container, $newcomer, $puzzle, 4000, 90);
        $calculator = $container->get(FeedFactsCalculator::class);
        self::assertTrue($calculator->calculate($first, $newcomer)['facts']->firstResult);
        self::assertSame(['first_result' => true], array_intersect_key($calculator->calculate($first, $newcomer)['facts']->toArray(), ['first_result' => true]));

        $second = self::insertFeedTime($container, $newcomer, $puzzle, 3900, 30);
        self::assertFalse($calculator->calculate($second, $newcomer)['facts']->firstResult);
    }

    public function testTheReweighAppliesTodaysRulesToTheStoredRows(): void
    {
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn("SELECT fe.id FROM feed_event fe JOIN puzzle_solving_time pst ON pst.id = fe.solving_time_id WHERE fe.kind = 'finish' AND pst.seconds_to_solve IS NOT NULL ORDER BY fe.id LIMIT 2");
        self::assertCount(2, $ids);

        // Written under the old rule: "beat own time by ≥ 10 %" alone was weight 2; now it is 1
        $this->database->executeStatement(
            "UPDATE feed_event fe SET weight = 2, facts = jsonb_build_object('own_best_previous', pst.seconds_to_solve * 2)
            FROM puzzle_solving_time pst WHERE pst.id = fe.solving_time_id AND fe.id = :id",
            ['id' => $ids[0]],
        );
        // A plain row with a wrong stored weight
        $this->database->executeStatement("UPDATE feed_event SET weight = 3, facts = '{}'::jsonb WHERE id = :id", ['id' => $ids[1]]);

        $handler = self::getContainer()->get(ReweighFeedEventsHandler::class);
        $result = $handler(new ReweighFeedEvents(2));

        self::assertGreaterThanOrEqual(2, $result['rows']);
        self::assertGreaterThanOrEqual(2, $result['changed']);
        self::assertSame(FeedWeight::CARD, (int) $this->scalar('SELECT weight FROM feed_event WHERE id = :id', ['id' => $ids[0]]));
        self::assertSame(FeedWeight::PLAIN, (int) $this->scalar('SELECT weight FROM feed_event WHERE id = :id', ['id' => $ids[1]]));

        // Idempotent
        self::assertSame(0, $handler(new ReweighFeedEvents(2))['changed']);
    }

    public function testThePruneKeepsNinetyDays(): void
    {
        $handler = self::getContainer()->get(BackfillFeedEventsHandler::class);

        for ($day = 0; $day < 10; $day++) {
            $handler(new BackfillFeedEvents(TestClock::now()->modify("-{$day} days")->format('Y-m-d')));
        }

        $this->database->executeStatement(
            "UPDATE feed_event SET occurred_at = " . TestClock::SQL_NOW . " - INTERVAL '91 days' WHERE id IN (SELECT id FROM feed_event LIMIT 1)",
        );
        $before = (int) $this->scalar('SELECT COUNT(*) FROM feed_event');

        $deleted = (self::getContainer()->get(PruneFeedEventsHandler::class))(new PruneFeedEvents());

        self::assertSame(1, $deleted);
        self::assertSame($before - 1, (int) $this->scalar('SELECT COUNT(*) FROM feed_event'));
    }

    /**
     * A faster private player, two slower ones opted out of rankings, and PLAYER_REGULAR's time
     *
     * @return array{string, string} puzzle id, PLAYER_REGULAR's time id
     */
    private function puzzleWithAPrivateAndTwoOptedOutSolvers(): array
    {
        $container = self::getContainer();
        $puzzle = $this->unsolvedPuzzle();
        $this->database->executeStatement(
            'UPDATE player SET ranking_opted_out = true WHERE id IN (:admin, :stripe)',
            ['admin' => PlayerFixture::PLAYER_ADMIN, 'stripe' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        self::insertFeedTime($container, PlayerFixture::PLAYER_PRIVATE, $puzzle, 3000, 600);
        self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzle, 3300, 500);
        self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 3400, 400);

        return [$puzzle, self::insertFeedTime($container, PlayerFixture::PLAYER_REGULAR, $puzzle, 3200, 60)];
    }

    private function unsolvedPuzzle(): string
    {
        return $this->scalar('SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id LIMIT 1');
    }

    /**
     * @param array<object> $events
     */
    private static function listedEvents(array $events): int
    {
        return count(array_filter($events, static fn (object $event): bool => $event instanceof PuzzleListedForSale));
    }

    private function feedRows(string $dedupeKey): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM feed_event WHERE dedupe_key = :key', ['key' => $dedupeKey]);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function scalar(string $sql, array $parameters = []): string
    {
        $value = $this->database->fetchOne($sql, $parameters);
        self::assertTrue(is_scalar($value), $sql);

        return (string) $value;
    }

    private function asyncTransport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        assert($transport instanceof InMemoryTransport);

        return $transport;
    }
}
