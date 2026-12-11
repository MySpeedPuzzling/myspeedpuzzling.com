<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetPuzzleIdsForSitemap;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The dates lie after GetPuzzleIdsForSitemap::PAGE_LAST_REBUILT_AT, the floor of every `lastmod`, unless a test
 * is about that floor.
 */
final class GetPuzzleIdsForSitemapTest extends KernelTestCase
{
    use OverridesFeatureFlagEnv;

    private GetPuzzleIdsForSitemap $query;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->query = self::getContainer()->get(GetPuzzleIdsForSitemap::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testLastmodIsTheLatestSolve(): void
    {
        // PUZZLE_500_01 has plenty of solves
        $this->setDates(PuzzleFixture::PUZZLE_500_01, addedAt: '2031-01-01 10:00:00', approvedAt: '2031-06-01 10:00:00', solvesTrackedAt: '2032-03-04 10:00:00');
        $this->database->executeStatement(
            "UPDATE puzzle_solving_time SET tracked_at = '2032-05-06 23:10:00'
             WHERE id = (SELECT id FROM puzzle_solving_time WHERE puzzle_id = :puzzleId ORDER BY id LIMIT 1)",
            ['puzzleId' => PuzzleFixture::PUZZLE_500_01],
        );

        self::assertSame('2032-05-06', $this->lastmodOf(PuzzleFixture::PUZZLE_500_01));
    }

    public function testLastmodIsTheApprovalWhenItCameLast(): void
    {
        $this->setDates(PuzzleFixture::PUZZLE_500_01, addedAt: '2031-01-01 10:00:00', approvedAt: '2032-08-09 10:00:00', solvesTrackedAt: '2031-02-02 10:00:00');

        self::assertSame('2032-08-09', $this->lastmodOf(PuzzleFixture::PUZZLE_500_01));
    }

    /**
     * A new name changes the page (title, "Also known as") - worth recrawling, also the image sitemap
     */
    public function testLastmodIsTheNamesChangeWhenItCameLast(): void
    {
        $this->setDates(PuzzleFixture::PUZZLE_500_01, addedAt: '2031-01-01 10:00:00', approvedAt: '2031-06-01 10:00:00', solvesTrackedAt: '2032-03-04 10:00:00');
        $this->database->executeStatement(
            "UPDATE puzzle SET names_changed_at = '2032-09-10 08:00:00', image = 'box.jpg' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_500_01],
        );

        self::assertSame('2032-09-10', $this->lastmodOf(PuzzleFixture::PUZZLE_500_01));

        $rows = array_values(array_filter(
            $this->query->approvedPageWithImages(limit: 10_000, offset: 0),
            static fn (array $row): bool => $row['id'] === PuzzleFixture::PUZZLE_500_01,
        ));
        self::assertSame('2032-09-10', $rows[0]['lastmod'] ?? null);

        // An older names change does not move it back
        $this->database->executeStatement(
            "UPDATE puzzle SET names_changed_at = '2031-02-02 08:00:00' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_500_01],
        );

        self::assertSame('2032-03-04', $this->lastmodOf(PuzzleFixture::PUZZLE_500_01));
    }

    public function testLastmodOfAPuzzleWithoutSolvesIsWhenItWasAdded(): void
    {
        $this->setDates(PuzzleFixture::PUZZLE_500_04, addedAt: '2031-01-01 10:00:00', approvedAt: null, solvesTrackedAt: null);

        self::assertSame('2031-01-01', $this->lastmodOf(PuzzleFixture::PUZZLE_500_04));
    }

    public function testLastmodWithoutAnyDateIsThePageRebuild(): void
    {
        $this->setDates(PuzzleFixture::PUZZLE_500_04, addedAt: null, approvedAt: null, solvesTrackedAt: null);

        self::assertSame(GetPuzzleIdsForSitemap::PAGE_LAST_REBUILT_AT, $this->lastmodOf(PuzzleFixture::PUZZLE_500_04));
    }

    /**
     * Every puzzle page changed at once (title, meta description, main content, structured data, links): no
     * `lastmod` is older than that day - in the image sitemap neither. A later change still wins.
     */
    public function testLastmodIsNeverEarlierThanThePageRebuild(): void
    {
        $this->setDates(PuzzleFixture::PUZZLE_500_01, addedAt: '2024-01-01 10:00:00', approvedAt: '2024-06-01 10:00:00', solvesTrackedAt: '2025-03-04 10:00:00');
        $this->database->executeStatement(
            "UPDATE puzzle SET names_changed_at = '2025-09-10 08:00:00', image = 'box.jpg' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_500_01],
        );

        self::assertSame(GetPuzzleIdsForSitemap::PAGE_LAST_REBUILT_AT, $this->lastmodOf(PuzzleFixture::PUZZLE_500_01));
        self::assertSame(GetPuzzleIdsForSitemap::PAGE_LAST_REBUILT_AT, $this->imageLastmodOf(PuzzleFixture::PUZZLE_500_01));

        foreach ($this->query->approvedPage(limit: 10_000, offset: 0) as $row) {
            self::assertGreaterThanOrEqual(GetPuzzleIdsForSitemap::PAGE_LAST_REBUILT_AT, $row['lastmod']);
        }

        foreach ($this->query->approvedPageWithImages(limit: 10_000, offset: 0) as $row) {
            self::assertGreaterThanOrEqual(GetPuzzleIdsForSitemap::PAGE_LAST_REBUILT_AT, $row['lastmod']);
        }

        // A solve logged after the rebuild moves it on
        $this->database->executeStatement(
            "UPDATE puzzle_solving_time SET tracked_at = '2031-07-08 09:00:00'
             WHERE id = (SELECT id FROM puzzle_solving_time WHERE puzzle_id = :puzzleId ORDER BY id LIMIT 1)",
            ['puzzleId' => PuzzleFixture::PUZZLE_500_01],
        );

        self::assertSame('2031-07-08', $this->lastmodOf(PuzzleFixture::PUZZLE_500_01));
        self::assertSame('2031-07-08', $this->imageLastmodOf(PuzzleFixture::PUZZLE_500_01));
    }

    public function testImagePagesUseTheSameLastmod(): void
    {
        $this->setDates(PuzzleFixture::PUZZLE_500_01, addedAt: '2031-01-01 10:00:00', approvedAt: null, solvesTrackedAt: '2032-03-04 10:00:00');
        $this->database->executeStatement(
            "UPDATE puzzle SET image = 'box.jpg' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_500_01],
        );

        $rows = array_values(array_filter(
            $this->query->approvedPageWithImages(limit: 10_000, offset: 0),
            static fn (array $row): bool => $row['id'] === PuzzleFixture::PUZZLE_500_01,
        ));

        self::assertCount(1, $rows);
        self::assertSame('2032-03-04', $rows[0]['lastmod']);
        self::assertSame('box.jpg', $rows[0]['image']);
    }

    /**
     * Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "As built: the guest view"): while it is on, the newest
     * write or edit of an entry a guest is shown moves lastmod - a private author's tip or an unanswered question never;
     * while dark nothing does
     */
    public function testLastmodTakesWhatGuestsReadOfQaOnlyWhileQaIsOn(): void
    {
        $puzzle = PuzzleFixture::PUZZLE_500_01;
        $this->setDates($puzzle, addedAt: '2031-01-01 10:00:00', approvedAt: '2031-06-01 10:00:00', solvesTrackedAt: '2032-03-04 10:00:00');
        $insert = function (string $kind, string $player, string $createdAt, null|string $questionId = null) use ($puzzle): string {
            $id = $this->database->fetchOne(
                "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at) VALUES (gen_uuid_v7(), :kind, :puzzle, :player, :question, 'en', 'Text', :createdAt) RETURNING id::text",
                ['kind' => $kind, 'puzzle' => $puzzle, 'player' => $player, 'question' => $questionId, 'createdAt' => $createdAt],
            );
            self::assertIsString($id);

            return $id;
        };
        $tip = $insert('tip', PlayerFixture::PLAYER_REGULAR, '2033-01-02 10:00:00');
        $insert('tip', PlayerFixture::PLAYER_PRIVATE, '2034-01-01 10:00:00');
        $question = $insert('question', PlayerFixture::PLAYER_REGULAR, '2033-07-01 10:00:00');

        self::assertSame('2032-03-04', $this->lastmodOf($puzzle), 'dark: Q&A moves nothing');

        $this->overrideFeatureFlagEnv('FEED_QA', true);

        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $this->query = self::getContainer()->get(GetPuzzleIdsForSitemap::class);
            $this->database = self::getContainer()->get(Connection::class);

            self::assertSame('2033-01-02', $this->lastmodOf($puzzle), 'the public tip, never the private one nor the unanswered question');

            $this->database->executeStatement("UPDATE puzzle_qa_entry SET edited_at = '2033-05-06 10:00:00' WHERE id = :id", ['id' => $tip]);
            self::assertSame('2033-05-06', $this->lastmodOf($puzzle), 'an edit');

            $insert('answer', PlayerFixture::PLAYER_WITH_STRIPE, '2033-08-09 10:00:00', $question);
            self::assertSame('2033-08-09', $this->lastmodOf($puzzle), 'the answer that opened the question to guests');
            $this->database->executeStatement("UPDATE puzzle SET image = 'box.jpg' WHERE id = :id", ['id' => $puzzle]);
            self::assertSame('2033-08-09', $this->imageLastmodOf($puzzle), 'the image sitemap too');
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    public function testPagingKeepsTheIdOrderAndEveryPuzzleOnce(): void
    {
        $all = array_column($this->query->approvedPage(limit: 10_000, offset: 0), 'id');
        $firstPage = array_column($this->query->approvedPage(limit: 5, offset: 0), 'id');
        $secondPage = array_column($this->query->approvedPage(limit: 5, offset: 5), 'id');

        self::assertCount($this->query->countApproved(), $all);
        self::assertSame(array_slice($all, 0, 10), [...$firstPage, ...$secondPage]);

        $sorted = $all;
        sort($sorted, SORT_STRING);
        self::assertSame($sorted, $all);
    }

    /**
     * @param null|string $solvesTrackedAt null = the puzzle has no solves at all
     */
    private function setDates(string $puzzleId, null|string $addedAt, null|string $approvedAt, null|string $solvesTrackedAt): void
    {
        $this->database->executeStatement(
            'UPDATE puzzle SET added_at = :addedAt, approved_at = :approvedAt WHERE id = :id',
            ['id' => $puzzleId, 'addedAt' => $addedAt, 'approvedAt' => $approvedAt],
        );

        if ($solvesTrackedAt === null) {
            $this->database->executeStatement(
                'DELETE FROM puzzle_solving_time WHERE puzzle_id = :puzzleId',
                ['puzzleId' => $puzzleId],
            );

            return;
        }

        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET tracked_at = :trackedAt WHERE puzzle_id = :puzzleId',
            ['puzzleId' => $puzzleId, 'trackedAt' => $solvesTrackedAt],
        );
    }

    private function imageLastmodOf(string $puzzleId): string
    {
        foreach ($this->query->approvedPageWithImages(limit: 10_000, offset: 0) as $row) {
            if ($row['id'] === $puzzleId) {
                return $row['lastmod'];
            }
        }

        self::fail(sprintf('Puzzle %s is not in the image sitemap', $puzzleId));
    }

    private function lastmodOf(string $puzzleId): string
    {
        foreach ($this->query->approvedPage(limit: 10_000, offset: 0) as $row) {
            if ($row['id'] === $puzzleId) {
                return $row['lastmod'];
            }
        }

        self::fail(sprintf('Puzzle %s is not in the sitemap', $puzzleId));
    }
}
