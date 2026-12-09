<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\BackfillFeedEvents;
use SpeedPuzzling\Web\Message\PruneFeedEvents;
use SpeedPuzzling\Web\Message\RecordResultInFeed;
use SpeedPuzzling\Web\Message\RefreshResultInFeed;
use SpeedPuzzling\Web\MessageHandler\BackfillFeedEventsHandler;
use SpeedPuzzling\Web\MessageHandler\PruneFeedEventsHandler;
use SpeedPuzzling\Web\MessageHandler\RecordResultInFeedHandler;
use SpeedPuzzling\Web\MessageHandler\RefreshResultInFeedHandler;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\FirstTryResolution;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Home's feed log writers (docs/features/home-feed/phase-2-feed.md "Write path"):
 * - the add-result flow only queues RecordResultInFeed on `async` - no feed row, no facts in the request;
 * - the async handler writes one row with its facts, idempotent; an edit refreshes it and never creates one;
 * - the backfill is idempotent and writes the same facts as the live path;
 * - the prune keeps 90 days.
 */
final class HomeFeedWritersTest extends KernelTestCase
{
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

    public function testImportedAndUnfinishedResultsGetNoRow(): void
    {
        // Copies of a finished solo result: imported from a spreadsheet, tracker-less, unfinished, logged a month late
        $source = $this->scalar(
            'SELECT id FROM puzzle_solving_time WHERE player_id IS NOT NULL AND pieces_placed IS NULL AND relay_result_id IS NULL ORDER BY tracked_at DESC LIMIT 1',
        );
        $this->database->executeStatement('CREATE TEMP TABLE writer_seed AS SELECT * FROM puzzle_solving_time WHERE id = :id', ['id' => $source]);
        $variants = [
            "created_via = 'spreadsheet_import'",
            'player_id = NULL',
            'pieces_placed = 100, seconds_to_solve = NULL',
            "finished_at = tracked_at - INTERVAL '30 days'",
        ];
        $skipped = [];

        foreach ($variants as $variant) {
            $id = Uuid::uuid7()->toString();
            $skipped[] = $id;
            $this->database->executeStatement("UPDATE writer_seed SET id = :id, {$variant}", ['id' => $id]);
            $this->database->executeStatement('INSERT INTO puzzle_solving_time SELECT * FROM writer_seed');
            $this->database->executeStatement('TRUNCATE writer_seed');
            $this->database->executeStatement('INSERT INTO writer_seed SELECT * FROM puzzle_solving_time WHERE id = :id', ['id' => $source]);
        }

        $handler = self::getContainer()->get(RecordResultInFeedHandler::class);

        foreach ($skipped as $timeId) {
            $handler(new RecordResultInFeed($timeId));
        }

        self::getContainer()->get(EntityManagerInterface::class)->flush();

        foreach ($skipped as $timeId) {
            self::assertSame(0, $this->feedRows('finish:' . $timeId), $timeId);
        }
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
